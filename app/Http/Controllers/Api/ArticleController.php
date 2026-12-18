<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ArticleIndexRequest;
use App\Http\Resources\ArticleListResource;
use App\Http\Resources\ArticleResource;
use App\Services\ArticleSearch;

final class ArticleController extends Controller
{
    /** Search the public catalogue without selecting article bodies or blocks. */
    public function index(ArticleIndexRequest $request, ArticleSearch $search): ArticleListResource
    {
        return new ArticleListResource($search->paginate(
            $request->term(),
            $request->integer('page', 1),
            $request->integer('per_page', 10),
        ));
    }

    /** Resolve a published article by its stable local ID. */
    public function show(string $id, ArticleSearch $search): ArticleResource
    {
        return new ArticleResource($search->find($id));
    }
}
