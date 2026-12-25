<?php

namespace Tests\Feature\Sync;

use App\Jobs\Notion\SyncNotion;
use App\Models\Article;
use App\Models\NotionConnection;
use App\Services\Notion\NotionClient;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionOAuth;
use App\Services\Notion\NotionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class NotionOAuthTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.notion.com/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.notion.client_id' => 'fake-app',
            'services.notion.client_secret' => 'fake-secret',
            'services.notion.token' => 'legacy-token',
            'app.url' => 'https://portal.example.test',
        ]);
        $this->freezeSecond();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        Queue::fake();
    }

    public function test_oauth_grant_is_encrypted_and_revalidated_after_logging_in_again(): void
    {
        $grant = $this->grant();
        $sourceId = Str::uuid()->toString();
        $source = $this->source($sourceId);
        Http::fake([
            self::API.'/oauth/token' => Http::sequence()->push($grant)->push([
                ...$grant, 'access_token' => 'later-access', 'refresh_token' => 'later-refresh',
            ]),
            self::API.'/data_sources/'.$sourceId => Http::response($source),
        ]);

        $state = $this->state();
        $oldSession = session()->getId();
        $login = $this->followCallback($state)
            ->assertRedirect(route('notion.index'))
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSessionMissing('notion.oauth_state');

        $connection = NotionConnection::sole();
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertFalse(str_contains((string) session()->previousUrl(), 'valid-code'));
        $this->assertSame($connection->id, session(NotionSettings::SESSION_CONNECTION));
        $this->assertSame($grant['owner']['user']['id'], $connection->user_id);
        $this->assertSame($grant['workspace_id'], $connection->workspace_id);
        $raw = DB::table('notion_connections')->sole();
        $this->assertNotSame($grant['access_token'], $raw->access_token);
        $this->assertNotSame($grant['refresh_token'], $raw->refresh_token);
        $this->assertSame($grant['refresh_token'], $connection->refresh_token);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/oauth/token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('fake-app:fake-secret'))
            && $request['grant_type'] === 'authorization_code'
            && $request['redirect_uri'] === 'https://portal.example.test/auth/notion/callback');

        $this->post('/notion/source', ['data_source_id' => $sourceId])->assertRedirect(route('notion.index'));
        $selected = $connection->refresh()->active_source_id;
        $this->assertNotNull($selected);
        Queue::assertPushed(SyncNotion::class, fn ($job) => $job->notionSourceId === $selected && $job->full);

        Article::create([
            'source' => 'notion', 'notion_source_id' => $selected, 'external_id' => 'example-page',
            'title' => 'Example', 'body_text' => 'Example', 'blocks' => [], 'published' => true, 'revision' => 'current',
        ]);
        $cookie = $login->getCookie(config('session.cookie'), false);
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue())->withCredentials();
        session()->flush();
        $this->getJson('/api/v1/articles')->assertOk()->assertJsonPath('data.0.title', 'Example');

        $this->post('/auth/notion/logout')->assertRedirect(route('articles.index'))
            ->assertSessionMissing(NotionSettings::SESSION_CONNECTION);
        $this->getJson('/api/v1/articles')->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertSame($selected, $connection->refresh()->active_source_id);
        $this->followCallback($this->state())->assertRedirect(route('notion.index'));
        $this->assertSame('later-refresh', $connection->refresh()->refresh_token);
        $this->assertSame($selected, $connection->active_source_id);
        $this->assertDatabaseCount('notion_connections', 1);
        $this->assertDatabaseCount('notion_sources', 1);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/data_sources/'.$sourceId
            && $request->hasHeader('Authorization', 'Bearer later-access'));
    }

    public function test_oauth_state_is_single_use_expires_and_must_match_the_session(): void
    {
        Http::fake();
        $state = $this->state();
        $this->followCallback('incorrect-state')->assertSessionMissing('notion.oauth_state');
        $this->followCallback($state)->assertRedirect(route('notion.index'));
        $expired = $this->state();
        $this->travel(10)->minutes();
        $this->followCallback($expired)->assertSessionMissing('notion.oauth_state');
        $state = $this->state();
        $this->get('/auth/notion/callback?'.http_build_query(['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect(route('notion.index'))->assertSessionMissing('notion.oauth_state');

        Http::assertNothingSent();
        $this->assertDatabaseCount('notion_connections', 0);
    }

    public function test_workspace_owned_grants_do_not_authenticate_a_user(): void
    {
        Http::fake([
            self::API.'/oauth/token' => Http::response([...$this->grant(), 'owner' => ['type' => 'workspace', 'workspace' => true]]),
        ]);

        $this->followCallback($this->state())->assertRedirect(route('notion.index'))
            ->assertSessionMissing(NotionSettings::SESSION_CONNECTION);
        $this->assertDatabaseCount('notion_connections', 0);
    }

    public function test_source_choices_are_paginated_and_posted_ids_are_checked_with_the_same_grant(): void
    {
        $grant = $this->grant();
        $allowed = Str::uuid()->toString();
        $other = Str::uuid()->toString();
        Http::fake([
            self::API.'/oauth/token' => Http::response($grant),
            self::API.'/search' => Http::sequence()
                ->push(['object' => 'list', 'has_more' => true, 'next_cursor' => 'next', 'results' => [
                    [...$this->source(Str::uuid()->toString()), 'properties' => [], 'title' => [['plain_text' => 'Bad schema']]],
                ]])
                ->push(['object' => 'list', 'has_more' => false, 'next_cursor' => null, 'results' => [$this->source($allowed)]]),
            self::API.'/data_sources/'.$other => Http::response(['message' => 'private'], 404),
        ]);
        $this->followCallback($this->state())->assertRedirect(route('notion.index'));
        $this->get('/notion')->assertOk()->assertSee('Личная база')->assertDontSee('Bad schema');
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/search'
            && $request->hasHeader('Authorization', 'Bearer first-access')
            && $request['filter'] === ['property' => 'object', 'value' => 'data_source']
            && ($request['start_cursor'] ?? null) === 'next');

        $this->post('/notion/source', ['data_source_id' => $other])
            ->assertRedirect(route('notion.index'))->assertSessionHas('notion.notice');
        $this->assertNull(NotionConnection::sole()->active_source_id);
        $this->assertDatabaseCount('notion_sources', 0);
        Queue::assertNothingPushed();
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/data_sources/'.$other
            && $request->hasHeader('Authorization', 'Bearer first-access'));
    }

    public function test_401_rotates_both_tokens_and_another_caller_reuses_that_rotation(): void
    {
        $id = Str::uuid()->toString();
        Http::fake([
            self::API.'/oauth/token' => Http::sequence()->push($this->grant())->push([
                'access_token' => 'rotated-access', 'refresh_token' => 'rotated-refresh',
            ]),
            self::API.'/data_sources/'.$id => Http::sequence()->push([], 401)->push($this->source($id)),
        ]);
        $oauth = app(NotionOAuth::class);
        ['connection' => $connection] = $oauth->authorize('test-code');
        $otherCaller = NotionConnection::findOrFail($connection->id);

        $result = app(NotionClient::class)->forConnection($connection)->dataSource($id);
        $this->assertSame($id, $result['id']);
        $this->assertSame('rotated-refresh', $connection->refresh()->refresh_token);
        $this->assertSame('rotated-access', $oauth->accessToken($otherCaller, 'first-access'));
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/oauth/token'
            && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'first-refresh');
        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/data_sources/'.$id
            && $request->hasHeader('Authorization', 'Bearer rotated-access'));
    }

    public function test_expired_grant_refreshes_before_the_api_call_and_invalid_grant_requires_reauthorization(): void
    {
        $id = Str::uuid()->toString();
        Http::fake([
            self::API.'/oauth/token' => Http::sequence()
                ->push([...$this->grant(), 'expires_in' => 5])
                ->push(['error' => 'invalid_grant'], 400),
        ]);
        ['connection' => $connection] = app(NotionOAuth::class)->authorize('test-code');
        $this->travel(6)->seconds();

        try {
            app(NotionClient::class)->forConnection($connection)->dataSource($id);
            $this->fail('The revoked grant was accepted.');
        } catch (NotionException $error) {
            $this->assertSame('oauth_reauthorize', $error->getMessage());
        }

        $this->assertTrue($connection->refresh()->needs_reauthorization);
        Http::assertSentCount(2);
    }

    public function test_github_setup_resumes_after_notion_login_without_a_data_source(): void
    {
        Http::fake([self::API.'/oauth/token' => Http::response($this->grant())]);
        $signIn = route('notion.index', ['for' => 'github']);
        $authorize = route('notion.authorize', ['for' => 'github']);

        $this->get('/github')->assertRedirect($signIn);
        $this->get($signIn)->assertOk()
            ->assertSeeInOrder([
                'Подготовьте страницу в Notion',
                'достаточно пустой страницы',
                'Пример таблицы и настройка полей',
                'Select pages',
                'Allow access',
                $authorize,
            ])
            ->assertSessionMissing('notion.oauth_state');
        $state = $this->state($authorize);
        $this->get('/auth/notion/callback?'.http_build_query(['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect($signIn)->assertSessionHas('notion.notice')
            ->assertSessionMissing(NotionSettings::SESSION_CONNECTION);
        Http::assertNothingSent();

        $this->followCallback($this->state($authorize))->assertRedirect(route('github.index'));
        $this->assertNull(NotionConnection::sole()->active_source_id);
        $this->get('/github')->assertOk()->assertSee('Подключите репозиторий');
        Queue::assertNothingPushed();
    }

    private function state(string $authorize = '/auth/notion'): string
    {
        $response = $this->get($authorize)->assertRedirect()
            ->assertHeader('Cache-Control', 'no-store, private');
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith(self::API.'/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('user', $query['owner']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('https://portal.example.test/auth/notion/callback', $query['redirect_uri']);

        return $query['state'];
    }

    private function followCallback(string $state): TestResponse
    {
        return $this->get('/auth/notion/callback?'.http_build_query(['state' => $state, 'code' => 'valid-code']));
    }

    private function grant(): array
    {
        return [
            'owner' => ['type' => 'user', 'user' => ['id' => Str::uuid()->toString()]],
            'workspace_id' => Str::uuid()->toString(),
            'bot_id' => Str::uuid()->toString(),
            'access_token' => 'first-access',
            'refresh_token' => 'first-refresh',
        ];
    }

    private function source(string $id): array
    {
        return [
            'object' => 'data_source', 'id' => $id,
            'title' => [['plain_text' => 'Личная база']],
            'properties' => ['Name' => ['type' => 'title'], 'Published' => ['type' => 'checkbox']],
        ];
    }
}
