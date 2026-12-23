<?php

namespace App\Services\Notion;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Closure;

final class ArticleBuilder
{
    public function __construct(private readonly BlockTree $tree) {}

    /** Read publication and revision before spending requests on the page body. */
    public function metadata(array $page): array
    {
        $title = collect($page['properties'])->firstWhere('type', 'title');
        $revision = $page['last_edited_time'] ?? null;

        if (! is_string($revision)
            || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/D', $revision)
            || date_parse($revision)['warning_count'] > 0) {
            throw new NotionException('invalid_revision');
        }

        try {
            $editedAt = new CarbonImmutable($revision);
        } catch (InvalidFormatException) {
            throw new NotionException('invalid_revision');
        }

        return [
            'title' => $this->text($title['title'] ?? null),
            'revision' => $revision,
            'source_edited_at' => $editedAt,
            'published' => $page['properties']['Published']['checkbox']
                && ! ($page['in_trash'] ?? false)
                && ! ($page['is_archived'] ?? false),
        ];
    }

    /**
     * Extract text in pre-order as each block is converted to the public vocabulary.
     *
     * @param  Closure(array): string  $storeImage
     * @return array{blocks: list<array<string, mixed>>, body_text: string}
     */
    public function content(string $pageId, Closure $storeImage, ?NotionClient $client = null): array
    {
        $lines = [];
        $blocks = $this->tree->read($pageId, function (array $block) use (&$lines, $storeImage) {
            $type = $block['type'];
            $value = $block[$type] ?? null;
            $kind = match ($type) {
                'heading_1', 'heading_2', 'heading_3', 'heading_4' => 'heading',
                'paragraph' => 'paragraph',
                'bulleted_list_item' => 'bullet',
                'image' => 'image',
                default => null,
            };

            if ($kind === null || ($kind === 'image' && ($value['type'] ?? null) === 'external')) {
                return null;
            }

            $text = $this->text($kind === 'image' ? ($value['caption'] ?? []) : ($value['rich_text'] ?? null));

            if ($text !== '') {
                $lines[] = $text;
            }

            return $kind === 'image'
                ? ['type' => $kind, 'alt' => $text, 'key' => $storeImage($block)]
                : ['type' => $kind, 'text' => $text];
        }, $client);

        return ['blocks' => $blocks, 'body_text' => implode("\n", $lines)];
    }

    private function text(mixed $parts): string
    {
        if (! is_array($parts) || ! array_is_list($parts)) {
            throw new NotionException('invalid_rich_text');
        }

        $text = '';
        foreach ($parts as $part) {
            if (! is_string($part['plain_text'] ?? null)) {
                throw new NotionException('invalid_rich_text');
            }

            $text .= $part['plain_text'];
        }

        return trim($text);
    }
}
