<?php

namespace App\Http\Controllers;

use App\Http\Requests\ArticleIndexRequest;
use App\Services\ArticleBlocks;
use App\Services\ArticleSearch;
use Illuminate\View\View;

class ArticleController extends Controller
{
    /** Keep validated filters when paging through local results. */
    public function index(ArticleIndexRequest $request, ArticleSearch $search): View
    {
        $query = $request->term();
        $filters = $request->filters();
        $articles = $search->paginate(
            $query,
            $request->integer('page', 1),
            $request->integer('per_page', 10),
            preview: true,
        )->appends($filters);

        return view('articles.index', compact('articles', 'query', 'filters'));
    }

    /** Preserve the exact catalogue page when returning from a document. */
    public function show(string $id, ArticleIndexRequest $request, ArticleSearch $search, ArticleBlocks $blocks): View
    {
        $article = $search->find($id);

        return view('articles.show', [
            'article' => $article,
            'blocks' => $blocks->forReader($article),
            'back' => route('articles.index', $request->filters()),
        ]);
    }
}
