<?php

namespace Ejonasson\SlackMock;

use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Turns Slack text into safe HTML. Everything is escaped before any tag is added, and
 * finished HTML is swapped for a placeholder so later rules cannot format inside it.
 */
class SlackMarkup
{
    private const string AUTO_LINK = '~(?<email>[\w.+-]+@[\w-]+(?:\.[\w-]+)+)'
        .'|(?<url>https?://(?:(?!&quot;|&\#039;|&lt;|&gt;)[^\s\x02\x03])+)'
        .'|(?<![\w@.-])(?<domain>(?:[a-z0-9-]+\.)+(?:com|org|net|io|co|gov|edu|app|dev|ai|us|ca)\b(?:/(?:(?!&quot;|&\#039;|&lt;|&gt;)[^\s\x02\x03])*)?)~i';

    /** The nearest character to each of Slack's own icons. */
    private const array ICONS = [
        'archive' => '🗄️', 'book' => '📖', 'bookmark' => '🔖', 'bot' => '🤖', 'bug' => '🐛', 'calendar' => '📅',
        'call' => '📞', 'caret-left' => '‹', 'caret-right' => '›', 'check' => '✓', 'clipboard' => '📋', 'code' => '⌨️',
        'comment' => '💬', 'compass' => '🧭', 'copy' => '⧉', 'cube' => '🧊', 'download' => '⤓', 'edit' => '✏️',
        'email' => '✉️', 'eye-closed' => '🙈', 'eye-open' => '👁️', 'file' => '📄', 'flag' => '🚩', 'folder' => '📁',
        'gear' => '⚙️', 'globe' => '🌐', 'heart' => '♥', 'help' => '❔', 'image' => '🖼️', 'info' => 'ℹ️',
        'key' => '🔑', 'lightbulb' => '💡', 'link' => '🔗', 'map' => '🗺️', 'mobile' => '📱', 'new-window' => '↗',
        'pin' => '📌', 'plus' => '＋', 'refine' => '🎚️', 'refresh' => '↻', 'rocket' => '🚀', 'save' => '💾',
        'screen' => '🖥️', 'share' => '➦', 'sparkle' => '✨', 'star' => '☆', 'star-filled' => '★', 'tag' => '🏷️',
        'thumbs-down' => '👎', 'thumbs-up' => '👍', 'trash' => '🗑️', 'upload' => '⤒', 'user' => '👤', 'warning' => '⚠️',
    ];

    /** @var array<string, string>|null */
    private static ?array $emoji = null;

    /** @var array<int, string> */
    private array $stash = [];

    private function __construct()
    {
    }

    public static function render(string $text, bool $markdown = true, bool $autoLink = true, bool $emoji = true): HtmlString
    {
        return new HtmlString((new self)->toHtml($text, $markdown, $autoLink, $emoji));
    }

    /**
     * A Block Kit text object.
     *
     * @param  array<string, mixed>  $object
     */
    public static function object(array $object): HtmlString
    {
        return $object['type'] === 'mrkdwn'
            ? self::render($object['text'], autoLink: ! ($object['verbatim'] ?? false))
            : self::render($object['text'], markdown: false, autoLink: false, emoji: $object['emoji'] ?? true);
    }

    public static function emoji(string $shortcode): ?string
    {
        self::$emoji ??= json_decode((string) file_get_contents(__DIR__.'/../resources/data/emoji.json'), true, flags: JSON_THROW_ON_ERROR);

        return self::$emoji[trim($shortcode, ':')] ?? null;
    }

    public static function icon(string $name): ?string
    {
        return self::ICONS[$name] ?? null;
    }

    /**
     * The text of a markdown block, which is standard Markdown. Slack shows an image there as a link.
     */
    public static function markdown(string $text): HtmlString
    {
        $html = Str::markdown($text, ['html_input' => 'escape', 'allow_unsafe_links' => false]);

        return new HtmlString((string) preg_replace('~<img src="([^"]*)" alt="([^"]*)"[^>]*>~', '<a href="$1">$2</a>', $html));
    }

    public static function safeUrl(?string $url): ?string
    {
        return $url !== null && preg_match('~^(?:https?://|mailto:|tel:|slack://)~i', $url) === 1 ? $url : null;
    }

    private function toHtml(string $text, bool $markdown, bool $autoLink, bool $emoji): string
    {
        $text = str_replace(["\x02", "\x03", "\r\n"], ['', '', "\n"], $text);

        $text = $this->replace('/<([^<>\n]+)>/', $text, fn (array $match): string => $this->token($match[1]) ?? $match[0]);
        $text = e(self::unescape($text));

        if ($markdown) {
            $text = $this->replace('/```\n?(.+?)\n?```/s', $text, fn (array $match): string => $this->stash("<pre>{$match[1]}</pre>"));
            $text = $this->replace('/`([^`\n]+)`/', $text, fn (array $match): string => $this->stash("<code>{$match[1]}</code>"));
        }

        if ($autoLink) {
            $text = $this->replace(self::AUTO_LINK, $text, fn (array $match): string => $this->autoLink($match));
        }

        if ($emoji) {
            $text = $this->replace('/:([a-z0-9_+\'-]+):(?::skin-tone-[2-6]:)?/', $text, fn (array $match): string => self::emoji($match[1]) ?? $match[0]);
        }

        if ($markdown) {
            foreach (['*' => 'strong', '_' => 'em', '~' => 's'] as $marker => $tag) {
                $quoted = preg_quote($marker, '/');
                $text = $this->replace(
                    "/(?<![\\w{$quoted}]){$quoted}(?!\\s)([^{$quoted}\\n]+)(?<!\\s){$quoted}(?![\\w{$quoted}])/u",
                    $text,
                    fn (array $match): string => "<{$tag}>{$match[1]}</{$tag}>",
                );
            }

            $text = $this->replace('/^&gt;&gt;&gt; ?(.+)\z/ms', $text, fn (array $match): string => "<blockquote>{$match[1]}</blockquote>");
            $text = $this->replace('/(?:^&gt;[^\n]*(?:\n|\z))+/m', $text, fn (array $match): string => '<blockquote>'
                .rtrim((string) preg_replace('/^&gt; ?/m', '', $match[0]), "\n").'</blockquote>');
        }

        // A stashed code span can itself hold a stashed link.
        while (str_contains($text, "\x02")) {
            $text = $this->replace('/\x02(\d+)\x03/', $text, fn (array $match): string => $this->stash[(int) $match[1]]);
        }

        return $text;
    }

    /**
     * The contents of Slack's <…> syntax: a mention, date or link. Null when it is none of them.
     */
    private function token(string $token): ?string
    {
        [$target, $label] = [...explode('|', $token, 2), null];

        if (preg_match('/^(?:@[UW]|#C)[A-Z0-9]+$/', $target) === 1) {
            return $this->mention($target[0].ltrim($label ?? SlackUser::name(substr($target, 1)), '@#'));
        }

        if (in_array($target, ['!here', '!channel', '!everyone'], true)) {
            return $this->mention('@'.substr($target, 1));
        }

        if (str_starts_with($target, '!subteam^')) {
            return $this->mention('@'.ltrim($label ?? Str::after($target, '^'), '@'));
        }

        if (preg_match('/^!date\^(\d+)\^([^^]+)(?:\^(.+))?$/', $target, $date) === 1) {
            $text = $this->date((int) $date[1], $date[2]);

            return isset($date[3]) ? $this->link($date[3], $text) : $this->stash(e(self::unescape($text)));
        }

        if (self::safeUrl($target) === null) {
            return null;
        }

        return $this->link($target, $label ?? (string) preg_replace('/^(?:mailto|tel):/', '', $target));
    }

    private function mention(string $name): string
    {
        return $this->stash('<span class="mention">'.e(self::unescape($name)).'</span>');
    }

    private function link(string $url, string $label): string
    {
        $label = $this->replace('/:([a-z0-9_+\'-]+):/', $label, fn (array $match): string => self::emoji($match[1]) ?? $match[0]);
        $label = e(self::unescape($label));
        $url = self::safeUrl(self::unescape($url));

        return $this->stash($url === null ? $label : '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer">'.$label.'</a>');
    }

    /**
     * @param  array<array-key, string>  $match  Already escaped
     */
    private function autoLink(array $match): string
    {
        $address = rtrim($match[0], '.,!?:;)*_~');
        $href = match (true) {
            filled($match['email'] ?? null) => "mailto:{$address}",
            filled($match['url'] ?? null) => $address,
            default => "http://{$address}",
        };

        return $this->stash("<a href=\"{$href}\" target=\"_blank\" rel=\"noopener noreferrer\">{$address}</a>").substr($match[0], strlen($address));
    }

    private function date(int $timestamp, string $format): string
    {
        $date = Carbon::createFromTimestamp($timestamp, config('app.timezone'));

        return strtr($format, [
            '{date_num}' => $date->format('Y-m-d'),
            '{date}' => $date->format('F jS, Y'),
            '{date_pretty}' => $date->format('F jS, Y'),
            '{date_short}' => $date->format('M j, Y'),
            '{date_short_pretty}' => $date->format('M j, Y'),
            '{date_long}' => $date->format('l, F jS, Y'),
            '{date_long_pretty}' => $date->format('l, F jS, Y'),
            '{time}' => $date->format('g:i A'),
            '{time_secs}' => $date->format('g:i:s A'),
            '{ago}' => $date->diffForHumans(),
        ]);
    }

    private function stash(string $html): string
    {
        $this->stash[] = $html;

        return "\x02".array_key_last($this->stash)."\x03";
    }

    private static function unescape(string $text): string
    {
        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text);
    }

    /**
     * @param  callable(array<array-key, string>): string  $callback
     */
    private function replace(string $pattern, string $text, callable $callback): string
    {
        return preg_replace_callback($pattern, $callback, $text) ?? $text;
    }
}
