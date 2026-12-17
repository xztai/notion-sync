<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use Database\Seeders\DemoArticleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class DemoArticleSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_repeated_local_seeding_preserves_ids_and_nested_search_text(): void
    {
        $this->app->detectEnvironment(fn () => 'local');

        $this->seed(DemoArticleSeeder::class);
        $ids = Article::orderBy('id')->pluck('id')->all();
        $this->seed(DemoArticleSeeder::class);

        $this->assertCount(3, $ids);
        $this->assertSame($ids, Article::orderBy('id')->pluck('id')->all());
        $this->assertSame(2, Article::where('published', true)->count());
        $article = Article::where('external_id', 'classroom')->sole();
        $this->assertStringContainsString('маяк', $article->blocks[2]['children'][0]['text']);
        $this->assertSame(1, substr_count($article->body_text, 'маяк'));
        $this->assertStringContainsString('фиолетовый', Article::where('published', false)->sole()->body_text);
    }

    public function test_demo_data_is_rejected_outside_local_environment(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Demo articles require APP_ENV=local.');

        $this->seed(DemoArticleSeeder::class);
    }
}
