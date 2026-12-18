<?php

namespace Tests\Feature\Sync;

use App\Models\Article;
use App\Models\SyncRun;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotionCheckpointTest extends TestCase
{
    use RefreshDatabase;

    private array $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-28T07:16:42.123456Z'));
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        config(['services.notion.token' => 'test-only', 'services.notion.data_source_id' => 'demo']);
        $this->pages = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true);
    }

    public function test_the_first_sync_checkpoints_its_start_then_reuses_unchanged_revisions(): void
    {
        Http::fakeSequence()
            ->push($this->batch($this->pages))
            ->push($this->body('маяк'))
            ->push($this->body('среда'))
            ->push($this->batch($this->pages));

        $importer = app(NotionImporter::class);
        $importer->run();
        $first = SyncRun::sole();
        $this->assertSame('full', $first->mode);
        $this->assertSame('success', $first->status);
        $this->assertSame('2026-10-28T07:16:42.123456Z', $this->checkpoint()->toISOString());
        $this->assertTrue($first->started_at->eq($this->checkpoint()));
        $this->assertTrue($first->finished_at->gt($first->started_at));
        $this->assertSame([3, 2, 1, 0], [$first->seen, $first->updated, $first->skipped, $first->hidden]);

        $this->travel(10)->minutes();
        $importer->run();
        $second = SyncRun::latest('id')->firstOrFail();
        $this->assertSame('delta', $second->mode);
        $this->assertSame([3, 0, 3, 0], [$second->seen, $second->updated, $second->skipped, $second->hidden]);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => ($request['filter'] ?? null) === [
            'timestamp' => 'last_edited_time',
            'last_edited_time' => ['on_or_after' => '2026-10-28T07:14:42.123Z'],
        ]);
    }

    public function test_an_edit_only_reloads_the_changed_page_and_preserves_ids_for_equal_source_times(): void
    {
        $edited = $this->pages;
        $edited[0]['last_edited_time'] = '2026-10-28T07:20:00.000Z';
        Http::fakeSequence()
            ->push($this->batch($this->pages))
            ->push($this->body('маяк'))
            ->push($this->body('среда'))
            ->push($this->batch($edited))
            ->push($this->body('парус'));

        $importer = app(NotionImporter::class);
        $importer->run();
        $articles = Article::orderBy('id')->get();
        $other = $articles[1]->getRawOriginal();
        $importer->run();

        $run = SyncRun::latest('id')->firstOrFail();
        $this->assertSame([3, 1, 2], [$run->seen, $run->updated, $run->skipped]);
        $this->assertSame('парус', $articles[0]->refresh()->body_text);
        $this->assertSame($other, $articles[1]->refresh()->getRawOriginal());
        $this->assertDatabaseCount('articles', 2);
        Http::assertSentCount(5);
    }

    public function test_only_full_scans_hide_missing_notion_ids_and_explicit_republication_reloads_the_tree(): void
    {
        $first = $this->pages[0];
        $draft = $first;
        $draft['properties']['Published']['checkbox'] = false;

        Http::fakeSequence()
            ->push($this->batch($this->pages))
            ->push($this->body('маяк'))
            ->push($this->body('среда'))
            ->push($this->batch([$draft]))
            ->push($this->batch([$first]))
            ->push($this->body('снова видно'))
            ->push($this->batch([$first]))
            ->push($this->body('снова видно'));

        $importer = app(NotionImporter::class);
        $importer->run();
        [$a, $b] = Article::orderBy('id')->get()->all();
        $guide = $a->replicate(['search_vector']);
        $guide->source = 'github';
        $guide->save();

        $importer->run();
        $this->assertFalse($a->refresh()->published);
        $this->assertTrue($b->refresh()->published);
        $this->assertSame(1, SyncRun::latest('id')->value('hidden'));
        Http::assertSentCount(4);

        $importer->run();
        $this->assertTrue($a->refresh()->published);
        $this->assertSame('снова видно', $a->body_text);
        $this->assertTrue($b->refresh()->published);

        $importer->run(full: true);
        $this->assertTrue($a->refresh()->published);
        $this->assertFalse($b->refresh()->published);
        $this->assertTrue($guide->refresh()->published);
        $this->assertSame(1, SyncRun::latest('id')->value('hidden'));
    }

    public function test_an_empty_full_scan_with_existing_data_requires_manual_review(): void
    {
        Http::fakeSequence()
            ->push($this->batch([$this->pages[0]]))
            ->push($this->body('маяк'))
            ->push($this->batch([]));

        $importer = app(NotionImporter::class);
        $importer->run();
        $before = $this->checkpoint();

        try {
            $importer->run(full: true);
            $this->fail('A suspiciously empty scan must fail.');
        } catch (NotionException $error) {
            $this->assertSame('unexpected_empty_source', $error->getMessage());
        }

        $this->assertTrue(Article::sole()->published);
        $this->assertTrue($this->checkpoint()->eq($before));
        $this->assertDatabaseHas('sync_runs', [
            'mode' => 'full', 'status' => 'failed', 'error_code' => 'unexpected_empty_source', 'hidden' => 0,
        ]);
    }

    #[DataProvider('interruptions')]
    public function test_a_broken_second_page_keeps_the_checkpoint_and_missing_articles_visible(
        int $status, ?string $requestStatus, string $reason
    ): void {
        $first = $this->batch([$this->pages[0]]);
        $second = $this->batch([$this->pages[1]]);
        Http::fakeSequence()
            ->push($this->batch($this->pages))
            ->push($this->body('маяк'))
            ->push($this->body('среда'))
            ->push([...$first, 'has_more' => true, 'next_cursor' => 'continued'])
            ->push($this->body('маяк'))
            ->push([...$second, 'request_status' => ['type' => $requestStatus]], $status)
            ->push($this->batch($this->pages));

        $importer = app(NotionImporter::class);
        $importer->run();
        $before = $this->checkpoint();
        $articles = Article::orderBy('id')->pluck('body_text', 'id')->all();
        $this->travel(10)->minutes();

        try {
            $importer->run(full: true);
            $this->fail('A partial list cannot confirm the absence of an article.');
        } catch (NotionException $error) {
            $this->assertSame($reason, $error->getMessage());
        }

        $this->assertTrue($this->checkpoint()->eq($before));
        $this->assertDatabaseHas('sync_runs', [
            'mode' => 'full', 'status' => 'failed', 'error_code' => $reason, 'hidden' => 0,
        ]);
        $this->assertSame($articles, Article::where('published', true)->orderBy('id')->pluck('body_text', 'id')->all());

        $importer->run();
        $this->assertTrue($this->checkpoint()->gt($before));
        $this->assertDatabaseCount('articles', 2);
        $this->assertSame('success', SyncRun::latest('id')->value('status'));
        Http::assertSent(fn (Request $request) => ($request['start_cursor'] ?? null) === 'continued');
        Http::assertSent(fn (Request $request) => ($request['filter']['last_edited_time']['on_or_after'] ?? null)
            === '2026-10-28T07:14:42.123Z');
        Http::assertSentCount(7);
    }

    public static function interruptions(): array
    {
        return [
            'permission lost' => [403, null, 'access_denied'],
            'temporary outage' => [503, null, 'http_503'],
            'partial result' => [200, 'incomplete', 'incomplete_response'],
            'malformed status' => [200, null, 'incomplete_response'],
        ];
    }

    public function test_an_empty_delta_advances_the_checkpoint_without_hiding_anything(): void
    {
        Http::fakeSequence()
            ->push($this->batch([$this->pages[0]]))
            ->push($this->body('маяк'))
            ->push($this->batch([]));

        $importer = app(NotionImporter::class);
        $importer->run();
        $before = $this->checkpoint();
        $this->travel(10)->minutes();
        $importer->run();

        $this->assertTrue(Article::sole()->published);
        $this->assertTrue($this->checkpoint()->gt($before));
        $this->assertDatabaseHas('sync_runs', [
            'mode' => 'delta', 'status' => 'success', 'seen' => 0, 'hidden' => 0,
        ]);
        Http::assertSentCount(3);
    }

    private function checkpoint(): CarbonImmutable
    {
        return CarbonImmutable::parse(DB::table('sync_states')->where('source', 'notion')->value('checkpoint_at'));
    }

    private function batch(array $results): array
    {
        return ['object' => 'list', 'results' => $results, 'has_more' => false, 'next_cursor' => null];
    }

    private function body(string $text): array
    {
        return $this->batch([[
            'object' => 'block', 'id' => 'leaf', 'type' => 'paragraph', 'has_children' => false,
            'paragraph' => ['rich_text' => [['plain_text' => $text]]],
        ]]);
    }
}
