<x-layout title="Подключение Notion">
    <h1>Подключение Notion</h1>

    @if (session()->has('notion.notice') || $notice !== null)
        <p role="status">{{ session('notion.notice') ?? $notice }}</p>
    @endif

    @if (! $configured)
        <p>Подключение Notion пока недоступно. Обратитесь к администратору.</p>
    @elseif ($connection === null || $connection->needs_reauthorization)
        <p>Подключите Notion и предоставьте доступ к базе со статьями.</p>
        <a class="btn btn-primary" href="{{ route('notion.authorize') }}">
            {{ $connection === null ? 'Войти через Notion' : 'Подключить Notion снова' }}
        </a>
    @else
        <p>Выберите источник с заголовком и флажком <code>Published</code>. Статьи с этим флажком появятся в вашем каталоге.</p>

        @if ($connection->activeSource !== null)
            <p>Выбран источник <strong>{{ $connection->activeSource->name }}</strong>.</p>

            @if ($latestRun !== null)
                <p>
                    @switch($latestRun->status)
                        @case('running')
                            Загрузка выполняется.
                            @break
                        @case('failed')
                            Последняя загрузка завершилась ошибкой. Проверьте доступ к источнику и запустите её снова.
                            @break
                        @default
                            Последняя загрузка завершена
                            <time datetime="{{ $latestRun->finished_at->toIso8601String() }}">
                                {{ $latestRun->finished_at->utc()->format('d.m.Y H:i') }} UTC</time>.
                    @endswitch
                </p>
            @endif

            <form class="mb-3" method="post" action="{{ route('notion.sync') }}">
                @csrf
                <button class="btn btn-outline-primary" type="submit">Загрузить статьи</button>
            </form>
        @endif

        @if ($sources !== [])
            <form class="mb-3" method="post" action="{{ route('notion.select') }}">
                @csrf
                <label class="form-label" for="notion-source">Источник данных</label>
                <div class="d-flex flex-wrap gap-2">
                    <select class="form-select w-auto" id="notion-source" name="data_source_id" required>
                        @foreach ($sources as $source)
                            <option value="{{ $source['id'] }}" @selected($source['id'] === $connection->activeSource?->data_source_id)>
                                {{ $source['name'] }}
                            </option>
                        @endforeach
                    </select>
                    <button class="btn btn-primary" type="submit">Выбрать</button>
                </div>
                @error('data_source_id')
                    <p class="text-danger" role="alert">Выберите доступный источник данных.</p>
                @enderror
            </form>
        @elseif ($notice === null)
            <p>Подходящие источники пока не найдены. Проверьте схему базы и доступ к ней в Notion.</p>
        @endif

        <a class="d-inline-flex py-2" href="{{ route('notion.authorize') }}">Изменить доступ в Notion</a>
    @endif

    @if ($connection !== null)
        <form class="mt-3" method="post" action="{{ route('notion.logout') }}">
            @csrf
            <button class="btn btn-outline-secondary" type="submit">Выйти</button>
        </form>
    @endif
</x-layout>
