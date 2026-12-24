@php
    use Ejonasson\SlackMock\SlackMarkup;
@endphp
@switch($block['type'] ?? null)
    @case('header')
        <h3 class="block block-header text">{{ SlackMarkup::object($block['text']) }}</h3>
        @break

    @case('divider')
        <hr class="block block-divider">
        @break

    @case('section')
        <div class="block block-section">
            <div>
                @isset($block['text'])
                    <div class="text">{{ SlackMarkup::object($block['text']) }}</div>
                @endisset
                @if (filled($block['fields'] ?? null))
                    <div class="fields">
                        @foreach ($block['fields'] as $field)
                            <div class="text">{{ SlackMarkup::object($field) }}</div>
                        @endforeach
                    </div>
                @endif
            </div>
            @isset($block['accessory'])
                @include('slack-mock::element', ['element' => $block['accessory']])
            @endisset
        </div>
        @break

    @case('context')
        <div class="block block-context">
            @each('slack-mock::element', $block['elements'], 'element')
        </div>
        @break

    @case('actions')
        <div class="block block-actions">
            @foreach ($block['elements'] as $element)
                @include('slack-mock::element')
            @endforeach
        </div>
        @break

    @case('image')
        <div class="block block-image">
            @isset($block['title'])
                <div class="text">{{ SlackMarkup::object($block['title']) }}</div>
            @endisset
            <img src="{{ $block['image_url'] ?? '' }}" alt="{{ $block['alt_text'] }}">
        </div>
        @break

    @default
        <div class="block unsupported">The mock cannot draw a “{{ $block['type'] ?? 'missing type' }}” block. Open Payload to read it.</div>
@endswitch
