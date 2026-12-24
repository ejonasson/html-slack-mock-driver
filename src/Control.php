<?php

namespace Ejonasson\SlackMock;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A button, menu or field, together with the block that holds it.
 *
 * @internal
 */
final readonly class Control
{
    /** The key each element reports its value under. Its starting value is under "initial_…". */
    private const array STATE_KEYS = [
        'plain_text_input' => 'value',
        'email_text_input' => 'value',
        'url_text_input' => 'value',
        'number_input' => 'value',
        'static_select' => 'selected_option',
        'radio_buttons' => 'selected_option',
        'users_select' => 'selected_user',
        'channels_select' => 'selected_channel',
        'conversations_select' => 'selected_conversation',
        'multi_static_select' => 'selected_options',
        'checkboxes' => 'selected_options',
        'multi_users_select' => 'selected_users',
        'multi_channels_select' => 'selected_channels',
        'multi_conversations_select' => 'selected_conversations',
        'datepicker' => 'selected_date',
        'timepicker' => 'selected_time',
        'datetimepicker' => 'selected_date_time',
        'external_select' => 'selected_option',
        'multi_external_select' => 'selected_options',
        'rich_text_input' => 'rich_text_value',
        'file_input' => 'files',
    ];

    /** Controls that send the app a click and remember nothing. */
    private const array CLICK_ONLY = ['button', 'workflow_button', 'icon_button', 'feedback_buttons', 'overflow'];

    private const string DISCONNECT = 'auth_provider_disconnect';

    public string $type;

    public string $actionId;

    public string $blockId;

    /**
     * @param  array<string, mixed>  $element
     * @param  array<string, mixed>  $block
     */
    public function __construct(public array $element, public array $block)
    {
        $this->type = $element['type'] ?? '';
        $this->actionId = $element['action_id'] ?? '';
        $this->blockId = $block['block_id'] ?? '';
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return Collection<int, self>
     */
    public static function all(array $blocks): Collection
    {
        $controls = [];

        foreach (self::blocks($blocks) as $block) {
            if (($block['type'] ?? null) === 'auth_provider') {
                $block['accessory'] = self::ofProvider($block);
            }

            self::changeElements($block, function (array $element) use (&$controls, $block): array {
                if (self::isControl($element) && isset($element['action_id'])) {
                    $controls[] = new self($element, $block);
                }

                return $element;
            });
        }

        return collect($controls);
    }

    /**
     * The blocks and every block inside them.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public static function blocks(array $blocks): array
    {
        $found = [];

        foreach ($blocks as $block) {
            $found[] = $block;

            self::changeChildren($block, function (array $child) use (&$found): array {
                array_push($found, ...self::blocks([$child]));

                return $child;
            });
        }

        return $found;
    }

    /**
     * Gives a block and its controls the IDs Slack makes up when the app has not set them.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public static function named(array $block): array
    {
        $block['block_id'] ??= Str::random(5);

        return self::changeElements(
            self::changeChildren($block, self::named(...)),
            fn (array $element): array => self::isControl($element)
                ? [...$element, 'action_id' => $element['action_id'] ?? Str::random(5)]
                : $element,
        );
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public static function changeChildren(array $block, Closure $change): array
    {
        return match ($block['type'] ?? null) {
            'container' => [...$block, 'child_blocks' => array_map($change, $block['child_blocks'] ?? [])],
            'carousel' => [...$block, 'elements' => array_map($change, $block['elements'] ?? [])],
            'layout' => [...$block, 'rows' => array_map(fn (array $row): array => [
                ...$row,
                'items' => array_map(fn (array $item): array => [...$item, 'block' => $change($item['block'] ?? [])], $row['items'] ?? []),
            ], $block['rows'] ?? [])],
            default => $block,
        };
    }

    /**
     * @param  array<string, mixed>  $block
     * @param  Closure(array<string, mixed>): array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public static function changeElements(array $block, Closure $change): array
    {
        foreach (['accessory', 'element'] as $field) {
            if (isset($block[$field])) {
                $block[$field] = $change($block[$field]);
            }
        }

        foreach (['elements', 'actions'] as $field) {
            if (isset($block[$field])) {
                $block[$field] = array_map($change, $block[$field]);
            }
        }

        if (($block['type'] ?? null) === 'data_table') {
            $block['rows'] = array_map(fn (array $row): array => array_map(
                fn (array $cell): array => isset($cell['element']) ? [...$cell, 'element' => $change($cell['element'])] : $cell,
                $row,
            ), $block['rows'] ?? []);
        }

        return $block;
    }

    /**
     * The control Slack adds to an auth_provider block.
     *
     * @param  array<string, mixed>  $block
     * @return array<string, mixed>
     */
    public static function ofProvider(array $block): array
    {
        $isConnected = $block['is_connected'] ?? false;
        $label = ['type' => 'plain_text', 'text' => $isConnected ? 'Disconnect' : 'Connect'];
        $url = array_filter(['url' => $block[$isConnected ? 'disconnect_url' : 'auth_url'] ?? null]);

        if (! $isConnected || ! isset($block['accessory'])) {
            return ['type' => 'button', 'action_id' => $isConnected ? self::DISCONNECT : 'auth_provider_connect', 'text' => $label, 'value' => $block['value'] ?? '', ...$url];
        }

        $own = array_filter($block['accessory']['options'] ?? [], fn (array $option): bool => $option['value'] !== self::DISCONNECT);

        return [...$block['accessory'], 'options' => [['text' => $label, 'value' => self::DISCONNECT, ...$url], ...array_slice($own, 0, 4)]];
    }

    /**
     * @param  array<string, mixed>  $element
     */
    private static function isControl(array $element): bool
    {
        $type = $element['type'] ?? '';

        return in_array($type, self::CLICK_ONLY, true) || isset(self::STATE_KEYS[$type]);
    }

    /**
     * Whether a person chooses or types something, instead of only clicking.
     */
    public function takesValue(): bool
    {
        return $this->hasState() || in_array($this->type, ['overflow', 'feedback_buttons'], true);
    }

    public function isDisabled(): bool
    {
        return $this->element['disabled'] ?? false;
    }

    /**
     * Whether the app supplies the options while a person types.
     */
    public function isExternal(): bool
    {
        return in_array($this->type, ['external_select', 'multi_external_select'], true);
    }

    public function hasState(): bool
    {
        return isset(self::STATE_KEYS[$this->type]);
    }

    public function isText(): bool
    {
        return $this->type === 'rich_text_input' || ($this->hasState() && self::STATE_KEYS[$this->type] === 'value');
    }

    public function isMultiple(): bool
    {
        return $this->hasState() && str_ends_with(self::STATE_KEYS[$this->type], 's');
    }

    public function isInput(): bool
    {
        return ($this->block['type'] ?? null) === 'input';
    }

    /**
     * Whether using the control tells the app at once. A form field waits for the submission.
     */
    public function dispatches(): bool
    {
        return ! $this->isInput() || ($this->block['dispatch_action'] ?? false);
    }

    /**
     * What a person sees on or above the control.
     */
    public function label(): ?string
    {
        return $this->block['label']['text'] ?? $this->element['text']['text'] ?? $this->element['placeholder']['text'] ?? null;
    }

    /**
     * What the control would report after a person chooses or types this.
     *
     * @param  string|array<int, string>|null  $input  An option's value or text, a name, a date, or typed text
     * @param  array<string, array<string, array<string, mixed>>>  $saved
     * @return array<string, mixed>
     */
    public function choose(string|array|null $input, array $saved = []): array
    {
        $values = array_values(array_filter(Arr::wrap($input), fn (?string $value): bool => $value !== null && $value !== ''));

        if (! $this->isMultiple() && count($values) > 1) {
            throw new InvalidArgumentException("\"{$this->actionId}\" takes one value.");
        }

        if ($this->type === 'rich_text_input') {
            $current = $this->value($saved);

            // The page shows plain text, so sending it back unchanged must not remove the styles.
            return ['rich_text_value' => $current !== null && RichText::text($current) === ($values[0] ?? '') ? $current : RichText::fromText($values[0] ?? '')];
        }

        $values = array_map(fn (string $value): string|int|array => $this->parse($value, $saved), $values);

        if ($this->type === 'feedback_buttons') {
            return ['value' => $values[0]['value']];
        }

        if ($this->type === 'overflow') {
            return ['selected_option' => $values[0]];
        }

        return [self::STATE_KEYS[$this->type] => $this->isMultiple() ? $values : $values[0] ?? null];
    }

    /**
     * What Slack reports for the control in state.values.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $saved  What people have chosen, by block and action
     * @return array<string, mixed>
     */
    public function state(array $saved): array
    {
        return ['type' => $this->type, self::STATE_KEYS[$this->type] => $this->value($saved)];
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $saved
     */
    public function value(array $saved): mixed
    {
        $key = self::STATE_KEYS[$this->type];
        $chosen = $saved[$this->blockId][$this->actionId] ?? [];

        return array_key_exists($key, $chosen)
            ? $chosen[$key]
            : $this->element['initial_'.($key === 'rich_text_value' ? 'value' : Str::after($key, 'selected_'))] ?? ($this->isMultiple() ? [] : null);
    }

    /**
     * Why Slack would not let a person submit the field with this value.
     */
    public function problem(mixed $value): ?string
    {
        if (blank($value)) {
            return ($this->block['optional'] ?? false) ? null : 'Please complete this required field.';
        }

        ['min_length' => $minLength, 'max_length' => $maxLength, 'min_value' => $min, 'max_value' => $max, 'max_selected_items' => $maxItems] = $this->element
            + ['min_length' => null, 'max_length' => null, 'min_value' => null, 'max_value' => null, 'max_selected_items' => null];

        return match (true) {
            $this->type === 'file_input' => $this->fileProblem($value),
            $minLength !== null && Str::length($value) < $minLength => "Please enter at least {$minLength} characters.",
            $maxLength !== null && Str::length($value) > $maxLength => "Please enter at most {$maxLength} characters.",
            $maxItems !== null && count($value) > $maxItems => "Please choose at most {$maxItems}.",
            $this->type === 'email_text_input' && filter_var($value, FILTER_VALIDATE_EMAIL) === false => 'Please enter a valid email address.',
            $this->type === 'url_text_input' && filter_var($value, FILTER_VALIDATE_URL) === false => 'Please enter a valid URL.',
            $this->type !== 'number_input' => null,
            ! is_numeric($value) => 'Please enter a number.',
            ! ($this->element['is_decimal_allowed'] ?? false) && filter_var($value, FILTER_VALIDATE_INT) === false => 'Please enter a whole number.',
            $min !== null && (float) $value < (float) $min => "Please enter {$min} or more.",
            $max !== null && (float) $value > (float) $max => "Please enter {$max} or less.",
            default => null,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     */
    private function fileProblem(array $files): ?string
    {
        $limit = $this->element['max_files'] ?? 10;
        $types = array_map(strtolower(...), $this->element['filetypes'] ?? []);

        return match (true) {
            count($files) > $limit => "Please choose at most {$limit}.",
            $types !== [] && array_diff(array_column($files, 'filetype'), $types) !== [] => 'Please choose files of type '.implode(', ', $types).'.',
            default => null,
        };
    }

    /**
     * What a person can choose. For a menu the app fills, that is what it last offered and what is chosen already.
     *
     * @param  array<string, array<string, array<string, mixed>>>  $saved
     * @return array<int, array<string, mixed>>
     */
    public function options(array $saved = []): array
    {
        if ($this->isExternal()) {
            $chosen = $this->value($saved);

            return [...$saved[$this->blockId][$this->actionId]['offered'] ?? [], ...$this->isMultiple() ? $chosen : array_filter([$chosen])];
        }

        if ($this->type === 'feedback_buttons') {
            return [$this->element['positive_button'], $this->element['negative_button']];
        }

        return array_merge($this->element['options'] ?? [], ...array_column($this->element['option_groups'] ?? [], 'options'));
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $saved
     * @return array<string, mixed>|null
     */
    public function option(string $value, array $saved = []): ?array
    {
        return collect($this->options($saved))->first(fn (array $option): bool => in_array($value, [$option['value'], $option['text']['text']], true));
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $saved
     * @return string|int|array<string, mixed>
     */
    private function parse(string $value, array $saved): string|int|array
    {
        return match (self::STATE_KEYS[$this->type] ?? 'selected_option') {
            'selected_option', 'selected_options' => $this->option($value, $saved)
                ?? throw new InvalidArgumentException("The menu \"{$this->actionId}\" has no option \"{$value}\". Available: ".collect($this->options($saved))->pluck('value')->implode(', ').'.'),
            'selected_user', 'selected_users' => SlackUser::id(ltrim($value, '@')),
            'selected_channel', 'selected_channels' => ltrim($value, '#'),
            'selected_conversation', 'selected_conversations' => str_starts_with($value, '@') ? SlackUser::id(substr($value, 1)) : ltrim($value, '#'),
            'selected_date' => $this->parseTime($value, 'Y-m-d'),
            'selected_time' => $this->parseTime($value, 'H:i'),
            'selected_date_time' => ctype_digit($value) ? (int) $value : Carbon::parse($value, config('app.timezone'))->getTimestamp(),
            default => $value,
        };
    }

    private function parseTime(string $value, string $format): string
    {
        return Carbon::hasFormat($value, $format)
            ? $value
            : throw new InvalidArgumentException("\"{$this->actionId}\" takes a value such as ".now()->format($format).", not \"{$value}\".");
    }
}
