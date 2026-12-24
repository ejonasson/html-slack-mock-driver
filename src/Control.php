<?php

namespace Ejonasson\SlackMock;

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
    ];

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

        foreach ($blocks as $block) {
            foreach ([...$block['elements'] ?? [], $block['accessory'] ?? [], $block['element'] ?? []] as $element) {
                if (self::isControl($element) && isset($element['action_id'])) {
                    $controls[] = new self($element, $block);
                }
            }
        }

        return collect($controls);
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

        $name = fn (array $element): array => self::isControl($element)
            ? [...$element, 'action_id' => $element['action_id'] ?? Str::random(5)]
            : $element;

        if (isset($block['elements'])) {
            $block['elements'] = array_map($name, $block['elements']);
        }

        foreach (['accessory', 'element'] as $field) {
            if (isset($block[$field])) {
                $block[$field] = $name($block[$field]);
            }
        }

        return $block;
    }

    /**
     * @param  array<string, mixed>  $element
     */
    private static function isControl(array $element): bool
    {
        $type = $element['type'] ?? '';

        return $type === 'button' || isset(self::STATE_KEYS[$type]);
    }

    public function hasState(): bool
    {
        return isset(self::STATE_KEYS[$this->type]);
    }

    public function isText(): bool
    {
        return $this->hasState() && self::STATE_KEYS[$this->type] === 'value';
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
     * @return array<string, mixed>
     */
    public function choose(string|array|null $input): array
    {
        $values = array_values(array_filter(Arr::wrap($input), fn (?string $value): bool => $value !== null && $value !== ''));

        if (! $this->isMultiple() && count($values) > 1) {
            throw new InvalidArgumentException("\"{$this->actionId}\" takes one value.");
        }

        $values = array_map($this->parse(...), $values);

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
            : $this->element['initial_'.Str::after($key, 'selected_')] ?? ($this->isMultiple() ? [] : null);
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
     * @return array<int, array<string, mixed>>
     */
    public function options(): array
    {
        return array_merge($this->element['options'] ?? [], ...array_column($this->element['option_groups'] ?? [], 'options'));
    }

    /**
     * @return string|int|array<string, mixed>
     */
    private function parse(string $value): string|int|array
    {
        return match (self::STATE_KEYS[$this->type]) {
            'selected_option', 'selected_options' => collect($this->options())->first(fn (array $option): bool => in_array($value, [$option['value'], $option['text']['text']], true))
                ?? throw new InvalidArgumentException("The menu \"{$this->actionId}\" has no option \"{$value}\". Available: ".collect($this->options())->pluck('value')->implode(', ').'.'),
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
