<x-layout title="Страница не найдена">
    <div class="error-page panel empty-state">
        <span class="icon-tile"><x-icon name="file" /></span>
        <h1>Страница не найдена</h1>
        <p>Проверьте адрес или вернитесь к списку опубликованных статей.</p>
        <a class="btn btn-primary" href="{{ route('articles.index') }}">Открыть каталог</a>
    </div>
</x-layout>
