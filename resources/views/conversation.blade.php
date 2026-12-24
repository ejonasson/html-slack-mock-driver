@php
    $channels = $messages->groupBy('channel');
    $replies = $messages->filter(fn (array $message): bool => isset($message['payload']['thread_ts']))->groupBy('payload.thread_ts');
    $threads = $messages->filter(fn (array $message): bool => $replies->has($message['ts']));
    $latest = $messages->last();
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mock Slack conversation</title>
    <style>
        * { box-sizing: border-box; }
        [hidden] { display: none !important; }
        body { margin: 0; color: #1d1c1d; background: #fff; font: 15px/1.46668 Lato, "Helvetica Neue", Helvetica, Arial, sans-serif; }
        a { color: #1264a3; text-decoration: none; }
        a:hover { text-decoration: underline; }
        button, select { font: inherit; }
        h1, h2, h3, p { margin: 0; font-size: inherit; }

        .workspace { display: flex; min-height: 100vh; }
        .sidebar { flex: 0 0 220px; padding: 16px 8px; background: #3f0e40; color: #cfc3cf; }
        .sidebar h1 { padding: 0 8px 12px; color: #fff; font-size: 18px; font-weight: 900; }
        .sidebar p { padding: 12px 8px; font-size: 12px; }
        .sidebar button { display: block; width: 100%; padding: 4px 8px; border: 0; border-radius: 6px; background: none; color: inherit; text-align: left; cursor: pointer; overflow-wrap: anywhere; }
        .sidebar button:hover { background: #350d36; }
        .sidebar button[aria-current="true"] { background: #1164a3; color: #fff; }

        .channel { flex: 1 1 0; min-width: 0; }
        .thread { flex: 0 0 420px; min-width: 0; border-left: 1px solid #ddd; }
        .pane-header { display: flex; align-items: center; justify-content: space-between; height: 50px; padding: 0 20px; border-bottom: 1px solid #ddd; font-size: 18px; font-weight: 900; }
        .pane-header small { margin-left: 8px; color: #616061; font-size: 13px; font-weight: 400; }
        .pane-header button { border: 0; background: none; font-size: 20px; cursor: pointer; }
        .separator { display: flex; align-items: center; gap: 12px; margin: 12px 20px; color: #616061; font-size: 13px; }
        .separator::after, .separator.day::before { content: ""; flex: 1; border-top: 1px solid #ddd; }
        .separator.day span { padding: 2px 14px; border: 1px solid #ddd; border-radius: 24px; color: #1d1c1d; font-weight: 700; }

        .message { display: flex; gap: 8px; padding: 8px 20px; }
        .message:hover { background: #f8f8f8; }
        .avatar { display: flex; flex: 0 0 36px; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 6px; background: #e8e8e8; color: #fff; font-weight: 900; object-fit: cover; }
        .avatar.emoji { background: none; font-size: 30px; line-height: 1; }
        .message-main { flex: 1; min-width: 0; }
        .message-header { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 6px; }
        .message-header strong { font-weight: 900; }
        .app-badge { padding: 0 4px; border-radius: 2px; background: #e8e8e8; color: #616061; font-size: 10px; font-weight: 700; line-height: 15px; }
        .muted, .message time { color: #616061; font-size: 12px; }
        .text { overflow-wrap: anywhere; white-space: pre-wrap; }
        .payload { margin-left: auto; font-size: 12px; }
        .payload[open] { flex-basis: 100%; }
        .payload summary { color: #868686; cursor: pointer; text-align: right; }
        .payload pre { max-height: 320px; overflow: auto; }
        .ephemeral { margin-bottom: 2px; }
        .reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 4px; }
        .reaction { display: inline-flex; align-items: center; gap: 4px; padding: 0 6px; border: 1px solid #e8e8e8; border-radius: 12px; background: #f8f8f8; font-size: 15px; line-height: 22px; }
        .reaction > span { color: #616061; font-size: 11px; font-weight: 700; }
        .open-thread { margin-top: 4px; padding: 4px 8px; border: 1px solid transparent; border-radius: 6px; background: none; color: #1264a3; font-size: 13px; font-weight: 700; cursor: pointer; }
        .open-thread:hover { border-color: #ddd; background: #fff; }

        pre { margin: 4px 0; padding: 8px; border: 1px solid #ddd; border-radius: 4px; background: #f8f8f8; font: 12px/1.5 Monaco, Menlo, Consolas, monospace; overflow-wrap: anywhere; white-space: pre-wrap; }
        code { padding: 2px 3px 1px; border: 1px solid #ddd; border-radius: 3px; background: #f8f8f8; color: #c01343; font: 12px/1.5 Monaco, Menlo, Consolas, monospace; }
        blockquote { margin: 0; padding-left: 12px; border-left: 4px solid #ddd; }
        .mention { padding: 0 2px 1px; border-radius: 3px; background: #e8f5fa; color: #1264a3; }

        .block { max-width: 600px; margin: 8px 0; }
        .block-header { font-size: 18px; font-weight: 900; }
        .block-divider { height: 0; margin: 16px 0; border: 0; border-top: 1px solid #ddd; }
        .block-context, .block-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
        .block-context { gap: 4px 8px; color: #616061; font-size: 13px; }
        .block-context img { width: 20px; height: 20px; border-radius: 2px; object-fit: cover; }
        .block-section { display: flex; align-items: flex-start; gap: 16px; }
        .block-section > div { flex: 1; min-width: 0; }
        .block-section > img { width: 88px; height: 88px; border-radius: 4px; object-fit: cover; }
        .fields { display: grid; grid-template-columns: 1fr 1fr; gap: 8px 16px; }
        .text + .fields { margin-top: 8px; }
        .block-image img, .attachment-image { display: block; max-width: min(360px, 100%); min-height: 40px; border-radius: 8px; background: #f8f8f8; }
        .unsupported { padding: 8px 12px; border: 1px dashed #e01e5a; border-radius: 4px; color: #b0103f; font-size: 13px; }

        .button { display: inline-block; max-width: 100%; padding: 3px 12px 4px; border: 1px solid #bbbabb; border-radius: 8px; background: #fff; color: #1d1c1d; font-size: 13px; font-weight: 700; cursor: pointer; }
        .button:hover { background: #f8f8f8; text-decoration: none; }
        .button.primary { border-color: #007a5a; color: #007a5a; }
        .button.danger { border-color: #e01e5a; color: #e01e5a; }
        .button.solid { border-color: #007a5a; background: #007a5a; color: #fff; }
        .button.solid.danger { border-color: #e01e5a; background: #e01e5a; color: #fff; }
        .select { max-width: 220px; padding: 4px 8px; border: 1px solid #bbbabb; border-radius: 8px; background: #fff; color: #1d1c1d; font-size: 13px; }
        dialog { width: 440px; max-width: calc(100vw - 32px); padding: 24px; border: 0; border-radius: 8px; box-shadow: 0 18px 48px rgb(0 0 0 / 35%); }
        dialog::backdrop { background: rgb(0 0 0 / 50%); }
        dialog h3 { margin-bottom: 12px; font-size: 20px; font-weight: 900; }
        dialog footer { display: flex; justify-content: flex-end; gap: 12px; margin-top: 24px; }

        .attachment { display: flex; gap: 12px; max-width: 600px; margin: 6px 0; }
        .attachment::before { content: ""; flex: 0 0 4px; border-radius: 8px; background: var(--bar, #ddd); }
        .attachment > div { flex: 1; min-width: 0; }
        .attachment > img { width: 75px; height: 75px; object-fit: cover; }
        .attachment .title { font-weight: 700; }
        .attachment .fields > * { grid-column: 1 / -1; }
        .attachment .fields > .short { grid-column: auto; }
        .attachment .small-image { width: 16px; height: 16px; border-radius: 2px; vertical-align: middle; }

        @media (max-width: 900px) {
            .workspace { display: block; }
            .thread { border-top: 8px solid #f0f0f0; border-left: 0; }
        }
    </style>
</head>
<body>
<div class="workspace" data-channel="{{ $latest['channel'] }}" data-thread="{{ $latest['payload']['thread_ts'] ?? '' }}">
    <nav class="sidebar" aria-label="Channels">
        <h1>Mock Slack</h1>
        @foreach ($channels->keys() as $channel)
            <button type="button" data-open-channel="{{ $channel }}"># {{ $channel }}</button>
        @endforeach
        <p>Nothing here was sent to Slack. Times are {{ config('app.timezone') }}.</p>
    </nav>

    @foreach ($channels as $channel => $channelMessages)
        <main class="channel" data-channel-pane="{{ $channel }}">
            <h2 class="pane-header"># {{ $channel }}</h2>
            @php($day = null)
            @foreach ($channelMessages as $message)
                @continue(isset($message['payload']['thread_ts']) && ! ($message['payload']['reply_broadcast'] ?? false))
                @php($date = \Illuminate\Support\Carbon::createFromTimestamp((int) $message['ts'], config('app.timezone')))
                @if ($day !== $date->toDateString())
                    @php($day = $date->toDateString())
                    <div class="separator day"><span>{{ $date->format('l, F jS') }}</span></div>
                @endif
                @include('slack-mock::message', [
                    'replies' => $replies->get($message['ts']),
                    'broadcastFrom' => isset($message['payload']['thread_ts']) ? $message['payload']['thread_ts'] : null,
                    'broadcastTo' => null,
                ])
            @endforeach
        </main>
    @endforeach

    @foreach ($threads as $parent)
        <aside class="thread" data-thread-pane="{{ $parent['ts'] }}" data-thread-channel="{{ $parent['channel'] }}" aria-label="Thread">
            <h2 class="pane-header">
                <span>Thread<small># {{ $parent['channel'] }}</small></span>
                <button type="button" data-close-thread aria-label="Close thread">&times;</button>
            </h2>
            @include('slack-mock::message', ['message' => $parent, 'replies' => null, 'broadcastFrom' => null, 'broadcastTo' => null])
            @php($replyCount = $replies[$parent['ts']]->reject(fn (array $reply): bool => $reply['ephemeral'] ?? false)->count())
            <div class="separator">{{ $replyCount > 0 ? $replyCount.' '.Str::plural('reply', $replyCount) : '' }}</div>
            @foreach ($replies[$parent['ts']] as $reply)
                @include('slack-mock::message', [
                    'message' => $reply,
                    'replies' => null,
                    'broadcastFrom' => null,
                    'broadcastTo' => ($reply['payload']['reply_broadcast'] ?? false) ? $reply['channel'] : null,
                ])
            @endforeach
        </aside>
    @endforeach
</div>
<script>
    const workspace = document.querySelector('.workspace')
    const show = (channel, thread) => {
        document.querySelectorAll('[data-channel-pane]').forEach(pane => pane.hidden = pane.dataset.channelPane !== channel)
        document.querySelectorAll('[data-thread-pane]').forEach(pane => pane.hidden = pane.dataset.threadPane !== thread)
        document.querySelectorAll('[data-open-channel]').forEach(button => button.setAttribute('aria-current', button.dataset.openChannel === channel))
    }
    const showFromHash = () => {
        const target = decodeURIComponent(location.hash.slice(1))
        const thread = [...document.querySelectorAll('[data-thread-pane]')].find(pane => pane.dataset.threadPane === target)
        const channel = [...document.querySelectorAll('[data-channel-pane]')].find(pane => pane.dataset.channelPane === target)

        if (thread) return show(thread.dataset.threadChannel, target)
        if (channel) return show(target, null)
        show(workspace.dataset.channel, workspace.dataset.thread)
    }

    document.addEventListener('click', event => {
        const target = event.target.closest('button')
        if (! target) return
        if (target.dataset.openChannel) show(target.dataset.openChannel, null)
        if (target.dataset.openThread) show(target.dataset.openThreadChannel, target.dataset.openThread)
        if ('closeThread' in target.dataset) document.querySelectorAll('[data-thread-pane]').forEach(pane => pane.hidden = true)
        if ('confirm' in target.dataset) target.nextElementSibling.showModal()
        if ('dismiss' in target.dataset) target.closest('dialog').close()
    })
    addEventListener('hashchange', showFromHash)
    showFromHash()
</script>
</body>
</html>
