<?php

namespace App\Http\Controllers;

use App\Models\Article;
use Illuminate\View\View;

class ArticleController extends Controller
{
    /** List public articles with a short local preview. */
    public function index(): View
    {
        $articles = Article::where('published', true)
            ->orderByDesc('id')
            ->paginate(10, ['id', 'title', 'source', 'body_text']);

        return view('articles.index', compact('articles'));
    }
}
