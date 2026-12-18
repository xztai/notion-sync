<?php

namespace App\Jobs\GitHub;

use App\Services\GitHub\GitHubException;
use App\Services\GitHub\GuideImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class SyncGuide implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30];

    /** A slow read of an older version must not overwrite a newer push. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('github-guide'))->releaseAfter(15)->expireAfter(45)];
    }

    /** Only the queue retries an import. Tokens and upstream bodies stay out of failed_jobs. */
    public function handle(GuideImporter $importer): void
    {
        $attempt = $this->attempts();

        try {
            $importer->run($attempt);
        } catch (GitHubException $error) {
            if (! $error->retryable || $attempt >= $this->tries) {
                $this->fail(new GitHubException($error->getMessage()));

                return;
            }

            $this->release($error->retryAfter ?? $this->backoff[$attempt - 1]);
        }
    }
}
