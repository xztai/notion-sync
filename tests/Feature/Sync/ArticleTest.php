<?php

namespace Tests\Feature\Sync;

use App\Models\Article;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_contract_round_trips_as_a_hidden_article_until_publication(): void
    {
        $data = $this->contract();
        $article = Article::create(array_diff_key($data, ['published' => true]))->refresh();

        $this->assertFalse($article->published);
        $this->assertEquals($data['blocks'], $article->blocks);
        $this->assertSame('Контрольное слово маяк', $article->blocks[1]['children'][0]['text']);
        $this->assertEquals($data['source_edited_at'], $article->source_edited_at->toISOString());
        $this->assertNotEquals($article->source_edited_at, $article->updated_at);

        $article->update(['published' => true]);
        $this->assertTrue($article->refresh()->published);
    }

    public function test_external_ids_are_unique_within_their_source(): void
    {
        $data = $this->contract();
        Article::create($data);
        Article::create([...$data, 'source' => 'github', 'source_edited_at' => null]);

        $this->assertDatabaseCount('articles', 2);
        $this->expectException(UniqueConstraintViolationException::class);
        Article::create($data);
    }

    /** @return array<string, mixed> */
    private function contract(): array
    {
        $document = file_get_contents(base_path('docs/contract.md'));
        preg_match('/```json\s+(.+?)\s+```/s', $document, $matches);

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
