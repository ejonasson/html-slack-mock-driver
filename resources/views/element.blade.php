@php
    use Ejonasson\SlackMock\Control;
    use Ejonasson\SlackMock\RichText;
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
    $isDisabled = $control->isDisabled();

    // The page's script reads a field by these, and sends the app a click for one with data-action.
    $field = new HtmlString(collect(['data-block' => $blockId, 'data-field' => $isDisabled ? null : $actionId, 'data-action' => $control->dispatches() ? $actionId : null, 'aria-label' => $label])
        ->filter(fn (?string $attribute): bool => filled($attribute))
        ->map(fn (string $attribute, string $name): string => $name.'="'.e($attribute).'"')
        ->implode(' '));
    $click = new HtmlString($actionId === '' ? '' : 'data-action="'.e($actionId).'" data-block="'.e($blockId).'"');

    // What a menu offers, as groups of value => text.
    $isPeople = str_contains($type, 'users_select');
    $isChannels = str_contains($type, 'channels_select');
    $chosen = array_map(fn (mixed $one): mixed => $one['value'] ?? $one['id'] ?? $one, $control->isMultiple() ? $value ?? [] : array_filter([$value]));
    $ids = collect()
        ->concat($isChannels ? [] : $people ?? [])
        ->concat($isPeople ? [] : $channelNames ?? [])
        ->concat($isPeople || $isChannels || str_contains($type, 'conversations_select') ? $chosen : [])
        ->unique()
        ->mapWithKeys(fn (string $id): array => [$id => $isChannels || ($channelNames ?? collect())->contains($id) ? "#{$id}" : '@'.SlackUser::name($id)]);
    $groups = match (true) {
        $control->isExternal() => [['options' => $control->isMultiple() ? $value : array_filter([$value])]],
        $type === 'file_input' => [['options' => array_map(fn (array $file): array => ['value' => $file['id'], 'text' => ['type' => 'plain_text', 'text' => $file['name'], 'emoji' => false]], $value)]],
        isset($element['option_groups']) => $element['option_groups'],
        isset($element['options']) => [['options' => $element['options']]],
        default => [['options' => $ids->map(fn (string $text, string $id): array => ['value' => $id, 'text' => ['type' => 'plain_text', 'text' => $text]])->values()->all()]],
    };
@endphp
@if ($isDisabled)
    <fieldset class="disabled" disabled title="{{ $element['disabled_reason']['text'] ?? '' }}">
@endif
@switch($element['type'] ?? null)
    @case('mrkdwn')
    @case('plain_text')
        <span class="text">{{ SlackMarkup::object($element) }}</span>
        @break

    @case('image')
        @include('slack-mock::image', ['image' => $element])
        @break

    @case('button')
    @case('workflow_button')
        @if ($url && ! $confirm)
            <a class="button {{ $element['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" {{ $click }} @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</a>
        @else
            <button type="button" class="button {{ $element['style'] ?? '' }}" @if ($confirm) data-confirm @else {{ $click }} @endif @isset($element['accessibility_label']) aria-label="{{ $element['accessibility_label'] }}" @endisset>{{ SlackMarkup::object($element['text']) }}</button>
        @endif
        @if ($confirm)
            @include('slack-mock::confirm', ['confirmed' => $click])
        @endif
        @break

    @case('icon_button')
        <button type="button" class="button icon" title="{{ $label }}" aria-label="{{ $element['accessibility_label'] ?? $label }}" @if ($confirm) data-confirm @else {{ $click }} @endif>{{ SlackMarkup::icon($element['icon']) ?? $element['icon'] }}</button>
        @if ($confirm)
            @include('slack-mock::confirm', ['confirmed' => $click])
        @endif
        @break

    @case('feedback_buttons')
        @foreach (['positive_button' => 'thumbs-up', 'negative_button' => 'thumbs-down'] as $side => $icon)
            <button type="button" class="button icon" title="{{ $element[$side]['text']['text'] }}" aria-label="{{ $element[$side]['accessibility_label'] ?? $element[$side]['text']['text'] }}" data-value="{{ $element[$side]['value'] }}" {{ $click }}>{{ SlackMarkup::icon($icon) }}</button>
        @endforeach
        @break

    @case('overflow')
        <details class="overflow">
            <summary class="button" aria-label="More actions">⋯</summary>
            <div>
                @foreach ($element['options'] as $option)
                    @php($optionUrl = SlackMarkup::safeUrl($option['url'] ?? null))
                    @if ($optionUrl)
                        <a href="{{ $optionUrl }}" target="_blank" rel="noopener noreferrer" data-value="{{ $option['value'] }}" {{ $click }}>{{ SlackMarkup::object($option['text']) }}</a>
                    @else
                        <button type="button" data-value="{{ $option['value'] }}" {{ $click }}>{{ SlackMarkup::object($option['text']) }}</button>
                    @endif
                @endforeach
            </div>
        </details>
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

    @case('external_select')
    @case('multi_external_select')
    @case('file_input')
    @case('radio_buttons')
    @case('checkboxes')
    @case('multi_static_select')
    @case('multi_users_select')
    @case('multi_channels_select')
    @case('multi_conversations_select')
        @php($inputType = $control->isMultiple() ? 'checkbox' : 'radio')
        <div @class(['choices', 'menu' => str_starts_with($type, 'multi_') || $control->isExternal(), 'loaded' => $control->isExternal() || $type === 'file_input']) role="{{ $type === 'radio_buttons' ? 'radiogroup' : 'group' }}" {{ $field }} data-input="{{ $inputType }}" @if ($control->isExternal()) data-least="{{ $element['min_query_length'] ?? 3 }}" @endif>
            @if ($control->isExternal())
                <input type="search" class="input" data-search placeholder="{{ $element['placeholder']['text'] ?? 'Search' }}" aria-label="Search {{ $label }}" autocomplete="off" @disabled(! $live)>
            @elseif ($type === 'file_input')
                <input type="file" data-upload aria-label="{{ $label }}" accept="{{ collect($element['filetypes'] ?? [])->map(fn (string $extension): string => ".{$extension}")->implode(',') }}" @if (($element['max_files'] ?? 10) > 1) multiple @endif @disabled(! $live)>
            @endif
            @foreach ($groups as $group)
                @isset($group['label'])
                    <div class="muted">{{ SlackMarkup::object($group['label']) }}</div>
                @endisset
                @foreach ($group['options'] as $option)
                    <label>
                        <input type="{{ $inputType }}" name="{{ $blockId.'/'.$actionId }}" value="{{ $option['value'] }}" @checked(in_array($option['value'], $chosen, true))>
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

    @case('rich_text_input')
        <textarea class="input" rows="{{ $element['min_lines'] ?? 4 }}" {{ $field }} placeholder="{{ $element['placeholder']['text'] ?? '' }}" @if ($element['focus_on_load'] ?? false) autofocus @endif>{{ "\n".($value === null ? '' : RichText::text($value)) }}</textarea>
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
{{-- A button carries its own dialog. For a menu, the page sends the choice once it is confirmed. --}}
@if ($confirm && $control->takesValue() && $control->dispatches())
    @include('slack-mock::confirm', ['url' => null, 'confirmed' => new HtmlString('data-confirmed')])
@endif
@if ($isDisabled)
    </fieldset>
@endif
