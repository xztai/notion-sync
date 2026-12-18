<?php

namespace Tests\Feature\Sync;

use App\Services\Notion\ArticleBuilder;
use App\Services\Notion\NotionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ArticleBuilderTest extends TestCase
{
    public function test_it_reads_the_title_by_type_and_keeps_source_precision(): void
    {
        $builder = app(ArticleBuilder::class);
        $pages = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true);

        $data = $builder->metadata($pages[0]);
        $this->assertSame('Подготовка аудитории', $data['title']);
        $this->assertSame('2026-10-28T07:15:12.123000Z', $data['source_edited_at']->toISOString());
        $this->assertTrue($data['published']);
        $this->assertFalse($builder->metadata($pages[2])['published']);
    }

    public function test_an_impossible_date_cannot_replace_the_source_revision(): void
    {
        $page = json_decode(file_get_contents(base_path('tests/Fixtures/Notion/pages.json')), true)[0];
        $page['last_edited_time'] = '2026-02-31T12:30:00Z';

        $this->expectException(NotionException::class);
        $this->expectExceptionMessage('invalid_revision');
        app(ArticleBuilder::class)->metadata($page);
    }

    public function test_text_and_normalized_blocks_follow_the_same_order_without_source_metadata(): void
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        config(['services.notion.token' => 'test-only']);
        Http::fakeSequence()
            ->push($this->batch([
                $this->textBlock('h', 'heading_2', 'Оборудование'),
                $this->textBlock('a', 'bulleted_list_item', 'Проверить экран', true),
                [
                    'object' => 'block', 'id' => 'photo', 'type' => 'image', 'has_children' => false,
                    'image' => [
                        'type' => 'file', 'file' => ['url' => 'https://example.invalid/photo'],
                        'caption' => [['plain_text' => 'Экран']],
                    ],
                ],
                $this->textBlock('b', 'paragraph', 'Соседний абзац'),
            ]))
            ->push($this->batch([$this->textBlock('child', 'bulleted_list_item', 'маяк')]));

        $key = str_repeat('a', 64).'.png';
        $content = app(ArticleBuilder::class)->content('page', fn () => $key);
        $blocks = $content['blocks'];

        $this->assertSame("Оборудование\nПроверить экран\nмаяк\nЭкран\nСоседний абзац", $content['body_text']);
        $this->assertSame(['heading', 'bullet', 'image', 'paragraph'], array_column($blocks, 'type'));
        $this->assertSame('маяк', $blocks[1]['children'][0]['text']);
        $this->assertSame(['type' => 'image', 'alt' => 'Экран', 'key' => $key, 'children' => []], $blocks[2]);
        $this->assertStringNotContainsString('example.invalid', json_encode($content));
        $this->assertStringNotContainsString('rich_text', json_encode($content));
    }

    public function test_malformed_text_is_not_silently_truncated(): void
    {
        config(['services.notion.token' => 'test-only']);
        $block = $this->textBlock('p', 'paragraph', 'Начало');
        $block['paragraph']['rich_text'][] = ['broken' => true];
        Http::fakeSequence()->push($this->batch([$block]));

        $this->expectException(NotionException::class);
        $this->expectExceptionMessage('invalid_rich_text');
        app(ArticleBuilder::class)->content('page', fn () => '');
    }

    private function batch(array $blocks): array
    {
        return ['object' => 'list', 'results' => $blocks, 'has_more' => false, 'next_cursor' => null];
    }

    private function textBlock(string $id, string $type, string $text, bool $children = false): array
    {
        return [
            'object' => 'block', 'id' => $id, 'type' => $type, 'has_children' => $children,
            $type => ['rich_text' => [['plain_text' => $text, 'href' => 'https://example.invalid/']]],
        ];
    }
}
