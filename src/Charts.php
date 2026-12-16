<?php

declare(strict_types=1);

namespace Monster;

/**
 * Server-rendered SVG charts for the Report page. No JS library or CDN (the
 * CSP allows only this origin), so they work offline and in the PDF-free
 * printout alike. Hover / tap / keyboard-focus tooltips come from
 * web/assets/charts.js, which reads each hit area's data-tip JSON.
 *
 * Colours are roles set in style.css: series-1 revenue (blue), series-2
 * expenses (orange), series-3 profit (aqua), the same on every chart, checked
 * for colour-blind separation on the app's dark card surface.
 */
final class Charts
{
    /**
     * Revenue and expenses as paired bars per month, profit as a line, on one
     * dollar axis that always includes zero.
     *
     * @param list<array{period: string, label: string, revenue: float, cost: float, net: float}> $months
     */
    public static function monthly(array $months): string
    {
        $n = count($months);
        if ($n === 0) {
            return '';
        }
        $w = 720.0;
        $h = 300.0;
        $padL = 58.0;
        $padR = 12.0;
        $padT = 14.0;
        $padB = 34.0;
        $plotW = $w - $padL - $padR;
        $plotH = $h - $padT - $padB;

        $vals = [0.0];
        foreach ($months as $m) {
            array_push($vals, $m['revenue'], $m['cost'], $m['net']);
        }
        [$lo, $hi, $step] = self::niceScale(min($vals), max($vals));
        $y = static fn(float $v): float => $padT + $plotH * (1 - ($v - $lo) / ($hi - $lo));
        $y0 = $y(0.0);

        $out = [];
        // Recessive grid + y ticks; the zero baseline a step stronger.
        for ($v = $lo; $v <= $hi + $step / 2; $v += $step) {
            $yy = $y($v);
            $cls = abs($v) < 1e-9 ? 'baseline' : 'grid';
            $out[] = sprintf('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" class="%s"/>', $padL, $yy, $w - $padR, $yy, $cls);
            $out[] = sprintf('<text x="%.1f" y="%.1f" class="ytick">%s</text>', $padL - 8, $yy + 4, e(self::short($v)));
        }

        $gw = $plotW / $n;
        $bw = max(2.0, min(26.0, ($gw - 10) / 2));
        $every = (int) ceil($n / 8); // at most ~8 month labels
        $bars = [];
        $hits = [];
        $points = [];
        foreach ($months as $i => $m) {
            $cx = $padL + $gw * ($i + 0.5);
            $bars[] = self::bar($cx - $bw - 1, $bw, $y0, $y($m['revenue']), 's1');
            $bars[] = self::bar($cx + 1, $bw, $y0, $y($m['cost']), 's2');
            $points[] = [$cx, $y($m['net'])];
            if ($i % $every === 0) {
                $out[] = sprintf('<text x="%.1f" y="%.1f" class="xtick">%s</text>', $cx, $h - 12, e(self::monthLabel($m['period'], $i === 0)));
            }
            $tip = [
                'title' => $m['label'],
                'rows' => [
                    ['Revenue', '$' . money($m['revenue']), 's1'],
                    ['Expenses', '$' . money($m['cost']), 's2'],
                    ['Profit', self::signed($m['net']), 's3'],
                ],
            ];
            $hits[] = sprintf(
                '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" class="hit" tabindex="0" role="img" aria-label="%s" data-tip="%s"/>',
                $padL + $gw * $i, $padT, $gw, $plotH,
                e($m['label'] . ': revenue $' . money($m['revenue']) . ', expenses $' . money($m['cost']) . ', profit ' . self::signed($m['net'])),
                e((string) json_encode($tip))
            );
        }
        $line = $n > 1
            ? sprintf('<polyline points="%s" class="line s3"/>', implode(' ', array_map(static fn($p) => sprintf('%.1f,%.1f', $p[0], $p[1]), $points)))
            : '';
        $dots = implode('', array_map(static fn($p) => sprintf('<circle cx="%.1f" cy="%.1f" r="4" class="dot s3"/>', $p[0], $p[1]), $points));

        return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" class="chart" role="group" aria-label="Revenue, expenses and profit by month">'
            . implode('', $out) . implode('', $bars) . $line . $dots . implode('', $hits) . '</svg>';
    }

    /**
     * A bar from the baseline to $yv with 4px rounded corners at the data end
     * only (square on the baseline); grows down for negative values.
     */
    private static function bar(float $x, float $bw, float $y0, float $yv, string $cls): string
    {
        $hgt = abs($y0 - $yv);
        if ($hgt < 0.5) {
            return '';
        }
        $r = min(4.0, $bw / 2, $hgt);
        if ($yv < $y0) { // up
            $d = sprintf('M%.1f,%.1f V%.1f Q%.1f,%.1f %.1f,%.1f H%.1f Q%.1f,%.1f %.1f,%.1f V%.1f Z',
                $x, $y0, $yv + $r, $x, $yv, $x + $r, $yv, $x + $bw - $r, $x + $bw, $yv, $x + $bw, $yv + $r, $y0);
        } else { // down
            $d = sprintf('M%.1f,%.1f V%.1f Q%.1f,%.1f %.1f,%.1f H%.1f Q%.1f,%.1f %.1f,%.1f V%.1f Z',
                $x, $y0, $yv - $r, $x, $yv, $x + $r, $yv, $x + $bw - $r, $x + $bw, $yv, $x + $bw, $yv - $r, $y0);
        }
        return '<path d="' . $d . '" class="bar ' . $cls . '"/>';
    }

    /**
     * Axis bounds snapped to a 1 / 2 / 2.5 / 5 x 10^k step, about 4 steps tall.
     * @return array{0: float, 1: float, 2: float} [min, max, step]
     */
    public static function niceScale(float $min, float $max): array
    {
        if ($max - $min < 1e-9) {
            $max = $min + 1;
        }
        $raw = ($max - $min) / 4;
        $mag = 10 ** floor(log10($raw));
        $step = $mag;
        foreach ([1, 2, 2.5, 5, 10] as $f) {
            if ($f * $mag >= $raw) {
                $step = $f * $mag;
                break;
            }
        }
        return [floor($min / $step) * $step, ceil($max / $step) * $step, $step];
    }

    /** $1.2k style tick label. */
    public static function short(float $v): string
    {
        $sign = $v < 0 ? '−' : '';
        $a = abs($v);
        if ($a >= 1000) {
            $k = $a / 1000;
            return $sign . '$' . rtrim(rtrim(number_format($k, $k >= 10 ? 0 : 1, '.', ''), '0'), '.') . 'k';
        }
        return $sign . '$' . number_format($a, 0);
    }

    public static function signed(float $v): string
    {
        return ($v < 0 ? '−$' : '$') . money(abs($v));
    }

    /** "Dec" or, for January and the first month shown, "Jan 2026". */
    private static function monthLabel(string $period, bool $first): string
    {
        $ts = strtotime($period . '-01');
        if ($ts === false) {
            return $period;
        }
        return ($first || date('n', $ts) === '1') ? date('M Y', $ts) : date('M', $ts);
    }
}
