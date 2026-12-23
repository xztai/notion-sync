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
    <a class="visually-hidden-focusable p-2" href="#content">Перейти к содержанию</a>
    <header class="masthead">
        <div class="container d-flex align-items-center justify-content-between">
            <a class="brand d-flex align-items-center gap-2" href="{{ route('articles.index') }}">
                <img src="/book.svg" alt="" width="34" height="31">
                {{ config('app.name') }}
            </a>
            <nav class="d-flex flex-wrap align-items-center justify-content-end column-gap-2 column-gap-sm-3" aria-label="Разделы">
                @if (\App\Services\Notion\NotionSettings::usesOAuth())
                    <a class="py-2" href="{{ route('notion.index') }}" @if(request()->routeIs('notion.*')) aria-current="page" @endif>Notion</a>
                    <a class="py-2" href="{{ route('github.index') }}" @if(request()->routeIs('github.*')) aria-current="page" @endif>GitHub</a>
                @endif
                <a class="py-2" href="{{ route('status') }}" @if(request()->routeIs('status')) aria-current="page" @endif>Статус</a>
                <a class="py-2" href="{{ route('api.articles.index') }}">API</a>
            </nav>
        </div>
    </header>
    <main class="container" id="content">
        {{ $slot }}
    </main>
</body>
</html>
