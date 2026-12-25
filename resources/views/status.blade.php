<x-layout title="Состояние сервиса">
    <header class="page-heading">
        <span class="icon-tile"><x-icon name="status" /></span>
        <h1>Состояние сервиса</h1>
    </header>
    @if ($offline)
        <section class="panel standalone-panel" aria-labelledby="offline-title">
            <h2 id="offline-title" class="signal signal-error">База данных недоступна</h2>
            <p>Проверить очередь и время последнего импорта пока нельзя. Попробуйте обновить страницу позже.</p>
        </section>
    @else
        <section class="panel status-panel" aria-labelledby="system-status">
            <h2 id="system-status">Инфраструктура</h2>
            <dl class="health">
                <div>
                    <dt>База данных</dt>
                    <dd class="signal signal-ok">Доступна</dd>
                </div>
                <div>
                    <dt>Воркер</dt>
                    <dd>
                        @if ($lastSeen === null)
                            <span class="signal">Ожидание первого сигнала</span>
                        @else
                            <span class="signal {{ $stale ? 'signal-error' : 'signal-ok' }}">
                                {{ $stale ? 'Нет сигнала больше трёх минут' : 'Работает' }}
                            </span>
                            <time datetime="{{ $lastSeen->toIso8601String() }}">{{ $lastSeen->format('d.m.Y H:i:s') }} UTC</time>
                        @endif
                    </dd>
                </div>
                @if ($failed !== null)
                    <div>
                        <dt>Неудачные задачи</dt>
                        <dd @class(['text-danger' => $failed > 0])>{{ $failed }}</dd>
                    </div>
                @endif
            </dl>
        </section>

        @if ($sources !== [])
            <section class="panel status-panel" aria-labelledby="import-status">
                <h2 id="import-status">Импорт статей</h2>
                <dl class="health">
                    @foreach ($sources as $name => ['latest' => $run, 'success' => $success])
                        <div>
                            <dt>{{ $name }}</dt>
                            <dd>
                                @if ($run === null)
                                    <span class="signal">Ожидание первой загрузки</span>
                                @else
                                    @if ($run->status === 'running')
                                        <span class="signal">Выполняется</span>
                                    @elseif ($run->status === 'failed')
                                        <span class="signal signal-error">Ошибка последнего запуска</span>
                                    @else
                                        <span class="signal signal-ok">Завершён</span>
                                        <span class="metrics">Проверено {{ $run->seen }}, обновлено {{ $run->updated }},
                                            пропущено {{ $run->skipped }}, скрыто {{ $run->hidden }}</span>
                                    @endif
                                    @if ($success)
                                        <time datetime="{{ $success->toIso8601String() }}">
                                            Последний успех {{ $success->utc()->format('d.m.Y H:i:s') }} UTC
                                        </time>
                                    @endif
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </section>
        @endif
    @endif
</x-layout>
