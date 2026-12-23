<?php

use App\Jobs\Notion\SyncNotion;
use App\Jobs\WorkerHeartbeat;
use App\Services\Notion\NotionSettings;
use Illuminate\Support\Facades\Schedule;

$patConfigured = fn () => ! NotionSettings::usesOAuth()
    && filled(config('services.notion.token')) && filled(config('services.notion.data_source_id'));

Schedule::job(new WorkerHeartbeat)->everyMinute();
Schedule::job(new SyncNotion)->name('kb:sync')->everyTenMinutes()->when($patConfigured);
Schedule::job(new SyncNotion(full: true))->name('kb:sync --full')->dailyAt('02:05')->when($patConfigured);
Schedule::call(fn () => SyncNotion::dispatchActive())->name('Notion OAuth delta')->everyTenMinutes()
    ->when(NotionSettings::oauthConfigured(...));
Schedule::call(fn () => SyncNotion::dispatchActive(full: true))->name('Notion OAuth full')->dailyAt('02:05')
    ->when(NotionSettings::oauthConfigured(...));
