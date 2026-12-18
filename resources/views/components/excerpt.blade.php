@props(['text', 'searching'])

@php
    $first = Str::before($text, "\n");
    $preview = ! $searching && mb_strlen($first) >= 60 ? $first : $text;
    $preview = Str::of($preview)
        ->replaceMatches('/(?<![.!?…])\n+/u', '. ')
        ->squish()
        ->limit(170, '…', preserveWords: true)
        ->replaceMatches('/([.!?…])…$/u', '$1');
@endphp

<p>{{ $preview }}</p>
