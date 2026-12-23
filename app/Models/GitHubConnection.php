<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/** GitHub repository and webhook settings owned by one portal account. */
#[Fillable([
    'notion_connection_id', 'repository', 'branch', 'generation', 'webhook_id',
    'webhook_secret', 'access_token', 'last_ping_at',
])]
#[Hidden(['webhook_secret', 'access_token'])]
final class GitHubConnection extends Model
{
    public $timestamps = false;

    protected $table = 'github_connections';

    protected $attributes = ['branch' => 'main', 'generation' => 1];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'generation' => 'integer',
            'last_ping_at' => 'immutable_datetime',
        ];
    }
}
