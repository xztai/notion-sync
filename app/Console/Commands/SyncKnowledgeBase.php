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
        SyncNotion::dispatch(full: $this->option('full'));
        $this->info('Notion import requested.');

        return self::SUCCESS;
    }
}
