<?php

namespace Tests\Feature\GitHub;

use App\Jobs\GitHub\SyncGuide;
use App\Models\Article;
use App\Models\SyncRun;
use App\Services\GitHub\GitHubException;
use App\Services\GitHub\GuideImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GuideImportTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.github.com/repos/example/manual/contents/kb/guide.md?ref=main';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['github.repo' => 'example/manual', 'github.token' => null, 'github.proxy' => null]);
    }

    public function test_a_manual_import_queues_the_same_job_without_making_an_http_call(): void
    {
        Http::fake();
        $this->artisan('kb:github')->assertSuccessful();
        Http::assertNothingSent();

        $job = DB::table('jobs')->sole();
        $this->assertSame(SyncGuide::class, json_decode($job->payload, true)['displayName']);
        $this->assertSame(0, $job->attempts);
    }

    public function test_repeated_sha_skips_writes_and_changed_file_keeps_id_and_escapes_markup(): void
    {
        $first = $this->file("# Карта\r\n\r\nПроверьте компас.\r\n");
        $second = $this->file("# Карта\n\nОриентир\n\n<script>Откройте карту</script>");
        Http::fake([self::API => Http::sequence()->push($first)->push($first)->push($second)]);
        $import = app(GuideImporter::class);

        $import->run(1);
        $article = Article::sole();
        $this->assertSame('example/manual:kb/guide.md', $article->external_id);
        $this->assertSame($first['sha'], $article->revision);
        $this->assertSame('Карта', $article->title);
        $this->assertSame('Проверьте компас.', $article->body_text);
        $this->get('/api/v1/articles?q=компас')->assertOk()->assertJsonPath('data.0.id', $article->id);

        $this->travel(1)->minute();
        $import->run(1);
        $this->assertEquals($article->updated_at, Article::sole()->updated_at);

        $import->run(1);
        $latest = Article::sole();
        $this->assertSame($article->id, $latest->id);
        $this->assertSame($second['sha'], $latest->revision);
        $this->get('/articles/'.$latest->id)->assertOk()->assertSee('<script>Откройте карту</script>')->assertDontSee('<script>', false);
        $this->get('/api/v1/articles?q=компас')->assertJsonCount(0, 'data');
        $this->get('/api/v1/articles?q=ориентир')->assertJsonPath('data.0.id', $article->id);
        $this->assertSame([1, 0, 1], SyncRun::orderBy('id')->pluck('updated')->all());
        $this->assertSame([0, 1, 0], SyncRun::orderBy('id')->pluck('skipped')->all());
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->url() === self::API && ! $request->hasHeader('Authorization'));
    }

    #[DataProvider('badFiles')]
    public function test_an_untrusted_file_never_replaces_the_last_valid_copy(array $change, string $reason): void
    {
        $good = $this->file('пример');
        Http::fake([self::API => Http::sequence()->push($good)->push($change + $good)]);
        $import = app(GuideImporter::class);
        $import->run(1);

        $job = (new SyncGuide)->withFakeQueueInteractions();
        $job->handle($import);
        $job->assertFailedWith(new GitHubException($reason))->assertNotReleased();
        $this->assertSame('пример', Article::sole()->body_text);
        $this->assertSame($reason, SyncRun::where('status', 'failed')->sole()->error_code);
    }

    /** @return iterable<string, array{array, string}> */
    public static function badFiles(): iterable
    {
        yield 'different path' => [['path' => 'README.md'], 'invalid_file'];
        yield 'directory' => [['type' => 'dir'], 'invalid_file'];
        yield 'unexpected encoding' => [['encoding' => 'utf-8'], 'invalid_file'];
        yield 'oversized' => [['size' => 102401], 'file_too_large'];
        yield 'size mismatch' => [['size' => 1], 'invalid_content'];
        yield 'malformed base64' => [['content' => '!@#'], 'invalid_content'];
        yield 'malformed UTF-8' => [['content' => base64_encode("\xff"), 'size' => 1], 'invalid_content'];
        yield 'nul byte' => [['content' => base64_encode("\0"), 'size' => 1], 'invalid_content'];
        yield 'wrong SHA' => [['sha' => str_repeat('a', 40)], 'sha_mismatch'];
    }

    #[DataProvider('failures')]
    public function test_http_errors_do_not_remove_the_current_article(int $status, string $reason, ?int $delay, array $headers): void
    {
        $first = $this->file('Карта');
        Http::fake([self::API => Http::sequence()->push($first)->push('private-response', $status, $headers)]);
        $import = app(GuideImporter::class);
        $import->run(1);

        $job = (new SyncGuide)->withFakeQueueInteractions();
        $job->handle($import);

        if ($delay === null) {
            $job->assertFailedWith(new GitHubException($reason))->assertNotReleased();
        } else {
            $job->assertReleased($delay)->assertNotFailed();
        }

        Http::assertSentCount(2);
        $this->assertSame($reason, SyncRun::where('status', 'failed')->sole()->error_code);
        $this->assertSame($first['sha'], Article::sole()->revision);
        $this->assertTrue(Article::sole()->published);
    }

    /** @return iterable<string, array{int, string, ?int, array}> */
    public static function failures(): iterable
    {
        yield 'unauthorized' => [401, 'access_denied', null, []];
        yield 'forbidden' => [403, 'access_denied', null, []];
        yield 'missing file' => [404, 'file_not_found', null, []];
        yield 'server error' => [503, 'http_503', 10, []];
        yield 'secondary limit' => [403, 'rate_limited', 43, ['Retry-After' => 43]];
        yield 'too many requests' => [429, 'rate_limited', 12, ['Retry-After' => 12]];
        yield 'overload' => [529, 'rate_limited', 22, ['Retry-After' => 22]];
    }

    private function file(string $text): array
    {
        return [
            'path' => 'kb/guide.md',
            'type' => 'file',
            'size' => strlen($text),
            'encoding' => 'base64',
            'content' => chunk_split(base64_encode($text), 60, "\n"),
            'sha' => sha1('blob '.strlen($text)."\0".$text),
        ];
    }
}
