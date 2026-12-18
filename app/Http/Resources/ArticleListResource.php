<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ArticleListResource extends JsonResource
{
    /** Return the same small page envelope even when the result set is empty. */
    public function toArray(Request $request): array
    {
        return [
            'data' => $this->getCollection()->map->only('id', 'title', 'source'),
            'meta' => [
                'current_page' => $this->currentPage(),
                'per_page' => $this->perPage(),
                'total' => $this->total(),
                'last_page' => $this->lastPage(),
            ],
        ];
    }
}
