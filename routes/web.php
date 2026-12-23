<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\GitHubConnectionController;
use App\Http\Controllers\GitHubSyncController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\NotionController;
use App\Http\Middleware\PreventNotionCaching;
use App\Services\ArticleBlocks;
use Illuminate\Support\Facades\Route;

Route::middleware(PreventNotionCaching::class)->group(function () {
    Route::get('/', [ArticleController::class, 'index'])->name('articles.index');
    Route::get('/articles/{id}', [ArticleController::class, 'show'])->whereNumber('id')->name('articles.show');
    Route::get('/media/{id}/{hash}', MediaController::class)
        ->whereNumber('id')
        ->where('hash', ArticleBlocks::IMAGE_KEY)
        ->name('articles.media');

    Route::get('/notion', [NotionController::class, 'index'])->name('notion.index');
    Route::get('/auth/notion', [NotionController::class, 'authorize'])->name('notion.authorize');
    Route::get('/auth/notion/callback', [NotionController::class, 'callback'])->name('notion.callback');
    Route::post('/notion/source', [NotionController::class, 'select'])->name('notion.select');
    Route::post('/notion/sync', [NotionController::class, 'sync'])->name('notion.sync');
    Route::post('/auth/notion/logout', [NotionController::class, 'logout'])->name('notion.logout');

    Route::get('/github', [GitHubConnectionController::class, 'index'])->name('github.index');
    Route::post('/github', [GitHubConnectionController::class, 'save'])->name('github.save');
    Route::post('/github/sync', GitHubSyncController::class)->name('github.sync');
});
