<?php

use App\Jobs\Notion\SyncNotion;
use App\Jobs\WorkerHeartbeat;
use Illuminate\Support\Facades\Schedule;

$notionConfigured = fn () => filled(config('services.notion.token')) && filled(config('services.notion.data_source_id'));

Schedule::job(new WorkerHeartbeat)->everyMinute();
Schedule::job(new SyncNotion)->name('kb:sync')->everyTenMinutes()->when($notionConfigured);
Schedule::job(new SyncNotion(full: true))->name('kb:sync --full')->dailyAt('02:05')->when($notionConfigured);
