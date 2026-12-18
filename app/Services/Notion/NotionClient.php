<?php

namespace App\Services\Notion;

use Carbon\CarbonImmutable;
use Generator;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

final class NotionClient
{
    private const API = 'https://api.notion.com/v1';

    public function __construct(private readonly NotionRateLimiter $limiter) {}

    /**
     * Read active pages including drafts so a cleared checkbox can unpublish an article.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function pages(int $pageSize = 100, ?CarbonImmutable $editedSince = null): Generator
    {
        $source = config('services.notion.data_source_id');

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
        $token = config('services.notion.token');

        if (! is_string($token) || blank($token)) {
            throw new NotionException('not_configured');
        }

        return $this->limiter->run(fn () => $this->send($method, $path, $parameters));
    }

    /** @return array<string, mixed> */
    private function send(string $method, string $path, array $parameters): array
    {
        try {
            $response = Http::asJson()->acceptJson()
                ->withToken(config('services.notion.token'))
                ->withHeader('Notion-Version', config('services.notion.version'))
                ->withOptions(['proxy' => (string) config('services.notion.proxy')])
                ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->send($method, self::API.$path, [$method === 'POST' ? 'json' : 'query' => $parameters]);
        } catch (ConnectionException|GuzzleException) {
            throw new NotionException('connection_failed', retryable: true);
        }

        if ($response->unauthorized() || $response->forbidden()
            || ($response->status() === 429 && $response->json('additional_data.rate_limit_reason') === 'public_api_request_blocked')) {
            throw new NotionException('access_denied');
        }

        if (in_array($response->status(), [429, 529], true)) {
            $seconds = $response->header('Retry-After') ?: $response->json('additional_data.retry_after', 10);

            throw NotionException::throttled((int) $seconds);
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
