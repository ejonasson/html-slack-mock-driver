@php
    use Ejonasson\SlackMock\SlackMarkup;

    $view = $modal['view'];
    $state = $modal['state'];
    $errors = $modal['errors'];
@endphp
<dialog class="modal" data-modal="{{ $modal['id'] }}" data-user="{{ $modal['user'] }}" aria-label="{{ $view['title']['text'] }}">
    <header>
        <span class="avatar" style="background: hsl({{ crc32(config('app.name')) % 360 }} 45% 40%)" aria-hidden="true">{{ Str::upper(Str::substr(config('app.name'), 0, 1)) }}</span>
        <h2>{{ SlackMarkup::object($view['title']) }}</h2>
        <button type="button" data-close="all" aria-label="Close modal">&times;</button>
    </header>
    <div class="modal-body">
        @foreach ($view['blocks'] as $block)
            @include('slack-mock::block')
        @endforeach
        <details class="payload">
            <summary>Payload</summary>
            <pre>{{ json_encode($view, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
        </details>
    </div>
    <footer>
        <span class="muted">Open for {{ $modal['user'] }}</span>
        <button type="button" class="button" data-close="view">{{ isset($view['close']) ? SlackMarkup::object($view['close']) : 'Close' }}</button>
        @isset($view['submit'])
            <button type="button" class="button solid" data-submit>{{ SlackMarkup::object($view['submit']) }}</button>
        @endisset
    </footer>
</dialog>
