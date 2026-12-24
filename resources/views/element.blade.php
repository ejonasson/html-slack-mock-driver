@php
    use Ejonasson\SlackMock\SlackMarkup;
    use Ejonasson\SlackMock\SlackUser;

    $url = SlackMarkup::safeUrl($element['url'] ?? null);
    $confirm = $element['confirm'] ?? null;
    $blockId = $block['block_id'] ?? '';
    $actionId = $element['action_id'] ?? null;
    $selected = $actionId === null ? null : $message['state'][$blockId][$actionId] ?? null;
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
            <a class="button {{ $element['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" @if ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</a>
        @else
            <button type="button" class="button {{ $element['style'] ?? '' }}" @if ($confirm) data-confirm @elseif ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</button>
        @endif
        @if ($confirm)
            <dialog>
                <h3>{{ SlackMarkup::object($confirm['title']) }}</h3>
                <div class="text">{{ SlackMarkup::object($confirm['text']) }}</div>
                <footer>
                    <button type="button" class="button" data-dismiss>{{ SlackMarkup::object($confirm['deny']) }}</button>
                    @if ($url)
                        <a class="button solid {{ $confirm['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" data-dismiss @if ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif>{{ SlackMarkup::object($confirm['confirm']) }}</a>
                    @else
                        <button type="button" class="button solid {{ $confirm['style'] ?? '' }}" data-dismiss @if ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif>{{ SlackMarkup::object($confirm['confirm']) }}</button>
                    @endif
                </footer>
            </dialog>
        @endif
        @break

    @case('static_select')
        <select class="select" @if ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif aria-label="{{ $element['placeholder']['text'] ?? 'Select an item' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>
            <option value="">{{ SlackMarkup::object($element['placeholder'] ?? ['type' => 'plain_text', 'text' => 'Select an item']) }}</option>
            @foreach ($element['options'] ?? [] as $option)
                <option value="{{ $option['value'] }}" @selected(($selected['selected_option']['value'] ?? $element['initial_option']['value'] ?? null) === $option['value'])>{{ SlackMarkup::object($option['text']) }}</option>
            @endforeach
        </select>
        @break

    @case('users_select')
        <select class="select" @if ($actionId) data-action="{{ $actionId }}" data-block="{{ $blockId }}" @endif aria-label="{{ $element['placeholder']['text'] ?? 'Select a user' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>
            <option value="">{{ SlackMarkup::object($element['placeholder'] ?? ['type' => 'plain_text', 'text' => 'Select a user']) }}</option>
            @php($selectedUser = $selected['selected_user'] ?? $element['initial_user'] ?? null)
            @foreach ($people->concat([$selectedUser])->filter()->unique() as $person)
                <option value="{{ $person }}" @selected($person === $selectedUser)>{{ '@'.SlackUser::name($person) }}</option>
            @endforeach
        </select>
        @break

    @default
        <div class="unsupported">The mock cannot draw a “{{ $element['type'] ?? 'missing type' }}” element. Open Payload to read it.</div>
@endswitch
