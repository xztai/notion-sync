<?php

namespace App\Services\GitHub;

use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class GitHubClient
{
    private const MAX_BYTES = 100 * 1024;

    /** @return array{external_id: string, revision: string, text: string} */
    public function guide(): array
    {
        $repo = config('github.repo');
        $path = config('github.path');
        if (! is_string($repo) || ! preg_match('#\A[a-z0-9-]+/[a-z0-9_.-]+\z#i', $repo)) {
            throw new GitHubException('not_configured');
        }

        $request = Http::accept('application/vnd.github+json')
            ->withUserAgent('notion-sync')
            ->withOptions(['proxy' => (string) config('github.proxy')])
            ->withoutRedirecting()->connectTimeout(3)->timeout(10);

        if (filled($token = config('github.token'))) {
            $request->withToken($token);
        }

        try {
            $response = $request->get("https://api.github.com/repos/{$repo}/contents/{$path}", [
                'ref' => config('github.branch'),
            ]);
        } catch (ConnectionException|GuzzleException) {
            throw new GitHubException('connection_failed', retryable: true);
        }

        $this->checkStatus($response);
        $file = $response->json();
        if (($file['type'] ?? null) !== 'file' || ($file['path'] ?? null) !== $path
            || ($file['encoding'] ?? null) !== 'base64' || ! is_string($file['content'] ?? null)
            || ! is_string($file['sha'] ?? null) || ! is_int($file['size'] ?? null)) {
            throw new GitHubException('invalid_file');
        }

        if ($file['size'] > self::MAX_BYTES || strlen($file['content']) > self::MAX_BYTES * 2) {
            throw new GitHubException('file_too_large');
        }

        $encoded = str_replace(["\r", "\n"], '', $file['content']);
        $text = base64_decode($encoded, true);
        if ($text === false || strlen($text) !== $file['size'] || base64_encode($text) !== $encoded
            || ! mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0") || blank($text)) {
            throw new GitHubException('invalid_content');
        }

        // Git hashes the original bytes with a blob header, including the final newline.
        $sha = sha1('blob '.strlen($text)."\0".$text);
        if ($sha !== $file['sha']) {
            throw new GitHubException('sha_mismatch');
        }

        return ['external_id' => $repo.':'.$path, 'revision' => $sha, 'text' => $text];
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
