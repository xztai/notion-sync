<?php

namespace App\Console\Commands;

use App\Services\Notion\NotionClient;
use App\Services\Notion\NotionException;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;
use Throwable;

final class ProbeNotion extends Command
{
    protected $signature = 'kb:probe';

    protected $description = 'Check Notion pagination and publication flags without importing content';

    /** Exercise every cursor and expose only a count and a local status code. */
    public function handle(NotionClient $client): int
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                $count = iterator_count($client->pages(pageSize: 1));
                $this->line("pages={$count} status=ok");

                return self::SUCCESS;
            } catch (NotionException $error) {
                if ($error->retryAfter === null || $attempt === 3 || $error->retryAfter > 60) {
                    $this->error('status='.$error->getMessage());

                    return self::FAILURE;
                }

                Sleep::sleep($error->retryAfter);
            } catch (Throwable) {
                $this->error('status=probe_failed');

                return self::FAILURE;
            }
        }

        return self::FAILURE;
    }
}
