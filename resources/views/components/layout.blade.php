@props(['title'])
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · {{ config('app.name') }}</title>
    <link rel="icon" href="/book.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/build/bootstrap.min.css">
    <link rel="stylesheet" href="/portal.css">
</head>
<body>
    <a class="skip-link visually-hidden-focusable" href="#content">Перейти к содержанию</a>
    <div class="workspace">
        <header class="sidebar">
            <a class="brand" href="{{ route('articles.index') }}">
                <img src="/book.svg" alt="" width="36" height="36">
                {{ config('app.name') }}
            </a>
            <nav class="navigation" aria-label="Разделы">
                <a href="{{ route('articles.index') }}"
                   @if(request()->routeIs('articles.index')) aria-current="page" @elseif(request()->routeIs('articles.show')) aria-current="location" @endif>
                    <x-icon name="catalogue" />Каталог
                </a>
                @if (App\Services\Notion\NotionSettings::usesOAuth())
                    @php
                        $githubSection = request()->routeIs('github.*')
                            || (request()->routeIs('notion.index') && request()->query('for') === 'github');
                    @endphp
                    <div class="nav-group">
                        <span class="nav-label">Источники</span>
                        <a href="{{ route('notion.index') }}" @if(request()->routeIs('notion.*') && ! $githubSection) aria-current="page" @endif>
                            <x-icon name="notion" />Notion
                        </a>
                        <a href="{{ route('github.index') }}" @if($githubSection) aria-current="page" @endif>
                            <x-icon name="github" />GitHub
                        </a>
                    </div>
                @endif
                <a href="{{ route('status') }}" @if(request()->routeIs('status')) aria-current="page" @endif>
                    <x-icon name="status" />Статус
                </a>
            </nav>
            <a class="api-link" href="{{ route('api.articles.index') }}">
                <x-icon name="code" /> API
            </a>
        </header>
        <main class="main" id="content" tabindex="-1">
            {{ $slot }}
        </main>
    </div>
</body>
</html>
