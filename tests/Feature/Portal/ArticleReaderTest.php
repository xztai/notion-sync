<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ArticleReaderTest extends TestCase
{
    use RefreshDatabase;

    private Article $article;

    private string $key;

    private string $image;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        ob_start();
        imagepng(imagecreatetruecolor(2, 2));
        $this->image = ob_get_clean();
        $this->key = hash('sha256', $this->image).'.png';
        Storage::disk('local')->put('media/'.$this->key, $this->image);

        $this->article = Article::create([
            'source' => 'notion',
            'external_id' => 'private-external-id',
            'title' => 'Занятие <script>',
            'body_text' => 'Текст из вложенного блока',
            'blocks' => [
                ['type' => 'unsupported', 'raw' => 'internal-payload', 'children' => [
                    ['type' => 'paragraph', 'text' => '<em>Текст из вложенного блока</em>', 'children' => []],
                ]],
                ['type' => 'bullet', 'text' => 'Проверить', 'children' => [
                    ['type' => 'bullet', 'text' => 'Экран', 'children' => []],
                    ['type' => 'image', 'key' => $this->key, 'alt' => 'Фото "А"', 'children' => []],
                ]],
                ['type' => 'paragraph', 'text' => 'Готово', 'children' => []],
            ],
            'published' => true,
            'revision' => 'current',
        ]);
    }

    public function test_nested_text_and_local_images_are_rendered_without_source_markup(): void
    {
        $id = $this->article->id;

        $this->get('/?q=вложенный')->assertOk()->assertSee("articles/{$id}");
        $this->get("/articles/{$id}?q=abc&page=2&per_page=3")
            ->assertOk()
            ->assertSee('Занятие <script>')
            ->assertSee('<em>Текст из вложенного блока</em>')
            ->assertDontSee('<script>', false)
            ->assertDontSee('internal-payload')
            ->assertDontSee('private-external-id')
            ->assertSee('q=abc&page=2&per_page=3')
            ->assertSeeInOrder(['Проверить', 'Экран', "/media/{$id}/{$this->key}", 'Фото "А"', 'Готово']);
    }

    public function test_json_only_includes_readable_fields_and_local_media_urls(): void
    {
        $id = $this->article->id;
        $this->get('/api/v1/articles?q='.rawurlencode('"из вложенного блока"'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $id);
        $this->getJson("/api/v1/articles/{$id}")
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.blocks.0.text', '<em>Текст из вложенного блока</em>')
            ->assertJsonPath('data.blocks.1.children.1', [
                'type' => 'image',
                'alt' => 'Фото "А"',
                'url' => "/media/{$id}/{$this->key}",
                'children' => [],
            ])
            ->assertDontSee('internal-payload')
            ->assertDontSee('private-external-id');
    }

    public function test_a_stored_photo_requires_a_current_published_reference(): void
    {
        $id = $this->article->id;
        $url = "/media/{$id}/{$this->key}";

        $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertStreamedContent($this->image);

        $this->article->update(['published' => false]);
        $this->get("/articles/{$id}")->assertNotFound()->assertDontSee('Занятие');
        $this->get($url)->assertNotFound();

        $this->article->update(['published' => true, 'blocks' => []]);
        $this->get($url)->assertNotFound();
        Storage::disk('local')->assertExists('media/'.$this->key);
    }

    public function test_invalid_keys_and_missing_files_are_not_exposed(): void
    {
        $id = $this->article->id;
        $invalid = str_repeat('c', 64).'.svg';
        Storage::disk('local')->put('media/'.$invalid, '<svg/>');
        $this->article->update(['blocks' => [
            ...$this->article->blocks,
            ['type' => 'image', 'key' => $invalid, 'alt' => '', 'children' => []],
        ]]);

        $this->get("/media/{$id}/{$invalid}")->assertNotFound();
        $this->get("/media/{$id}/other.png")->assertNotFound();
        $this->get("/articles/{$id}")->assertOk()->assertDontSee($invalid);

        Storage::disk('local')->delete('media/'.$this->key);
        $this->get("/media/{$id}/{$this->key}")->assertNotFound();
    }
}
