<?php

use App\Http\Controllers\ArticleController;
use App\Http\Controllers\GitHubSyncController;
use App\Http\Controllers\MediaController;
use App\Http\Middleware\PreventNotionCaching;
use App\Services\ArticleBlocks;
use Illuminate\Support\Facades\Route;

Route::get('/', [ArticleController::class, 'index'])->name('articles.index');
Route::get('/articles/{id}', [ArticleController::class, 'show'])->whereNumber('id')->name('articles.show');
Route::get('/media/{id}/{hash}', MediaController::class)
    ->whereNumber('id')
    ->where('hash', ArticleBlocks::IMAGE_KEY)
    ->name('articles.media');

Route::post('/github/sync', GitHubSyncController::class)
    ->middleware(PreventNotionCaching::class)->name('github.sync');
