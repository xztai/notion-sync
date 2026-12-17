<x-layout title="Каталог статей">
    <h1>Каталог статей</h1>

    @if ($articles->isNotEmpty())
        <p class="count"><strong>{{ $articles->total() }}</strong> {{ trans_choice('статья|статьи|статей', $articles->total(), [], 'ru') }}</p>
        <ol class="list-unstyled catalogue">
            @foreach ($articles as $article)
                <li>
                    <article>
                        <h2>{{ $article->title }}</h2>
                        <p>{{ Str::limit(Str::before($article->body_text, "\n"), 170) }}</p>
                        <x-source :source="$article->source" />
                    </article>
                </li>
            @endforeach
        </ol>
    @elseif ($articles->total() > 0)
        <p>На этой странице нет статей. <a href="{{ $articles->url(1) }}">На первую страницу</a></p>
    @else
        <p>В каталоге пока нет статей. Они появятся после первой публикации.</p>
    @endif

    @if ($articles->hasPages() && $articles->isNotEmpty())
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
