<?php

namespace App\Services;

use App\Models\Article;

final class ArticleBlocks
{
    public const IMAGE_KEY = '[0-9a-f]{64}\.(?:jpg|png|webp)';

    /** Project only the fields used by the local reader and JSON client. */
    public function forReader(Article $article): array
    {
        return $this->project($article->id, $article->blocks);
    }

    /** The same image hash may be referenced by several different articles. */
    public function containsImage(array $blocks, string $key): bool
    {
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'image' && ($block['key'] ?? null) === $key) {
                return true;
            }

            if ($this->containsImage($block['children'] ?? [], $key)) {
                return true;
            }
        }

        return false;
    }

    private function project(int $id, array $blocks): array
    {
        $items = [];

        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            $children = $this->project($id, $block['children'] ?? []);

            if (in_array($type, ['heading', 'paragraph', 'bullet'], true)) {
                $items[] = ['type' => $type, 'text' => $block['text'] ?? '', 'children' => $children];
            } elseif ($type === 'image' && preg_match('/\A'.self::IMAGE_KEY.'\z/', $block['key'] ?? '')) {
                $items[] = [
                    'type' => 'image',
                    'alt' => $block['alt'] ?? '',
                    'url' => route('articles.media', [$id, $block['key']], absolute: false),
                    'children' => $children,
                ];
            } else {
                array_push($items, ...$children);
            }
        }

        return $items;
    }
}
