@props(['source'])

<span class="source">
    <x-icon :name="in_array($source, ['notion', 'github'], true) ? $source : 'file'" />
    <span class="visually-hidden">Источник</span>
    {{ match ($source) { 'notion' => 'Notion', 'github' => 'GitHub', 'demo' => 'Локальный пример', default => $source } }}
</span>
