<x-layout :title="$article->title">
    <a href="{{ $back }}" class="back d-inline-flex align-items-center gap-2">
        <svg aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M20 12H4m7-7-7 7 7 7"/>
        </svg>
        К списку статей
    </a>
    <article class="reader">
        <h1>{{ $article->title }}</h1>
        <x-source :source="$article->source" />
        <div class="prose">
            @include('articles.blocks')
        </div>
    </article>
</x-layout>
