@use(Ejonasson\SlackMock\SlackMarkup)
@php
    // Slack puts the primary button last, and moves a danger button to the far left only beside two others.
    $actions = collect($block['actions'] ?? [])->sortBy(fn (array $action): int => ['danger' => 0, 'primary' => 2][$action['style'] ?? ''] ?? 1)->values();
@endphp
<div class="block card">
    @isset($block['hero_image'])
        <div class="hero">@include('slack-mock::image', ['image' => $block['hero_image']])</div>
    @endisset
    <div class="card-body">
        @if (isset($block['title']) || isset($block['subtitle']))
            <div class="heading">
                @include('slack-mock::icon', ['icon' => $block['icon'] ?? $block['slack_icon'] ?? null])
                <div>
                    @isset($block['title'])
                        <div class="text title">{{ SlackMarkup::object($block['title']) }}</div>
                    @endisset
                    @isset($block['subtitle'])
                        <div class="text muted">{{ SlackMarkup::object($block['subtitle']) }}</div>
                    @endisset
                </div>
            </div>
        @endif
        @isset($block['body'])
            <div class="text">{{ SlackMarkup::object($block['body']) }}</div>
        @endisset
        @isset($block['subtext'])
            <div class="text muted">{{ SlackMarkup::object($block['subtext']) }}</div>
        @endisset
        @if ($actions->isNotEmpty())
            <div @class(['card-actions', 'split' => $actions->count() === 3 && ($actions[0]['style'] ?? '') === 'danger'])>
                @foreach ($actions as $element)
                    @include('slack-mock::element')
                @endforeach
            </div>
        @endif
    </div>
</div>
