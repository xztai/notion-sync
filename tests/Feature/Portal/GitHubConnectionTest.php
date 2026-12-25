<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use App\Models\GitHubConnection;
use App\Models\NotionConnection;
use App\Models\SyncRun;
use App\Services\Notion\NotionSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class GitHubConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://portal.example.test',
            'services.notion.client_id' => 'test-only',
            'services.notion.client_secret' => 'test-only',
        ]);
        Http::preventStrayRequests();
        $this->freezeSecond();
    }

    public function test_only_a_signed_in_owner_can_see_webhook_settings_without_a_notion_data_source(): void
    {
        if (! Route::has('github.webhook')) {
            Route::post('/api/webhooks/github/{webhookId}', fn () => abort(404))->name('github.webhook');
        }
        Route::getRoutes()->refreshNameLookups();
        $owner = $this->owner();
        $other = $this->owner();
        $otherConnection = $this->connect($other, 'other/repository');
        $otherSecret = $otherConnection->webhook_secret;
        $this->get('/github')->assertRedirect(route('notion.index', ['for' => 'github']))->assertDontSee($otherSecret);
        $this->post('/github', ['repository' => 'example/repository'])->assertForbidden();

        $this->withSession([NotionSettings::SESSION_CONNECTION => $owner->id]);
        $this->get('/github')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertDontSee('other/repository')->assertDontSee($otherSecret);
        $this->post('/github', [
            'repository' => 'Example/Repository',
            'access_token' => 'contents-token',
            'notion_connection_id' => $other->id,
            'webhook_secret' => 'posted-webhook-secret',
        ])->assertRedirect(route('github.index'));

        $connection = $owner->githubConnection()->sole();
        $this->assertSame('example/repository', $connection->repository);
        $this->assertSame('main', $connection->branch);
        $this->assertSame('contents-token', $connection->access_token);
        $this->assertNotSame('posted-webhook-secret', $connection->webhook_secret);
        $record = DB::table('github_connections')->find($connection->id);
        $this->assertNotSame($connection->webhook_secret, $record->webhook_secret);
        $this->assertNotSame($connection->access_token, $record->access_token);
        $this->assertArrayNotHasKey('webhook_secret', $connection->toArray());
        $this->assertArrayNotHasKey('access_token', $connection->toArray());

        $this->get('/github')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSee($connection->webhook_secret)
            ->assertSee('https://portal.example.test/api/webhooks/github/'.$connection->webhook_id)
            ->assertSee('application/json')->assertSee('SSL verification')->assertSee('Just the push event')
            ->assertDontSee('contents-token')->assertDontSee($otherSecret);

        $owner->update(['needs_reauthorization' => true]);
        $this->get('/github')->assertRedirect(route('notion.index', ['for' => 'github']));
        $this->post('/github', ['repository' => 'new/repository'])->assertForbidden();
        $this->assertSame('example/repository', $connection->refresh()->repository);
    }

    public function test_validation_keeps_the_token_out_of_the_response_and_session(): void
    {
        $this->withSession([NotionSettings::SESSION_CONNECTION => $this->owner()->id]);
        $this->from(route('github.index'))->post('/github', [
            'repository' => 'https://github.com/account/repo',
            'branch' => 'refs/../heads/main',
            'access_token' => 'never-flash-this',
        ])->assertRedirect(route('github.index'))
            ->assertSessionHasErrors(['repository', 'branch'])->assertSessionMissing('_old_input.access_token');
        $this->get('/github')->assertOk()->assertDontSee('never-flash-this');

        $this->from(route('github.index'))->post('/github', [
            'repository' => ['account/repo'],
            'branch' => ['main'],
        ])->assertSessionHasErrors(['repository', 'branch']);
        $this->get('/github')->assertOk();
        $this->assertDatabaseCount('github_connections', 0);
    }

    public function test_scope_changes_rotate_the_webhook_and_repo_changes_clear_previous_credentials(): void
    {
        $owner = $this->owner();
        $connection = $this->connect($owner, 'owner/first');
        $connection->update(['last_ping_at' => now()]);
        $webhookId = $connection->webhook_id;
        $secret = $connection->webhook_secret;

        $this->withSession([NotionSettings::SESSION_CONNECTION => $owner->id])->post('/github', [
            'repository' => 'owner/first', 'branch' => 'main', 'access_token' => 'replacement-token',
        ])->assertRedirect(route('github.index'));
        $this->assertSame($webhookId, $connection->refresh()->webhook_id);
        $this->assertSame($secret, $connection->webhook_secret);
        $this->assertSame(1, $connection->generation);
        $this->assertNotNull($connection->last_ping_at);

        $this->post('/github', ['repository' => 'owner/first', 'branch' => 'release/current'])
            ->assertRedirect(route('github.index'));
        $this->assertNotSame($webhookId, $connection->refresh()->webhook_id);
        $this->assertNotSame($secret, $connection->webhook_secret);
        $this->assertSame(2, $connection->generation);
        $this->assertSame('replacement-token', $connection->access_token);
        $this->assertNull($connection->last_ping_at);

        $this->post('/github', ['repository' => 'owner/new'])->assertRedirect(route('github.index'));
        $this->assertSame(3, $connection->refresh()->generation);
        $this->assertSame('main', $connection->branch);
        $this->assertNull($connection->access_token);
        $this->assertDatabaseCount('github_connections', 1);
    }

    public function test_github_snapshots_require_an_owner_session_and_the_current_generation(): void
    {
        config(['github.legacy_enabled' => false]);
        $owner = $this->owner();
        $other = $this->owner();
        $connection = $this->connect($owner, 'owner/first');
        $otherConnection = $this->connect($other, 'other/repo');
        $article = $this->article('Секрет Альфа', 'github', $connection);
        $this->article('Секрет Бета', 'github', $otherConnection);
        $legacy = $this->article('Старый общий GitHub', 'github');
        $this->article('Общий пример', 'demo');
        $articleUrl = "/articles/{$article->id}";
        $apiUrl = '/api/v1'.$articleUrl;

        Storage::fake('local');
        ob_start();
        imagepng(imagecreatetruecolor(2, 2));
        $png = ob_get_clean();
        $key = hash('sha256', $png).'.png';
        Storage::disk('local')->put('media/'.$key, $png);
        $article->update(['blocks' => [['type' => 'image', 'key' => $key, 'alt' => 'Фото', 'children' => []]]]);
        $mediaUrl = "/media/{$article->id}/{$key}";
        SyncRun::start('github', 'repository', CarbonImmutable::now('UTC'), githubConnectionId: $connection->id, githubGeneration: 1)
            ->finish();

        $this->get('/')->assertOk()->assertSee('Общий пример')->assertDontSee('Секрет')->assertDontSee('Старый общий GitHub');
        $this->getJson('/api/v1/articles')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/articles/'.$legacy->id)->assertNotFound();
        $this->get($articleUrl)->assertNotFound();
        $this->getJson($apiUrl)->assertNotFound();
        $this->get($mediaUrl)->assertNotFound();
        $this->get('/status')->assertOk()->assertDontSee('Ожидание первой загрузки');

        $this->withSession([NotionSettings::SESSION_CONNECTION => $other->id]);
        $this->get('/?q=секрет')->assertOk()->assertSee('Секрет Бета')->assertDontSee('Секрет Альфа');
        $this->get($articleUrl)->assertNotFound();
        $this->getJson($apiUrl)->assertNotFound();
        $this->get($mediaUrl)->assertNotFound();

        $this->withSession([NotionSettings::SESSION_CONNECTION => $owner->id]);
        $this->get('/?q=секрет')->assertOk()->assertSee('Секрет Альфа')->assertDontSee('Секрет Бета');
        $this->get($articleUrl)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($apiUrl)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.blocks.0.url', $mediaUrl);
        $this->get($mediaUrl)->assertOk()->assertStreamedContent($png);

        $this->post('/github', ['repository' => 'owner/first', 'branch' => 'release'])->assertRedirect(route('github.index'));
        $this->get('/?q=секрет')->assertOk()->assertDontSee('Секрет');
        $this->get($articleUrl)->assertNotFound();
        $this->getJson($apiUrl)->assertNotFound();
        $this->get($mediaUrl)->assertNotFound();
        $this->assertModelExists($article);
        $this->assertModelExists($legacy);
    }

    private function owner(): NotionConnection
    {
        return NotionConnection::create([
            'workspace_id' => Str::uuid()->toString(),
            'user_id' => Str::uuid()->toString(),
            'bot_id' => Str::uuid()->toString(),
            'access_token' => 'notion-test-access',
            'refresh_token' => 'notion-test-refresh',
        ]);
    }

    private function connect(NotionConnection $owner, string $repository): GitHubConnection
    {
        return $owner->githubConnection()->create([
            'repository' => $repository,
            'webhook_id' => Str::uuid()->toString(),
            'webhook_secret' => Str::random(48),
            'access_token' => 'contents-token',
        ]);
    }

    private function article(string $title, string $source, ?GitHubConnection $connection = null): Article
    {
        return Article::create([
            'source' => $source,
            'github_connection_id' => $connection?->id,
            'github_generation' => $connection?->generation,
            'external_id' => 'same-id',
            'title' => $title,
            'body_text' => $title,
            'blocks' => [],
            'revision' => 'current',
            'published' => true,
        ]);
    }
}
