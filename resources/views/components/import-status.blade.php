@props(['run', 'failure'])

<div class="import-status">
    @switch($run?->status)
        @case('running')
            <p class="signal">Загрузка выполняется</p>
            @break
        @case('failed')
            <p class="signal signal-error">Загрузка завершилась ошибкой</p>
            <p>{{ $failure }}</p>
            @break
        @case('success')
            <p class="signal signal-ok">Последняя загрузка завершена</p>
            @if ($run->finished_at !== null)
                <time datetime="{{ $run->finished_at->toIso8601String() }}">
                    {{ $run->finished_at->utc()->format('d.m.Y H:i') }} UTC
                </time>
            @endif
            @break
        @default
            <p class="signal">Ожидание первой загрузки</p>
    @endswitch
</div>
