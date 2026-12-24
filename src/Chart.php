<?php

namespace Ejonasson\SlackMock;

use Illuminate\Support\HtmlString;

/**
 * Draws the chart of a data_visualization block.
 *
 * @internal
 */
class Chart
{
    private const array COLORS = ['#1264a3', '#e8912d', '#2eb67d', '#9b51e0', '#e01e5a', '#36c5f0', '#ecb22e', '#6b5b95', '#5b8c5a', '#c2185b', '#00838f', '#8d6e63'];

    private const int WIDTH = 560;

    private const int HEIGHT = 240;

    private const int LEFT = 56;

    private const int TOP = 12;

    /**
     * @param  array<string, mixed>  $chart
     */
    public static function svg(array $chart, string $title): HtmlString
    {
        [$drawing, $height] = $chart['type'] === 'pie' ? [self::pie($chart['segments']), 200] : [self::plot($chart), self::HEIGHT + 60];

        return new HtmlString('<svg viewBox="0 0 '.($chart['type'] === 'pie' ? 200 : self::WIDTH)." {$height}\" role=\"img\" aria-label=\"".e($title)."\">{$drawing}</svg>");
    }

    /**
     * What each color stands for.
     *
     * @param  array<string, mixed>  $chart
     * @return array<int, array{color: string, label: string}>
     */
    public static function legend(array $chart): array
    {
        $total = array_sum(array_column($chart['segments'] ?? [], 'value'));
        $labels = $chart['type'] === 'pie'
            ? array_map(fn (array $segment): string => $segment['label'].' '.round($segment['value'] / $total * 100).'%', $chart['segments'])
            : array_column($chart['series'], 'name');

        return array_map(fn (string $label, int $index): array => ['color' => self::color($index), 'label' => $label], $labels, array_keys($labels));
    }

    /**
     * @param  array<int, array{label: string, value: int|float}>  $segments
     */
    private static function pie(array $segments): string
    {
        $total = array_sum(array_column($segments, 'value'));
        $svg = '';
        $turn = 0.0;

        foreach ($segments as $index => $segment) {
            $share = $segment['value'] / $total;
            $tip = '<title>'.e("{$segment['label']}: {$segment['value']}").'</title>';
            $from = self::onCircle($turn);
            $to = self::onCircle($turn + $share);
            $large = $share > 0.5 ? 1 : 0;
            $turn += $share;

            // An arc that ends where it starts draws nothing.
            $svg .= count($segments) === 1
                ? '<circle cx="100" cy="100" r="92" fill="'.self::color($index)."\">{$tip}</circle>"
                : "<path d=\"M100 100L{$from}A92 92 0 {$large} 1 {$to}Z\" fill=\"".self::color($index)."\" stroke=\"#fff\" stroke-width=\"1.5\">{$tip}</path>";
        }

        return $svg;
    }

    private static function onCircle(float $turn): string
    {
        $angle = 2 * M_PI * $turn;

        return round(100 + 92 * sin($angle), 2).' '.round(100 - 92 * cos($angle), 2);
    }

    /**
     * A bar, line or area chart.
     *
     * @param  array<string, mixed>  $chart
     */
    private static function plot(array $chart): string
    {
        $categories = $chart['axis_config']['categories'];
        $series = array_map(fn (array $one): array => array_column($one['data'], 'value', 'label'), $chart['series']);
        $values = array_merge(...array_map(array_values(...), $series));
        [$low, $high, $step] = self::scale(min(0, ...$values), max(0, ...$values));

        $slot = (self::WIDTH - self::LEFT - 8) / count($categories);
        $x = fn (int $index): float => round(self::LEFT + $slot * ($index + 0.5), 2);
        $y = fn (int|float $value): float => round(self::TOP + (self::HEIGHT - self::TOP) * ($high - $value) / ($high - $low), 2);
        $right = self::WIDTH - 8;
        $svg = '';

        for ($line = 0; $line <= round(($high - $low) / $step); $line++) {
            $value = round($low + $line * $step, 10);
            $svg .= '<line x1="'.self::LEFT."\" x2=\"{$right}\" y1=\"{$y($value)}\" y2=\"{$y($value)}\" stroke=\"".($value == 0 ? '#868686' : '#e8e8e8').'"/>'
                .'<text x="'.(self::LEFT - 8).'" y="'.($y($value) + 4)."\" text-anchor=\"end\">{$value}</text>";
        }

        foreach ($categories as $index => $category) {
            $label = mb_strimwidth((string) $category, 0, max(4, (int) ($slot / 6.5)), '…');
            $svg .= "<text x=\"{$x($index)}\" y=\"".(self::HEIGHT + 18).'" text-anchor="middle">'.e($label).'<title>'.e($category).'</title></text>';
        }

        foreach ($series as $index => $data) {
            $color = self::color($index);
            $points = [];

            foreach ($categories as $position => $category) {
                $value = $data[$category] ?? null;

                if ($value === null) {
                    continue;
                }

                $points[] = [$x($position), $y($value)];
                $tip = '<title>'.e("{$chart['series'][$index]['name']}, {$category}: {$value}").'</title>';

                if ($chart['type'] === 'bar') {
                    $width = $slot * 0.7 / count($series);
                    $svg .= '<rect x="'.round($x($position) - $slot * 0.35 + $width * $index, 2).'" y="'.min($y($value), $y(0)).'" width="'.round($width, 2).'" height="'.abs($y($value) - $y(0))."\" fill=\"{$color}\">{$tip}</rect>";
                } else {
                    $svg .= "<circle cx=\"{$x($position)}\" cy=\"{$y($value)}\" r=\"3\" fill=\"{$color}\">{$tip}</circle>";
                }
            }

            if ($chart['type'] === 'bar' || $points === []) {
                continue;
            }

            $path = implode(' ', array_map(fn (array $point): string => implode(',', $point), $points));
            $svg .= "<polyline points=\"{$path}\" fill=\"none\" stroke=\"{$color}\" stroke-width=\"2\"/>";

            if ($chart['type'] === 'area') {
                $svg .= "<polygon points=\"{$points[0][0]},{$y(0)} {$path} ".end($points)[0].",{$y(0)}\" fill=\"{$color}\" fill-opacity=\".35\"/>";
            }
        }

        $middle = (self::LEFT + $right) / 2;
        $svg .= isset($chart['axis_config']['x_label']) ? "<text x=\"{$middle}\" y=\"".(self::HEIGHT + 42).'" text-anchor="middle">'.e($chart['axis_config']['x_label']).'</text>' : '';

        return $svg.(isset($chart['axis_config']['y_label']) ? '<text transform="translate(12 '.(self::HEIGHT / 2).') rotate(-90)" text-anchor="middle">'.e($chart['axis_config']['y_label']).'</text>' : '');
    }

    /**
     * Round numbers that enclose the values, with four or so steps between them.
     *
     * @return array{float, float, float}
     */
    private static function scale(int|float $low, int|float $high): array
    {
        $rough = (($high - $low) ?: 1) / 4;
        $power = 10 ** floor(log10($rough));
        $step = $power * match (true) {
            $rough / $power <= 1 => 1,
            $rough / $power <= 2 => 2,
            $rough / $power <= 5 => 5,
            default => 10,
        };

        return [floor($low / $step) * $step, (ceil($high / $step) ?: 1) * $step, $step];
    }

    private static function color(int $index): string
    {
        return self::COLORS[$index % count(self::COLORS)];
    }
}
