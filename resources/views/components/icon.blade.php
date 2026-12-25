@props(['name'])

<svg {{ $attributes->class('icon') }} viewBox="0 0 24 24" fill="none" stroke="currentColor"
     stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
    @switch($name)
        @case('book')
            <path d="M12 6a9 9 0 0 0-9-2v15a9 9 0 0 1 9 2 9 9 0 0 1 9-2V4a9 9 0 0 0-9 2Zm0 0v15"/>
            @break
        @case('catalogue')
            <rect x="4" y="3" width="16" height="18" rx="2"/>
            <path d="M8 3v18m4-13h4m-4 4h4"/>
            @break
        @case('notion')
            <rect x="4" y="4" width="16" height="16" rx="2"/>
            <path d="M9 16V8l6 8V8"/>
            @break
        @case('github')
            <path d="M8 21c-4 1-4-2-6-2m12 4v-3.5a3 3 0 0 0-.8-2.2c2.6-.3 5.3-1.3 5.3-5.8a4.5 4.5 0 0 0-1.2-3.1A4.2 4.2 0 0 0 17.2 5S16.3 4.7 14 6.2a11 11 0 0 0-5.8 0C6 4.7 5 5 5 5a4.2 4.2 0 0 0-.1 3.4 4.5 4.5 0 0 0-1.2 3.1c0 4.5 2.7 5.5 5.3 5.8a3 3 0 0 0-.8 2.2V23" transform="translate(1 -2)"/>
            @break
        @case('status')
            <path d="M2 12h5l3-7 4 14 3-7h5"/>
            @break
        @case('code')
            <path d="m8 6-6 6 6 6m8-12 6 6-6 6m-2-15-4 18"/>
            @break
        @case('file')
            <path d="M6 3h8l4 4v14H6z M14 3v5h4 M9 12h6 M9 16h6"/>
            @break
        @case('search')
            <circle cx="10.5" cy="10.5" r="6.5"/>
            <path d="m16 16 4 4"/>
            @break
        @case('next')
            <path d="M4 12h15m-6-6 6 6-6 6"/>
            @break
        @case('back')
            <path d="M20 12H5m6-6-6 6 6 6"/>
            @break
    @endswitch
</svg>
