<?php

namespace App\Services\GitHub;

use App\Models\Article;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class GuideImporter
{
    public function __construct(private GitHubClient $client) {}

    /** A failed fetch, including a 404, must preserve the last verified article. */
    public function run(int $attempt): void
    {
        $run = SyncRun::start('github', 'guide', CarbonImmutable::now('UTC'));

        try {
            $file = $this->client->guide();
            $run->seen++;

            DB::transaction(function () use ($file, $run) {
                $key = ['source' => 'github', 'external_id' => $file['external_id']];
                if (Article::where($key)->where('revision', $file['revision'])->exists()) {
                    $run->skipped++;
                } else {
                    Article::updateOrCreate($key, [
                        'published' => true,
                        'revision' => $file['revision'],
                        ...$this->article($file['text']),
                    ]);
                    $run->updated++;
                }

                $run->finish();
            });
        } catch (Throwable $exception) {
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
            ]);
        }
    }

    /** Keep Markdown links and HTML as literal text. */
    private function article(string $text): array
    {
        $body = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $title = 'Памятка';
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
