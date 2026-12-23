<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Local snapshot of a document, including its last complete block tree. */
#[Fillable([
    'source', 'external_id', 'title', 'blocks', 'body_text',
    'published', 'source_edited_at', 'revision', 'notion_source_id',
])]
#[DateFormat('Y-m-d H:i:s.u')]
class Article extends Model
{
    protected $attributes = ['published' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'blocks' => 'array',
            'published' => 'boolean',
            'source_edited_at' => 'immutable_datetime',
        ];
    }
}
