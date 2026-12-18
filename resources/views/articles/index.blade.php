<x-layout title="Каталог статей">
    <h1>Каталог статей</h1>

    <form class="search d-flex gap-2" role="search" method="get" action="{{ route('articles.index') }}">
        <label for="q" class="visually-hidden">Поиск по названию и тексту статей</label>
        <div class="position-relative flex-grow-1">
            <svg aria-hidden="true" width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                 stroke-width="1.8" stroke-linecap="round">
                <circle cx="10.5" cy="10.5" r="7.5" />
                <path d="m16 16 5 5" />
            </svg>
            <input id="q" name="q" type="search" class="form-control" placeholder="Поиск статей"
                   value="{{ $query }}" maxlength="100"
                   @isset($error) aria-invalid="true" aria-describedby="search-error" @endisset>
        </div>
        <button type="submit" class="btn btn-primary">Найти</button>
    </form>

    @if (isset($error))
        <p id="search-error" class="text-danger" role="alert">{{ $error }}</p>
        <a href="{{ route('articles.index') }}">Открыть все статьи</a>
    @elseif ($articles->isNotEmpty())
        <div class="d-flex justify-content-between align-items-center count mb-3">
            <span><strong>{{ $articles->total() }}</strong> {{ trans_choice('статья|статьи|статей', $articles->total(), [], 'ru') }}</span>
            @if ($query !== '')
                <a href="{{ route('articles.index') }}">Сбросить поиск</a>
            @endif
        </div>
        <ol class="list-unstyled catalogue">
            @foreach ($articles as $article)
                <li>
                    <article>
                        <h2>
                            <a class="article-link" href="{{ route('articles.show', ['id' => $article->id, ...$filters]) }}">
                                {{ $article->title }}
                                <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none"
                                     stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M4 12h16m-7-7 7 7-7 7" />
                                </svg>
                            </a>
                        </h2>
                        @if ($article->excerpt !== '')
                            <p>{{ Str::of($article->excerpt)->replaceMatches('/(?<![.!?…])\n/u', '. ')->squish()->limit(170, '…', preserveWords: true) }}</p>
                        @endif
                        <x-source :source="$article->source" />
                    </article>
                </li>
            @endforeach
        </ol>
    @elseif ($articles->total() > 0)
        <p>На этой странице нет статей. <a href="{{ $articles->url(1) }}">На первую страницу</a></p>
    @elseif ($query !== '')
        <h2>Ничего не найдено</h2>
        <p>Попробуйте другие слова или <a href="{{ route('articles.index') }}">откройте все статьи</a>.</p>
    @else
        <p>В каталоге пока нет статей. Они появятся после первой публикации.</p>
    @endif

    @if (isset($articles) && $articles->hasPages() && $articles->isNotEmpty())
        <nav class="pages d-flex justify-content-between align-items-center gap-2" aria-label="Страницы каталога">
            @if ($articles->onFirstPage())
                <span>Назад</span>
            @else
                <a href="{{ $articles->previousPageUrl() }}" rel="prev">Назад</a>
            @endif
            <span>{{ $articles->currentPage() }} из {{ $articles->lastPage() }}</span>
            @if ($articles->hasMorePages())
                <a href="{{ $articles->nextPageUrl() }}" rel="next">Далее</a>
            @else
                <span>Далее</span>
            @endif
        </nav>
    @endif
</x-layout>
