<?php

namespace Tests\Feature\Sync;

use App\Jobs\Notion\SyncNotion;
use App\Models\Article;
use App\Models\SyncRun;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class RetryNotionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeSecond();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        config([
            'queue.default' => 'database',
            'cache.default' => 'database',
            'services.notion.token' => 'test-only',
            'services.notion.data_source_id' => 'demo',
            'services.notion.proxy' => 'http://example.test:8888',
        ]);
    }

    public function test_a_selected_failed_job_recovers_without_duplicating_articles(): void
    {
        $page = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true)[0];
        $batch = ['object' => 'list', 'results' => [$page], 'has_more' => false, 'next_cursor' => null];
        $blocks = [...$batch, 'results' => []];
        $failure = ['message' => 'https://private.example.test/image?signature=do-not-log'];
        Http::fakeSequence()
            ->push($batch)->push($blocks)
            ->push($failure, 503)->push($failure, 503)->push($failure, 503)
            ->push($batch)->push($blocks);

        app(NotionImporter::class)->run();
        $id = Article::sole()->id;
        $before = DB::table('sync_states')->sole()->checkpoint_at;
        $this->travel(1)->minute();
        Log::spy();
        $this->artisan('kb:sync --full')->assertSuccessful();
        foreach ([1 => 10, 2 => 30] as $attempt => $delay) {
            $this->workOnce();
            $pending = DB::table('jobs')->sole();
            $this->assertSame($attempt, $pending->attempts);
            $this->assertSame(now()->timestamp + $delay, $pending->available_at);
            $this->assertDatabaseCount('failed_jobs', 0);
            $this->travel($delay)->seconds();
        }

        $this->workOnce();
        $this->assertDatabaseCount('jobs', 0);
        $failed = DB::table('failed_jobs')->sole();
        $this->assertStringContainsString('http_503', $failed->exception);
        foreach (['test-only', 'example.test', 'do-not-log'] as $sensitive) {
            $this->assertStringNotContainsString($sensitive, $failed->payload.$failed->exception);
        }
        $this->assertSame($before, DB::table('sync_states')->sole()->checkpoint_at);
        $this->assertSame(3, SyncRun::where('status', 'failed')->count());
        Log::shouldHaveReceived('log')->with('warning', 'Notion import', [
            'run_id' => SyncRun::max('id'),
            'source' => 'notion',
            'mode' => 'full',
            'status' => 'failed',
            'attempt' => 3,
            'error_code' => 'http_503',
            'seen' => 0,
            'updated' => 0,
            'skipped' => 0,
            'hidden' => 0,
        ])->once();

        $this->artisan('queue:failed')->expectsOutputToContain($failed->uuid)->assertSuccessful();
        $this->artisan('queue:retry '.$failed->uuid)->assertSuccessful();
        $this->workOnce();
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertSame('success', SyncRun::latest('id')->value('status'));
        $this->assertNotSame($before, DB::table('sync_states')->sole()->checkpoint_at);
        $this->assertSame($id, Article::sole()->id);
        Http::assertSentCount(7);
    }

    public function test_a_rate_limit_releases_the_job_for_the_requested_interval(): void
    {
        Http::fakeSequence()->push([], 529, ['Retry-After' => 41]);
        $job = (new SyncNotion)->withFakeQueueInteractions();
        $job->handle(app(NotionImporter::class));
        $job->assertReleased(41);
        $job->assertNotFailed();
        Http::assertSentCount(1);
    }

    public function test_a_denied_request_fails_immediately_with_a_local_code(): void
    {
        Http::fakeSequence()->push(['message' => 'private'], 403);
        $job = (new SyncNotion)->withFakeQueueInteractions();
        $job->handle(app(NotionImporter::class));
        $job->assertFailedWith(NotionException::class);
        $job->assertNotReleased();
        $this->assertSame('access_denied', SyncRun::sole()->error_code);
        Http::assertSentCount(1);
    }

    private function workOnce(): void
    {
        $this->artisan('queue:work database --once --sleep=0')->assertSuccessful();
    }
}
