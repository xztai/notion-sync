<?php

namespace Tests\Feature\Sync;

use App\Models\Article;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class NotionImportTest extends TestCase
{
    use RefreshDatabase;

    private array $pages;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        Storage::fake('local');
        config(['services.notion.token' => 'test-only', 'services.notion.data_source_id' => 'demo']);
        $this->pages = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true);
    }

    public function test_two_imports_keep_both_ids_and_never_request_the_draft(): void
    {
        $sequence = Http::fakeSequence();
        for ($i = 0; $i < 2; $i++) {
            $sequence->push($this->batch($this->pages))
                ->push($this->batch([$this->paragraph('Проверить экран', true)]))
                ->push($this->batch([$this->paragraph('маяк')]))
                ->push($this->batch([$this->paragraph('среда')]));
        }

        $importer = app(NotionImporter::class);
        $importer->run(full: true);
        $ids = Article::orderBy('id')->pluck('id')->all();
        $importer->run(full: true);

        $this->assertCount(2, $ids);
        $this->assertSame($ids, Article::orderBy('id')->pluck('id')->all());
        $this->assertSame(2, Article::where('published', true)->count());
        $this->assertSame("Проверить экран\nмаяк", Article::findOrFail($ids[0])->body_text);
        $this->assertSame('среда', Article::findOrFail($ids[1])->body_text);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), $this->pages[2]['id']));
    }

    public function test_clearing_publication_hides_a_known_article_without_loading_its_blocks(): void
    {
        $page = $this->pages[0];
        $hidden = $page;
        $hidden['properties']['Published']['checkbox'] = false;
        Http::fakeSequence()
            ->push($this->batch([$page]))
            ->push($this->batch([$this->paragraph('маяк')]))
            ->push($this->batch([$hidden]));

        $importer = app(NotionImporter::class);
        $importer->run(full: true);
        $article = Article::sole();
        $importer->run(full: true);

        $this->assertFalse($article->refresh()->published);
        $this->assertDatabaseCount('articles', 1);
        Http::assertSentCount(3);
    }

    public function test_a_failure_at_the_last_child_preserves_the_previous_tree_and_revision(): void
    {
        $page = $this->pages[0];
        $edited = [...$page, 'last_edited_time' => '2026-10-28T07:25:00Z'];
        Http::fakeSequence()
            ->push($this->batch([$page]))
            ->push($this->batch([$this->paragraph('маяк')]))
            ->push($this->batch([$edited]))
            ->push($this->batch([$this->paragraph('парус', true)]))
            ->push([], 503);

        $this->assertFailedUpdateKeepsSnapshot('http_503');
        Http::assertSentCount(5);
    }

    public function test_a_second_storage_denial_keeps_the_old_photo_and_has_no_third_attempt(): void
    {
        $page = $this->pages[0];
        $edited = [...$page, 'last_edited_time' => '2026-10-28T07:25:00Z'];
        $image = [
            'object' => 'block', 'id' => 'photo', 'type' => 'image', 'has_children' => false,
            'image' => ['type' => 'file', 'file' => ['url' => 'https://prod-files-secure.s3.us-west-2.amazonaws.com/photo']],
        ];
        ob_start();
        imagepng(imagecreatetruecolor(8, 8));
        $bytes = ob_get_clean();

        Http::fakeSequence()
            ->push($this->batch([$page]))
            ->push($this->batch([$image]))
            ->push($bytes)
            ->push($this->batch([$edited]))
            ->push($this->batch([$image]))
            ->push('', 403)
            ->push($image)
            ->push('', 403);

        $this->assertFailedUpdateKeepsSnapshot('media_expired');
        $article = Article::sole();
        $key = $article->blocks[0]['key'];
        $this->assertSame($bytes, Storage::disk('local')->get('media/'.$key));
        $this->assertStringNotContainsString('https://', json_encode($article->blocks, JSON_UNESCAPED_SLASHES));
        Http::assertSentCount(8);
    }

    private function assertFailedUpdateKeepsSnapshot(string $reason): void
    {
        $importer = app(NotionImporter::class);
        $importer->run(full: true);
        $before = Article::sole()->getRawOriginal();

        try {
            $importer->run(full: true);
            $this->fail('A failed update must be reported to the queue.');
        } catch (NotionException $error) {
            $this->assertSame($reason, $error->getMessage());
        }

        $this->assertSame($before, Article::sole()->getRawOriginal());
    }

    private function batch(array $results): array
    {
        return ['object' => 'list', 'results' => $results, 'has_more' => false, 'next_cursor' => null];
    }

    private function paragraph(string $text, bool $children = false): array
    {
        return [
            'object' => 'block', 'id' => $children ? 'parent' : 'leaf', 'type' => 'paragraph',
            'has_children' => $children, 'paragraph' => ['rich_text' => [['plain_text' => $text]]],
        ];
    }
}
