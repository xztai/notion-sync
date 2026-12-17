@props(['source'])
<span class="source d-inline-flex align-items-center gap-2">
    <svg aria-hidden="true" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor"
         stroke-width="1.8" stroke-linejoin="round" stroke-linecap="round">
        <path d="M5 3h9l5 5v13H5z M14 3v6h5 M9 13h6 M9 17h4" />
    </svg>
    <span class="visually-hidden">Источник</span>
    {{ match ($source) { 'notion' => 'Notion', 'github' => 'GitHub', 'demo' => 'Локальный пример', default => $source } }}
</span>
