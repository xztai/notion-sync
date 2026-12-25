<x-layout :title="$article->title">
    <div class="reading-layout">
        <a href="{{ $back }}" class="back">
            <x-icon name="back" /> К списку статей
        </a>
        <article class="reader">
            <header class="reader-heading">
                <x-source :source="$article->source" />
                <h1>{{ $article->title }}</h1>
            </header>
            <div class="prose">
                @include('articles.blocks')
            </div>
        </article>
    </div>
</x-layout>
