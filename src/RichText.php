<?php

namespace Ejonasson\SlackMock;

use Illuminate\Support\HtmlString;

/**
 * Slack's rich_text blocks, as HTML and as the plain text a person would type.
 *
 * @internal
 */
class RichText
{
    private const array STYLE_TAGS = ['code' => 'code', 'bold' => 'strong', 'italic' => 'em', 'strike' => 's', 'underline' => 'u'];

    /**
     * @param  array<string, mixed>  $block
     */
    public static function html(array $block): HtmlString
    {
        return new HtmlString(implode('', array_map(self::part(...), $block['elements'] ?? [])));
    }

    /**
     * @param  array<string, mixed>  $block
     */
    public static function text(array $block): string
    {
        $inline = fn (array $part): string => implode('', array_map(fn (array $element): string => match ($element['type'] ?? null) {
            'text', 'link' => $element['text'] ?? $element['url'] ?? '',
            'emoji' => ":{$element['name']}:",
            'date' => $element['fallback'] ?? '',
            default => self::label($element),
        }, $part['elements'] ?? []));

        return implode("\n", array_map(fn (array $part): string => ($part['type'] ?? null) === 'rich_text_list'
            ? implode("\n", array_map(fn (array $item): string => "• {$inline($item)}", $part['elements'] ?? []))
            : $inline($part), $block['elements'] ?? []));
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function fromText(string $text): ?array
    {
        return $text === '' ? null : ['type' => 'rich_text', 'elements' => [
            ['type' => 'rich_text_section', 'elements' => [['type' => 'text', 'text' => $text]]],
        ]];
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private static function part(array $part): string
    {
        $elements = $part['elements'] ?? [];
        $border = ($part['border'] ?? 0) ? ' class="bordered"' : '';

        return match ($part['type'] ?? null) {
            'rich_text_section' => '<div class="text">'.self::inline($elements).'</div>',
            'rich_text_quote' => '<blockquote class="text">'.self::inline($elements).'</blockquote>',
            'rich_text_preformatted' => "<pre{$border}>".self::inline($elements).'</pre>',
            'rich_text_list' => self::list($part, $border),
            default => '<div class="unsupported">The mock cannot draw a “'.e($part['type'] ?? 'missing type').'” in rich text.</div>',
        };
    }

    /**
     * @param  array<string, mixed>  $list
     */
    private static function list(array $list, string $border): string
    {
        $indent = (int) ($list['indent'] ?? 0);
        $isOrdered = ($list['style'] ?? null) === 'ordered';
        $marker = ($isOrdered ? ['decimal', 'lower-alpha', 'lower-roman'] : ['disc', 'circle', 'square'])[$indent % 3];
        $items = implode('', array_map(fn (array $item): string => '<li class="text">'.self::inline($item['elements'] ?? []).'</li>', $list['elements'] ?? []));
        [$open, $close] = $isOrdered ? ['ol start="'.((int) ($list['offset'] ?? 0) + 1).'"', 'ol'] : ['ul', 'ul'];

        return "<{$open}{$border} style=\"margin-left: ".($indent * 24)."px; list-style-type: {$marker}\">{$items}</{$close}>";
    }

    /**
     * @param  array<int, array<string, mixed>>  $elements
     */
    private static function inline(array $elements): string
    {
        return implode('', array_map(function (array $element): string {
            $html = match ($element['type'] ?? null) {
                'text' => e($element['text'] ?? ''),
                'link', 'attachment_mention' => self::link($element['url'] ?? '', $element['text'] ?? $element['url'] ?? ''),
                'emoji' => e(SlackMarkup::emoji($element['name']) ?? ":{$element['name']}:"),
                'date' => (string) SlackMarkup::render("<!date^{$element['timestamp']}^{$element['format']}|{$element['fallback']}>"),
                'color' => '<span class="swatch" style="background: '.(preg_match('/^#[0-9a-f]{3,8}$/i', $element['value']) === 1 ? $element['value'] : 'none').'"></span>'.e($element['value']),
                default => '<span class="mention">'.e(self::label($element)).'</span>',
            };

            foreach (self::STYLE_TAGS as $style => $tag) {
                if ($element['style'][$style] ?? false) {
                    $html = "<{$tag}>{$html}</{$tag}>";
                }
            }

            return $html;
        }, $elements));
    }

    private static function link(string $url, string $text): string
    {
        return SlackMarkup::safeUrl($url) === null
            ? e($text)
            : '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer">'.e($text).'</a>';
    }

    /**
     * @param  array<string, mixed>  $element
     */
    private static function label(array $element): string
    {
        return match ($element['type'] ?? null) {
            'user' => '@'.SlackUser::name($element['user_id']),
            'usergroup' => "@{$element['usergroup_id']}",
            'broadcast' => "@{$element['range']}",
            'channel' => "#{$element['channel_id']}",
            'team' => "@{$element['team_id']}",
            'color' => $element['value'],
            'canvas' => $element['text'] ?? $element['label'] ?? 'Canvas',
            'attachment_mention' => $element['text'] ?? $element['url'],
            default => '['.($element['type'] ?? 'missing type').']',
        };
    }
}
