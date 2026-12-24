<?php

namespace Ejonasson\SlackMock;

/**
 * Where Slack takes each block and what it must hold, so blocks that show here also show in Slack.
 *
 * @internal
 */
class BlockRules
{
    private const array MODAL_ONLY = ['alert', 'auth_provider', 'file_input', 'rich_text_input'];

    private const array MESSAGE_ONLY = ['carousel', 'container', 'context_actions', 'data_table', 'data_visualization', 'file', 'plan', 'task_card', 'workflow_button'];

    private const array REQUIRED = [
        'alert' => ['text'],
        'auth_provider' => ['value', 'name', 'is_connected'],
        'carousel' => ['elements'],
        'container' => ['child_blocks'],
        'context_actions' => ['elements'],
        'data_table' => ['rows', 'caption'],
        'data_visualization' => ['title', 'chart'],
        'file' => ['external_id'],
        'layout' => ['label', 'rows'],
        'markdown' => ['text'],
        'plan' => ['title', 'tasks'],
        'rich_text' => ['elements'],
        'table' => ['rows'],
        'task_card' => ['task_id', 'title', 'status'],
        'video' => ['title', 'thumbnail_url', 'video_url', 'alt_text'],
        'feedback_buttons' => ['positive_button', 'negative_button'],
        'icon_button' => ['icon', 'text'],
        'overflow' => ['options'],
        'workflow_button' => ['text', 'workflow', 'action_id'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @return array<int, string>
     */
    public static function problems(array $blocks, bool $inModal): array
    {
        $place = $inModal ? 'modals' : 'messages';
        $problems = [];

        $check = function (array $part) use ($inModal, $place, &$problems): array {
            $type = $part['type'] ?? '';

            if (in_array($type, $inModal ? self::MESSAGE_ONLY : self::MODAL_ONLY, true)) {
                $problems[] = "`{$type}` is not supported in {$place}";
            }

            foreach (self::REQUIRED[$type] ?? [] as $field) {
                if (! isset($part[$field])) {
                    $problems[] = "`{$type}` needs `{$field}`";
                }
            }

            $choices = ['container' => ['title', 'rich_text_title'], 'card' => ['hero_image', 'title', 'body', 'actions']][$type] ?? [];

            if ($choices !== [] && array_intersect_key($part, array_flip($choices)) === []) {
                $problems[] = "`{$type}` needs one of `".implode('`, `', $choices).'`';
            }

            if ($type === 'data_visualization' && isset($part['chart'])) {
                array_push($problems, ...self::chartProblems($part['chart']));
            }

            if ($type === 'data_table' && isset($part['rows']) && count(array_unique(array_map(count(...), $part['rows']))) > 1) {
                $problems[] = '`data_table` needs the same number of cells in every row';
            }

            return $part;
        };

        foreach (Control::blocks($blocks) as $block) {
            $check($block);

            // A carousel's elements are blocks, which are in the list already.
            if (($block['type'] ?? null) !== 'carousel') {
                Control::changeElements($block, $check);
            }
        }

        return array_values(array_unique($problems));
    }

    /**
     * @param  array<string, mixed>  $chart
     * @return array<int, string>
     */
    private static function chartProblems(array $chart): array
    {
        $type = $chart['type'] ?? null;

        if ($type === 'pie') {
            $values = array_column($chart['segments'] ?? [], 'value');
            $isValid = $values !== [] && min($values) > 0;

            return $isValid ? [] : ['a pie chart needs `segments` with values above 0'];
        }

        if (! in_array($type, ['bar', 'area', 'line'], true)) {
            return ['`chart.type` must be pie, bar, area or line'];
        }

        $categories = $chart['axis_config']['categories'] ?? [];

        if ($categories === [] || blank($chart['series'] ?? null)) {
            return ["a {$type} chart needs `series` and `axis_config.categories`"];
        }

        $problems = [];
        sort($categories);

        foreach ($chart['series'] as $series) {
            $labels = array_column($series['data'] ?? [], 'label');
            sort($labels);

            if ($labels !== $categories) {
                $problems[] = "the series \"{$series['name']}\" needs one point for each of `axis_config.categories`";
            }
        }

        return $problems;
    }
}
