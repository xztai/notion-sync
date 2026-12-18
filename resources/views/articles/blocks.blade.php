@foreach ($blocks as $block)
    @if ($block['type'] === 'bullet')
        @if ($loop->first || $blocks[$loop->index - 1]['type'] !== 'bullet')
            <ul>
        @endif
        <li>
            {{ $block['text'] }}
            @if ($block['children'])
                @include('articles.blocks', ['blocks' => $block['children']])
            @endif
        </li>
        @if ($loop->last || $blocks[$loop->index + 1]['type'] !== 'bullet')
            </ul>
        @endif
    @else
        @switch($block['type'])
            @case('heading')
                <h2>{{ $block['text'] }}</h2>
                @break
            @case('paragraph')
                <p>{{ $block['text'] }}</p>
                @break
            @case('image')
                <figure>
                    <img class="img-fluid" src="{{ $block['url'] }}" alt="{{ $block['alt'] }}" loading="lazy">
                    @if ($block['alt'] !== '')
                        <figcaption>{{ $block['alt'] }}</figcaption>
                    @endif
                </figure>
                @break
        @endswitch
        @if ($block['children'])
            @include('articles.blocks', ['blocks' => $block['children']])
        @endif
    @endif
@endforeach
