<?php

namespace Tests\Feature\Sync;

use App\Services\Notion\BlockTree;
use App\Services\Notion\NotionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class BlockTreeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Http::preventStrayRequests();
        config(['services.notion.token' => 'test-only']);
    }

    public function test_each_parent_keeps_its_own_cursor_and_children_precede_the_next_sibling(): void
    {
        Http::fakeSequence()
            ->push($this->batch([$this->block('first'), $this->block('list', true)], 'next'))
            ->push($this->batch([$this->block('child-a')], 'next'))
            ->push($this->batch([$this->block('child-b')]))
            ->push($this->batch([$this->block('last')]));

        $order = [];
        $nodes = app(BlockTree::class)->read('page', function ($block) use (&$order) {
            $order[] = $block['id'];

            return ['text' => $block['id']];
        });

        $this->assertSame(['first', 'list', 'child-a', 'child-b', 'last'], $order);
        $this->assertSame(['first', 'list', 'last'], array_column($nodes, 'text'));
        $this->assertSame(['child-a', 'child-b'], array_column($nodes[1]['children'], 'text'));
        $this->assertSame([], $nodes[1]['children'][0]['children']);

        $base = 'https://api.notion.com/v1/blocks/';
        Http::assertSentInOrder(array_map(
            fn (string $url) => fn (Request $request) => $request->method() === 'GET' && $request->url() === $base.$url,
            [
                'page/children?page_size=100',
                'list/children?page_size=100',
                'list/children?page_size=100&start_cursor=next',
                'page/children?page_size=100&start_cursor=next',
            ],
        ));
    }

    public function test_unknown_containers_preserve_descendants_without_following_pages_or_databases(): void
    {
        Http::fakeSequence()
            ->push($this->batch([
                $this->block('container', true, 'unknown'),
                $this->block('draft', true, 'child_page'),
                $this->block('private', true, 'child_database'),
                [...$this->block('trashed', true), 'in_trash' => true],
            ]))
            ->push($this->batch([$this->block('visible')]));

        $nodes = app(BlockTree::class)->read('page', fn ($block) => $block['type'] === 'unknown'
            ? null : ['text' => $block['id']]);

        $this->assertSame([['text' => 'visible', 'children' => []]], $nodes);
        Http::assertSentCount(2);
    }

    public function test_a_cycle_stops_before_another_request_for_the_same_ancestor(): void
    {
        Http::fakeSequence()
            ->push($this->batch([$this->block('parent', true)]))
            ->push($this->batch([$this->block('page', true)]));

        $this->expectException(NotionException::class);
        $this->expectExceptionMessage('block_cycle');
        app(BlockTree::class)->read('page', fn () => null);
    }

    public function test_the_depth_limit_stops_unbounded_nesting(): void
    {
        $sequence = Http::fakeSequence();

        for ($depth = 1; $depth <= 20; $depth++) {
            $sequence->push($this->batch([$this->block('level-'.$depth, true)]));
        }

        $this->expectException(NotionException::class);
        $this->expectExceptionMessage('block_depth_exceeded');
        app(BlockTree::class)->read('page', fn () => null);
    }

    private function batch(array $blocks, ?string $cursor = null): array
    {
        return ['object' => 'list', 'results' => $blocks, 'has_more' => $cursor !== null, 'next_cursor' => $cursor];
    }

    private function block(string $id, bool $children = false, string $type = 'paragraph'): array
    {
        return ['object' => 'block', 'id' => $id, 'type' => $type, 'has_children' => $children];
    }
}
