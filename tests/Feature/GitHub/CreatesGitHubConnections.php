<?php

namespace Tests\Feature\GitHub;

use App\Models\GitHubConnection;
use App\Models\NotionConnection;
use Illuminate\Support\Str;

trait CreatesGitHubConnections
{
    private function githubConnection(array $attributes = []): GitHubConnection
    {
        $owner = NotionConnection::create([
            'workspace_id' => Str::uuid(),
            'user_id' => Str::uuid(),
            'bot_id' => Str::uuid(),
            'access_token' => 'test-notion-access',
            'refresh_token' => 'test-notion-refresh',
        ]);

        return $owner->githubConnection()->create($attributes + [
            'webhook_id' => (string) Str::uuid(),
            'repository' => 'example/manual_repo',
            'branch' => 'main',
            'generation' => 1,
            'webhook_secret' => Str::random(48),
        ]);
    }
}
