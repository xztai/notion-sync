<x-layout title="Подключение GitHub">
    <header class="page-heading">
        <span class="icon-tile"><x-icon name="github" /></span>
        <div>
            <h1>Подключение GitHub</h1>
            <p>Публикуйте в каталоге статьи из файлов Markdown.</p>
        </div>
    </header>

    @if (session()->has('github.notice'))
        <p class="notice" role="status">{{ session('github.notice') }}</p>
    @endif

    <ol class="setup-steps" role="list">
        <li class="panel">
            <h2>Подготовьте файлы в GitHub</h2>
            <p>Создайте папку <code>kb/</code> в корне нужной ветки. Каждый файл <code>.md</code> или <code>.markdown</code> в этой папке или её подпапках станет отдельной статьёй.</p>
            <details class="setup-details" @if ($connection === null) open @endif>
                <summary>Пример файла для первой загрузки</summary>
                <p>На вкладке <strong>Code</strong> выберите нужную ветку, затем <strong>Add file → Create new file</strong>. Введите путь <code>kb/start.md</code>, добавьте текст и сохраните файл через <strong>Commit changes</strong>.</p>
                <pre class="setup-example"><code># Памятка для команды

Проверьте доступ к рабочим материалам.</code></pre>
                <p>Первая строка с <code>#</code> задаёт заголовок статьи. Сохраняйте файлы в UTF-8, до 100 КиБ на файл.</p>
            </details>
        </li>

        <li class="panel" id="github-settings">
            <h2>Подключите репозиторий</h2>
            <form method="post" action="{{ route('github.save') }}">
                @csrf
                <div class="repo-fields">
                    <div>
                        <label class="form-label" for="github-repository">Репозиторий</label>
                        <input class="form-control @error('repository') is-invalid @enderror" id="github-repository"
                               name="repository" value="{{ is_string(old('repository')) ? old('repository') : $connection?->repository }}"
                               placeholder="owner/repo" maxlength="140" spellcheck="false" required
                               aria-describedby="github-repository-help{{ $errors->has('repository') ? ' github-repository-error' : '' }}"
                               @error('repository') aria-invalid="true" @enderror>
                        <p class="form-text" id="github-repository-help">
                            Из адреса <code>github.com/owner/repo</code> возьмите <code>owner/repo</code>.
                        </p>
                        @error('repository')
                            <p class="invalid-feedback" id="github-repository-error">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="form-label" for="github-branch">Ветка</label>
                        <input class="form-control @error('branch') is-invalid @enderror" id="github-branch"
                               name="branch" value="{{ is_string(old('branch')) ? old('branch') : ($connection?->branch ?? 'main') }}"
                               maxlength="255" spellcheck="false"
                               aria-describedby="github-branch-help{{ $errors->has('branch') ? ' github-branch-error' : '' }}"
                               @error('branch') aria-invalid="true" @enderror>
                        <p class="form-text" id="github-branch-help">
                            Посмотрите имя ветки в переключателе на вкладке <strong>Code</strong>.
                        </p>
                        @error('branch')
                            <p class="invalid-feedback" id="github-branch-error">{{ $message }}</p>
                        @enderror
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="github-token">Токен чтения закрытого репозитория</label>
                    <input class="form-control @error('access_token') is-invalid @enderror" id="github-token"
                           type="password" name="access_token" maxlength="1024" autocomplete="new-password"
                           aria-describedby="github-token-help{{ $errors->has('access_token') ? ' github-token-error' : '' }}"
                           @error('access_token') aria-invalid="true" @enderror>
                    <p class="form-text" id="github-token-help">
                        Токен нужен для закрытого репозитория. Для открытого репозитория оставьте поле пустым.
                    </p>
                    @error('access_token')
                        <p class="invalid-feedback" id="github-token-error">{{ $message }}</p>
                    @enderror
                    <details class="setup-details github-token-guide">
                        <summary>Как получить токен в GitHub</summary>
                        <ol class="setup-instructions">
                            <li>Откройте настройки аккаунта GitHub <strong>Settings → Developer settings → Personal access tokens → Fine-grained tokens</strong> и нажмите <strong>Generate new token</strong>.</li>
                            <li>В <strong>Resource owner</strong> выберите владельца репозитория, затем в <strong>Repository access</strong> выберите <strong>Only select repositories</strong> и укажите нужный репозиторий.</li>
                            <li>В <strong>Repository permissions</strong> установите для <strong>Contents</strong> значение <strong>Read-only</strong>. Создайте токен и вставьте его в поле выше.</li>
                        </ol>
                        <p><a href="https://github.com/settings/personal-access-tokens/new">Открыть форму создания токена в GitHub</a></p>
                    </details>
                    @if ($connection?->getRawOriginal('access_token') !== null)
                        <div class="form-check">
                            <input class="form-check-input" id="github-token-clear" type="checkbox" name="clear_access_token" value="1">
                            <label class="form-check-label" for="github-token-clear">Удалить сохранённый токен</label>
                        </div>
                    @endif
                </div>
                <button class="btn btn-primary" type="submit">Сохранить</button>
            </form>
        </li>

        <li class="panel" id="github-import">
            <h2>Загрузите статьи</h2>
            @if ($connection !== null && Route::has('github.sync'))
                <p>Нажмите «Загрузить статьи». После завершения импорта откройте <a href="{{ route('articles.index') }}">каталог</a>. Если статей нет, проверьте, что файлы сохранены в <code>kb/</code> выбранной ветки.</p>
                <x-import-status :run="$latestRun" failure="Проверьте имя ветки и доступ к репозиторию. Для закрытого репозитория проверьте срок действия токена и право Contents: Read-only." />
                <div class="d-flex flex-wrap gap-2">
                    <form method="post" action="{{ route('github.sync') }}">
                        @csrf
                        <button class="btn btn-outline-primary" type="submit">Загрузить статьи</button>
                    </form>
                    <form method="get" action="{{ route('github.index') }}#github-import">
                        <button class="btn btn-outline-secondary" type="submit">Обновить статус</button>
                    </form>
                </div>
            @else
                <p>Сохраните настройки репозитория, чтобы загрузить файлы из папки <code>kb/</code>.</p>
            @endif
        </li>

        <li class="panel" id="github-webhook">
            <h2>Включите автообновление</h2>
            <p>Этот шаг нужен, если вы хотите обновлять статьи автоматически после push в выбранную ветку.</p>
            @if ($webhookUrl !== null)
                <p>Откройте в репозитории GitHub <strong>Settings → Webhooks → Add webhook</strong>. Скопируйте значения ниже в одноимённые поля GitHub.</p>
                <div class="webhook-fields">
                    <div>
                        <label class="form-label" for="github-webhook-url">Payload URL</label>
                        <input class="form-control font-monospace" id="github-webhook-url" value="{{ $webhookUrl }}" readonly>
                    </div>
                    <div>
                        <label class="form-label" for="github-webhook-secret">Secret</label>
                        <input class="form-control font-monospace" id="github-webhook-secret"
                               value="{{ $connection->webhook_secret }}" autocomplete="off" readonly>
                    </div>
                </div>
                <ol class="setup-instructions">
                    <li>В <strong>Content type</strong> выберите <code>application/json</code> и оставьте <strong>SSL verification</strong> включённой.</li>
                    <li>Выберите <strong>Just the push event</strong>, оставьте <strong>Active</strong> отмеченным и нажмите <strong>Add webhook</strong>.</li>
                    <li>Вернитесь сюда и обновите страницу. При успешной проверке ниже появится сообщение «GitHub подтвердил подключение».</li>
                </ol>
                <p>Для доставки нужен адрес HTTPS, доступный GitHub. При смене репозитория или ветки обновите адрес и секрет в настройках вебхука.</p>
                <div class="panel-footer">
                    @if ($connection->last_ping_at !== null)
                        <span class="signal signal-ok">GitHub подтвердил подключение</span>
                    @else
                        <span class="signal">Ожидается проверка вебхука от GitHub</span>
                    @endif
                </div>
            @else
                <p>Адрес и секрет для вебхука появятся после сохранения настроек репозитория.</p>
            @endif
        </li>
    </ol>
</x-layout>
