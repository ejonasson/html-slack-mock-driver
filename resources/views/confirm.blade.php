@use(Ejonasson\SlackMock\SlackMarkup)
<dialog>
    <h3>{{ SlackMarkup::object($confirm['title']) }}</h3>
    <div class="text">{{ SlackMarkup::object($confirm['text']) }}</div>
    <footer>
        <button type="button" class="button" data-dismiss>{{ SlackMarkup::object($confirm['deny']) }}</button>
        @if ($url)
            <a class="button solid {{ $confirm['style'] ?? '' }}" href="{{ $url }}" target="_blank" rel="noopener noreferrer" data-dismiss {{ $confirmed }}>{{ SlackMarkup::object($confirm['confirm']) }}</a>
        @else
            <button type="button" class="button solid {{ $confirm['style'] ?? '' }}" data-dismiss {{ $confirmed }}>{{ SlackMarkup::object($confirm['confirm']) }}</button>
        @endif
    </footer>
</dialog>
