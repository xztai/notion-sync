<?php

namespace App\Services\Notion;

use App\Models\NotionConnection;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SensitiveParameter;

final class NotionOAuth
{
    private const AUTHORIZE = 'https://api.notion.com/v1/oauth/authorize';

    private const TOKEN = 'https://api.notion.com/v1/oauth/token';

    /** Ask Notion for authorization owned by the consenting user. */
    public function authorizationUrl(#[SensitiveParameter] string $state): string
    {
        return self::AUTHORIZE.'?'.http_build_query([
            'client_id' => config('services.notion.client_id'),
            'redirect_uri' => NotionSettings::redirectUri(),
            'response_type' => 'code',
            'owner' => 'user',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{connection: NotionConnection, previousSource: ?string} Require revalidation after grant changes. */
    public function authorize(#[SensitiveParameter] string $code): array
    {
        $grant = $this->request([
            'grant_type' => 'authorization_code',
            'redirect_uri' => NotionSettings::redirectUri(),
            'code' => $code,
        ]);
        $workspaceId = $grant['workspace_id'] ?? null;
        $userId = data_get($grant, 'owner.user.id');
        $botId = $grant['bot_id'] ?? null;

        if (data_get($grant, 'owner.type') !== 'user'
            || ! Str::isUuid($workspaceId) || ! Str::isUuid($userId) || ! Str::isUuid($botId)) {
            throw new NotionException('oauth_invalid_identity');
        }

        $identity = ['workspace_id' => strtolower($workspaceId), 'user_id' => strtolower($userId)];
        $tokens = $this->tokenAttributes($grant) + ['bot_id' => strtolower($botId)];

        return DB::transaction(function () use ($identity, $tokens) {
            $connection = NotionConnection::firstOrCreate($identity, $tokens);
            $connection = NotionConnection::lockForUpdate()->findOrFail($connection->id);
            $previousSource = $connection->sources()->whereKey($connection->active_source_id)->value('data_source_id');
            $connection->update($tokens + [
                'active_source_id' => null,
                'selection_version' => $connection->selection_version + 1,
                'needs_reauthorization' => false,
            ]);

            return ['connection' => $connection, 'previousSource' => $previousSource];
        });
    }

    /** Refresh on expiry or rejection, sharing a rotated grant with concurrent callers. */
    public function accessToken(
        NotionConnection $selection,
        #[SensitiveParameter] ?string $rejectedToken = null,
    ): string {
        $current = $this->currentConnection($selection);
        if (! $this->needsRefresh($current, $rejectedToken)) {
            return $current->access_token;
        }

        $token = DB::transaction(function () use ($selection, $rejectedToken) {
            $current = $this->currentConnection($selection, lock: true);
            if (! $this->needsRefresh($current, $rejectedToken)) {
                return $current->access_token;
            }

            try {
                $grant = $this->request(['grant_type' => 'refresh_token', 'refresh_token' => $current->refresh_token]);
                $current->update($this->tokenAttributes($grant));
            } catch (NotionException $error) {
                if ($error->getMessage() !== 'oauth_reauthorize') {
                    throw $error;
                }

                $current->update(['needs_reauthorization' => true]);

                return null;
            }

            return $current->access_token;
        });

        return $token ?? throw new NotionException('oauth_reauthorize');
    }

    /** Hide snapshots after credentials fail even after rotation. */
    public function reject(NotionConnection $selection, #[SensitiveParameter] string $token): void
    {
        DB::transaction(function () use ($selection, $token) {
            $current = $this->currentConnection($selection, lock: true);
            if (hash_equals($current->access_token, $token)) {
                $current->update(['needs_reauthorization' => true]);
            }
        });
    }

    private function currentConnection(NotionConnection $selection, bool $lock = false): NotionConnection
    {
        if (! NotionSettings::oauthConfigured()) {
            throw new NotionException('not_configured');
        }

        $connection = NotionConnection::query()->when($lock, fn ($query) => $query->lockForUpdate())->find($selection->id);
        if ($connection === null || $connection->selection_version !== $selection->selection_version) {
            throw new NotionException('oauth_stale_selection');
        }

        if ($connection->needs_reauthorization) {
            throw new NotionException('oauth_reauthorize');
        }

        return $connection;
    }

    private function needsRefresh(NotionConnection $connection, #[SensitiveParameter] ?string $rejectedToken): bool
    {
        return ($rejectedToken !== null && hash_equals($connection->access_token, $rejectedToken))
            || ($connection->expires_at !== null && $connection->expires_at->isPast());
    }

    private function tokenAttributes(#[SensitiveParameter] array $grant): array
    {
        $accessToken = $grant['access_token'] ?? null;
        $refreshToken = $grant['refresh_token'] ?? null;
        $seconds = filter_var($grant['expires_in'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (! is_string($accessToken) || blank($accessToken) || ! is_string($refreshToken) || blank($refreshToken)) {
            throw new NotionException('oauth_invalid_response');
        }

        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_at' => $seconds === false ? null : now('UTC')->addSeconds($seconds),
        ];
    }

    private function request(#[SensitiveParameter] array $payload): array
    {
        try {
            $response = Http::asJson()->acceptJson()
                ->withBasicAuth(config('services.notion.client_id'), config('services.notion.client_secret'))
                ->withHeader('Notion-Version', config('services.notion.version'))
                ->withOptions(['proxy' => (string) config('services.notion.proxy')])
                ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->post(self::TOKEN, $payload);
        } catch (ConnectionException|GuzzleException) {
            throw new NotionException('connection_failed', retryable: true);
        }

        if (in_array($response->status(), [429, 529], true)) {
            throw NotionException::throttled((int) ($response->header('Retry-After') ?: 10));
        }

        if ($response->failed() && ($response->json('error') ?? $response->json('code')) === 'invalid_grant') {
            throw new NotionException('oauth_reauthorize');
        }

        if (! $response->successful()) {
            throw new NotionException('oauth_failed', retryable: $response->serverError());
        }

        $grant = $response->json();

        return is_array($grant) ? $grant : throw new NotionException('oauth_invalid_response');
    }
}
