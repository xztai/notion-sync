<?php

namespace App\Services\Notion;

use Closure;

final class BlockTree
{
    private const MAX_DEPTH = 20;

    public function __construct(private readonly NotionClient $client) {}

    /**
     * Visit a page in reading order. A skipped container promotes its children.
     *
     * @param  Closure(array): ?array  $normalize
     * @return list<array<string, mixed>>
     */
    public function read(string $pageId, Closure $normalize, ?NotionClient $client = null): array
    {
        return $this->walk($pageId, $normalize, [], $client ?? $this->client);
    }

    private function walk(string $parent, Closure $normalize, array $path, NotionClient $client): array
    {
        if (count($path) >= self::MAX_DEPTH) {
            throw new NotionException('block_depth_exceeded');
        }

        $path[$parent] = true;
        $nodes = [];

        foreach ($client->children($parent) as $block) {
            if (($block['in_trash'] ?? false)
                || in_array($block['type'], ['child_page', 'child_database', 'link_to_page'], true)) {
                continue;
            }

            if (isset($path[$block['id']])) {
                throw new NotionException('block_cycle');
            }

            $node = $normalize($block);
            $children = $block['has_children'] ? $this->walk($block['id'], $normalize, $path, $client) : [];

            if ($node === null) {
                array_push($nodes, ...$children);
            } else {
                $nodes[] = [...$node, 'children' => $children];
            }
        }

        return $nodes;
    }
}
