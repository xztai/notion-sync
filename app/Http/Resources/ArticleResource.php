<?php

namespace App\Http\Resources;

use App\Services\ArticleBlocks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ArticleResource extends JsonResource
{
    /** Expose local URLs instead of storage keys and upstream identifiers. */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'source' => $this->source,
            'blocks' => app(ArticleBlocks::class)->forReader($this->resource),
        ];
    }
}
