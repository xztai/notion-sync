<?php

namespace App\Http\Controllers;

use App\Jobs\GitHub\SyncGuide;
use App\Services\Notion\NotionSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class GitHubSyncController extends Controller
{
    /** Queue a sync for the GitHub connection of the signed-in account. */
    public function __invoke(Request $request): RedirectResponse
    {
        $owner = NotionSettings::connection($request);
        abort_if($owner === null || $owner->needs_reauthorization, 403);

        $connection = $owner->githubConnection()->first();
        abort_if($connection === null, 404);

        SyncGuide::dispatch($connection->id, $connection->generation)->onConnection('database');

        return redirect()->route('github.index', status: 303)->with('github.notice', 'Импорт GitHub поставлен в очередь.');
    }
}
