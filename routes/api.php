<?php

use App\Http\Controllers\Api\ArticleController;
use App\Http\Controllers\Api\GitHubWebhookController;
use App\Http\Middleware\PreventNotionCaching;
use App\Http\Middleware\StartPortalSession;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware([EncryptCookies::class, StartPortalSession::class, PreventNotionCaching::class])->group(function () {
    Route::get('/v1/articles', [ArticleController::class, 'index'])->name('api.articles.index');
    Route::get('/v1/articles/{id}', [ArticleController::class, 'show'])->whereNumber('id')->name('api.articles.show');
});

Route::post('/webhooks/github/{webhookId}', GitHubWebhookController::class)
    ->whereUuid('webhookId')->name('github.webhook');
