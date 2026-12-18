<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class WorkerHeartbeat implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    /** Keep the last value after a long outage so a stale worker stays distinguishable from a new one. */
    public function handle(): void
    {
        Cache::forever('worker:heartbeat', now()->timestamp);
    }
}
