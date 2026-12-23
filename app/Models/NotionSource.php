<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An imported data source, scoped to the connection that granted access. */
#[Fillable(['data_source_id', 'name'])]
#[DateFormat('Y-m-d H:i:s.u')]
final class NotionSource extends Model
{
    public $timestamps = false;

    /** @return BelongsTo<NotionConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(NotionConnection::class, 'notion_connection_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['checkpoint_at' => 'immutable_datetime'];
    }
}
