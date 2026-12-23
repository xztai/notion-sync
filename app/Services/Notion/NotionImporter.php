<?php

namespace App\Services\Notion;

use App\Models\Article;
use App\Models\NotionSource;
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
    public function run(bool $full = false, int $attempt = 1, ?NotionSource $source = null): void
    {
        if ($source === null && NotionSettings::usesOAuth()) {
            return;
        }

        $startedAt = CarbonImmutable::now('UTC');
        $checkpoint = $source === null
            ? DB::table('sync_states')->where('source', 'notion')->value('checkpoint_at')
            : $source->checkpoint_at;
        $full = $full || $checkpoint === null;
        $run = SyncRun::start('notion', $full ? 'full' : 'delta', $startedAt, $source?->id);
        $client = $source === null ? $this->client : $this->client->forConnection($source->connection);

        try {
            // Notion may round last_edited_time to the minute.
            $since = $full ? null : CarbonImmutable::parse($checkpoint)->subMinutes(2);

            $seen = [];
            foreach ($client->pages(editedSince: $since, sourceId: $source?->data_source_id) as $page) {
                if (isset($seen[$page['id']])) {
                    throw new NotionException('duplicate_page');
                }

                $seen[$page['id']] = true;
                $run->seen++;
                $this->importPage($page, $run, $full, $client);
            }

            DB::transaction(function () use ($startedAt, $run, $full, $seen, $source) {
                if ($source !== null) {
                    $this->lockSelection($source);
                }

                if ($full) {
                    $run->hidden += $this->hideMissing(array_keys($seen), $source?->id);
                }

                if ($source === null) {
                    DB::table('sync_states')->updateOrInsert(
                        ['source' => 'notion'],
                        ['checkpoint_at' => $startedAt->format('Y-m-d H:i:s.uP')],
                    );
                } else {
                    $source->checkpoint_at = $startedAt;
                    $source->save();
                }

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

    private function lockSelection(NotionSource $source): void
    {
        // A source change while Notion was responding invalidates the scan.
        $active = $source->connection()->where('active_source_id', $source->id)
            ->where('selection_version', $source->connection->selection_version)
            ->where('needs_reauthorization', false)->lockForUpdate()->first(['id']);

        if ($active === null) {
            throw new NotionException('oauth_stale_selection');
        }
    }

    /** The difference is safe only when every page of the full scan succeeded. */
    private function hideMissing(array $ids, ?int $sourceId): int
    {
        $articles = Article::where(['source' => 'notion', 'notion_source_id' => $sourceId]);

        if ($ids === [] && $articles->exists()) {
            throw new NotionException('unexpected_empty_source');
        }

        return $articles->where('published', true)
            ->whereNotIn('external_id', $ids)
            ->update(['published' => false]);
    }

    private function importPage(array $page, SyncRun $run, bool $full, NotionClient $client): void
    {
        $key = ['source' => 'notion', 'external_id' => $page['id'], 'notion_source_id' => $run->notion_source_id];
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

        $content = $this->builder->content($page['id'], fn ($block) => $this->media->store($block, $client), $client);
        DB::transaction(fn () => Article::updateOrCreate($key, $metadata + $content));
        $run->updated++;
    }
}
