<?php

namespace Tests\Feature\Sync;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProbeNotionTest extends TestCase
{
    private const EMPTY_LIST = ['object' => 'list', 'results' => [], 'has_more' => false, 'next_cursor' => null];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        config([
            'services.notion.token' => 'test-only',
            'services.notion.data_source_id' => 'demo',
        ]);
    }

    public function test_the_probe_waits_for_retry_after_and_returns_only_the_complete_count(): void
    {
        $pages = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true);
        $sequence = Http::fakeSequence()->push([], 429, ['Retry-After' => '2']);

        foreach ($pages as $i => $page) {
            $sequence->push([
                'object' => 'list',
                'results' => [$page],
                'has_more' => $i < 2,
                'next_cursor' => $i < 2 ? 'next-'.$i : null,
            ]);
        }

        $start = now();
        $this->artisan('kb:probe')->expectsOutput('pages=3 status=ok')->assertSuccessful();

        $this->assertGreaterThanOrEqual(2, $start->diffInSeconds(now()));
        Http::assertSentCount(4);
        Http::assertSequencesAreEmpty();
    }

    public function test_throttling_cannot_trigger_unbounded_retries(): void
    {
        Http::fake(fn () => Http::response([], 529, ['Retry-After' => '2']));

        $this->artisan('kb:probe')->expectsOutput('status=rate_limited')->assertFailed();

        Http::assertSentCount(3);
    }

    #[DataProvider('permanentFailures')]
    public function test_the_probe_does_not_repeat_or_print_private_error_details(int $status, string $reason): void
    {
        Http::fake(fn () => Http::response([
            'message' => 'private details and test-only',
            'additional_data' => ['rate_limit_reason' => 'public_api_request_blocked'],
        ], $status));

        $this->artisan('kb:probe')
            ->expectsOutput('status='.$reason)
            ->doesntExpectOutputToContain('test-only')
            ->doesntExpectOutputToContain('private')
            ->assertFailed();

        Http::assertSentCount(1);
    }

    public static function permanentFailures(): array
    {
        return [[401, 'access_denied'], [403, 'access_denied'], [404, 'http_404'], [429, 'access_denied']];
    }

    public function test_connection_errors_do_not_echo_the_proxy(): void
    {
        Http::fake(['*' => Http::failedConnection('proxy.example')]);

        $this->artisan('kb:probe')
            ->expectsOutput('status=connection_failed')
            ->doesntExpectOutputToContain('proxy.example')
            ->assertFailed();
    }

    #[DataProvider('invalidLists')]
    public function test_bad_responses_do_not_report_success(array $changes, string $reason): void
    {
        Http::fake(fn () => Http::response(array_replace(self::EMPTY_LIST, $changes)));

        $this->artisan('kb:probe')->expectsOutput('status='.$reason)->assertFailed();
    }

    public static function invalidLists(): array
    {
        return [
            'missing cursor' => [['has_more' => true], 'invalid_cursor'],
            'incomplete' => [['request_status' => ['type' => 'incomplete']], 'incomplete_response'],
            'missing flag' => [['results' => [['id' => 'p', 'object' => 'page']]], 'invalid_page_schema'],
            'invalid continuation' => [['has_more' => 'false'], 'invalid_response'],
            'invalid results' => [['results' => null], 'invalid_response'],
        ];
    }

    public function test_a_repeated_cursor_stops_the_scan(): void
    {
        $page = [...self::EMPTY_LIST, 'has_more' => true, 'next_cursor' => 'same'];
        Http::fakeSequence()->push($page)->push($page);

        $this->artisan('kb:probe')->expectsOutput('status=invalid_cursor')->assertFailed();
        Http::assertSentCount(2);
    }

    public function test_missing_credentials_do_not_send_a_request(): void
    {
        config(['services.notion.token' => '']);
        Http::fake();

        $this->artisan('kb:probe')->expectsOutput('status=not_configured')->assertFailed();

        Http::assertNothingSent();
    }
}
