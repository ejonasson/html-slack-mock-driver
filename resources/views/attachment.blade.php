@php
    use Ejonasson\SlackMock\SlackMarkup;

    // Links work in every attachment, but Slack applies *bold* and the like only where mrkdwn_in says so.
    $markup = fn (?string $text, string $field) => SlackMarkup::render((string) $text, markdown: in_array($field, $attachment['mrkdwn_in'] ?? [], true), autoLink: $autoLink);
    $color = ['good' => '#2eb67d', 'warning' => '#ecb22e', 'danger' => '#e01e5a'][$attachment['color'] ?? ''] ?? $attachment['color'] ?? '#ddd';
    $color = preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $color, $hex) === 1 ? '#'.$hex[1] : '#ddd';
    $titleUrl = SlackMarkup::safeUrl($attachment['title_link'] ?? null);
    $authorUrl = SlackMarkup::safeUrl($attachment['author_link'] ?? null);
    $isEmpty = collect($attachment)->only(['author_name', 'title', 'text', 'pretext', 'fields', 'blocks', 'actions', 'image_url', 'thumb_url', 'footer'])->filter()->isEmpty();
@endphp
@if (filled($attachment['pretext'] ?? null))
    <div class="text">{{ $markup($attachment['pretext'], 'pretext') }}</div>
@endif
<div class="attachment" style="--bar: {{ $color }}">
    <div>
        @if (filled($attachment['author_name'] ?? null))
            <div class="muted">
                @if (filled($attachment['author_icon'] ?? null))
                    <img class="small-image" src="{{ $attachment['author_icon'] }}" alt="">
                @endif
                @if ($authorUrl)
                    <a href="{{ $authorUrl }}" target="_blank" rel="noopener noreferrer">{{ $attachment['author_name'] }}</a>
                @else
                    {{ $attachment['author_name'] }}
                @endif
            </div>
        @endif

        @if (filled($attachment['title'] ?? null))
            <div class="title">
                @if ($titleUrl)
                    <a href="{{ $titleUrl }}" target="_blank" rel="noopener noreferrer">{{ SlackMarkup::render($attachment['title'], markdown: false, autoLink: false) }}</a>
                @else
                    {{ SlackMarkup::render($attachment['title'], markdown: false, autoLink: false) }}
                @endif
            </div>
        @endif

        @if (filled($attachment['text'] ?? null) || $isEmpty)
            <div class="text">{{ $markup($attachment['text'] ?? $attachment['fallback'] ?? '', 'text') }}</div>
        @endif

        @foreach ($attachment['blocks'] ?? [] as $block)
            @include('slack-mock::block')
        @endforeach

        @if (filled($attachment['fields'] ?? null))
            <div class="fields">
                @foreach ($attachment['fields'] as $field)
                    <div @class(['short' => $field['short'] ?? false])>
                        <div class="title">{{ SlackMarkup::render((string) $field['title'], markdown: false, autoLink: false) }}</div>
                        <div class="text">{{ $markup((string) $field['value'], 'fields') }}</div>
                    </div>
                @endforeach
            </div>
        @endif

        @if (filled($attachment['image_url'] ?? null))
            <img class="attachment-image" src="{{ $attachment['image_url'] }}" alt="{{ $attachment['fallback'] ?? 'Attached image' }}">
        @endif

        @if (filled($attachment['actions'] ?? null))
            <div class="block block-actions">
                @foreach ($attachment['actions'] as $action)
                    @include('slack-mock::element', ['element' => [...$action, 'text' => ['type' => 'plain_text', 'text' => $action['text']]]])
                @endforeach
            </div>
        @endif

        @if (filled($attachment['footer'] ?? null) || filled($attachment['ts'] ?? null))
            <div class="muted">
                @if (filled($attachment['footer_icon'] ?? null))
                    <img class="small-image" src="{{ $attachment['footer_icon'] }}" alt="">
                @endif
                {{ collect([
                    $attachment['footer'] ?? null,
                    filled($attachment['ts'] ?? null) ? \Illuminate\Support\Carbon::createFromTimestamp((int) $attachment['ts'], config('app.timezone'))->format('M jS, Y g:i A') : null,
                ])->filter()->implode(' | ') }}
            </div>
        @endif
    </div>
    @if (filled($attachment['thumb_url'] ?? null))
        <img src="{{ $attachment['thumb_url'] }}" alt="">
    @endif
</div>
