<?php

namespace Tests\Feature\Sync;

use App\Jobs\Notion\SyncNotion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_full_sync_is_queued_in_postgresql_before_any_network_call(): void
    {
        Http::fake();
        config(['queue.default' => 'database']);

        $this->artisan('kb:sync --full')->assertSuccessful();

        Http::assertNothingSent();
        $job = DB::table('jobs')->sole();
        $this->assertSame(SyncNotion::class, json_decode($job->payload, true)['displayName']);
        $this->assertSame(0, $job->attempts);
    }
}
