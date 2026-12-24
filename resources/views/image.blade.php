@php($source = $files->source($image))
@if ($source !== null)
    <img src="{{ $source }}" alt="{{ $image['alt_text'] ?? '' }}">
@else
    <span class="missing-image">{{ $image['alt_text'] ?? 'Image' }} (Slack file {{ $image['slack_file']['id'] ?? $image['slack_file']['url'] ?? 'missing' }})</span>
@endif
