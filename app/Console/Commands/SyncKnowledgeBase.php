<?php

namespace App\Console\Commands;

use App\Jobs\Notion\SyncNotion;
use Illuminate\Console\Command;

final class SyncKnowledgeBase extends Command
{
    protected $signature = 'kb:sync {--full : Read the entire Notion source}';

    protected $description = 'Queue a Notion import';

    /** Leave all API calls to the queue worker. */
    public function handle(): int
    {
        if (! $this->option('full')) {
            $this->error('Specify --full to import the entire source.');

            return self::INVALID;
        }

        SyncNotion::dispatch();
        $this->info('Notion import queued.');

        return self::SUCCESS;
    }
}
