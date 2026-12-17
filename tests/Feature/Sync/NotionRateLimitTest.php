<?php

namespace Tests\Feature\Sync;

use App\Services\Notion\NotionClient;
use App\Services\Notion\NotionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const EMPTY_LIST = ['object' => 'list', 'results' => [], 'has_more' => false, 'next_cursor' => null];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'cache.default' => 'database',
            'services.notion.token' => 'test-only',
            'services.notion.data_source_id' => 'demo',
        ]);
    }

    public function test_seven_requests_share_a_real_interval_across_client_instances(): void
    {
        $starts = [];
        Http::fake(function () use (&$starts) {
            $starts[] = hrtime(true);

            return Http::response(self::EMPTY_LIST);
        });

        for ($i = 0; $i < 7; $i++) {
            iterator_count(app(NotionClient::class)->pages());
        }

        $this->assertCount(7, $starts);
        foreach (array_slice($starts, 1) as $index => $start) {
            $this->assertGreaterThanOrEqual(350_000_000, $start - $starts[$index]);
        }
    }

    #[DataProvider('throttledStatuses')]
    public function test_retry_after_applies_to_the_next_client_too(int $status): void
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::fakeSequence()->push([], $status, ['Retry-After' => '2'])->push(self::EMPTY_LIST);

        for ($i = 0; $i < 2; $i++) {
            try {
                iterator_count(app(NotionClient::class)->pages());
                $this->fail('A new client must respect the same cooldown.');
            } catch (NotionException $error) {
                $this->assertTrue($error->retryable);
                $this->assertSame(2, $error->retryAfter);
            }
        }

        Http::assertSentCount(1);
        $this->travel(2)->seconds();
        $this->assertSame(0, iterator_count(app(NotionClient::class)->pages()));
        Http::assertSentCount(2);
    }

    public static function throttledStatuses(): array
    {
        return [[429], [529]];
    }
}
