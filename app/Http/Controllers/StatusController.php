<?php

namespace App\Http\Controllers;

use App\Models\NotionConnection;
use App\Models\SyncRun;
use App\Services\Notion\NotionSettings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDOException;

final class StatusController extends Controller
{
    /** Report only local state. A missing first heartbeat is distinct from an expired one. */
    public function __invoke(): Response
    {
        try {
            $privateNotion = NotionSettings::usesOAuth() || NotionConnection::exists();
            $failed = $privateNotion ? null : DB::table('failed_jobs')->count();
            $heartbeat = Cache::get('worker:heartbeat');
            $lastSeen = is_int($heartbeat) ? CarbonImmutable::createFromTimestampUTC($heartbeat) : null;
            $sources = NotionSettings::usesOAuth() ? [] : ['Notion' => $this->summary('notion')];
            if (config('github.legacy_enabled', true)) {
                $sources['GitHub'] = $this->summary('github');
            }
        } catch (PDOException) {
            return response()->view('status', ['offline' => true], 503)->header('Cache-Control', 'no-store');
        }

        $stale = $lastSeen !== null && now()->timestamp - $heartbeat > 180;

        return response()->view('status', [
            'offline' => false,
            'failed' => $failed,
            'lastSeen' => $lastSeen,
            'stale' => $stale,
            'sources' => $sources,
        ], $stale ? 503 : 200)->header('Cache-Control', 'no-store');
    }

    /** @return array{latest: ?SyncRun, success: ?CarbonInterface} */
    private function summary(string $source): array
    {
        $runs = SyncRun::where('source', $source)
            ->whereNull('notion_source_id')->whereNull('github_connection_id')
            ->latest('started_at')->latest('id');
        $latest = (clone $runs)->first(['status', 'started_at', 'finished_at', 'seen', 'updated', 'skipped', 'hidden']);
        $success = $latest?->status === 'success'
            ? $latest->finished_at
            : $runs->where('status', 'success')->first(['finished_at'])?->finished_at;

        return compact('latest', 'success');
    }
}
