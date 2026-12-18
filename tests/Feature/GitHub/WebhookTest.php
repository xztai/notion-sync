<?php

namespace Tests\Feature\GitHub;

use App\Jobs\GitHub\SyncGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    private const DELIVERY = '301978b0-a6c1-11ee-bd82-3944ebb36914';

    private const PUSH = '{"repository":{"full_name":"example/manual"}, "ref":"refs/heads/main"}';

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->secret = bin2hex(random_bytes(24));
        config([
            'github.repo' => 'example/manual',
            'github.webhook_secret' => $this->secret,
            'queue.connections.database.after_commit' => true,
        ]);
    }

    public function test_a_verified_push_is_queued_exactly_once_even_if_default_queue_is_synchronous(): void
    {
        $this->send()->assertAccepted()->assertExactJson(['status' => 'queued']);
        $this->send()->assertOk()->assertExactJson(['status' => 'duplicate']);
        $delivery = DB::table('webhook_deliveries')->sole();
        $this->assertSame(self::DELIVERY, $delivery->delivery_id);
        $this->assertSame('github', $delivery->provider);
        $this->assertSame('push', $delivery->event_type);

        $job = DB::table('jobs')->sole();
        $this->assertSame(SyncGuide::class, json_decode($job->payload, true)['displayName']);
        $this->assertStringNotContainsString($this->secret, $job->payload);
        $this->assertStringNotContainsString('example/manual', $job->payload);
        $this->send(delivery: 'c5918c15-d183-4d86-bc4c-686131acaa72')->assertAccepted();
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

        config(['github.webhook_secret' => '']);
        $this->send(signature: 'sha256='.hash_hmac('sha256', self::PUSH, ''))->assertForbidden();
        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_ping_and_irrelevant_events_do_not_consume_a_delivery_id(): void
    {
        $this->send(event: 'ping', body: '{}', delivery: '')->assertOk()->assertExactJson(['status' => 'ok']);
        $this->send(event: 'issues')->assertNoContent();
        $this->send(body: str_replace('main', 'topic', self::PUSH))->assertNoContent();
        $this->send(body: str_replace('example/manual', 'other/manual', self::PUSH))->assertNoContent();

        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[DataProvider('malformedPushes')]
    public function test_a_signed_push_requires_a_delivery_id_repository_and_ref(string $delivery, string $body): void
    {
        $this->send(body: $body, delivery: $delivery)->assertUnprocessable()->assertJsonStructure(['message']);
        $this->assertDatabaseCount('webhook_deliveries', 0);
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
            ->assertDontSee($this->secret);

        $this->assertDatabaseCount('webhook_deliveries', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    private function send(
        string $event = 'push',
        string $body = self::PUSH,
        string $delivery = self::DELIVERY,
        ?string $signature = null,
        bool $https = true,
    ): TestResponse {
        $url = ($https ? 'https' : 'http').'://localhost/api/webhooks/github';

        return $this->call('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_GITHUB_DELIVERY' => $delivery,
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? $this->signature($body),
        ], content: $body);
    }

    private function signature(string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $this->secret);
    }
}
