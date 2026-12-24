@use(Ejonasson\SlackMock\SlackMarkup)
@if (($icon['type'] ?? null) === 'icon')
    <span class="slack-icon" role="img" aria-label="{{ $icon['name'] }}">{{ SlackMarkup::icon($icon['name']) ?? $icon['name'] }}</span>
@elseif ($icon !== null)
    @include('slack-mock::image', ['image' => $icon])
@endif
