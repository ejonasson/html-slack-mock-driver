@php
    use Ejonasson\SlackMock\Control;
    use Ejonasson\SlackMock\SlackMarkup;
    use Ejonasson\SlackMock\SlackUser;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\HtmlString;

    $url = SlackMarkup::safeUrl($element['url'] ?? null);
    $confirm = $element['confirm'] ?? null;
    $control = new Control($element, $block ?? []);
    $blockId = $control->blockId;
    $actionId = $control->actionId;
    $type = $control->type;
    $value = $control->hasState() ? $control->value($state ?? []) : null;
    $label = $control->label();

    // The page's script reads a field by these, and sends the app a click for one with data-action.
    $field = new HtmlString(collect(['data-block' => $blockId, 'data-field' => $actionId, 'data-action' => $control->dispatches() ? $actionId : null, 'aria-label' => $label])
        ->filter(fn (?string $attribute): bool => filled($attribute))
        ->map(fn (string $attribute, string $name): string => $name.'="'.e($attribute).'"')
        ->implode(' '));

    // What a menu offers, as groups of value => text.
    $isPeople = str_contains($type, 'users_select');
    $isChannels = str_contains($type, 'channels_select');
    $chosen = array_map(fn (mixed $one): mixed => $one['value'] ?? $one, $control->isMultiple() ? $value ?? [] : array_filter([$value]));
    $ids = collect()
        ->concat($isChannels ? [] : $people ?? [])
        ->concat($isPeople ? [] : $channelNames ?? [])
        ->concat($isPeople || $isChannels || str_contains($type, 'conversations_select') ? $chosen : [])
        ->unique()
        ->mapWithKeys(fn (string $id): array => [$id => $isChannels || ($channelNames ?? collect())->contains($id) ? "#{$id}" : '@'.SlackUser::name($id)]);
    $groups = match (true) {
        isset($element['option_groups']) => $element['option_groups'],
        isset($element['options']) => [['options' => $element['options']]],
        default => [['options' => $ids->map(fn (string $text, string $id): array => ['value' => $id, 'text' => ['type' => 'plain_text', 'text' => $text]])->values()->all()]],
    };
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
    @case('users_select')
    @case('channels_select')
    @case('conversations_select')
        <select class="select" {{ $field }} @if ($element['focus_on_load'] ?? false) autofocus @endif>
            <option value="">{{ SlackMarkup::object($element['placeholder'] ?? ['type' => 'plain_text', 'text' => $isPeople ? 'Select a user' : 'Select an item']) }}</option>
            @foreach ($groups as $group)
                @isset($group['label'])
                    <optgroup label="{{ $group['label']['text'] }}">
                @endisset
                @foreach ($group['options'] as $option)
                    <option value="{{ $option['value'] }}" @selected(in_array($option['value'], $chosen, true))>{{ SlackMarkup::object($option['text']) }}</option>
                @endforeach
                @isset($group['label'])
                    </optgroup>
                @endisset
            @endforeach
        </select>
        @break

    @case('radio_buttons')
    @case('checkboxes')
    @case('multi_static_select')
    @case('multi_users_select')
    @case('multi_channels_select')
    @case('multi_conversations_select')
        <div @class(['choices', 'menu' => str_starts_with($type, 'multi_')]) role="{{ $type === 'radio_buttons' ? 'radiogroup' : 'group' }}" {{ $field }}>
            @foreach ($groups as $group)
                @isset($group['label'])
                    <div class="muted">{{ SlackMarkup::object($group['label']) }}</div>
                @endisset
                @foreach ($group['options'] as $option)
                    <label>
                        <input type="{{ $type === 'radio_buttons' ? 'radio' : 'checkbox' }}" name="{{ $blockId.'/'.$actionId }}" value="{{ $option['value'] }}" @checked(in_array($option['value'], $chosen, true))>
                        <span>
                            {{ SlackMarkup::object($option['text']) }}
                            @isset($option['description'])
                                <span class="muted">{{ SlackMarkup::object($option['description']) }}</span>
                            @endisset
                        </span>
                    </label>
                @endforeach
            @endforeach
        </div>
        @break

    @case('plain_text_input')
        @if ($element['multiline'] ?? false)
            {{-- HTML drops the first line break inside a textarea. --}}
            <textarea class="input" rows="4" {{ $field }} placeholder="{{ $element['placeholder']['text'] ?? '' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>{{ "\n".$value }}</textarea>
            @break
        @endif
    @case('email_text_input')
    @case('url_text_input')
    @case('number_input')
        <input class="input" type="text" inputmode="{{ ['email_text_input' => 'email', 'url_text_input' => 'url', 'number_input' => 'decimal'][$type] ?? 'text' }}" {{ $field }} value="{{ $value }}" placeholder="{{ $element['placeholder']['text'] ?? '' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>
        @break

    @case('datepicker')
        <input class="input short" type="date" {{ $field }} value="{{ $value }}">
        @break

    @case('timepicker')
        <input class="input short" type="time" {{ $field }} value="{{ $value }}">
        @break

    @case('datetimepicker')
        <input class="input short" type="datetime-local" {{ $field }} value="{{ $value === null ? '' : Carbon::createFromTimestamp((int) $value, config('app.timezone'))->format('Y-m-d\TH:i') }}">
        @break

    @default
        <div class="unsupported">The mock cannot draw a “{{ $element['type'] ?? 'missing type' }}” element. Open Payload to read it.</div>
@endswitch
