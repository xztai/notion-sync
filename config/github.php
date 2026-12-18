<?php

return [
    'repo' => env('GITHUB_REPO', 'xztai/notion-sync'),
    'branch' => 'main',
    'path' => 'kb/guide.md',
    'token' => env('GITHUB_TOKEN'),
    'proxy' => env('GITHUB_PROXY'),
    'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
];
