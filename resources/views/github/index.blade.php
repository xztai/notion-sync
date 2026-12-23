<x-layout title="Подключение GitHub">
    <h1>Подключение GitHub</h1>

    @if (session()->has('github.notice'))
        <p role="status">{{ session('github.notice') }}</p>
    @endif

    <form class="mb-4" method="post" action="{{ route('github.save') }}">
        @csrf
        <div class="row g-3 mb-3">
            <div class="col-sm-8">
                <label class="form-label" for="github-repository">Репозиторий</label>
                <input class="form-control @error('repository') is-invalid @enderror" id="github-repository"
                       name="repository" value="{{ is_string(old('repository')) ? old('repository') : $connection?->repository }}"
                       placeholder="owner/repo" maxlength="140" spellcheck="false" required>
                @error('repository')
                    <p class="invalid-feedback">{{ $message }}</p>
                @enderror
            </div>
            <div class="col-sm-4">
                <label class="form-label" for="github-branch">Ветка</label>
                <input class="form-control @error('branch') is-invalid @enderror" id="github-branch"
                       name="branch" value="{{ is_string(old('branch')) ? old('branch') : ($connection?->branch ?? 'main') }}"
                       maxlength="255" spellcheck="false">
                @error('branch')
                    <p class="invalid-feedback">{{ $message }}</p>
                @enderror
            </div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="github-token">Токен чтения закрытого репозитория</label>
            <input class="form-control @error('access_token') is-invalid @enderror" id="github-token"
                   type="password" name="access_token" maxlength="1024" autocomplete="new-password"
                   aria-describedby="github-token-help">
            <p class="form-text" id="github-token-help">
                Для открытого репозитория оставьте поле пустым. Для закрытого создайте fine-grained PAT
                для этого репозитория с разрешением Contents на чтение.
            </p>
            @error('access_token')
                <p class="invalid-feedback">{{ $message }}</p>
            @enderror
            @if ($connection?->getRawOriginal('access_token') !== null)
                <div class="form-check">
                    <input class="form-check-input" id="github-token-clear" type="checkbox" name="clear_access_token" value="1">
                    <label class="form-check-label" for="github-token-clear">Удалить сохранённый токен</label>
                </div>
            @endif
        </div>
        <button class="btn btn-primary" type="submit">Сохранить</button>
    </form>

    @if ($webhookUrl !== null)
        <section class="mb-4" aria-labelledby="github-webhook">
            <h2 id="github-webhook">Вебхук</h2>
            <p>Откройте в репозитории GitHub <strong>Settings → Webhooks → Add webhook</strong>.</p>
            <div class="mb-3">
                <label class="form-label" for="github-webhook-url">Payload URL</label>
                <input class="form-control font-monospace" id="github-webhook-url" value="{{ $webhookUrl }}" readonly>
            </div>
            <div class="mb-3">
                <label class="form-label" for="github-webhook-secret">Secret</label>
                <input class="form-control font-monospace" id="github-webhook-secret"
                       value="{{ $connection->webhook_secret }}" autocomplete="off" readonly>
            </div>
            <p>Укажите Content type <code>application/json</code>, включите SSL verification,
                выберите <strong>Just the push event</strong>, отметьте <strong>Active</strong> и сохраните вебхук.</p>
            <p>Для доставки нужен доступный GitHub адрес HTTPS. При смене репозитория или ветки обновите адрес и секрет вебхука.</p>
            @if ($connection->last_ping_at !== null)
                <p class="signal signal-ok">GitHub подтвердил подключение</p>
            @else
                <p class="signal">Ожидается проверка вебхука от GitHub</p>
            @endif
        </section>
    @endif

    @if ($connection !== null && Route::has('github.sync'))
        <section aria-labelledby="github-import">
            <h2 id="github-import">Импорт статей</h2>
            <p>Загрузите файлы Markdown из <code>kb/</code> выбранной ветки. После настройки вебхука их будут обновлять новые push.</p>
            @if ($latestRun !== null)
                @switch($latestRun->status)
                    @case('running')
                        <p class="signal">Загрузка выполняется</p>
                        @break
                    @case('failed')
                        <p class="signal signal-error">Загрузка завершилась ошибкой. Проверьте ветку и доступ к репозиторию.</p>
                        @break
                    @case('success')
                        <p class="signal signal-ok">
                            Последняя загрузка завершена
                            <time datetime="{{ $latestRun->finished_at->toIso8601String() }}">
                                {{ $latestRun->finished_at->utc()->format('d.m.Y H:i') }} UTC
                            </time>
                        </p>
                        @break
                @endswitch
            @endif
            <form method="post" action="{{ route('github.sync') }}">
                @csrf
                <button class="btn btn-outline-primary" type="submit">Загрузить статьи</button>
            </form>
        </section>
    @endif
</x-layout>
