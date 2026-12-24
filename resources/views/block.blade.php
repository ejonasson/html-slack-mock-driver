@php
    use Ejonasson\SlackMock\Chart;
    use Ejonasson\SlackMock\Control;
    use Ejonasson\SlackMock\RichText;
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
            @foreach ($block['elements'] as $element)
                @include('slack-mock::element')
            @endforeach
        </div>
        @break

    @case('actions')
    @case('context_actions')
        <div class="block block-actions">
            @foreach ($block['elements'] as $element)
                @include('slack-mock::element')
            @endforeach
        </div>
        @break

    @case('input')
        <div class="block block-input" role="group" aria-label="{{ $block['label']['text'] }}">
            <div class="label">{{ SlackMarkup::object($block['label']) }}@if ($block['optional'] ?? false) <span class="muted">(optional)</span>@endif</div>
            @include('slack-mock::element', ['element' => $block['element']])
            @isset($errors[$block['block_id'] ?? ''])
                <div class="field-error" role="alert">{{ $errors[$block['block_id']] }}</div>
            @endisset
            @isset($block['hint'])
                <div class="muted">{{ SlackMarkup::object($block['hint']) }}</div>
            @endisset
        </div>
        @break

    @case('image')
        <div class="block block-image">
            @isset($block['title'])
                <div class="text">{{ SlackMarkup::object($block['title']) }}</div>
            @endisset
            @include('slack-mock::image', ['image' => $block])
        </div>
        @break

    @case('rich_text')
        <div class="block rich-text">{{ RichText::html($block) }}</div>
        @break

    @case('markdown')
        <div class="block markdown">{{ SlackMarkup::markdown($block['text']) }}</div>
        @break

    @case('alert')
        @php
            $level = in_array($block['level'] ?? null, ['info', 'warning', 'error', 'success'], true) ? $block['level'] : 'default';
        @endphp
        <div class="block alert {{ $level }}" role="note">
            <span class="status" aria-hidden="true">{{ ['success' => '✓', 'info' => 'i', 'default' => 'i'][$level] ?? '!' }}</span>
            <div class="text">{{ SlackMarkup::object($block['text']) }}</div>
        </div>
        @break

    @case('card')
        @include('slack-mock::card')
        @break

    @case('carousel')
        <div class="block carousel" tabindex="0" role="group" aria-label="Cards">
            @foreach ($block['elements'] as $card)
                @include('slack-mock::card', ['block' => $card])
            @endforeach
        </div>
        @break

    @case('container')
        @php
            $isCollapsible = $block['is_collapsible'] ?? false;
            $width = in_array($block['width'] ?? null, ['narrow', 'wide', 'full'], true) ? $block['width'] : 'standard';
        @endphp
        <{{ $isCollapsible ? 'details' : 'div' }} class="block container {{ $width }}" @if ($isCollapsible && ! ($block['default_collapsed'] ?? false)) open @endif>
            <{{ $isCollapsible ? 'summary' : 'div' }} @class(['heading', 'divided' => ! $isCollapsible && ($block['has_header_divider'] ?? false)])>
                @include('slack-mock::icon', ['icon' => $block['icon'] ?? null])
                <div>
                    <div class="title rich-text">{{ isset($block['rich_text_title']) ? RichText::html($block['rich_text_title']) : SlackMarkup::object($block['title']) }}</div>
                    @isset($block['subtitle'])
                        <div class="text muted">{{ SlackMarkup::object($block['subtitle']) }}</div>
                    @endisset
                </div>
            </{{ $isCollapsible ? 'summary' : 'div' }}>
            @foreach ($block['child_blocks'] as $child)
                @include('slack-mock::block', ['block' => $child])
            @endforeach
        </{{ $isCollapsible ? 'details' : 'div' }}>
        @break

    @case('layout')
        <div class="block layout {{ in_array($block['grid_lines'] ?? null, ['rows', 'outer'], true) ? $block['grid_lines'] : '' }}" role="group" aria-label="{{ $block['label'] ?? '' }}">
            @if ($block['is_label_visible'] ?? false)
                <div class="title">{{ $block['label'] }}</div>
            @endif
            @foreach ($block['rows'] as $row)
                <div class="layout-row">
                    @foreach ($row['items'] as $item)
                        <div @class(['layout-item', $item['width'] ?? 'standard', $item['horizontal_alignment'] ?? ''])>
                            @include('slack-mock::block', ['block' => $item['block']])
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
        @break

    @case('table')
    @case('data_table')
        @include('slack-mock::table')
        @break

    @case('data_visualization')
        <figure class="block chart {{ $block['chart']['type'] }}">
            <figcaption class="title">{{ $block['title'] }}</figcaption>
            {{ Chart::svg($block['chart'], $block['title']) }}
            <div class="legend">
                @foreach (Chart::legend($block['chart']) as $entry)
                    <span><i style="background: {{ $entry['color'] }}"></i>{{ $entry['label'] }}</span>
                @endforeach
            </div>
        </figure>
        @break

    @case('task_card')
        <div class="block tasks">@include('slack-mock::task', ['task' => $block])</div>
        @break

    @case('plan')
        <div class="block tasks">
            <div class="title">{{ $block['title'] }}</div>
            @foreach ($block['tasks'] as $task)
                @include('slack-mock::task')
            @endforeach
        </div>
        @break

    @case('video')
        @php($titleUrl = SlackMarkup::safeUrl($block['title_url'] ?? null))
        <div class="block video">
            @if (filled($block['provider_name'] ?? null) || filled($block['author_name'] ?? null))
                <div class="muted">{{ collect([$block['provider_name'] ?? null, $block['author_name'] ?? null])->filter()->implode(' | ') }}</div>
            @endif
            <div class="title">
                @if ($titleUrl)
                    <a href="{{ $titleUrl }}" target="_blank" rel="noopener noreferrer">{{ SlackMarkup::object($block['title']) }}</a>
                @else
                    {{ SlackMarkup::object($block['title']) }}
                @endif
            </div>
            @isset($block['description'])
                <div class="text">{{ SlackMarkup::object($block['description']) }}</div>
            @endisset
            <a class="thumbnail" href="{{ SlackMarkup::safeUrl($block['video_url'] ?? null) ?? '#' }}" target="_blank" rel="noopener noreferrer" title="{{ $block['alt_text'] ?? '' }}">
                <img src="{{ $block['thumbnail_url'] ?? '' }}" alt="{{ $block['alt_text'] ?? '' }}">
            </a>
        </div>
        @break

    @case('file')
        <div class="block file">
            <span class="slack-icon" aria-hidden="true">📄</span>
            <div>
                <div class="title">{{ $block['external_id'] }}</div>
                <div class="muted">Remote file</div>
            </div>
        </div>
        @break

    @case('auth_provider')
        @php($isConnected = $block['is_connected'] ?? false)
        <div class="block provider">
            @if (isset($block['icon_url']))
                <img src="{{ $block['icon_url'] }}" alt="">
            @else
                <span class="avatar" style="background: #616061" aria-hidden="true">{{ Str::upper(Str::substr($block['name']['text'], 0, 1)) }}</span>
            @endif
            <div>
                <div class="title">{{ SlackMarkup::object($block['name']) }}</div>
                @if ($isConnected)
                    <div class="muted">{{ collect([$block['connected_identity']['text'] ?? 'Connected', $block['connected_context']['text'] ?? null])->filter()->implode(' · ') }}</div>
                @elseif (isset($block['description']))
                    <div class="muted">{{ SlackMarkup::object($block['description']) }}</div>
                @endif
            </div>
            @include('slack-mock::element', ['element' => Control::ofProvider($block)])
        </div>
        @break

    @default
        <div class="block unsupported">The mock cannot draw a “{{ $block['type'] ?? 'missing type' }}” block. Open Payload to read it.</div>
@endswitch
