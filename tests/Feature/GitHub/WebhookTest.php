<?php

namespace Tests\Feature\GitHub;

use App\Jobs\GitHub\SyncGuide;
use App\Models\GitHubConnection;
use App\Services\Notion\NotionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use CreatesGitHubConnections;
    use RefreshDatabase;

    private const DELIVERY = '301978b0-a6c1-11ee-bd82-3944ebb36914';

    private const PUSH = '{"repository":{"full_name":"Example/Manual_Repo"}, "ref":"refs/heads/main"}';

    private GitHubConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->connection = $this->githubConnection(['access_token' => Str::random(48)]);
        config([
            'queue.connections.database.after_commit' => true,
            'services.notion.client_id' => 'test-client-id',
            'services.notion.client_secret' => 'test-client-secret',
        ]);
    }

    public function test_a_verified_push_is_queued_exactly_once_even_if_default_queue_is_synchronous(): void
    {
        $this->send()->assertAccepted()->assertExactJson(['status' => 'queued']);
        $this->send()->assertOk()->assertExactJson(['status' => 'duplicate']);
        $delivery = DB::table('github_webhook_deliveries')->sole();
        $this->assertSame(self::DELIVERY, $delivery->delivery_id);
        $this->assertSame($this->connection->id, $delivery->github_connection_id);

        $job = DB::table('jobs')->sole();
        $this->assertSame(SyncGuide::class, json_decode($job->payload, true)['displayName']);
        $this->assertStringNotContainsString($this->connection->webhook_secret, $job->payload);
        $this->assertStringNotContainsString($this->connection->access_token, $job->payload);
        $this->assertStringNotContainsString($this->connection->repository, $job->payload);
        $other = $this->githubConnection();
        $this->send(connection: $other, signature: $this->signature(self::PUSH))->assertForbidden();
        $this->send(connection: $other)->assertAccepted();
        $this->assertDatabaseCount('github_webhook_deliveries', 2);
        $this->assertDatabaseCount('jobs', 2);
        Http::assertNothingSent();
    }

    public function test_https_and_an_exact_signature_are_required_before_decoding(): void
    {
        $this->send(https: false)->assertForbidden();
        $this->send(signature: '')->assertForbidden();
        $this->send(body: self::PUSH."\n", signature: $this->signature(self::PUSH))->assertForbidden();
        $this->send(body: '{', signature: 'sha256=incorrect')->assertForbidden();
        $this->send(event: 'ping', signature: 'invalid')->assertForbidden();

        $this->send(signature: 'sha256='.hash_hmac('sha256', self::PUSH, ''))->assertForbidden();
        $this->send(webhookId: (string) Str::uuid())->assertForbidden();
        $this->postJson('/api/webhooks/github')->assertNotFound();
        $this->assertDatabaseCount('github_webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_ping_and_irrelevant_events_do_not_consume_a_delivery_id(): void
    {
        $this->send(event: 'ping', body: '{"repository":{"full_name":"Other/Repo"}}')->assertNoContent();
        $this->assertNull($this->connection->fresh()->last_ping_at);
        $this->send(event: 'ping', body: '{"repository":{"full_name":"Example/Manual_Repo"}}', delivery: '')
            ->assertOk()->assertExactJson(['status' => 'ok']);
        $this->assertNotNull($this->connection->fresh()->last_ping_at);
        $this->send(event: 'issues')->assertNoContent();
        $this->send(body: str_replace('main', 'topic', self::PUSH))->assertNoContent();
        $this->send(body: str_replace('Example/Manual_Repo', 'other/manual', self::PUSH))->assertNoContent();

        $this->assertDatabaseCount('github_webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[DataProvider('malformedPushes')]
    public function test_a_signed_push_requires_a_delivery_id_repository_and_ref(string $delivery, string $body): void
    {
        $this->send(body: $body, delivery: $delivery)->assertUnprocessable()->assertJsonStructure(['message']);
        $this->assertDatabaseCount('github_webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedPushes(): iterable
    {
        yield 'missing delivery' => ['', self::PUSH];
        yield 'invalid delivery' => ['invalid', self::PUSH];
        yield 'malformed JSON' => [self::DELIVERY, '{'];
        yield 'missing ref' => [self::DELIVERY, '{"repository":{"full_name":"example/manual"}}'];
        yield 'missing repository' => [self::DELIVERY, '{"ref":"refs/heads/main"}'];
        yield 'invalid ref' => [self::DELIVERY, '{"repository":{"full_name":"example/manual"},"ref":[]}'];
    }

    public function test_failed_enqueue_rolls_back_the_delivery_as_well(): void
    {
        config(['queue.connections.database.table' => 'missing_queue_table']);

        $this->send()
            ->assertServiceUnavailable()
            ->assertJsonStructure(['message'])
            ->assertDontSee('missing_queue_table')
            ->assertDontSee($this->connection->webhook_secret);

        $this->assertDatabaseCount('github_webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_manual_sync_uses_only_the_signed_in_connection(): void
    {
        $other = $this->githubConnection();
        $this->post('/github/sync')->assertForbidden();
        $this->assertDatabaseCount('jobs', 0);

        $this->withSession([NotionSettings::SESSION_CONNECTION => $this->connection->notion_connection_id])
            ->post('/github/sync', ['connectionId' => $other->id])->assertRedirectToRoute('github.index');

        $payload = json_decode(DB::table('jobs')->sole()->payload, true, flags: JSON_THROW_ON_ERROR);
        $job = unserialize($payload['data']['command'], ['allowed_classes' => [SyncGuide::class]]);
        $this->assertSame($this->connection->id, $job->connectionId);
        $this->assertSame($this->connection->generation, $job->generation);
    }

    private function send(
        string $event = 'push',
        string $body = self::PUSH,
        string $delivery = self::DELIVERY,
        ?string $signature = null,
        bool $https = true,
        ?GitHubConnection $connection = null,
        ?string $webhookId = null,
    ): TestResponse {
        $connection ??= $this->connection;
        $url = ($https ? 'https' : 'http').'://localhost/api/webhooks/github/'.($webhookId ?? $connection->webhook_id);

        return $this->call('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_GITHUB_DELIVERY' => $delivery,
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? $this->signature($body, $connection),
        ], content: $body);
    }

    private function signature(string $body, ?GitHubConnection $connection = null): string
    {
        return 'sha256='.hash_hmac('sha256', $body, ($connection ?? $this->connection)->webhook_secret);
    }
}
