<?php

namespace App\Jobs\GitHub;

use App\Services\GitHub\DirectoryImporter;
use App\Services\GitHub\GitHubException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/** Legacy payloads have no connection ID and expire without importing. */
final class SyncGuide implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [10, 30];

    public ?int $connectionId = null;

    public ?int $generation = null;

    public function __construct(int $connectionId, int $generation)
    {
        $this->connectionId = $connectionId;
        $this->generation = $generation;
    }

    /** A slow read of an older version must not overwrite a newer push. */
    public function middleware(): array
    {
        return $this->connectionId === null
            ? []
            : [(new WithoutOverlapping('github:'.$this->connectionId))->releaseAfter(120)->expireAfter(150)];
    }

    /** Only the queue retries an import. Tokens and upstream bodies stay out of failed_jobs. */
    public function handle(DirectoryImporter $importer): void
    {
        if ($this->connectionId === null || $this->generation === null) {
            return;
        }

        $attempt = $this->attempts();

        try {
            $importer->run($this->connectionId, $this->generation, $attempt);
        } catch (GitHubException $error) {
            if (! $error->retryable || $attempt >= $this->tries) {
                $this->fail(new GitHubException($error->getMessage()));

                return;
            }

            $this->release($error->retryAfter ?? $this->backoff[$attempt - 1]);
        }
    }
}
