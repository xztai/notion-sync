<?php

namespace App\Services\GitHub;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Traversable;

final class GitHubClient
{
    public const DIRECTORY = 'kb';

    private const MAX_BYTES = 100 * 1024;

    private const ENTRY_TYPES = [
        '040000' => 'tree',
        '100644' => 'blob',
        '100755' => 'blob',
        '120000' => 'blob',
        '160000' => 'commit',
    ];

    /** Return the configured repository after checking its URL path. */
    public function repository(): string
    {
        $repo = config('github.repo');
        if (! is_string($repo) || ! preg_match('#\A[a-z0-9-]{1,39}/[a-z0-9_.-]{1,100}\z#i', $repo)
            || in_array(explode('/', $repo)[1], ['.', '..'], true)) {
            throw new GitHubException('not_configured');
        }

        return $repo;
    }

    /** @return Traversable<string, array{sha: string, size: int}> */
    public function markdownFiles(string $repo): Traversable
    {
        $branch = config('github.branch');
        if (! is_string($branch) || $branch === '') {
            throw new GitHubException('not_configured');
        }

        $root = $this->tree($repo, 'heads/'.$branch);
        $directory = $root[self::DIRECTORY] ?? null;
        if ($directory?->type === 'tree') {
            yield from $this->markdownInTree($repo, $directory->sha, self::DIRECTORY.'/');
        }
    }

    /** Read a verified Git blob. A binary file has no text to publish. */
    public function markdownText(string $repo, string $sha, int $size): ?string
    {
        if ($size > self::MAX_BYTES) {
            throw new GitHubException('file_too_large');
        }

        $blob = $this->get($repo, 'blobs/'.$sha)->object();
        if (($blob->encoding ?? null) !== 'base64' || ! is_string($blob->content ?? null)
            || ! is_string($blob->sha ?? null) || ! is_int($blob->size ?? null)) {
            throw new GitHubException('invalid_file');
        }

        if ($blob->size > self::MAX_BYTES || strlen($blob->content) > self::MAX_BYTES * 2) {
            throw new GitHubException('file_too_large');
        }

        $encoded = str_replace(["\r", "\n"], '', $blob->content);
        $text = base64_decode($encoded, true);
        if ($text === false || strlen($text) !== $size || $blob->size !== $size || base64_encode($text) !== $encoded) {
            throw new GitHubException('invalid_content');
        }

        // Git hashes the original bytes with a blob header, including the final newline.
        if ($blob->sha !== $sha || sha1('blob '.strlen($text)."\0".$text) !== $sha) {
            throw new GitHubException('sha_mismatch');
        }

        return mb_check_encoding($text, 'UTF-8') && ! str_contains($text, "\0") ? $text : null;
    }

    /** @return Traversable<string, array{sha: string, size: int}> */
    private function markdownInTree(string $repo, string $sha, string $prefix): Traversable
    {
        foreach ($this->tree($repo, $sha) as $entry) {
            $path = $prefix.$entry->path;
            if ($entry->type === 'tree') {
                yield from $this->markdownInTree($repo, $entry->sha, $path.'/');
            } elseif (in_array($entry->mode, ['100644', '100755'], true) && preg_match('/\.(md|markdown)\z/i', $path)) {
                if (! is_int($entry->size ?? null) || $entry->size < 0) {
                    throw new GitHubException('invalid_tree');
                }

                yield $path => ['sha' => $entry->sha, 'size' => $entry->size];
            }
        }
    }

    /** @return array<array-key, object> */
    private function tree(string $repo, string $ref): array
    {
        $tree = $this->get($repo, 'trees/'.rawurlencode($ref))->object();
        if (($tree->truncated ?? null) !== false || ! is_array($tree->tree ?? null)
            || ! $this->isSha($tree->sha ?? null)
            || (! str_starts_with($ref, 'heads/') && $tree->sha !== $ref)) {
            throw new GitHubException('invalid_tree');
        }

        $entries = [];
        foreach ($tree->tree as $entry) {
            $name = $entry->path ?? null;
            $mode = $entry->mode ?? null;
            if (! is_string($name) || ! preg_match('~\A[^/\x00]+\z~u', $name)
                || in_array($name, ['.', '..'], true) || isset($entries[$name])
                || ! is_string($mode) || ! isset(self::ENTRY_TYPES[$mode]) || self::ENTRY_TYPES[$mode] !== ($entry->type ?? null)
                || ! $this->isSha($entry->sha ?? null)) {
                throw new GitHubException('invalid_tree');
            }

            $entries[$name] = $entry;
        }

        return $entries;
    }

    private function isSha(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{40}\z/', $value) === 1;
    }

    private function get(string $repo, string $object): Response
    {
        $request = Http::accept('application/vnd.github+json')
            ->withUserAgent('notion-sync')
            ->withOptions(['proxy' => (string) config('github.proxy')])
            ->withoutRedirecting()->connectTimeout(3)->timeout(10);

        if (filled($token = config('github.token'))) {
            $request->withToken($token);
        }

        try {
            $response = $request->get("https://api.github.com/repos/{$repo}/git/{$object}");
        } catch (ConnectionException|GuzzleException) {
            throw new GitHubException('connection_failed', retryable: true);
        }

        $this->checkStatus($response);

        return $response;
    }

    private function checkStatus(Response $response): void
    {
        $limited = $response->forbidden()
            && ($response->header('X-RateLimit-Remaining') === '0' || $response->header('Retry-After') !== '');
        if ($limited || in_array($response->status(), [429, 529], true)) {
            $seconds = (int) $response->header('Retry-After');
            if ($seconds < 1) {
                $seconds = max(10, (int) $response->header('X-RateLimit-Reset') - time());
            }

            throw new GitHubException('rate_limited', retryable: true, retryAfter: $seconds);
        }

        if ($response->unauthorized() || $response->forbidden()) {
            throw new GitHubException('access_denied');
        }

        if ($response->notFound()) {
            throw new GitHubException('file_not_found');
        }

        if (! $response->ok()) {
            throw new GitHubException('http_'.$response->status(), retryable: $response->serverError());
        }
    }
}
