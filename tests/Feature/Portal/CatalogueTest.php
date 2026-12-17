<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_reader_can_distinguish_an_empty_catalogue(): void
    {
        Http::preventStrayRequests();

        $this->get('/')
            ->assertOk()
            ->assertSee('В каталоге пока нет статей')
            ->assertSee('/build/bootstrap.min.css');
    }

    public function test_only_published_articles_are_paginated_in_reverse_id_order(): void
    {
        Http::preventStrayRequests();

        foreach (range(1, 12) as $number) {
            Article::create([
                'source' => 'notion',
                'external_id' => (string) $number,
                'title' => "Статья №$number.",
                'blocks' => [],
                'body_text' => "Текст №$number.",
                'revision' => '1',
                'published' => $number !== 12,
            ]);
        }

        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder(['Статья №11.', 'Статья №2.'])
            ->assertSee('Notion')
            ->assertSee('Текст №11.')
            ->assertDontSee('Статья №1.')
            ->assertDontSee('Статья №12.')
            ->assertDontSee('Текст №12.')
            ->assertSee('page=2');

        $this->get('/?page=2')
            ->assertOk()
            ->assertSee('Статья №1.')
            ->assertDontSee('Статья №2.')
            ->assertSee('page=1');
    }
}
