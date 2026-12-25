<?php

namespace Tests\Feature\Portal;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArticleApiTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/articles';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_both_views_trim_and_page_the_same_ranked_search(): void
    {
        $top = $this->publish('Маяк', 'В порту');
        $last = $this->publish('Порт', 'Маяк');
        $middle = $this->publish('Берег', 'Маяк');
        $this->publish('Скрытый маяк', 'Маяк')->update(['published' => false]);

        $query = '?q=%20маяками%20&per_page=2';
        $this->checkResults($query, [$top, $middle], 3, 1, 2)
            ->assertSee('value="маяками"', false)
            ->assertSee('q='.rawurlencode('маяками').'&per_page=2&page=2');
        $this->checkResults($query.'&page=2', [$last], 3, 2, 2);
        $this->checkResults($query.'&page=3', [], 3, 3, 2)->assertSee('На первую страницу');
        $this->checkResults('?q=%20%20', [$middle, $last, $top], 3);
    }

    public function test_editing_a_document_changes_the_search_but_keeps_its_url(): void
    {
        $article = $this->publish('Занятие', 'Найдите маяк.');
        $this->checkResults('?q=маяк', [$article], 1);

        $article->update(['body_text' => 'Найдите парус.', 'blocks' => $this->blocks('Найдите парус.')]);

        $this->checkResults('?q=маяк', [], 0)->assertSee('Ничего не найдено');
        $this->checkResults('?q=парус', [$article], 1);
        $this->getJson(self::API.'/'.$article->id)
            ->assertOk()
            ->assertJsonPath('data.blocks.0.text', 'Найдите парус.');
    }

    public function test_partial_search_keeps_ranking_pagination_and_exact_phrase_search(): void
    {
        $exact = $this->publish('Берег', 'Маяк порт');
        $prefixInTitle = $this->publish('Маяковый порт', 'В городе');
        $prefixInBody = $this->publish('Навигация', 'Маяковый порт');
        $this->publish('Полевой журнал', 'Маяковый маршрут');
        $this->publish('Черновик', 'Маяк порт')->update(['published' => false]);

        $query = '?q='.rawurlencode('порт мая').'&per_page=1';
        $this->checkResults($query, [$prefixInTitle], 3, 1, 1)
            ->assertSee('name="per_page" value="1"', false);
        $this->checkResults($query.'&page=2', [$prefixInBody], 3, 2, 1);
        $this->checkResults('?q='.rawurlencode('порт маяк'), [$exact, $prefixInTitle, $prefixInBody], 3);
        $this->checkResults('?q='.rawurlencode('"порт мая"'), [], 0);
    }

    public function test_a_multiline_preview_keeps_the_intro_or_extends_a_short_heading(): void
    {
        $intro = 'Проверьте проектор и подготовьте материалы перед началом занятия.';
        $this->publish('Аудитория', $intro."\nНастройка экрана");
        $this->publish('Инвентарь', "Оборудование\nПодключите ноутбук.");

        $this->get('/')
            ->assertOk()
            ->assertSee($intro)
            ->assertDontSee('Настройка экрана')
            ->assertSee('Оборудование. Подключите ноутбук.');
    }

    public function test_hidden_documents_are_indistinguishable_from_missing_ones(): void
    {
        $article = $this->publish('Расписание', 'Фиолетовый');
        $article->update(['published' => false]);

        $this->checkResults('?q=фиолетовый', [], 0)->assertDontSee('Расписание');
        foreach ([$article->id, $article->id + 1, 0, '9999999999999999999999'] as $id) {
            $this->get('/articles/'.$id)->assertNotFound()->assertDontSee('Фиолетовый');
            $this->get(self::API.'/'.$id)
                ->assertNotFound()
                ->assertExactJson(['message' => 'Статья не найдена.']);
        }
    }

    #[DataProvider('invalidFilters')]
    public function test_errors_are_json_on_the_api_and_readable_on_the_site(string $filter, string $input): void
    {
        $query = "?{$filter}={$input}";

        $this->get(self::API.$query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($filter);
        $this->get('/'.$query)
            ->assertUnprocessable()
            ->assertSee('Открыть все статьи');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidFilters(): iterable
    {
        yield 'too long' => ['q', str_repeat('я', 101)];
        yield 'null byte' => ['q', 'a%00b'];
        yield 'array' => ['q', 'a&q[]=b'];
        yield 'first page is one' => ['page', '0'];
        yield 'integer page' => ['page', '1.2'];
        yield 'too many items' => ['per_page', '51'];
        yield 'empty page size' => ['per_page', ''];
    }

    /** @param  list<Article>  $articles */
    private function checkResults(string $query, array $articles, int $total, int $page = 1, int $perPage = 10): TestResponse
    {
        $web = $this->get('/'.$query)->assertOk();
        preg_match_all('~/articles/(\d+)~', $web->getContent(), $matches);
        $this->assertSame(array_column($articles, 'id'), array_map('intval', $matches[1]));
        $web->assertViewHas('articles', fn ($list) => $list->total() === $total);

        $this->getJson(self::API.$query)->assertOk()->assertExactJson([
            'data' => array_map(fn (Article $article) => $article->only('id', 'title', 'source'), $articles),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);

        return $web;
    }

    private function publish(string $title, string $text): Article
    {
        return Article::create([
            'source' => 'notion',
            'external_id' => $title,
            'title' => $title,
            'body_text' => $text,
            'blocks' => $this->blocks($text),
            'published' => true,
            'revision' => 'a',
        ]);
    }

    private function blocks(string $text): array
    {
        return [['type' => 'paragraph', 'text' => $text, 'children' => []]];
    }
}
