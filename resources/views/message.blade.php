@php
    use Ejonasson\SlackMock\SlackMarkup;
    use Ejonasson\SlackMock\SlackUser;

    // Slack keeps a deleted message only as a placeholder above its replies.
    $payload = isset($message['deleted']) ? ['text' => '_This message was deleted._'] : $message['payload'];
    $isApp = $message['user'] === null;
    $name = $message['user'] ?? $payload['username'] ?? config('app.name');
    $sentAt = \Illuminate\Support\Carbon::createFromTimestamp((int) $message['ts'], config('app.timezone'));
    $emoji = isset($payload['icon_emoji']) ? SlackMarkup::emoji($payload['icon_emoji']) : null;
    $autoLink = ($payload['parse'] ?? null) !== 'none';
    $blocks = $payload['blocks'] ?? [];
    $state = $message['state'] ?? [];
    $reactions = isset($message['deleted']) ? [] : $message['reactions'] ?? [];
    // Slack leaves ephemeral messages out of a thread's reply count.
    $replyCount = $replies?->reject(fn (array $reply): bool => isset($reply['visible_to']))->count();
@endphp
<article class="message" data-ts="{{ $message['ts'] }}">
    @if (isset($payload['icon_url']))
        <img class="avatar" src="{{ $payload['icon_url'] }}" alt="">
    @elseif ($emoji !== null)
        <span class="avatar emoji" aria-hidden="true">{{ $emoji }}</span>
    @else
        <span class="avatar" style="background: hsl({{ crc32($name) % 360 }} 45% 40%)" aria-hidden="true">{{ Str::upper(Str::substr($name, 0, 1)) }}</span>
    @endif
    <div class="message-main">
        <header class="message-header">
            <strong>{{ $name }}</strong>
            @if ($isApp)
                <span class="app-badge">APP</span>
            @endif
            <time datetime="{{ $sentAt->toIso8601String() }}">{{ $sentAt->format('g:i A') }}</time>
            <details class="payload">
                <summary>Payload</summary>
                <pre>{{ json_encode(['ts' => $message['ts'], ...$payload], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
            </details>
        </header>

        @isset($message['visible_to'])
            <div class="muted ephemeral"><span aria-hidden="true">👁</span> Only visible to {{ SlackMarkup::render('<@'.SlackUser::id($message['visible_to']).'>') }}</div>
        @endisset

        @if ($broadcastFrom)
            <div class="muted">replied to a thread</div>
        @endif

        {{-- With blocks, Slack uses the text only as the notification preview. --}}
        @if ($blocks === [] && filled($payload['text'] ?? null))
            <div class="text">{{ SlackMarkup::render($payload['text'], markdown: $payload['mrkdwn'] ?? true, autoLink: $autoLink) }}</div>
        @endif

        @foreach ($blocks as $block)
            @include('slack-mock::block')
        @endforeach

        @foreach ($payload['attachments'] ?? [] as $attachment)
            @include('slack-mock::attachment')
        @endforeach

        @if ($reactions !== [])
            <div class="reactions">
                @foreach ($reactions as $reaction)
                    <span class="reaction" title=":{{ $reaction }}:">{{ SlackMarkup::emoji($reaction) ?? ":{$reaction}:" }} <span>1</span></span>
                @endforeach
            </div>
        @endif

        @if ($broadcastTo)
            <div class="muted">Also sent to # {{ $broadcastTo }}</div>
        @endif

        @if ($replies || $broadcastFrom)
            <button type="button" class="open-thread" data-open-thread="{{ $broadcastFrom ?? $message['ts'] }}" data-open-thread-channel="{{ $message['channel'] }}">
                {{ $broadcastFrom || $replyCount === 0 ? 'View thread' : $replyCount.' '.Str::plural('reply', $replyCount) }}
            </button>
        @endif
    </div>
</article>
