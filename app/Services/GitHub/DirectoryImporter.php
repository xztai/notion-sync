<?php

namespace App\Services\GitHub;

use App\Models\Article;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class DirectoryImporter
{
    public function __construct(private GitHubClient $client) {}

    /** Reconcile the directory only after reading a complete snapshot. */
    public function run(int $attempt): void
    {
        $run = SyncRun::start('github', 'directory', CarbonImmutable::now('UTC'));

        try {
            $repo = $this->client->repository();
            $stored = Article::where('source', 'github')
                ->where(fn ($query) => $query
                    ->whereRaw('starts_with(external_id, ?)', [$repo.':'.GitHubClient::DIRECTORY.'/'])
                    ->orWhereRaw('starts_with(external_id, ?)', [$repo.':sha256:']))
                ->get(['id', 'external_id', 'revision', 'published'])
                ->keyBy('external_id');

            $changed = [];
            foreach ($this->client->markdownFiles($repo) as $path => $file) {
                $run->seen++;
                $key = $this->externalId($repo, $path);
                $article = $stored->get($key) ?? new Article(['source' => 'github', 'external_id' => $key]);
                if ($article->revision !== $file['sha']) {
                    $text = $this->client->markdownText($repo, $file['sha'], $file['size']);
                    if ($text === null) {
                        continue;
                    }

                    $article->fill([
                        'revision' => $file['sha'],
                        ...$this->article($path, $text),
                    ]);
                }

                $stored->forget($key);
                $article->published = true;
                if ($article->isDirty()) {
                    $changed[] = $article;
                } else {
                    $run->skipped++;
                }
            }

            DB::transaction(function () use ($changed, $stored, $run) {
                foreach ($changed as $article) {
                    $article->save();
                }

                $run->updated = count($changed);
                $run->hidden = Article::where('published', true)->whereIntegerInRaw('id', $stored->modelKeys())
                    ->update(['published' => false]);
                $run->finish();
            });
        } catch (Throwable $exception) {
            $run->updated = 0;
            $run->hidden = 0;
            $error = $exception instanceof GitHubException
                ? $exception : new GitHubException('import_failed', retryable: true);
            $run->finish($error->getMessage());

            throw $error;
        } finally {
            Log::log($run->status === 'success' ? 'info' : 'warning', 'GitHub import', [
                'run_id' => $run->id,
                'source' => $run->source,
                'status' => $run->status,
                'attempt' => $attempt,
                'error_code' => $run->error_code,
                'updated' => $run->updated,
                'skipped' => $run->skipped,
                'hidden' => $run->hidden,
            ]);
        }
    }

    private function externalId(string $repo, string $path): string
    {
        $key = $repo.':'.$path;

        // Keep existing keys while fitting deep paths into the indexed column.
        return mb_strlen($key, 'UTF-8') <= 255 ? $key : $repo.':sha256:'.hash('sha256', $path);
    }

    /** Keep Markdown links and HTML as literal text. */
    private function article(string $path, string $text): array
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $filename = Str::afterLast($path, '/');
        $stem = Str::beforeLast($filename, '.');
        $title = $stem === '' ? $filename : $stem;
        if (preg_match('/^# +([^\n]+)/u', $body, $heading)) {
            $title = trim($heading[1]);
            $body = trim(substr($body, strlen($heading[0])));
        }

        $paragraphs = preg_split('/\n{2,}/', $body, flags: PREG_SPLIT_NO_EMPTY);

        return [
            'title' => $title,
            'body_text' => implode("\n", $paragraphs),
            'blocks' => array_map(fn (string $line) => [
                'type' => 'paragraph',
                'text' => $line,
                'children' => [],
            ], $paragraphs),
        ];
    }
}
