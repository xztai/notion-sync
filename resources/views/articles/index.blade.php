<x-layout title="Каталог статей">
    <header class="catalogue-heading">
        <div class="catalogue-heading-content">
            <h1>Каталог статей</h1>
            <p>Ищите по заголовкам и тексту публикаций.</p>
            <form class="search" role="search" method="get" action="{{ route('articles.index') }}" data-live-search>
                @isset($filters['per_page'])
                    <input type="hidden" name="per_page" value="{{ $filters['per_page'] }}">
                @endisset
                <label for="q" class="visually-hidden">Поиск по названию и тексту статей</label>
                <div class="search-field">
                    <x-icon name="search" />
                    <input id="q" name="q" type="search" class="form-control" placeholder="Поиск статей"
                           value="{{ $query }}" maxlength="100"
                           @isset($error) aria-invalid="true" aria-describedby="search-error" @endisset>
                </div>
                <button type="submit" class="btn btn-search">Найти</button>
            </form>
            <p class="mt-2 mb-0 visually-hidden" data-search-status role="status"></p>
        </div>
        <div class="catalogue-art" aria-hidden="true">
            <span></span><span></span><span></span>
        </div>
    </header>

    <div class="catalogue-grid">
        <section aria-labelledby="results-title" data-search-results>
            <div class="section-heading">
                <h2 id="results-title">{{ $query === '' ? 'Все статьи' : 'Результаты поиска' }}</h2>
                @if (isset($articles))
                    <span class="count" data-search-count="{{ $articles->total() }}">{{ $articles->total() }} {{ trans_choice('статья|статьи|статей', $articles->total(), [], 'ru') }}</span>
                @endif
            </div>

            @if (isset($error))
                <div class="panel empty-state">
                    <p id="search-error" class="text-danger" role="alert">{{ $error }}</p>
                    <a href="{{ route('articles.index') }}">Открыть все статьи</a>
                </div>
            @elseif ($articles->isNotEmpty())
                @if ($query !== '')
                    <a class="reset-search" href="{{ route('articles.index', array_intersect_key($filters, ['per_page' => true])) }}">Сбросить поиск</a>
                @endif
                <ul class="catalogue list-unstyled">
                    @foreach ($articles as $article)
                        <li>
                            <article class="article-item">
                                <div class="article-item-icon"><x-icon name="file" /></div>
                                <div class="article-item-body">
                                    <h3>
                                        <a class="stretched-link" href="{{ route('articles.show', ['id' => $article->id, ...$filters]) }}">
                                            {{ $article->title }}
                                        </a>
                                    </h3>
                                    @if ($article->excerpt !== '')
                                        <x-excerpt :text="$article->excerpt" :searching="$query !== ''" />
                                    @endif
                                    <x-source :source="$article->source" />
                                </div>
                                <x-icon name="next" class="article-item-arrow" />
                            </article>
                        </li>
                    @endforeach
                </ul>

                @if ($articles->hasPages())
                    <nav class="pagination-bar" aria-label="Страницы каталога">
                        @if ($articles->onFirstPage())
                            <span class="btn btn-outline-secondary disabled">Назад</span>
                        @else
                            <a class="btn btn-outline-secondary" href="{{ $articles->previousPageUrl() }}" rel="prev">Назад</a>
                        @endif
                        <span>{{ $articles->currentPage() }} из {{ $articles->lastPage() }}</span>
                        @if ($articles->hasMorePages())
                            <a class="btn btn-outline-secondary" href="{{ $articles->nextPageUrl() }}" rel="next">Далее</a>
                        @else
                            <span class="btn btn-outline-secondary disabled">Далее</span>
                        @endif
                    </nav>
                @endif
            @else
                <div class="panel empty-state">
                    <span class="icon-tile"><x-icon :name="$query !== '' ? 'search' : 'file'" /></span>
                    @if ($articles->total() > 0)
                        <h3>На этой странице нет статей</h3>
                        <a href="{{ $articles->url(1) }}">На первую страницу</a>
                    @elseif ($query !== '')
                        <h3>Ничего не найдено</h3>
                        <p>Попробуйте другие слова или <a href="{{ route('articles.index', array_intersect_key($filters, ['per_page' => true])) }}">откройте все статьи</a>.</p>
                    @else
                        <h3>В каталоге пока нет статей</h3>
                        <p>Они появятся после первой публикации.</p>
                    @endif
                </div>
            @endif
        </section>

        @if (\App\Services\Notion\NotionSettings::usesOAuth())
            <aside aria-labelledby="catalogue-sources">
                <div class="section-heading">
                    <h2 id="catalogue-sources">Источники</h2>
                </div>
                <div class="source-links">
                    <a href="{{ route('notion.index') }}">
                        <span class="icon-tile"><x-icon name="notion" /></span>
                        <span><strong>Notion</strong><small>Публикации из базы данных</small></span>
                        <x-icon name="next" />
                    </a>
                    <a href="{{ route('github.index') }}">
                        <span class="icon-tile"><x-icon name="github" /></span>
                        <span><strong>GitHub</strong><small>Markdown из репозитория</small></span>
                        <x-icon name="next" />
                    </a>
                </div>
            </aside>
        @endif
    </div>
    <script type="module" src="{{ asset('catalogue.js') }}"></script>
</x-layout>
