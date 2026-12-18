<?php

namespace App\Http\Controllers;

use App\Services\ArticleBlocks;
use App\Services\ArticleSearch;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MediaController extends Controller
{
    /** Recheck publication and current ownership before streaming a private file. */
    public function __invoke(string $id, string $hash, ArticleSearch $search, ArticleBlocks $blocks): StreamedResponse
    {
        $article = $search->find($id);
        abort_unless($blocks->containsImage($article->blocks, $hash), 404);

        $disk = Storage::disk('local');
        $path = 'media/'.$hash;
        abort_unless($disk->fileExists($path), 404);

        return $disk->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
