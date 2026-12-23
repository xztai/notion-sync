<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Notion authorization belonging to one user within a workspace. */
#[Fillable([
    'workspace_id', 'user_id', 'bot_id', 'access_token', 'refresh_token', 'expires_at',
    'needs_reauthorization', 'selection_version', 'active_source_id',
])]
#[Hidden(['access_token', 'refresh_token'])]
final class NotionConnection extends Model
{
    public $timestamps = false;

    protected $attributes = ['selection_version' => 0, 'needs_reauthorization' => false];

    /** @return HasMany<NotionSource, $this> */
    public function sources(): HasMany
    {
        return $this->hasMany(NotionSource::class);
    }

    /** @return BelongsTo<NotionSource, $this> */
    public function activeSource(): BelongsTo
    {
        return $this->belongsTo(NotionSource::class);
    }

    /** @return HasOne<GitHubConnection, $this> */
    public function githubConnection(): HasOne
    {
        return $this->hasOne(GitHubConnection::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'needs_reauthorization' => 'boolean',
        ];
    }
}
