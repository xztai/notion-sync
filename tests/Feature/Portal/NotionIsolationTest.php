<?php

namespace Tests\Feature\Portal;

use App\Jobs\Notion\SyncNotion;
use App\Models\Article;
use App\Models\NotionConnection;
use App\Models\NotionSource;
use App\Models\SyncRun;
use App\Services\Notion\NotionImporter;
use App\Services\Notion\NotionSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

final class NotionIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.notion.client_id' => 'fake-app',
            'services.notion.client_secret' => 'fake-secret',
            'services.notion.token' => 'legacy-token',
            'services.notion.data_source_id' => 'legacy-source',
        ]);
        $this->freezeSecond();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
    }

    public function test_private_articles_are_owner_only_in_search_reader_json_and_media(): void
    {
        Storage::fake('local');
        ob_start();
        imagepng(imagecreatetruecolor(2, 2));
        $png = ob_get_clean();
        $key = hash('sha256', $png).'.png';
        Storage::disk('local')->put('media/'.$key, $png);

        $workspaceId = Str::uuid()->toString();
        $one = $this->connect('one', $workspaceId);
        $two = $this->connect('two', $workspaceId);
        $article = $this->article('Секрет Альфа', 'notion', $one->activeSource);
        $article->update(['blocks' => [['type' => 'image', 'key' => $key, 'alt' => 'Фото', 'children' => []]]]);
        $this->article('Секрет Бета', 'notion', $two->activeSource);
        $legacy = $this->article('Общий Notion', 'notion');
        $this->article('Общий GitHub', 'github');
        $this->article('Общий пример', 'demo');
        $media = "/media/{$article->id}/{$key}";
        $detail = "/articles/{$article->id}";
        $api = '/api/v1'.$detail;

        $this->get('/')->assertOk()->assertDontSee('Общий GitHub')->assertSee('Общий пример')
            ->assertDontSee('Общий Notion')->assertDontSee('Секрет');
        $this->getJson('/api/v1/articles')->assertOk()->assertJsonPath('meta.total', 1);
        $this->get($detail)->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($api)->assertNotFound();
        $this->get($media)->assertNotFound();

        $this->withSession([NotionSettings::SESSION_CONNECTION => $two->id]);
        $this->get('/?q=секрет')->assertOk()->assertSee('Секрет Бета')->assertDontSee('Секрет Альфа');
        $this->getJson('/api/v1/articles?q=секрет')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.title', 'Секрет Бета');
        $this->get($detail)->assertNotFound();
        $this->getJson($api)->assertNotFound();
        $this->get($media)->assertNotFound();

        $this->withSession([NotionSettings::SESSION_CONNECTION => $one->id]);
        $this->get('/?q=секрет')->assertOk()->assertSee('Секрет Альфа')->assertDontSee('Секрет Бета');
        $this->get($detail)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('Секрет Альфа');
        $this->getJson($api)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.blocks.0.url', $media);
        $this->get($media)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent($png);
        $this->getJson('/api/v1/articles/'.$legacy->id)->assertNotFound();

        $one->update(['needs_reauthorization' => true]);
        $this->get($detail)->assertNotFound();
        $this->getJson($api)->assertNotFound();
        $this->get($media)->assertNotFound();

        config(['services.notion.client_secret' => null]);
        $this->get('/')->assertOk()->assertDontSee('Общий GitHub')->assertDontSee('Общий Notion');
        $this->getJson('/api/v1/articles/'.$legacy->id)->assertNotFound();
        config(['services.notion.client_id' => null]);
        $this->getJson('/api/v1/articles/'.$legacy->id)->assertOk();
        $this->getJson($api)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_scheduled_and_manual_jobs_keep_their_own_source_scope(): void
    {
        Queue::fake();
        $one = $this->connect('one');
        $two = $this->connect('two');
        $oldSource = $one->activeSource;
        $otherSource = $two->activeSource;
        $oldJob = new SyncNotion(true, $oldSource->id, $one->selection_version);
        $newSource = $one->sources()->create(['data_source_id' => Str::uuid()->toString(), 'name' => 'Other database']);
        $one->update(['active_source_id' => $newSource->id, 'selection_version' => $one->selection_version + 1]);
        $this->travelTo(CarbonImmutable::parse('2026-12-17T12:40:00Z'));
        $this->artisan('schedule:run')->assertSuccessful();
        Queue::assertPushed(SyncNotion::class, 2);
        Queue::assertPushed(SyncNotion::class, fn ($job) => $job->notionSourceId === $newSource->id && ! $job->full);
        Queue::assertPushed(SyncNotion::class, fn ($job) => $job->notionSourceId === $otherSource->id && ! $job->full);

        $importer = app(NotionImporter::class);
        $oldJob->handle($importer);
        $legacy = unserialize('O:'.strlen(SyncNotion::class).':"'.SyncNotion::class.'":1:{s:4:"full";b:1;}');
        $legacy->handle($importer);
        $this->assertDatabaseCount('sync_runs', 0);
        Http::assertNothingSent();

        $this->post('/notion/sync', ['notion_source_id' => $otherSource->id])->assertForbidden();
        $one->increment('selection_version');
        $this->withSession([NotionSettings::SESSION_CONNECTION => $one->id])
            ->post('/notion/sync', ['notion_source_id' => $otherSource->id])->assertRedirect(route('notion.index'));
        Queue::assertPushed(SyncNotion::class, fn ($job) => $job->notionSourceId === $newSource->id && $job->full);
        Queue::assertNotPushed(SyncNotion::class, fn ($job) => $job->notionSourceId === $otherSource->id && $job->full);
    }

    public function test_full_import_and_checkpoint_only_update_the_selected_oauth_snapshot(): void
    {
        $one = $this->connect('one');
        $two = $this->connect('two');
        $page = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true)[0];
        $metadata = ['external_id' => $page['id']];
        $own = $this->article('Previous copy', 'notion', $one->activeSource, $metadata);
        $other = $this->article('Other copy', 'notion', $two->activeSource, $metadata);
        $missing = $this->article('Removed', 'notion', $one->activeSource, ['external_id' => 'removed']);
        $current = $one->activeSource;
        $otherSource = $two->activeSource;
        $list = ['object' => 'list', 'has_more' => false, 'next_cursor' => null];
        Http::fake([
            'https://api.notion.com/v1/data_sources/'.$current->data_source_id.'/query*' => Http::response($list + ['results' => [$page]]),
            'https://api.notion.com/v1/blocks/'.$page['id'].'/children*' => Http::response($list + ['results' => []]),
        ]);

        (new SyncNotion(true, $current->id, $one->selection_version))->handle(app(NotionImporter::class));
        $this->assertNotSame('Previous copy', $own->refresh()->title);
        $this->assertSame('Other copy', $other->refresh()->title);
        $this->assertFalse($missing->refresh()->published);
        $this->assertNotNull($current->refresh()->checkpoint_at);
        $this->assertNull($otherSource->refresh()->checkpoint_at);
        $this->assertDatabaseCount('articles', 3);
        $this->assertDatabaseCount('sync_states', 0);
        $run = SyncRun::sole();
        $this->assertSame($current->id, $run->notion_source_id);
        $this->assertSame('success', $run->status);
        $this->assertSame(1, $run->updated);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => ! $request->hasHeader('Authorization', 'Bearer access-one'));

        DB::table('sync_runs')->where('id', $run->id)->update(['seen' => 99999]);
        $this->get('/status')->assertOk()->assertDontSee('99999')->assertDontSee('Неудачные задачи');
    }

    private function connect(string $name, ?string $workspaceId = null): NotionConnection
    {
        $connection = NotionConnection::create([
            'workspace_id' => $workspaceId ?? Str::uuid()->toString(),
            'user_id' => Str::uuid()->toString(),
            'bot_id' => Str::uuid()->toString(),
            'access_token' => 'access-'.$name,
            'refresh_token' => 'refresh-'.$name,
        ]);
        $source = $connection->sources()->create(['data_source_id' => Str::uuid()->toString(), 'name' => $name]);
        $connection->update(['active_source_id' => $source->id, 'selection_version' => 1]);

        return $connection;
    }

    private function article(string $title, string $source, ?NotionSource $notionSource = null, array $metadata = []): Article
    {
        return Article::create($metadata + [
            'source' => $source,
            'notion_source_id' => $notionSource?->id,
            'external_id' => 'same-id',
            'title' => $title,
            'body_text' => $title,
            'blocks' => [],
            'revision' => 'current',
            'published' => true,
        ]);
    }
}
