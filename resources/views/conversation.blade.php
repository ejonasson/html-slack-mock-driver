@php
    use Ejonasson\SlackMock\SlackUser;

    $people = $messages->pluck('user')->push($modal['user'] ?? null)->filter()->unique()->map(SlackUser::id(...))->values();
    $replies = $messages->filter(fn (array $message): bool => isset($message['payload']['thread_ts']))->reject(fn (array $message): bool => isset($message['deleted']))->groupBy('payload.thread_ts');
    $messages = $messages->reject(fn (array $message): bool => isset($message['deleted']) && ! $replies->has($message['ts']));
    $channels = $messages->groupBy('channel');
    // Someone can type the first message or command on the page.
    $channels = $live && $channels->isEmpty() ? collect([$home => collect()]) : $channels;
    $channelNames = $channels->keys();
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
        button, select, input, textarea { font: inherit; }
        h1, h2, h3, p { margin: 0; font-size: inherit; }

        .workspace { display: flex; min-height: 100vh; }
        .sidebar { flex: 0 0 220px; padding: 16px 8px; background: #3f0e40; color: #cfc3cf; }
        .sidebar h1 { padding: 0 8px 12px; color: #fff; font-size: 18px; font-weight: 900; }
        .sidebar p { padding: 12px 8px; font-size: 12px; }
        .sidebar button { display: block; width: 100%; padding: 4px 8px; border: 0; border-radius: 6px; background: none; color: inherit; text-align: left; cursor: pointer; overflow-wrap: anywhere; }
        .sidebar button:hover { background: #350d36; }
        .sidebar button[aria-current="true"] { background: #1164a3; color: #fff; }

        .channel { display: flex; flex: 1 1 0; flex-direction: column; min-width: 0; }
        .thread { flex: 0 0 420px; min-width: 0; border-left: 1px solid #ddd; }
        .pane-header { display: flex; align-items: center; justify-content: space-between; flex: 0 0 50px; height: 50px; padding: 0 20px; border-bottom: 1px solid #ddd; font-size: 18px; font-weight: 900; }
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
        .input { display: block; width: 100%; padding: 7px 12px; border: 1px solid #868686; border-radius: 8px; background: #fff; color: #1d1c1d; }
        .input.short { width: auto; }
        textarea.input { resize: vertical; }
        .choices { display: grid; gap: 6px; }
        .choices.menu { width: 100%; max-height: 160px; overflow: auto; padding: 8px 12px; border: 1px solid #868686; border-radius: 8px; }
        .choices label { display: flex; align-items: baseline; gap: 8px; cursor: pointer; }
        .choices .muted { display: block; }
        .choices input { accent-color: #1264a3; }
        .block-input { margin: 16px 0; }
        .block-input .label { margin-bottom: 6px; font-weight: 700; }
        .block-input .label .muted { font-weight: 400; }
        .block-input > .muted { margin-top: 4px; }
        .block-input .select { max-width: 100%; padding: 7px 12px; border-color: #868686; font-size: inherit; }
        .block-input:has(.field-error) :is(.input, .select, .menu) { border-color: #e01e5a; box-shadow: 0 0 0 1px #e01e5a; }
        .field-error { margin-top: 4px; color: #b0103f; font-size: 13px; }
        [data-busy] { opacity: .5; pointer-events: none; }
        .act-as { display: block; padding: 12px 8px 0; font-size: 12px; }
        .act-as input { width: 100%; margin-top: 4px; padding: 4px 8px; border: 1px solid #8d6a8e; border-radius: 6px; background: #350d36; color: #fff; font: inherit; }
        .notice { position: fixed; bottom: 12px; left: 50%; max-width: min(560px, calc(100vw - 32px)); padding: 10px 16px; border-radius: 8px; background: #b0103f; color: #fff; font-size: 13px; overflow-wrap: anywhere; transform: translateX(-50%); margin: 0; border: 0; inset-block-start: auto; }
        dialog { width: 440px; max-width: calc(100vw - 32px); padding: 24px; border: 0; border-radius: 8px; box-shadow: 0 18px 48px rgb(0 0 0 / 35%); }
        dialog::backdrop { background: rgb(0 0 0 / 50%); }
        dialog h3 { margin-bottom: 12px; font-size: 20px; font-weight: 900; }
        dialog footer { display: flex; justify-content: flex-end; gap: 12px; margin-top: 24px; }
        .modal { width: 520px; max-height: min(720px, calc(100vh - 128px)); padding: 0; flex-direction: column; }
        .modal[open] { display: flex; }
        .modal > header { display: flex; align-items: center; gap: 12px; padding: 16px 20px; }
        .modal > header h2 { flex: 1; min-width: 0; font-size: 20px; font-weight: 900; overflow-wrap: anywhere; }
        .modal > header button { padding: 0 6px; border: 0; background: none; color: #616061; font-size: 24px; line-height: 1; cursor: pointer; }
        .modal-body { flex: 1; min-height: 0; overflow: auto; padding: 0 20px; }
        .modal-body > .block { max-width: none; }
        .modal > footer { align-items: center; margin: 0; padding: 16px 20px; border-top: 1px solid #ddd; }
        .modal > footer .muted { flex: 1; }
        .modal > footer .button { padding: 7px 14px 8px; font-size: 15px; }

        .composer { position: sticky; bottom: 0; display: flex; gap: 8px; margin-top: auto; padding: 12px 20px 16px; background: #fff; }

        .title { font-weight: 700; }
        .missing-image { padding: 8px 12px; border: 1px dashed #868686; border-radius: 4px; color: #616061; font-size: 12px; }
        .slack-icon { flex: none; font-weight: 400; }
        .swatch { display: inline-block; width: 12px; height: 12px; margin-right: 4px; border: 1px solid #ddd; border-radius: 3px; vertical-align: -1px; }
        .rich-text ul, .rich-text ol, .markdown ul, .markdown ol { margin: 0; padding-left: 26px; }
        .rich-text .bordered { padding-left: 38px; border: 0; border-left: 4px solid #ddd; }
        .markdown { overflow-wrap: anywhere; }
        pre code { padding: 0; border: 0; background: none; color: inherit; }
        .rich-text :is(blockquote, .bordered) { margin-block: 4px; }
        .markdown > * + * { margin-top: 8px; }
        .markdown :is(h1, h2, h3, h4, h5, h6) { margin-bottom: 0; font-size: 18px; font-weight: 900; }
        .markdown hr { border: 0; border-top: 1px solid #ddd; }
        .markdown li:has(> input) { margin-left: -20px; list-style: none; }
        .status { display: inline-flex; flex: 0 0 18px; align-items: center; justify-content: center; width: 18px; height: 18px; border-radius: 50%; background: #616061; color: #fff; font-size: 12px; font-weight: 900; line-height: 1; }
        .alert { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border: 1px solid #ddd; border-radius: 8px; background: #f8f8f8; }
        .alert .status { margin-top: 2px; }
        .alert.info { border-color: #9fc6de; background: #e8f5fa; }
        .alert.info .status { background: #1264a3; }
        .alert.success { border-color: #9cd3bd; background: #e9f7f1; }
        .alert.success .status { background: #007a5a; }
        .alert.warning { border-color: #ecd08a; background: #fef8e8; }
        .alert.warning .status { background: #b27b00; }
        .alert.error { border-color: #efa6bb; background: #fdeef2; }
        .alert.error .status { background: #e01e5a; }

        .heading { display: flex; align-items: center; gap: 10px; }
        .heading > div { min-width: 0; }
        .heading > img { width: 36px; height: 36px; border-radius: 6px; object-fit: cover; }
        .card { display: flex; flex-direction: column; max-width: 360px; border: 1px solid #ddd; border-radius: 12px; background: #fff; overflow: hidden; }
        .hero img { display: block; width: 100%; height: 160px; background: #f8f8f8; object-fit: cover; }
        .hero .missing-image { display: block; }
        .card-body { display: flex; flex: 1; flex-direction: column; gap: 8px; padding: 12px 16px; }
        .card-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 8px; margin-top: auto; padding-top: 4px; }
        .card-actions.split > :first-child { margin-right: auto; }
        .carousel { display: flex; gap: 12px; padding-bottom: 8px; overflow-x: auto; }
        .carousel .card { flex: 0 0 260px; margin: 0; }
        .container { padding: 12px 16px; border: 1px solid #ddd; border-radius: 12px; }
        .container.narrow { max-width: 360px; }
        .container.wide { max-width: 760px; }
        .container.full { max-width: none; }
        .container > summary { cursor: pointer; list-style: none; }
        .container > summary::after { content: "›"; margin-left: auto; color: #616061; font-size: 20px; line-height: 1; }
        .container[open] > summary::after { transform: rotate(90deg); }
        .container .divided { padding-bottom: 12px; border-bottom: 1px solid #ddd; }
        .layout-row { display: flex; flex-wrap: wrap; gap: 0 16px; }
        .layout-item { display: flex; flex: 2 2 0; flex-direction: column; min-width: 140px; }
        .layout-item.narrow { flex: 1 1 0; min-width: 80px; }
        .layout-item.wide { flex: 3 3 0; min-width: 200px; }
        .layout-item.start { align-items: flex-start; }
        .layout-item.center { align-items: center; }
        .layout-item.end { align-items: flex-end; }
        .layout.rows .layout-row, .layout.outer .layout-row { padding: 0 12px; border: solid #ddd; border-width: 0 1px; }
        .layout.rows .layout-row { border-bottom-width: 1px; }
        .layout:is(.rows, .outer) .layout-row:nth-child(1 of .layout-row) { border-top-width: 1px; border-radius: 8px 8px 0 0; }
        .layout:is(.rows, .outer) .layout-row:nth-last-child(1 of .layout-row) { border-bottom-width: 1px; border-radius: 0 0 8px 8px; }
        .layout:is(.rows, .outer) .layout-row:only-of-type { border-radius: 8px; }

        .table-block { max-width: 760px; }
        .table-block .scroll { border: 1px solid #ddd; border-radius: 8px; overflow-x: auto; }
        table { border-collapse: collapse; font-size: 13px; }
        .table-block table { width: 100%; }
        .markdown table { display: block; overflow-x: auto; }
        caption { padding: 8px 12px; font-weight: 700; text-align: left; }
        td, th { padding: 6px 12px; border-top: 1px solid #ddd; text-align: left; white-space: nowrap; }
        .markdown :is(td, th) { border: 1px solid #ddd; }
        thead th { background: #f8f8f8; }
        table:not(:has(caption)) thead th { border-top: 0; }
        td .text, th .text { white-space: inherit; }
        .wrap { white-space: normal; }
        [data-sort] { padding: 0; border: 0; background: none; font-weight: 700; cursor: pointer; }
        [aria-sort=ascending] [data-sort]::after { content: " ↑"; }
        [aria-sort=descending] [data-sort]::after { content: " ↓"; }
        .pager { display: flex; align-items: center; gap: 8px; margin-top: 8px; }
        .pager span { margin-right: auto; }
        .button:disabled { opacity: .4; cursor: default; }
        .chart { margin-inline: 0; }
        .chart svg { display: block; width: 100%; max-width: 560px; margin-top: 8px; }
        .chart.pie svg { max-width: 200px; }
        .chart svg text { fill: #616061; font-size: 11px; }
        .legend { display: flex; flex-wrap: wrap; gap: 4px 16px; margin-top: 8px; font-size: 13px; }
        .legend i { display: inline-block; width: 10px; height: 10px; margin-right: 6px; border-radius: 2px; }

        .tasks { display: grid; gap: 10px; padding: 12px 16px; border: 1px solid #ddd; border-radius: 12px; }
        .task { display: flex; gap: 10px; }
        .task > div { flex: 1; min-width: 0; }
        .task .status { margin-top: 2px; }
        .task.complete .status { background: #007a5a; }
        .task.error .status { background: #e01e5a; }
        .task.in_progress .status { border: 2px solid #ddd; border-top-color: #1264a3; background: none; animation: spin 1s linear infinite; }
        @keyframes spin { to { transform: rotate(1turn); } }
        @media (prefers-reduced-motion: reduce) { .task .status { animation: none !important; } }
        .task .details { color: #616061; font-size: 13px; }
        .sources { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
        .sources a { padding: 1px 8px; border: 1px solid #ddd; border-radius: 12px; font-size: 12px; }
        .video { padding-left: 12px; border-left: 4px solid #ddd; }
        .thumbnail { position: relative; display: inline-block; margin-top: 8px; }
        .thumbnail img { display: block; min-width: 160px; max-width: min(360px, 100%); min-height: 90px; border-radius: 8px; background: #1d1c1d; }
        .thumbnail::after { content: "▶"; position: absolute; inset: 0; width: 56px; height: 40px; margin: auto; border-radius: 10px; background: rgb(0 0 0 / 70%); color: #fff; line-height: 40px; text-align: center; }
        .file, .provider { display: flex; align-items: center; gap: 12px; max-width: 420px; padding: 10px 12px; border: 1px solid #ddd; border-radius: 12px; overflow-wrap: anywhere; }
        .file .slack-icon { font-size: 24px; }
        .provider { max-width: none; }
        .provider > img { width: 36px; height: 36px; border-radius: 6px; object-fit: cover; }
        .provider > div { flex: 1; min-width: 0; }

        .button.icon { padding: 2px 8px 3px; border-color: transparent; font-size: 15px; }
        .button.icon:hover { border-color: #ddd; }
        .overflow { position: relative; }
        .overflow summary { list-style: none; }
        .overflow > div { position: absolute; right: 0; z-index: 1; min-width: 180px; margin-top: 4px; padding: 8px 0; border: 1px solid #ddd; border-radius: 8px; background: #fff; box-shadow: 0 4px 12px rgb(0 0 0 / 15%); }
        .block-actions .overflow > div { right: auto; left: 0; }
        .overflow > div > * { display: block; width: 100%; padding: 4px 20px; border: 0; background: none; color: #1d1c1d; text-align: left; cursor: pointer; }
        .overflow > div > :hover { background: #1264a3; color: #fff; text-decoration: none; }
        .disabled { min-width: 0; margin: 0; padding: 0; border: 0; opacity: .5; cursor: not-allowed; }
        .disabled > * { pointer-events: none; }
        .disabled .button { opacity: 1; }
        .results { display: grid; gap: 6px; }
        .block-section .choices.menu { width: 240px; }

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
<body @if ($live) data-live="{{ filled(config('slack-notifications.html.interactivity_path')) ? 'connected' : 'unconnected' }}" @endif>
<div class="workspace" data-channel="{{ $latest['channel'] ?? $channelNames->first() }}" data-thread="{{ $latest['payload']['thread_ts'] ?? '' }}">
    <nav class="sidebar" aria-label="Channels">
        <h1>Mock Slack</h1>
        @foreach ($channels->keys() as $channel)
            <button type="button" data-open-channel="{{ $channel }}"># {{ $channel }}</button>
        @endforeach
        @if ($live)
            <label class="act-as">Act as <input data-act-as value="Slack User" autocomplete="off"></label>
        @endif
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
            @if ($live)
                <form class="composer" data-composer="{{ $channel }}">
                    <input class="input" name="text" placeholder="Message #{{ $channel }}, or type / for a command" aria-label="Message #{{ $channel }}" autocomplete="off">
                    <button class="button solid">Send</button>
                </form>
            @endif
        </main>
    @endforeach

    @foreach ($threads as $parent)
        <aside class="thread" data-thread-pane="{{ $parent['ts'] }}" data-thread-channel="{{ $parent['channel'] }}" aria-label="Thread">
            <h2 class="pane-header">
                <span>Thread<small># {{ $parent['channel'] }}</small></span>
                <button type="button" data-close-thread aria-label="Close thread">&times;</button>
            </h2>
            @include('slack-mock::message', ['message' => $parent, 'replies' => null, 'broadcastFrom' => null, 'broadcastTo' => null])
            @php($replyCount = $replies[$parent['ts']]->reject(fn (array $reply): bool => isset($reply['visible_to']))->count())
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

    @if ($modal)
        @include('slack-mock::modal')
    @endif
</div>
<div class="notice" role="alert" popover="manual"></div>
<script>
    const live = 'live' in document.body.dataset
    const connected = document.body.dataset.live === 'connected'
    const page = location.pathname.replace(/\/$/, '')
    const notice = document.querySelector('.notice')
    let rendered = document.querySelector('.workspace').outerHTML
    let refreshes = 0
    let current = {}

    const warn = text => {
        notice.textContent = text
        // A popover opened last is drawn above an open modal.
        notice.hidePopover()
        if (text) notice.showPopover()
    }
    const showActor = () => {
        const input = document.querySelector('[data-act-as]')
        if (input) input.value = localStorage.getItem('slack-mock-act-as') ?? input.value
    }
    const valueOf = field => field.matches('input, select, textarea')
        ? field.value
        : [...field.querySelectorAll('input:checked')].map(input => input.value)
    const modalFields = () => [...document.querySelectorAll('[data-modal] [data-field]')]
    const isSameField = (a, b) => a.dataset.field === b.dataset.field && a.dataset.block === b.dataset.block
    const actor = () => document.querySelector('[data-act-as]').value.trim() || null
    const post = (path, body) => fetch(`${page}/${path}`, {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-Slack-Mock': '1', ...body instanceof FormData ? {} : { 'Content-Type': 'application/json' } },
        body: body instanceof FormData ? body : JSON.stringify(body),
    })
    const showModal = () => {
        const modal = document.querySelector('[data-modal]')
        if (! modal) return
        modalFields().forEach(field => field.shownValue = JSON.stringify(valueOf(field)))
        modal.showModal()
        modal.querySelector('[autofocus], input[type=text], textarea')?.focus()
    }
    // Remembers what someone has typed but not sent, so a new copy of the page does not lose it.
    const keepModal = () => {
        const old = document.querySelector('[data-modal]')
        const typed = modalFields().filter(field => JSON.stringify(valueOf(field)) !== field.shownValue)
        const focused = document.activeElement
        const scroll = old?.querySelector('.modal-body').scrollTop

        return () => {
            const modal = document.querySelector('[data-modal]')
            if (! old || modal?.dataset.modal !== old.dataset.modal) return

            modalFields().forEach(field => {
                const previous = typed.find(other => isSameField(field, other))
                // Only this copy knows the search results and uploads it shows.
                if (previous && field.matches('.loaded')) return field.replaceWith(previous)
                if (previous && field.matches('input, select, textarea')) field.value = previous.value
                else if (previous) field.querySelectorAll('input').forEach(input => input.checked = valueOf(previous).includes(input.value))

                if (focused.closest('[data-field]') && isSameField(field, focused.closest('[data-field]'))) {
                    const target = field.matches('input, select, textarea') ? field : [...field.querySelectorAll('input')].find(input => input.value === focused.value)
                    target?.focus()
                    if (target?.matches('textarea, input[type=text]')) target.setSelectionRange(focused.selectionStart, focused.selectionEnd)
                }
            })
            modal.querySelector('.modal-body').scrollTop = scroll
        }
    }
    const refresh = async (force = false) => {
        const turn = ++refreshes
        const html = await (await fetch(page)).text()
        const next = new DOMParser().parseFromString(html, 'text/html').querySelector('.workspace')
        const busy = document.querySelector('dialog[open]:not([data-modal]), [data-act-as]:focus, select:focus, [type^=date]:focus, [type=time]:focus, [data-search]:focus, .overflow[open], [data-busy]')

        // A newer refresh has started, or replacing the page would interrupt someone.
        if (turn !== refreshes || ! next || (! force && (busy || next.outerHTML === rendered))) return

        const restoreModal = keepModal()
        const composers = [...document.querySelectorAll('[data-composer]')]
        const focused = document.activeElement
        rendered = next.outerHTML
        document.querySelector('.workspace').replaceWith(next)
        showActor()
        // Moving the old message boxes keeps what is typed in them.
        composers.forEach(old => {
            const fresh = [...document.querySelectorAll('[data-composer]')].find(form => form.dataset.composer === old.dataset.composer)
            fresh?.replaceWith(old)
            if (old.contains(focused)) focused.focus()
        })
        showModal()
        restoreModal()

        const has = (name, value) => [...document.querySelectorAll(`[data-${name}-pane]`)].some(pane => Object.values(pane.dataset).includes(value))
        if (! current.channel || ! has('channel', current.channel)) return showFromHash()
        show(current.channel, current.thread && has('thread', current.thread) ? current.thread : null)
    }
    const send = async (path, control, body) => {
        let problem = ''

        warn('')
        control.dataset.busy = ''
        try {
            const response = await post(path, body)
            if (! response.ok) problem = (await response.json()).message
        } catch {
            problem = 'The mock did not get an answer. Check the app\'s log.'
        }
        delete control.dataset.busy
        await refresh(true)
        warn(problem)

        return ! problem
    }
    const typedFields = () => {
        const fields = {}
        modalFields().forEach(field => (fields[field.dataset.block] ??= {})[field.dataset.field] = valueOf(field))
        return fields
    }
    const place = control => {
        const modal = control.closest('[data-modal]')

        return modal
            ? { as: modal.dataset.user, fields: typedFields() }
            : { as: actor(), message: control.closest('.message').dataset.ts }
    }
    const act = (control, value) => {
        const { action, block } = control.dataset
        const shown = control.closest('dialog:not([data-modal])')?.previousElementSibling ?? control

        return send('click', shown, { action, block, value, ...place(control) })
    }
    let pending = null
    // Asks before using a menu that has a confirmation, whose dialog comes right after it.
    const asksFirst = (control, value, menu = control) => {
        const dialog = menu.nextElementSibling
        if (! dialog?.matches('dialog')) return false
        pending = { control, value }
        dialog.showModal()

        return true
    }
    const undo = field => field.querySelectorAll('option, input').forEach(input => input.matches('option') ? input.selected = input.defaultSelected : input.checked = input.defaultChecked)
    const choice = (field, value, text) => {
        const label = document.createElement('label')
        const input = Object.assign(document.createElement('input'), { type: field.dataset.input, name: `${field.dataset.block}/${field.dataset.field}`, value })
        const span = document.createElement('span')
        span.textContent = text
        label.append(input, span)

        return label
    }
    const search = async input => {
        const field = input.closest('[data-field]')
        const text = input.value
        const show = labels => {
            const kept = [...field.querySelectorAll('input:checked')]
            const isKept = label => kept.some(other => other.value === label.querySelector('input')?.value)
            field.querySelectorAll(':scope > :not([data-search])').forEach(element => element.remove())
            field.append(...kept.map(other => other.closest('label')), ...labels.filter(label => ! isKept(label)))
        }

        if (text.length < field.dataset.least) return show([])

        const response = await post('options', { action: field.dataset.field, block: field.dataset.block, search: text, ...place(field) })
        const answer = await response.json()
        if (input.value !== text) return
        warn(response.ok ? '' : answer.message)
        show((answer.option_groups ?? [{ options: answer.options ?? [] }]).flatMap(group => {
            const heading = document.createElement('div')
            heading.className = 'muted'
            heading.textContent = group.label?.text

            return [...group.label ? [heading] : [], ...group.options.map(option => choice(field, option.value, option.text.text))]
        }))
    }
    const upload = async input => {
        const field = input.closest('[data-field]')

        for (const file of input.files) {
            const body = new FormData
            body.append('file', file)
            body.append('as', place(field).as)
            const response = await post('upload', body)
            const answer = await response.json()
            if (! response.ok) return warn(answer.message)
            const label = choice(field, answer.id, answer.name)
            label.querySelector('input').checked = true
            field.append(label)
        }
        input.value = ''
    }
    const showPage = (block, start) => {
        const rows = [...block.querySelectorAll('tbody tr')]
        const size = Number(block.dataset.pageSize)
        block.dataset.start = start
        rows.forEach((row, index) => row.hidden = index < start || index >= start + size)
        if (rows.length <= size) return
        block.querySelector('[data-range]').textContent = `${start + 1}–${Math.min(start + size, rows.length)} of ${rows.length}`
        block.querySelector('[data-page="-1"]').disabled = start === 0
        block.querySelector('[data-page="1"]').disabled = start + size >= rows.length
    }
    const sort = button => {
        const block = button.closest('.table-block')
        const heading = button.closest('th')
        const order = heading.ariaSort === 'ascending' ? 'descending' : 'ascending'
        const cell = row => row.children[button.dataset.sort]
        const compare = 'numeric' in button.dataset
            ? (a, b) => cell(a).dataset.value - cell(b).dataset.value
            : (a, b) => cell(a).textContent.trim().localeCompare(cell(b).textContent.trim())
        block.querySelectorAll('th').forEach(other => other.ariaSort = null)
        heading.ariaSort = order
        block.querySelector('tbody').append(...[...block.querySelectorAll('tbody tr')].sort((a, b) => order === 'ascending' ? compare(a, b) : compare(b, a)))
        showPage(block, 0)
    }
    const closeModal = (control, all) => {
        const modal = control.closest('[data-modal]')
        // A saved copy has no app behind it, but closing the modal still shows the conversation.
        return live ? send('close', control, { as: modal.dataset.user, all }) : modal.close()
    }
    const show = (channel, thread) => {
        current = { channel, thread }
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
        const { dataset } = document.querySelector('.workspace')
        show(dataset.channel, dataset.thread)
    }

    document.addEventListener('click', event => {
        const target = event.target.closest('button, a.button, a[data-action]')
        document.querySelectorAll('.overflow[open]').forEach(menu => menu.open = menu.contains(event.target) && ! target)
        if (! target) return
        if (target.dataset.sort) sort(target)
        if (target.dataset.page) {
            const block = target.closest('.table-block')
            showPage(block, Number(block.dataset.start ?? 0) + target.dataset.page * block.dataset.pageSize)
        }
        const menu = target.closest('.overflow')
        if (menu && asksFirst(target, target.dataset.value, menu)) return event.preventDefault()
        if ('confirmed' in target.dataset) {
            const { control, value } = pending
            pending = null
            if (control.href) window.open(control.href, '_blank', 'noopener')
            if (live) act(control, value)
        }
        if (target.dataset.openChannel) show(target.dataset.openChannel, null)
        if (target.dataset.openThread) show(target.dataset.openThreadChannel, target.dataset.openThread)
        if ('closeThread' in target.dataset) show(current.channel, null)
        if ('confirm' in target.dataset) target.nextElementSibling.showModal()
        if ('dismiss' in target.dataset) target.closest('dialog').close()
        // A link button opens its link even when the app takes no clicks.
        if (target.dataset.close) closeModal(target, target.dataset.close === 'all')
        if (live && 'submit' in target.dataset) send('submit', target, { as: target.closest('[data-modal]').dataset.user, fields: typedFields() })
        if (live && target.dataset.action && (connected || target.matches('button'))) act(target, target.dataset.value)
    })
    document.addEventListener('change', event => {
        const field = event.target.closest('[data-field][data-action]')
        if (live && event.target.matches('[data-upload]')) upload(event.target)
        if (! live || ! field || event.target.matches('[data-search], [data-upload]') || field.matches('[type=text], textarea') || (field.matches('select') && ! field.value)) return
        if (! asksFirst(field, valueOf(field))) act(field, valueOf(field))
    })
    // Denying the confirmation, or pressing Escape, puts the menu back. The event does not bubble.
    document.addEventListener('close', () => {
        if (pending) undo(pending.control)
        pending = null
    }, true)
    document.addEventListener('submit', async event => {
        const form = event.target.closest('[data-composer]')
        if (! form) return
        event.preventDefault()
        const { text } = form.elements
        if ('busy' in form.dataset || ! text.value.trim()) return
        if (await send('send', form, { text: text.value, channel: form.dataset.composer, as: actor() ?? 'Slack User' })) text.value = ''
    })
    document.addEventListener('keydown', event => {
        if (live && event.key === 'Enter' && event.target.matches('[type=text][data-field][data-action]')) act(event.target, valueOf(event.target))
    })
    // Escape closes the modal in Slack too, which the app may want to know. The event does not bubble.
    document.addEventListener('cancel', event => {
        if (! event.target.matches('[data-modal]')) return
        event.preventDefault()
        closeModal(event.target, true)
    }, true)
    addEventListener('hashchange', showFromHash)
    showFromHash()
    showModal()

    if (live) {
        let searching
        showActor()
        document.addEventListener('input', event => {
            if (event.target.matches('[data-act-as]')) localStorage.setItem('slack-mock-act-as', event.target.value)
            if (! event.target.matches('[data-search]')) return
            clearTimeout(searching)
            searching = setTimeout(() => search(event.target), 300)
        })
        // A menu that needs no typing loads its options when it opens.
        document.addEventListener('focusin', event => {
            if (event.target.matches('[data-search]') && event.target.closest('[data-least="0"]')) search(event.target)
        })
        // Replies from queued jobs and commands arrive on their own.
        setInterval(() => refresh().catch(() => {}), 2000)
    }
</script>
</body>
</html>
