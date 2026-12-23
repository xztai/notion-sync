<?php

namespace Tests\Feature\GitHub;

use App\Jobs\GitHub\SyncGuide;
use App\Models\Article;
use App\Models\GitHubConnection;
use App\Models\SyncRun;
use App\Services\GitHub\DirectoryImporter;
use App\Services\GitHub\GitHubException;
use App\Services\Notion\NotionSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DirectoryImportTest extends TestCase
{
    use CreatesGitHubConnections;
    use RefreshDatabase;

    private const API = 'https://api.github.com/repos/example/manual_repo/git/';

    private const HEAD = self::API.'trees/heads%2Fmain';

    private const GUIDE = 'example/manual_repo:kb/guide.md';

    private GitHubConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config([
            'github.proxy' => null,
            'services.notion.client_id' => 'test-client-id',
            'services.notion.client_secret' => 'test-client-secret',
        ]);
        $this->connection = $this->githubConnection();
    }

    public function test_a_manual_import_queues_the_same_job_without_making_an_http_call(): void
    {
        Http::fake();
        $this->artisan('kb:github', ['webhookId' => 'unknown'])->assertFailed();
        $this->artisan('kb:github', ['webhookId' => $this->connection->webhook_id])->assertSuccessful();
        Http::assertNothingSent();

        $job = DB::table('jobs')->sole();
        $this->assertSame(SyncGuide::class, json_decode($job->payload, true)['displayName']);
        $this->assertSame(0, $job->attempts);
    }

    public function test_a_legacy_job_without_a_connection_exits_without_importing(): void
    {
        $payload = 'O:'.strlen(SyncGuide::class).':"'.SyncGuide::class.'":0:{}';
        $job = unserialize($payload, ['allowed_classes' => [SyncGuide::class]]);

        $job->handle(app(DirectoryImporter::class));

        Http::assertNothingSent();
        $this->assertDatabaseCount('sync_runs', 0);
    }

    public function test_imports_nested_markdown_and_updates_only_changed_revisions(): void
    {
        $this->withSession([NotionSettings::SESSION_CONNECTION => $this->connection->notion_connection_id]);
        $legacy = $this->savedArticle(self::GUIDE);
        $first = $this->blob("# Карта\r\n\r\nПроверьте компас.\r\n");
        $second = $this->blob("# Карта\n\nОриентир\n\n<script>Откройте карту</script>");
        $nested = $this->blob('Контрольное слово горизонт');
        $binary = $this->blob("\0\xff");
        $ignored = $this->blob('Не входит в каталог');
        $empty = $this->blob('');
        $subtree = $this->tree($this->blobEntry('Путь #1%?.MARKDOWN', $nested, '100755'));
        $otherEntries = [
            $this->treeEntry('Раздел с пробелами', $subtree),
            $this->blobEntry('draft.txt', $ignored),
            $this->blobEntry('link.md', $ignored, '120000'),
            $this->blobEntry('binary.md', $binary),
            $this->blobEntry('empty.md', $empty),
            ['path' => 'submodule.md', 'type' => 'commit', 'mode' => '160000', 'sha' => str_repeat('a', 40)],
        ];
        $folder = $this->tree($this->blobEntry('guide.md', $first), ...$otherEntries);
        $changed = $this->tree($this->blobEntry('guide.md', $second), ...$otherEntries);
        $outside = $this->blobEntry('README.md', $ignored);
        $root = $this->tree($this->treeEntry('kb', $folder), $outside);

        Http::fake([
            self::HEAD => Http::sequence()->push($root)->push($root)->push($this->tree($this->treeEntry('kb', $changed), $outside)),
            self::API.'trees/'.$folder['sha'] => $folder,
            self::API.'trees/'.$changed['sha'] => $changed,
            self::API.'trees/'.$subtree['sha'] => $subtree,
            self::API.'blobs/'.$first['sha'] => Http::sequence()->push($first),
            self::API.'blobs/'.$second['sha'] => Http::sequence()->push($second),
            self::API.'blobs/'.$nested['sha'] => Http::sequence()->push($nested),
            self::API.'blobs/'.$binary['sha'] => $binary,
            self::API.'blobs/'.$empty['sha'] => Http::sequence()->push($empty),
        ]);
        $importer = app(DirectoryImporter::class);
        $importer->run($this->connection->id, 1, 1);

        $guide = $legacy->fresh();
        $this->assertSame($first['sha'], $guide->revision);
        $this->assertSame('Карта', $guide->title);
        $this->assertSame('Проверьте компас.', $guide->body_text);
        $this->assertDatabaseCount('articles', 3);
        $this->assertDatabaseHas('articles', ['title' => 'empty', 'body_text' => '', 'published' => true]);
        $nested = Article::where('external_id', 'example/manual_repo:kb/Раздел с пробелами/Путь #1%?.MARKDOWN')->sole();
        $this->assertSame('Путь #1%?', $nested->title);
        $this->get('/api/v1/articles?q=компас')->assertOk()->assertJsonPath('data.0.id', $legacy->id);
        $this->get('/api/v1/articles?q=горизонт')->assertOk()->assertJsonPath('data.0.id', $nested->id);

        $this->travel(1)->minute();
        $importer->run($this->connection->id, 1, 1);
        $this->assertEquals($guide->updated_at, $legacy->fresh()->updated_at);

        $importer->run($this->connection->id, 1, 1);
        $this->assertSame($second['sha'], $legacy->fresh()->revision);
        $this->assertEquals($nested->updated_at, $nested->fresh()->updated_at);
        $this->get('/articles/'.$legacy->id)->assertOk()->assertSee('<script>Откройте карту</script>')->assertDontSee('<script>', false);
        $this->get('/api/v1/articles?q=компас')->assertJsonCount(0, 'data');
        $this->get('/api/v1/articles?q=ориентир')->assertJsonPath('data.0.id', $legacy->id);
        $this->assertSame([3, 0, 1], SyncRun::orderBy('id')->pluck('updated')->all());
        $this->assertSame([0, 3, 2], SyncRun::orderBy('id')->pluck('skipped')->all());
        Http::assertSent(fn (Request $request) => $request->url() === self::HEAD && ! $request->hasHeader('Authorization'));
    }

    public function test_complete_snapshots_hide_only_missing_articles_in_the_folder_and_republish_the_same_rows(): void
    {
        $this->withSession([NotionSettings::SESSION_CONNECTION => $this->connection->notion_connection_id]);
        $guide = $this->savedArticle(self::GUIDE);
        $other = $this->githubConnection();
        $samePathOtherOwner = $this->savedArticle(self::GUIDE, connection: $other);
        $notion = $this->savedArticle(self::GUIDE, 'notion');
        $name = str_repeat('a', 240).'.md';
        $file = $this->blob('Сохранённый файл');
        $nested = $this->tree($this->blobEntry($name, $file));
        $folder = $this->tree($this->treeEntry('chapter', $nested));
        $root = $this->tree($this->treeEntry('kb', $folder));

        Http::fake([
            self::HEAD => Http::sequence()->push($root)->push($this->tree())->push($root),
            self::API.'trees/'.$folder['sha'] => $folder,
            self::API.'trees/'.$nested['sha'] => $nested,
            self::API.'blobs/'.$file['sha'] => Http::sequence()->push($file),
        ]);
        $importer = app(DirectoryImporter::class);
        $importer->run($this->connection->id, 1, 1);
        $key = 'example/manual_repo:sha256:'.hash('sha256', 'kb/chapter/'.$name);
        $longPath = Article::where('external_id', $key)->sole();
        $this->assertFalse($guide->fresh()->published);
        $this->assertTrue($longPath->published);

        $importer->run($this->connection->id, 1, 1);
        $this->assertFalse($longPath->fresh()->published);
        $this->get('/api/v1/articles/'.$longPath->id)->assertNotFound();

        $importer->run($this->connection->id, 1, 1);
        $this->assertTrue($longPath->fresh()->published);
        $this->get('/api/v1/articles/'.$longPath->id)->assertOk();
        $this->get('/api/v1/articles/'.$samePathOtherOwner->id)->assertNotFound();
        $this->assertTrue($samePathOtherOwner->fresh()->published);
        $this->assertTrue($notion->fresh()->published);
        $this->assertDatabaseCount('articles', 4);
        $this->assertSame([1, 1, 0], SyncRun::orderBy('id')->pluck('hidden')->all());
    }

    public function test_stale_jobs_cannot_publish_after_the_connection_changes_mid_import(): void
    {
        $file = $this->blob('Старая ветка');
        $folder = $this->tree($this->blobEntry('guide.md', $file));
        Http::fake([
            self::HEAD => $this->tree($this->treeEntry('kb', $folder)),
            self::API.'trees/'.$folder['sha'] => $folder,
            self::API.'blobs/'.$file['sha'] => function () use ($file) {
                $this->connection->forceFill(['generation' => 2, 'branch' => 'topic'])->save();

                return Http::response($file);
            },
        ]);
        $job = new SyncGuide($this->connection->id, 1);
        $job->handle(app(DirectoryImporter::class));
        $job->handle(app(DirectoryImporter::class));

        Http::assertSentCount(3);
        $this->assertDatabaseCount('articles', 0);
        $this->assertDatabaseCount('sync_runs', 1);
        $this->assertDatabaseHas('sync_runs', [
            'github_connection_id' => $this->connection->id,
            'github_generation' => 1,
            'error_code' => 'connection_changed',
        ]);
    }

    public function test_new_branch_can_reuse_a_verified_revision_and_uses_its_own_token(): void
    {
        $token = 'test-contents-token';
        $legacy = $this->savedArticle(self::GUIDE);
        $file = $this->blob($legacy->body_text);
        $legacy->revision = $file['sha'];
        $legacy->save();
        $this->connection->forceFill(['generation' => 2, 'branch' => 'docs/topic', 'access_token' => $token])->save();
        $folder = $this->tree($this->blobEntry('guide.md', $file));
        Http::fake([
            self::API.'trees/heads%2Fdocs%2Ftopic' => $this->tree($this->treeEntry('kb', $folder)),
            self::API.'trees/'.$folder['sha'] => $folder,
        ]);

        app(DirectoryImporter::class)->run($this->connection->id, 2, 1);

        $this->assertDatabaseCount('articles', 1);
        $this->assertSame(2, $legacy->fresh()->github_generation);
        $this->assertSame($file['sha'], $legacy->fresh()->revision);
        $this->assertSame($legacy->body_text, $legacy->fresh()->body_text);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer '.$token));
        }
    }

    #[DataProvider('badTrees')]
    public function test_incomplete_nested_trees_prevent_all_article_changes(array $response, int $status, string $reason): void
    {
        $legacy = $this->savedArticle(self::GUIDE);
        $removed = $this->savedArticle('example/manual_repo:kb/removed.md');
        $good = $this->blob('Новая версия');
        $badTree = $this->tree();
        $folder = $this->tree($this->blobEntry('guide.md', $good), $this->treeEntry('section', $badTree));
        Http::fake([
            self::HEAD => $this->tree($this->treeEntry('kb', $folder)),
            self::API.'trees/'.$folder['sha'] => $folder,
            self::API.'blobs/'.$good['sha'] => $good,
            self::API.'trees/'.$badTree['sha'] => Http::response($response + $badTree, $status),
        ]);

        $job = (new SyncGuide($this->connection->id, 1))->withFakeQueueInteractions();
        $job->handle(app(DirectoryImporter::class));
        $job->assertFailedWith(new GitHubException($reason))->assertNotReleased();

        Http::assertSentCount(4);
        $this->assertSame($legacy->revision, $legacy->fresh()->revision);
        $this->assertTrue($removed->fresh()->published);
        $run = SyncRun::where('status', 'failed')->sole();
        $this->assertSame($reason, $run->error_code);
        $this->assertSame(0, $run->updated);
        $this->assertSame(0, $run->hidden);
    }

    public static function badTrees(): iterable
    {
        yield 'truncated' => [['truncated' => true], 200, 'invalid_tree'];
        yield 'invalid container' => [['tree' => new \stdClass], 200, 'invalid_tree'];
        yield 'invalid entry' => [['tree' => [['path' => 'guide.md']]], 200, 'invalid_tree'];
        yield 'wrong tree SHA' => [['sha' => str_repeat('e', 40)], 200, 'invalid_tree'];
        yield 'missing subtree' => [[], 404, 'file_not_found'];
    }

    #[DataProvider('badBlobs')]
    public function test_an_untrusted_blob_never_replaces_the_last_valid_copy(array $change, string $reason): void
    {
        $legacy = $this->savedArticle(self::GUIDE);
        $blob = $this->blob('пример');
        $folder = $this->tree($this->blobEntry('guide.md', $blob));
        Http::fake([
            self::HEAD => $this->tree($this->treeEntry('kb', $folder)),
            self::API.'trees/'.$folder['sha'] => $folder,
            self::API.'blobs/'.$blob['sha'] => $change + $blob,
        ]);

        $job = (new SyncGuide($this->connection->id, 1))->withFakeQueueInteractions();
        $job->handle(app(DirectoryImporter::class));
        $job->assertFailedWith(new GitHubException($reason))->assertNotReleased();
        $this->assertSame($legacy->body_text, $legacy->fresh()->body_text);
        $this->assertSame($reason, SyncRun::where('status', 'failed')->sole()->error_code);
    }

    public static function badBlobs(): iterable
    {
        yield 'unexpected encoding' => [['encoding' => 'utf-8'], 'invalid_file'];
        yield 'oversized' => [['size' => 102401], 'file_too_large'];
        yield 'size mismatch' => [['size' => 1], 'invalid_content'];
        yield 'malformed base64' => [['content' => '!@#'], 'invalid_content'];
        yield 'wrong SHA' => [['sha' => str_repeat('a', 40)], 'sha_mismatch'];
        yield 'wrong content' => [['content' => base64_encode('призыв')], 'sha_mismatch'];
    }

    #[DataProvider('failures')]
    public function test_http_errors_do_not_remove_the_current_article(int $status, string $reason, ?int $delay, array $headers): void
    {
        $legacy = $this->savedArticle(self::GUIDE);
        Http::fake([self::HEAD => Http::response('private-response', $status, $headers)]);

        $job = (new SyncGuide($this->connection->id, 1))->withFakeQueueInteractions();
        $job->handle(app(DirectoryImporter::class));

        if ($delay === null) {
            $job->assertFailedWith(new GitHubException($reason))->assertNotReleased();
        } else {
            $job->assertReleased($delay)->assertNotFailed();
        }

        Http::assertSentCount(1);
        $this->assertSame($reason, SyncRun::where('status', 'failed')->sole()->error_code);
        $this->assertSame($legacy->revision, $legacy->fresh()->revision);
        $this->assertTrue($legacy->fresh()->published);
    }

    public static function failures(): iterable
    {
        yield 'unauthorized' => [401, 'access_denied', null, []];
        yield 'forbidden' => [403, 'access_denied', null, []];
        yield 'missing branch' => [404, 'file_not_found', null, []];
        yield 'server error' => [503, 'http_503', 10, []];
        yield 'secondary limit' => [403, 'rate_limited', 43, ['Retry-After' => 43]];
        yield 'too many requests' => [429, 'rate_limited', 12, ['Retry-After' => 12]];
        yield 'overload' => [529, 'rate_limited', 22, ['Retry-After' => 22]];
    }

    private function savedArticle(string $externalId, string $source = 'github', ?GitHubConnection $connection = null): Article
    {
        $article = new Article([
            'source' => $source,
            'external_id' => $externalId,
            'title' => 'Сохранённая копия',
            'body_text' => 'Старый текст',
            'blocks' => [],
            'revision' => str_repeat('f', 40),
            'published' => true,
        ]);
        if ($source === 'github') {
            $connection ??= $this->connection;
            $article->github_connection_id = $connection->id;
            $article->github_generation = $connection->generation;
        }
        $article->save();

        return $article;
    }

    private function tree(array ...$entries): array
    {
        return ['sha' => sha1(json_encode($entries, JSON_THROW_ON_ERROR)), 'tree' => $entries, 'truncated' => false];
    }

    private function treeEntry(string $name, array $tree): array
    {
        return ['path' => $name, 'type' => 'tree', 'mode' => '040000', 'sha' => $tree['sha']];
    }

    private function blobEntry(string $name, array $blob, string $mode = '100644'): array
    {
        return ['path' => $name, 'type' => 'blob', 'mode' => $mode, 'sha' => $blob['sha'], 'size' => $blob['size']];
    }

    private function blob(string $text): array
    {
        return [
            'size' => strlen($text),
            'encoding' => 'base64',
            'content' => chunk_split(base64_encode($text), 60, "\n"),
            'sha' => sha1('blob '.strlen($text)."\0".$text),
        ];
    }
}
