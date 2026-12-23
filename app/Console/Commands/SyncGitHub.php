<?php

namespace App\Console\Commands;

use App\Jobs\GitHub\SyncGuide;
use App\Models\GitHubConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class SyncGitHub extends Command
{
    protected $signature = 'kb:github {webhookId : Webhook ID of the connection}';

    protected $description = 'Queue the GitHub knowledge base directory for import';

    /** Manual recovery follows the same import path as incoming pushes. */
    public function handle(): int
    {
        $webhookId = $this->argument('webhookId');
        $connection = Str::isUuid($webhookId) ? GitHubConnection::where('webhook_id', $webhookId)->first() : null;
        if ($connection === null) {
            $this->error('GitHub connection not found.');

            return self::FAILURE;
        }

        SyncGuide::dispatch($connection->id, $connection->generation)->onConnection('database');
        $this->info('GitHub import queued.');

        return self::SUCCESS;
    }
}
