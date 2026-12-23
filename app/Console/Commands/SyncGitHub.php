<?php

namespace App\Console\Commands;

use App\Jobs\GitHub\SyncGuide;
use Illuminate\Console\Command;

final class SyncGitHub extends Command
{
    protected $signature = 'kb:github';

    protected $description = 'Queue the GitHub knowledge base directory for import';

    /** Manual recovery follows the same import path as incoming pushes. */
    public function handle(): int
    {
        SyncGuide::dispatch()->onConnection('database');
        $this->info('GitHub import queued.');

        return self::SUCCESS;
    }
}
