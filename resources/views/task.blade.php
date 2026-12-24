@use(Ejonasson\SlackMock\RichText)
@use(Ejonasson\SlackMock\SlackMarkup)
@php($status = $task['status'] ?? 'in_progress')
<div class="task {{ $status }}">
    <span class="status" role="img" aria-label="{{ str_replace('_', ' ', $status) }}">{{ ['complete' => '✓', 'error' => '!'][$status] ?? '' }}</span>
    <div>
        @unless ($task['hide_title'] ?? false)
            <div class="title">@include('slack-mock::icon', ['icon' => $task['icon'] ?? null]) {{ $task['title'] }}</div>
        @endunless
        @foreach (['details', 'output'] as $part)
            @isset($task[$part])
                <div class="rich-text {{ $part }}">{{ RichText::html($task[$part]) }}</div>
            @endisset
        @endforeach
        @if (filled($task['sources'] ?? null))
            <div class="sources">
                @foreach ($task['sources'] as $source)
                    <a href="{{ SlackMarkup::safeUrl($source['url']) ?? '#' }}" target="_blank" rel="noopener noreferrer">{{ $source['text'] }}</a>
                @endforeach
            </div>
        @endif
    </div>
</div>
