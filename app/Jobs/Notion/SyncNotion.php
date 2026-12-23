<?php

namespace App\Jobs\Notion;

use App\Models\NotionConnection;
use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
use App\Services\Notion\NotionSettings;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class SyncNotion implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 86400;

    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [10, 30];

    public ?int $notionSourceId = null;

    public ?int $selectionVersion = null;

    public function __construct(public readonly bool $full = false, ?int $notionSourceId = null, ?int $selectionVersion = null)
    {
        $this->notionSourceId = $notionSourceId;
        $this->selectionVersion = $selectionVersion;
    }

    /** Queue only identifiers so serialized jobs never contain credentials. */
    public static function dispatchFor(NotionConnection $connection, bool $full = false): void
    {
        if ($connection->active_source_id !== null && ! $connection->needs_reauthorization) {
            self::dispatch($full, $connection->active_source_id, $connection->selection_version);
        }
    }

    /** Preserve automatic sync for each active OAuth source. */
    public static function dispatchActive(bool $full = false): void
    {
        NotionConnection::whereNotNull('active_source_id')->where('needs_reauthorization', false)
            ->eachById(fn (NotionConnection $connection) => self::dispatchFor($connection, $full));
    }

    /** Both modes write the same checkpoint and must share one key. */
    public function uniqueId(): string
    {
        return $this->notionSourceId === null
            ? 'notion'
            : 'notion:'.$this->notionSourceId.':'.$this->selectionVersion;
    }

    /** Manual retries bypass dispatch-time uniqueness. */
    public function middleware(): array
    {
        $scope = $this->notionSourceId === null ? 'notion' : 'notion:'.$this->notionSourceId;

        return [(new WithoutOverlapping($scope))->releaseAfter(130)->expireAfter(150)];
    }

    /** Defer rate limits without multiplying queue and HTTP attempts. */
    public function handle(NotionImporter $importer): void
    {
        $attempt = $this->attempts();
        $source = null;
        if ($this->notionSourceId !== null) {
            if (! NotionSettings::oauthConfigured()) {
                return;
            }

            $connection = NotionConnection::where('active_source_id', $this->notionSourceId)
                ->where('selection_version', $this->selectionVersion)
                ->where('needs_reauthorization', false)->first();
            $source = $connection?->sources()->find($this->notionSourceId);

            if ($source === null) {
                return;
            }

            $source->setRelation('connection', $connection);
        }

        try {
            $importer->run($this->full, $attempt, $source);
        } catch (NotionException $error) {
            if ($error->getMessage() === 'oauth_stale_selection') {
                return;
            }

            if (! $error->retryable || $attempt >= $this->tries) {
                // Keep the HTTP call stack and its arguments out of failed_jobs.
                $this->fail(new NotionException($error->getMessage()));

                return;
            }

            $this->release($error->retryAfter ?? $this->backoff[$attempt - 1]);
        }
    }
}
