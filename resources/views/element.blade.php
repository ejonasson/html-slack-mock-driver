@php
    use Shelterluv\SlackMock\SlackMarkup;

    $url = SlackMarkup::safeUrl($element['url'] ?? null);
    $confirm = $element['confirm'] ?? null;
@endphp
@switch($element['type'] ?? null)
    @case('mrkdwn')
    @case('plain_text')
        <span class="text">{{ SlackMarkup::object($element) }}</span>
        @break

    @case('image')
        <img src="{{ $element['image_url'] ?? '' }}" alt="{{ $element['alt_text'] }}">
        @break

    @case('button')
        @if ($url && ! $confirm)
            <a class="button {{ $element['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</a>
        @else
            <button type="button" class="button {{ $element['style'] ?? '' }}" @if ($confirm) data-confirm @endif @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</button>
        @endif
        @if ($confirm)
            <dialog>
                <h3>{{ SlackMarkup::object($confirm['title']) }}</h3>
                <div class="text">{{ SlackMarkup::object($confirm['text']) }}</div>
                <footer>
                    <button type="button" class="button" data-dismiss>{{ SlackMarkup::object($confirm['deny']) }}</button>
                    @if ($url)
                        <a class="button solid {{ $confirm['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ SlackMarkup::object($confirm['confirm']) }}</a>
                    @else
                        <button type="button" class="button solid {{ $confirm['style'] ?? '' }}" data-dismiss>{{ SlackMarkup::object($confirm['confirm']) }}</button>
                    @endif
                </footer>
            </dialog>
        @endif
        @break

    @case('static_select')
        <select class="select" aria-label="{{ $element['placeholder']['text'] ?? 'Select an item' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>
            <option value="">{{ SlackMarkup::object($element['placeholder'] ?? ['type' => 'plain_text', 'text' => 'Select an item']) }}</option>
            @foreach ($element['options'] ?? [] as $option)
                <option value="{{ $option['value'] }}" @selected(($element['initial_option']['value'] ?? null) === $option['value'])>{{ SlackMarkup::object($option['text']) }}</option>
            @endforeach
        </select>
        @break

    @case('users_select')
        <select class="select" aria-label="{{ $element['placeholder']['text'] ?? 'Select a user' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>
            <option value="">{{ SlackMarkup::object($element['placeholder'] ?? ['type' => 'plain_text', 'text' => 'Select a user']) }}</option>
            @isset($element['initial_user'])
                <option value="{{ $element['initial_user'] }}" selected>{{ '@'.$element['initial_user'] }}</option>
            @endisset
        </select>
        @break

    @default
        <div class="unsupported">The mock cannot draw a “{{ $element['type'] ?? 'missing type' }}” element. Open Payload to read it.</div>
@endswitch
