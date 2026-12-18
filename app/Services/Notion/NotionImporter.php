<?php

namespace App\Services\Notion;

use App\Models\Article;
use Illuminate\Support\Facades\DB;

final readonly class NotionImporter
{
    public function __construct(
        private NotionClient $client,
        private ArticleBuilder $builder,
        private MediaCache $media,
    ) {}

    /** Only replace a published snapshot after its last block and every image succeeded. */
    public function full(): void
    {
        foreach ($this->client->pages() as $page) {
            $key = ['source' => 'notion', 'external_id' => $page['id']];
            $metadata = $this->builder->metadata($page);

            if (! $metadata['published']) {
                Article::where($key)->where('published', true)->update(['published' => false]);

                continue;
            }

            $content = $this->builder->content($page['id'], $this->media->store(...));
            DB::transaction(fn () => Article::updateOrCreate($key, $metadata + $content));
        }
    }
}
