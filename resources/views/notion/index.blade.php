<x-layout title="Подключение Notion">
    <header class="page-heading">
        <span class="icon-tile"><x-icon name="notion" /></span>
        <div>
            <h1>Подключение Notion</h1>
            @if ($forGitHub)
                <p>Войдите через Notion, чтобы продолжить настройку GitHub.</p>
            @else
                <p>Публикуйте в каталоге статьи из базы данных Notion.</p>
            @endif
        </div>
    </header>

    @if (session()->has('notion.notice') || $notice !== null)
        <p class="notice" role="status">{{ session('notion.notice') ?? $notice }}</p>
    @endif

    @if (! $configured)
        <section class="panel standalone-panel" aria-labelledby="notion-unavailable">
            <h2 id="notion-unavailable">Вход через Notion пока недоступен</h2>
            <p>Обратитесь к администратору.</p>
        </section>
    @elseif ($forGitHub && $connection !== null && ! $connection->needs_reauthorization)
        <section class="panel standalone-panel" aria-labelledby="github-access">
            <h2 id="github-access">Вход через Notion выполнен</h2>
            <a class="btn btn-primary" href="{{ route('github.index') }}">Перейти к настройке GitHub</a>
        </section>
    @else
        <ol class="setup-steps" role="list">
            <li class="panel">
                @if ($forGitHub)
                    <h2>Подготовьте страницу в Notion</h2>
                    <p>Для импорта из GitHub достаточно пустой страницы. Создайте её в своём рабочем пространстве, например с названием «Вход в портал». Если вы хотите импортировать статьи и из Notion, используйте страницу с базой данных.</p>
                @else
                    <h2>Подготовьте базу в Notion</h2>
                @endif

                <details class="setup-details" @if (! $forGitHub && ($connection?->active_source_id === null || $connection->needs_reauthorization)) open @endif>
                    <summary>Пример таблицы и настройка полей</summary>
                    <p>Создайте базу данных с видом <strong>Table</strong> или откройте существующую. Каждая строка базы станет отдельной статьёй. Текст статьи добавляйте внутрь страницы строки.</p>
                    <p>Оставьте стандартную колонку типа <strong>Title</strong>. Её название может быть любым. Через <strong>+</strong> добавьте свойство типа <strong>Checkbox</strong> и назовите его <code>Published</code>.</p>
                    <table class="setup-example">
                        <caption class="visually-hidden">Пример базы данных для импорта из Notion</caption>
                        <thead>
                            <tr>
                                <th scope="col">Название <small>Title</small></th>
                                <th scope="col"><code>Published</code> <small>Checkbox</small></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr><td>Памятка для команды</td><td>Отмечен</td></tr>
                            <tr><td>Черновик инструкции</td><td>Снят</td></tr>
                        </tbody>
                    </table>
                    <p>Отметьте <code>Published</code> у статей, которые должны появиться в каталоге. Чтобы скрыть статью, снимите флажок и повторите загрузку.</p>
                    <p>Из страницы импортируются абзацы, заголовки, маркированные списки и изображения, загруженные в Notion.</p>
                </details>
            </li>

            <li class="panel" id="notion-access">
                <h2>Разрешите доступ к странице</h2>
                @if ($connection === null || $connection->needs_reauthorization)
                    @if ($forGitHub)
                        <p>После нажатия кнопки откроется Notion. Выберите своё рабочее пространство, затем в <strong>Select pages</strong> отметьте подготовленную страницу и нажмите <strong>Allow access</strong>. После подтверждения откроются настройки GitHub.</p>
                        @if ($connection?->active_source_id !== null)
                            <p>Если хотите продолжать импорт из Notion, отметьте также страницу с ранее подключённой базой.</p>
                        @endif
                    @else
                        <p>Войдите в нужное рабочее пространство Notion. На экране выдачи доступа откройте <strong>Select pages</strong> и выберите страницу с базой.</p>
                    @endif
                    <a class="btn btn-primary" href="{{ route('notion.authorize', $forGitHub ? ['for' => 'github'] : []) }}">
                        {{ $connection === null ? 'Войти через Notion' : 'Подключить Notion снова' }}
                    </a>
                @else
                    <p class="signal signal-ok">Вход через Notion выполнен</p>
                    <p>Если нужной базы нет в списке ниже, обновите доступ и выберите страницу с базой на экране Notion.</p>
                    <a href="{{ route('notion.authorize') }}">Изменить доступ в Notion</a>
                @endif
            </li>

            @unless ($forGitHub)
                <li class="panel" id="notion-settings">
                    <h2>Выберите базу в портале</h2>
                    @if ($connection === null || $connection->needs_reauthorization)
                        <p>После входа здесь появятся базы с колонкой заголовка и флажком <code>Published</code>.</p>
                    @elseif ($sources !== [])
                        <p>Нажмите «Выбрать и загрузить». Портал поставит импорт этой базы в очередь.</p>
                        <form method="post" action="{{ route('notion.select') }}">
                            @csrf
                            <label class="form-label" for="notion-source">База Notion</label>
                            <select class="form-select" id="notion-source" name="data_source_id" required
                                    @error('data_source_id') aria-invalid="true" aria-describedby="notion-source-error" @enderror>
                                @foreach ($sources as $source)
                                    <option value="{{ $source['id'] }}" @selected($source['id'] === $connection->activeSource?->data_source_id)>{{ $source['name'] }}</option>
                                @endforeach
                            </select>
                            @error('data_source_id')
                                <p id="notion-source-error" class="field-error" role="alert">Выберите доступный источник данных.</p>
                            @enderror
                            <button class="btn btn-primary mt-3" type="submit">Выбрать и загрузить</button>
                        </form>
                    @else
                        @if ($notice === null)
                            <p class="notice">База не найдена. Проверьте, что <code>Published</code> написано именно так и имеет тип Checkbox, а интеграции доступна страница с базой.</p>
                        @endif
                        <form method="get" action="{{ route('notion.index') }}#notion-settings">
                            <button class="btn btn-outline-secondary" type="submit">Обновить список баз</button>
                        </form>
                    @endif
                </li>

                <li class="panel" id="notion-import">
                    <h2>Проверьте импорт</h2>
                    @if ($connection !== null && ! $connection->needs_reauthorization && $connection->activeSource !== null)
                        <p>Выбранная база — <strong>{{ $connection->activeSource->name }}</strong>.</p>
                        <x-import-status :run="$latestRun" failure="Проверьте доступ к базе и её поля. Затем запустите загрузку снова." />
                        <p>После загрузки проверьте отмеченные статьи в <a href="{{ route('articles.index') }}">каталоге</a>. Чтобы сразу загрузить изменения, запустите импорт вручную.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <form method="post" action="{{ route('notion.sync') }}">
                                @csrf
                                <button class="btn btn-outline-primary" type="submit">Загрузить статьи</button>
                            </form>
                            <form method="get" action="{{ route('notion.index') }}#notion-import">
                                <button class="btn btn-outline-secondary" type="submit">Обновить статус</button>
                            </form>
                        </div>
                    @else
                        <p>Когда вы выберете базу, здесь появится состояние загрузки. После её завершения откройте <a href="{{ route('articles.index') }}">каталог</a>.</p>
                    @endif
                </li>
            @endunless
        </ol>
    @endif

    @if ($connection !== null)
        <form class="page-actions" method="post" action="{{ route('notion.logout') }}">
            @csrf
            <button class="btn btn-outline-secondary" type="submit">Выйти</button>
        </form>
    @endif
</x-layout>
