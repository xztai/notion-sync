<?php

namespace App\Jobs\Notion;

use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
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

    public function __construct(public readonly bool $full = false) {}

    /** Both modes write the same checkpoint and must share one key. */
    public function uniqueId(): string
    {
        return 'notion';
    }

    /** Manual retries bypass dispatch-time uniqueness. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(130)->expireAfter(150)];
    }

    /** Defer rate limits without multiplying queue and HTTP attempts. */
    public function handle(NotionImporter $importer): void
    {
        $attempt = $this->attempts();

        try {
            $importer->run($this->full, $attempt);
        } catch (NotionException $error) {
            if (! $error->retryable || $attempt >= $this->tries) {
                // Keep the HTTP call stack and its arguments out of failed_jobs.
                $this->fail(new NotionException($error->getMessage()));

                return;
            }

            $this->release($error->retryAfter ?? $this->backoff[$attempt - 1]);
        }
    }
}
