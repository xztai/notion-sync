<?php

namespace Tests\Feature\Sync;

use App\Models\Article;
use App\Models\SyncRun;
use App\Services\Notion\NotionImporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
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
