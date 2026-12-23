<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** One import attempt. Metrics are flushed together when the attempt finishes. */
#[Fillable(['source', 'mode', 'started_at', 'notion_source_id', 'github_connection_id', 'github_generation'])]
#[DateFormat('Y-m-d H:i:s.u')]
class SyncRun extends Model
{
    public $timestamps = false;

    protected $attributes = [
        'status' => 'running',
        'seen' => 0,
        'updated' => 0,
        'skipped' => 0,
        'hidden' => 0,
    ];

    /** Persist the start before calling the external source. */
    public static function start(
        string $source,
        string $mode,
        CarbonImmutable $startedAt,
        ?int $notionSourceId = null,
        ?int $githubConnectionId = null,
        ?int $githubGeneration = null,
    ): self {
        return self::create([
            'source' => $source, 'mode' => $mode, 'started_at' => $startedAt, 'notion_source_id' => $notionSourceId,
            'github_connection_id' => $githubConnectionId, 'github_generation' => $githubGeneration,
        ]);
    }

    /** A failure stores a local code, never the upstream exception message. */
    public function finish(?string $errorCode = null): void
    {
        $this->finished_at = now('UTC');
        $this->status = $errorCode === null ? 'success' : 'failed';
        $this->error_code = $errorCode;
        $this->save();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
