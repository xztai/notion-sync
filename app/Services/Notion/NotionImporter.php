<?php

namespace App\Services\Notion;

use App\Models\Article;
use App\Models\SyncRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class NotionImporter
{
    public function __construct(
        private NotionClient $client,
        private ArticleBuilder $builder,
        private MediaCache $media,
    ) {}

    /** Advance to the start of the scan so edits made while it ran are still visible. */
    public function run(bool $full = false, int $attempt = 1): void
    {
        $startedAt = CarbonImmutable::now('UTC');
        $checkpoint = DB::table('sync_states')->where('source', 'notion')->value('checkpoint_at');
        $full = $full || $checkpoint === null;
        $run = SyncRun::start('notion', $full ? 'full' : 'delta', $startedAt);

        try {
            // Notion may round last_edited_time to the minute.
            $since = $full ? null : CarbonImmutable::parse($checkpoint)->subMinutes(2);

            $seen = [];
            foreach ($this->client->pages(editedSince: $since) as $page) {
                if (isset($seen[$page['id']])) {
                    throw new NotionException('duplicate_page');
                }

                $seen[$page['id']] = true;
                $run->seen++;
                $this->importPage($page, $run, $full);
            }

            DB::transaction(function () use ($startedAt, $run, $full, $seen) {
                if ($full) {
                    $run->hidden += $this->hideMissing(array_keys($seen));
                }

                DB::table('sync_states')->updateOrInsert(
                    ['source' => 'notion'],
                    ['checkpoint_at' => $startedAt->format('Y-m-d H:i:s.uP')],
                );
                $run->finish();
            });
        } catch (Throwable $exception) {
            $error = $exception instanceof NotionException
                ? $exception : new NotionException('import_failed', retryable: true);
            $run->finish($error->getMessage());

            throw $error;
        } finally {
            Log::log($run->status === 'success' ? 'info' : 'warning', 'Notion import', [
                'run_id' => $run->id,
                'source' => $run->source,
                'mode' => $run->mode,
                'status' => $run->status,
                'attempt' => $attempt,
                'error_code' => $run->error_code,
                'seen' => $run->seen,
                'updated' => $run->updated,
                'skipped' => $run->skipped,
                'hidden' => $run->hidden,
            ]);
        }
    }

    /** The difference is safe only when every page of the full scan succeeded. */
    private function hideMissing(array $ids): int
    {
        $articles = Article::where('source', 'notion');

        if ($ids === [] && $articles->exists()) {
            throw new NotionException('unexpected_empty_source');
        }

        return $articles->where('published', true)
            ->whereNotIn('external_id', $ids)
            ->update(['published' => false]);
    }

    private function importPage(array $page, SyncRun $run, bool $full): void
    {
        $key = ['source' => 'notion', 'external_id' => $page['id']];
        $metadata = $this->builder->metadata($page);

        if (! $metadata['published']) {
            if (Article::where($key)->where('published', true)->update(['published' => false])) {
                $run->hidden++;
            } else {
                $run->skipped++;
            }

            return;
        }

        if (! $full && Article::where($key)->where('published', true)->where('revision', $metadata['revision'])->exists()) {
            $run->skipped++;

            return;
        }

        $content = $this->builder->content($page['id'], $this->media->store(...));
        DB::transaction(fn () => Article::updateOrCreate($key, $metadata + $content));
        $run->updated++;
    }
}
