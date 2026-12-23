<?php

namespace App\Services\Notion;

use App\Models\NotionConnection;
use Carbon\CarbonImmutable;
use Generator;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use SensitiveParameter;

final class NotionClient
{
    private const API = 'https://api.notion.com/v1';

    private ?NotionConnection $connection = null;

    public function __construct(
        private readonly NotionRateLimiter $limiter,
        private readonly NotionOAuth $oauth,
    ) {}

    /** Bind requests to the authorization that supplied the data source. */
    public function forConnection(NotionConnection $connection): self
    {
        $client = clone $this;
        $client->connection = $connection;

        return $client;
    }

    /** @return Generator<int, array{id: string, name: string}> Read selectable data sources. */
    public function dataSources(): Generator
    {
        foreach ($this->paginate('POST', '/search', ['filter' => ['property' => 'object', 'value' => 'data_source']]) as $source) {
            if ($this->usableSource($source)) {
                yield $this->sourceSummary($source);
            }
        }
    }

    /** @return array{id: string, name: string} Independently validate a selection. */
    public function dataSource(string $id): array
    {
        $source = $this->request('GET', '/data_sources/'.rawurlencode($id), []);

        if (! $this->usableSource($source) || strcasecmp($source['id'], $id) !== 0) {
            throw new NotionException('invalid_data_source');
        }

        return $this->sourceSummary($source);
    }

    /**
     * Read active pages including drafts so a cleared checkbox can unpublish an article.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function pages(int $pageSize = 100, ?CarbonImmutable $editedSince = null, ?string $sourceId = null): Generator
    {
        $source = $this->connection === null ? config('services.notion.data_source_id') : $sourceId;

        if (! is_string($source) || blank($source)) {
            throw new NotionException('not_configured');
        }

        if ($pageSize < 1 || $pageSize > 100) {
            throw new InvalidArgumentException('Page size must be between 1 and 100.');
        }

        // Passing an associative query array would lose the repeated parameter.
        $path = '/data_sources/'.rawurlencode($source).'/query?filter_properties=title&filter_properties=Published';
        $parameters = ['result_type' => 'page', 'page_size' => $pageSize];

        if ($editedSince !== null) {
            $parameters['filter'] = [
                'timestamp' => 'last_edited_time',
                'last_edited_time' => ['on_or_after' => $editedSince->utc()->format('Y-m-d\TH:i:s.v\Z')],
            ];
        }

        foreach ($this->paginate('POST', $path, $parameters) as $page) {
            $flag = $page['properties']['Published'] ?? null;

            if (($page['object'] ?? null) !== 'page'
                || ($flag['type'] ?? null) !== 'checkbox'
                || ! is_bool($flag['checkbox'] ?? null)) {
                throw new NotionException('invalid_page_schema');
            }

            yield $page;
        }
    }

    /** @return Generator<int, array<string, mixed>> Direct children in source order. */
    public function children(string $parentId): Generator
    {
        $path = '/blocks/'.rawurlencode($parentId).'/children';

        foreach ($this->paginate('GET', $path, ['page_size' => 100]) as $block) {
            if (($block['object'] ?? null) !== 'block'
                || ! is_string($block['type'] ?? null)
                || ! is_bool($block['has_children'] ?? null)) {
                throw new NotionException('invalid_block_schema');
            }

            yield $block;
        }
    }

    /** Fetch a fresh file URL for the original block only. */
    public function block(string $id): array
    {
        $block = $this->request('GET', '/blocks/'.rawurlencode($id), []);

        if (($block['object'] ?? null) !== 'block' || ($block['id'] ?? null) !== $id || ($block['in_trash'] ?? false)) {
            throw new NotionException('invalid_block_schema');
        }

        return $block;
    }

    private function usableSource(array $source): bool
    {
        return ($source['object'] ?? null) === 'data_source' && Str::isUuid($source['id'] ?? null)
            && ! ($source['in_trash'] ?? false) && ! ($source['is_archived'] ?? false)
            && ($source['properties']['Published']['type'] ?? null) === 'checkbox'
            && collect($source['properties'])->contains(fn ($property) => ($property['type'] ?? null) === 'title');
    }

    private function sourceSummary(array $source): array
    {
        $title = collect($source['title'] ?? [])->pluck('plain_text')->implode('');

        return ['id' => strtolower($source['id']), 'name' => filled($title) ? $title : $source['id']];
    }

    /** @return Generator<int, array<string, mixed>> */
    private function paginate(string $method, string $path, array $parameters): Generator
    {
        $cursors = [];

        do {
            $response = $this->request($method, $path, $parameters);
            $results = $response['results'] ?? null;
            $more = $response['has_more'] ?? null;
            $cursor = $response['next_cursor'] ?? null;

            if (($response['object'] ?? null) !== 'list' || ! is_bool($more)
                || ! is_array($results) || ! array_is_list($results)) {
                throw new NotionException('invalid_response');
            }

            if (array_key_exists('request_status', $response)
                && ($response['request_status']['type'] ?? null) !== 'complete') {
                throw new NotionException('incomplete_response');
            }

            if ($more) {
                if (! is_string($cursor) || blank($cursor) || isset($cursors[$cursor])) {
                    throw new NotionException('invalid_cursor');
                }

                $cursors[$cursor] = true;
                $parameters['start_cursor'] = $cursor;
            } elseif ($cursor !== null) {
                throw new NotionException('invalid_cursor');
            }

            foreach ($results as $item) {
                if (! is_array($item) || ! is_string($item['id'] ?? null) || blank($item['id'])) {
                    throw new NotionException('invalid_response');
                }

                yield $item;
            }
        } while ($more);
    }

    /** @return array<string, mixed> */
    private function request(string $method, string $path, array $parameters): array
    {
        $connection = $this->connection;
        $token = $connection === null
            ? (NotionSettings::usesOAuth() ? null : config('services.notion.token'))
            : $this->oauth->accessToken($connection);

        if (! is_string($token) || blank($token)) {
            throw new NotionException('not_configured');
        }

        $response = $this->limitedRequest($method, $path, $parameters, $token);
        if ($connection !== null && $response->unauthorized()) {
            $token = $this->oauth->accessToken($connection, $token);
            $response = $this->limitedRequest($method, $path, $parameters, $token);

            if ($response->unauthorized()) {
                $this->oauth->reject($connection, $token);

                throw new NotionException('oauth_reauthorize');
            }
        }

        return $this->data($response);
    }

    private function limitedRequest(
        string $method,
        string $path,
        array $parameters,
        #[SensitiveParameter] string $token,
    ): Response {
        return $this->limiter->run(function () use ($method, $path, $parameters, $token) {
            try {
                $response = Http::asJson()->acceptJson()
                    ->withToken($token)
                    ->withHeader('Notion-Version', config('services.notion.version'))
                    ->withOptions(['proxy' => (string) config('services.notion.proxy')])
                    ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                    ->send($method, self::API.$path, [$method === 'POST' ? 'json' : 'query' => $parameters]);
            } catch (ConnectionException|GuzzleException) {
                throw new NotionException('connection_failed', retryable: true);
            }

            if (in_array($response->status(), [429, 529], true)
                && $response->json('additional_data.rate_limit_reason') !== 'public_api_request_blocked') {
                $seconds = $response->header('Retry-After') ?: $response->json('additional_data.retry_after', 10);

                throw NotionException::throttled((int) $seconds);
            }

            return $response;
        }, $this->connection?->bot_id);
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        if ($response->unauthorized() || $response->forbidden()
            || ($response->status() === 429 && $response->json('additional_data.rate_limit_reason') === 'public_api_request_blocked')) {
            throw new NotionException('access_denied');
        }

        if (! $response->ok()) {
            throw new NotionException('http_'.$response->status(), retryable: $response->serverError());
        }

        $data = $response->json();

        if (! is_array($data)) {
            throw new NotionException('invalid_response');
        }

        return $data;
    }
}
