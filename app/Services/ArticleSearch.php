<?php

namespace App\Services;

use App\Models\Article;
use App\Services\Notion\NotionSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final class ArticleSearch
{
    public function __construct(private readonly Request $request) {}

    /** @return LengthAwarePaginator<int, Article> */
    public function paginate(string $query, int $page, int $perPage, bool $preview = false): LengthAwarePaginator
    {
        $articles = $this->published()->select('id', 'title', 'source');

        if ($query !== '') {
            $this->match($articles, $query);
        }

        // Laravel multiplies the page and size before casting the SQL offset.
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            return new LengthAwarePaginator([], $articles->count(), $perPage, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
            ]);
        }

        if ($preview) {
            if ($query === '') {
                $articles->selectRaw('left(body_text, 171) as excerpt');
            } else {
                // A plain snippet allows Blade to escape all text from the source.
                $articles->selectRaw(<<<'SQL'
                    ts_headline('russian', body_text, search_terms.exact || search_terms.prefix,
                        'StartSel="", StopSel="", MaxFragments=1, MaxWords=18, MinWords=5') as excerpt
                    SQL);
            }
        }

        return $articles->orderByDesc('id')->paginate($perPage, page: $page);
    }

    /** @param Builder<Article> $articles */
    private function match(Builder $articles, string $query): void
    {
        $terms = DB::query()->selectRaw("websearch_to_tsquery('russian', ?) AS exact", [$query]);

        // Keep websearch operators intact and avoid stemming an unfinished word.
        if (preg_match('/\A(?:([\p{L}\p{N}]+(?:\s+[\p{L}\p{N}]+)*)\s+)?([\p{L}\p{N}]{2,})\z/u', $query, $words)
            && ! preg_match('/\bor\b/i', $query)) {
            $terms->selectRaw("plainto_tsquery('russian', ?) && to_tsquery('simple', ?) AS prefix", [
                $words[1],
                $words[2].':*',
            ]);
        } else {
            $terms->selectRaw("''::tsquery AS prefix");
        }

        $articles->crossJoinSub($terms, 'search_terms')
            ->whereRaw('search_vector @@ (search_terms.exact || search_terms.prefix)')
            ->orderByRaw('(search_vector @@ search_terms.exact) DESC')
            ->orderByRaw(<<<'SQL'
                ts_rank(search_vector, CASE WHEN search_vector @@ search_terms.exact
                    THEN search_terms.exact ELSE search_terms.prefix END) DESC
                SQL);
    }

    /** Unknown and unpublished documents are indistinguishable to readers. */
    public function find(string $id): Article
    {
        abort_unless(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 404, 'Статья не найдена.');

        $article = $this->published()->find($id, ['id', 'title', 'source', 'blocks']);
        abort_if($article === null, 404, 'Статья не найдена.');

        return $article;
    }

    /** @return Builder<Article> */
    private function published(): Builder
    {
        $articles = Article::query()->where('published', true);
        $connectionId = NotionSettings::sessionConnectionId($this->request);

        return $articles->where(function (Builder $visible) use ($connectionId) {
            $visible->where(function (Builder $public) {
                $public->whereNull('notion_source_id')->whereNull('github_connection_id');

                if (NotionSettings::usesOAuth()) {
                    $public->where('source', '<>', 'notion');
                }

                if (! config('github.legacy_enabled', true)) {
                    $public->where('source', '<>', 'github');
                }
            });

            if ($connectionId !== null) {
                $visible->orWhereIn('notion_source_id', DB::table('notion_connections')
                    ->join('notion_sources', function ($join) {
                        $join->on('notion_sources.id', '=', 'notion_connections.active_source_id')
                            ->on('notion_sources.notion_connection_id', '=', 'notion_connections.id');
                    })
                    ->where('notion_connections.id', $connectionId)
                    ->where('notion_connections.needs_reauthorization', false)
                    ->select('notion_sources.id'));

                $visible->orWhereExists(DB::table('github_connections')
                    ->join('notion_connections', 'notion_connections.id', '=', 'github_connections.notion_connection_id')
                    ->where('notion_connections.id', $connectionId)
                    ->where('notion_connections.needs_reauthorization', false)
                    ->whereColumn('github_connections.id', 'articles.github_connection_id')
                    ->whereColumn('github_connections.generation', 'articles.github_generation'));
            }
        });
    }
}
