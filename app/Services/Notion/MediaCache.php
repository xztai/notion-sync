<?php

namespace App\Services\Notion;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use SensitiveParameter;

final class MediaCache
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    // Bound the decoded bitmap as well as the compressed download.
    private const MAX_PIXELS = 16_000_000;

    private const HOSTS = [
        'prod-files-secure.s3.us-west-2.amazonaws.com',
        'prod-files-secure-euc1.s3.eu-central-1.amazonaws.com',
    ];

    public function __construct(private readonly NotionClient $client) {}

    /** Return a content key only after the entire image is readable on the shared disk. */
    public function store(#[SensitiveParameter] array $block, ?NotionClient $client = null): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('media');
        $temporary = tempnam($disk->path('media'), '.download-');

        if ($temporary === false) {
            throw new NotionException('media_storage_failed', retryable: true);
        }

        try {
            if (! $this->download($block, $temporary)) {
                $fresh = ($client ?? $this->client)->block($block['id']);

                if (! $this->download($fresh, $temporary)) {
                    throw new NotionException('media_expired');
                }
            }

            $extension = $this->validate($temporary);
            $key = hash_file('sha256', $temporary).'.'.$extension;
            if (! rename($temporary, $disk->path('media/'.$key))) {
                throw new NotionException('media_storage_failed', retryable: true);
            }

            return $key;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** Only an expired signature warrants a second read of the Notion block. */
    private function download(#[SensitiveParameter] array $block, string $target): bool
    {
        $image = $block['image'] ?? null;
        $file = $image['file'] ?? null;
        $url = $file['url'] ?? null;

        if (($block['type'] ?? null) !== 'image' || ($image['type'] ?? null) !== 'file'
            || ! is_string($url) || ! $this->allowed($url)) {
            throw new NotionException('media_not_allowed');
        }

        if (isset($file['expiry_time']) && strtotime($file['expiry_time']) <= now()->timestamp) {
            return false;
        }

        $response = $this->fetch($url, $target);

        if ($response->forbidden()) {
            return false;
        }

        if (in_array($response->status(), [429, 529], true)) {
            throw NotionException::throttled((int) ($response->header('Retry-After') ?: 10));
        }

        if (! $response->ok()) {
            throw new NotionException('media_http_'.$response->status(), retryable: $response->serverError());
        }

        return true;
    }

    private function allowed(#[SensitiveParameter] string $url): bool
    {
        $parts = parse_url($url);

        if (! filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || ($parts['port'] ?? 443) !== 443 || isset($parts['user']) || isset($parts['fragment'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        $path = rawurldecode($parts['path'] ?? '');

        if (in_array('..', explode('/', $path), true)) {
            return false;
        }

        return in_array($host, self::HOSTS, true)
            || ($host === 's3.us-west-2.amazonaws.com'
                && str_starts_with($path, '/secure.notion-static.com/'));
    }

    private function fetch(#[SensitiveParameter] string $url, string $target): Response
    {
        $tooLarge = false;

        try {
            // The object store must never receive the Notion authorization header.
            return Http::withoutRedirecting()->connectTimeout(3)->timeout(20)
                ->withOptions([
                    'decode_content' => false,
                    'progress' => static function (int $size, int $received) use (&$tooLarge): bool {
                        $tooLarge = max($size, $received) > self::MAX_BYTES;

                        return $tooLarge;
                    },
                ])
                ->sink($target)->get($url);
        } catch (ConnectionException|GuzzleException) {
            throw $tooLarge
                ? new NotionException('media_too_large')
                : new NotionException('media_connection_failed', retryable: true);
        }
    }

    private function validate(string $path): string
    {
        clearstatcache(true, $path);

        if (filesize($path) > self::MAX_BYTES) {
            throw new NotionException('media_too_large');
        }

        $size = @getimagesize($path);
        $extension = match ($size[2] ?? null) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };

        if ($extension === null || $size[0] * $size[1] > self::MAX_PIXELS
            || ! @imagecreatefromstring(file_get_contents($path))) {
            throw new NotionException('invalid_media');
        }

        return $extension;
    }
}
