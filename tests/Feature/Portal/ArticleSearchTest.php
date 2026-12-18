<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use App\Services\ArticleSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticleSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_weights_russian_inflections_and_ties_are_stable_across_projections(): void
    {
        $title = $this->article('Маяк', 'В порту');
        $older = $this->article('Порт', 'Маяк');
        $newer = $this->article('Берег', 'Маяк');
        $this->article('Маяк', 'Маяк', published: false);

        $search = app(ArticleSearch::class);
        $page = $search->paginate('маяками', 1, 10);
        $preview = $search->paginate('маяками', 1, 10, preview: true);

        $this->assertSame([$title->id, $newer->id, $older->id], $page->pluck('id')->all());
        $this->assertSame($page->pluck('id')->all(), $preview->pluck('id')->all());
        $this->assertSame(['id', 'title', 'source'], array_keys($page->first()->getAttributes()));
        $this->assertStringContainsString('Маяк', $preview->last()->excerpt);
        $this->assertSame(3, $page->total());
        $this->assertSame($newer->id, $search->paginate('', 1, 10)->first()->id);
    }

    public function test_a_large_page_number_does_not_wrap_the_offset_to_page_one(): void
    {
        $this->article('Море', 'Маяк');

        $page = app(ArticleSearch::class)->paginate('маяк', PHP_INT_MAX, 10);

        $this->assertSame(1, $page->total());
        $this->assertSame(PHP_INT_MAX, $page->currentPage());
        $this->assertEmpty($page->items());
    }

    public function test_updates_are_searchable_without_a_manual_reindex(): void
    {
        $article = $this->article('Море', 'Маяк');
        $search = app(ArticleSearch::class);

        $this->assertSame($article->id, $search->paginate('маяк', 1, 10)->sole()->id);
        $article->update(['body_text' => 'Парус']);

        $this->assertSame(0, $search->paginate('маяк', 1, 10)->total());
        $this->assertSame($article->id, $search->paginate('парус', 1, 10)->sole()->id);
    }

    private function article(string $title, string $text, bool $published = true): Article
    {
        return Article::create([
            'source' => 'notion',
            'external_id' => $title.'-'.$text,
            'title' => $title,
            'body_text' => $text,
            'blocks' => [],
            'published' => $published,
            'revision' => '1',
        ]);
    }
}
