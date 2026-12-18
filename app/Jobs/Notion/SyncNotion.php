<?php

namespace App\Jobs\Notion;

use App\Services\Notion\NotionException;
use App\Services\Notion\NotionImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncNotion implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [10, 30];

    public function __construct(public readonly bool $full = false) {}

    /** Defer rate limits without multiplying queue and HTTP attempts. */
    public function handle(NotionImporter $importer): void
    {
        try {
            $importer->run($this->full);
        } catch (NotionException $error) {
            if (! $error->retryable) {
                $this->fail($error);

                return;
            }

            if ($error->retryAfter !== null && $this->attempts() < $this->tries) {
                $this->release($error->retryAfter);

                return;
            }

            throw $error;
        }
    }
}
