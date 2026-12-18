<?php

namespace Tests\Feature\Sync;

use App\Jobs\Notion\SyncNotion;
use App\Jobs\WorkerHeartbeat;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_both_modes_share_a_dispatch_lock_in_postgresql(): void
    {
        config(['queue.default' => 'database', 'cache.default' => 'database']);

        $this->artisan('kb:sync')->assertSuccessful();
        $this->artisan('kb:sync --full')->assertSuccessful();
        $this->artisan('kb:sync')->assertSuccessful();

        $this->assertDatabaseCount('jobs', 1);
    }

    #[DataProvider('scheduledTimes')]
    public function test_the_scheduler_only_dispatches_work_and_the_worker_sets_the_heartbeat(
        string $time, ?bool $full, bool $configured
    ): void {
        $this->travelTo(CarbonImmutable::parse("2026-12-17T{$time}:00Z"));
        config([
            'services.notion.token' => $configured ? 'test-only' : '',
            'services.notion.data_source_id' => 'demo',
        ]);
        Queue::fake();
        $this->artisan('schedule:run')->assertSuccessful();

        if ($full === null) {
            Queue::assertNotPushed(SyncNotion::class);
        } else {
            Queue::assertPushed(SyncNotion::class, fn ($job) => $job->full === $full);
        }

        Queue::assertPushed(WorkerHeartbeat::class, 1);
        $this->assertNull(Cache::get('worker:heartbeat'));
        $this->travel(5)->minutes();
        (new WorkerHeartbeat)->handle();
        $this->assertSame(now()->timestamp, Cache::get('worker:heartbeat'));
    }

    public static function scheduledTimes(): array
    {
        return [
            'nightly full' => ['02:05', true, true],
            'ten-minute delta' => ['12:40', false, true],
            'heartbeat only' => ['12:41', null, true],
            'unconfigured source' => ['12:40', null, false],
        ];
    }
}
