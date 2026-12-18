<?php

namespace Tests\Feature\Sync;

use App\Services\Notion\MediaCache;
use App\Services\Notion\NotionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MediaCacheTest extends TestCase
{
    private const HOST = 'prod-files-secure-euc1.s3.eu-central-1.amazonaws.com';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        config(['services.notion.token' => 'test-only']);
    }

    #[DataProvider('formats')]
    public function test_content_determines_the_key_and_no_private_headers_reach_storage(string $format, string $ext): void
    {
        $bytes = $this->image($format);

        Http::fake(function (Request $request, array $options) use ($bytes) {
            $this->assertFalse($request->hasHeader('Authorization'));
            $this->assertFalse($request->hasHeader('Notion-Version'));
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(20, $options['timeout']);
            $this->assertSame(3, $options['connect_timeout']);
            $this->assertNotEmpty($options['sink']);
            $this->assertFalse($options['progress'](0, 5 * 1024 * 1024));
            $this->assertTrue($options['progress'](0, 5 * 1024 * 1024 + 1));

            return Http::response($bytes, 200, ['Content-Type' => 'application/octet-stream']);
        });

        $key = app(MediaCache::class)->store($this->block());

        $this->assertSame(hash('sha256', $bytes).'.'.$ext, $key);
        $this->assertSame($bytes, Storage::disk('local')->get('media/'.$key));
        $this->assertSame(['media/'.$key], Storage::disk('local')->allFiles());
    }

    public static function formats(): array
    {
        return [['png', 'png'], ['jpeg', 'jpg'], ['webp', 'webp']];
    }

    public function test_403_refreshes_the_block_once_before_storing_the_new_image(): void
    {
        $bytes = $this->image('jpeg');
        Http::fakeSequence()->push('', 403)->push($this->block('new'))->push($bytes);

        $key = app(MediaCache::class)->store($this->block('old'));

        $this->assertSame($bytes, Storage::disk('local')->get('media/'.$key));
        Http::assertSentInOrder([
            fn (Request $request) => $request->url() === 'https://'.self::HOST.'/old' && ! $request->hasHeader('Authorization'),
            fn (Request $request) => $request->url() === 'https://api.notion.com/v1/blocks/photo'
                && $request->hasHeader('Authorization', 'Bearer test-only'),
            fn (Request $request) => $request->url() === 'https://'.self::HOST.'/new' && ! $request->hasHeader('Authorization'),
        ]);
        Http::assertSentCount(3);
    }

    public function test_expired_urls_are_skipped_and_a_second_denial_is_final(): void
    {
        $block = $this->block();
        $block['image']['file']['expiry_time'] = '2020-01-01T00:00:00Z';
        Http::fakeSequence()->push($this->block('new'))->push('', 403);

        $this->assertFailure($block, 'media_expired');
        Http::assertSentCount(2);
    }

    #[DataProvider('untrustedUrls')]
    public function test_only_expected_https_locations_are_requested(string $url): void
    {
        Http::fake();
        $block = $this->block();
        $block['image']['file']['url'] = $url;

        $this->assertFailure($block, 'media_not_allowed');
        Http::assertNothingSent();
    }

    public static function untrustedUrls(): array
    {
        return [
            ['http://'.self::HOST.'/path'],
            ['https://'.self::HOST.'.example.org/path'],
            ['https://name@'.self::HOST.'/path'],
            ['https://'.self::HOST.':8443/path'],
            ['https://s3.us-west-2.amazonaws.com/unknown-bucket/path'],
            ['https://s3.us-west-2.amazonaws.com/secure.notion-static.com/%2e%2e/unknown-bucket/path'],
            ['https://localhost/photo.png'],
        ];
    }

    public function test_an_oversized_download_without_a_length_header_is_deleted(): void
    {
        Http::fakeSequence()->push(str_repeat('x', 5 * 1024 * 1024 + 1));

        $this->assertFailure($this->block(), 'media_too_large');
    }

    public function test_object_storage_rate_limits_defer_the_job_without_refreshing_the_block(): void
    {
        Http::fakeSequence()->push('', 429, ['Retry-After' => '20']);

        try {
            app(MediaCache::class)->store($this->block());
            $this->fail('A throttled response is not an image.');
        } catch (NotionException $error) {
            $this->assertSame(20, $error->retryAfter);
        }

        Http::assertSentCount(1);
    }

    public function test_redirects_are_not_followed(): void
    {
        Http::fakeSequence()->push('', 302, ['Location' => 'https://example.invalid/']);

        $this->assertFailure($this->block(), 'media_http_302');
        Http::assertSentCount(1);
    }

    public function test_an_image_header_without_the_body_is_not_a_valid_download(): void
    {
        Http::fakeSequence()->push(substr($this->image('png'), 0, 32));

        $this->assertFailure($this->block(), 'invalid_media');
    }

    private function assertFailure(array $block, string $reason): void
    {
        try {
            app(MediaCache::class)->store($block);
            $this->fail('Invalid media must not be published.');
        } catch (NotionException $error) {
            $this->assertSame($reason, $error->getMessage());
        }

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function block(string $path = 'photo'): array
    {
        return [
            'id' => 'photo', 'object' => 'block', 'type' => 'image', 'has_children' => false,
            'image' => ['type' => 'file', 'file' => ['url' => 'https://'.self::HOST.'/'.$path]],
        ];
    }

    private function image(string $format): string
    {
        ob_start();
        ('image'.$format)(imagecreatetruecolor(8, 8));

        return ob_get_clean();
    }
}
