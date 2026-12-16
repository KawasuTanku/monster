<?php
declare(strict_types=1);

namespace Monster;

/**
 * Render the P&L report as a dependency-free PDF.
 *
 * Mirrors the on-screen report.php layout: summary stat cards for the
 * filtered period, a monthly cumulative-net bar chart, best sellers, expenses
 * by category, and the filtered transaction list. Built on the tiny Pdf writer so no third-party library is
 * required.
 */
final class ReportPdf
{
    /**
     * @param array{revenue: float, expenses: float, net: float, marginPct: ?float} $summary Report::totals()
     * @param list<array{period: string, label: string, revenue: float, cost: float, net: float, roiPct: float, cumNet: float, count: int}> $roiSeries
     * @param list<array{label: string, units: float, revenue: float, profit: float, marginPct: ?float}> $products Report::products()
     * @param list<array{category: string, amount: float, sharePct: float}> $expenseCats Report::expensesByCategory()
     * @param list<\Monster\Transaction> $txns
     * @param array{type?: string, category?: string, from?: string, to?: string} $filters
     */
    public static function build(
        array $summary,
        array $roiSeries,
        array $products,
        array $expenseCats,
        array $txns,
        array $filters,
        string $owner
    ): string {
        $pdf = new Pdf();
        $m = Pdf::margin();
        $w = Pdf::pageWidth() - 2 * $m;

        // ---- Title + meta (each line advances by its font size; no overlap) ----
        $pdf->line('Monster P&L Report', $m, 18.0, true, 8.0);
        $sub = 'Owner: ' . $owner;
        $filterBits = [];
        if (($filters['type'] ?? 'all') !== 'all') {
            $filterBits[] = 'type=' . $filters['type'];
        }
        if (!empty($filters['category'])) {
            $filterBits[] = 'category=' . $filters['category'];
        }
        if (!empty($filters['from'])) {
            $filterBits[] = 'from=' . $filters['from'];
        }
        if (!empty($filters['to'])) {
            $filterBits[] = 'to=' . $filters['to'];
        }
        if ($filterBits !== []) {
            $sub .= '  |  filters: ' . implode(', ', $filterBits);
        }
        $pdf->line($sub, $m, 9.0, false, 2.0);
        $pdf->line('Generated: ' . date('Y-m-d H:i'), $m, 9.0, false, 12.0);

        // ---- Summary stat cards (label above value, 4 columns) ----
        $pdf->line('Summary', $m, 13.0, true, 6.0);
        $statCols = [
            ['Revenue', '$' . number_format($summary['revenue'], 2)],
            ['Expenses', '$' . number_format($summary['expenses'], 2)],
            ['Net Profit', '$' . number_format($summary['net'], 2)],
            ['Product margin', $summary['marginPct'] !== null ? number_format($summary['marginPct'], 1) . '%' : '-'],
        ];
        $colW = $w / 4;
        $cardTop = $pdf->getY();
        $ci = 0;
        foreach ($statCols as [$label, $val]) {
            $cx = $m + $ci * $colW;
            $pdf->setY($cardTop);
            $pdf->line($label, $cx, 9.0, false, 2.0);
            $pdf->line($val, $cx, 13.0, true, 0.0);
            $ci++;
        }
        // Move below the tallest card.
        $pdf->setY($cardTop - 26);
        $pdf->down(8);

        // ---- Monthly cumulative net chart ----
        if ($roiSeries !== []) {
            $pdf->line('Cumulative Net Profit by Month', $m, 13.0, true, 8.0);
            $pdf->down(10);
            $chartSeries = array_map(static fn ($r) => ['label' => $r['label'], 'cumNet' => $r['cumNet']], $roiSeries);
            $pdf->barChart($chartSeries, $w);
            $pdf->down(8);
        }

        // ---- Best sellers ----
        if ($products !== []) {
            $pdf->line('Best Sellers', $m, 13.0, true, 6.0);
            $pdf->row([
                ['Product', $w * 0.40, 'L'],
                ['Units', $w * 0.12, 'R'],
                ['Revenue', $w * 0.16, 'R'],
                ['Profit', $w * 0.16, 'R'],
                ['Margin', $w * 0.16, 'R'],
            ], 16.0, true);
            foreach ($products as $p) {
                $pdf->row([
                    [mb_strlen($p['label']) > 40 ? mb_substr($p['label'], 0, 39) . '…' : $p['label'], $w * 0.40, 'L'],
                    [rtrim(rtrim(number_format($p['units'], 2, '.', ''), '0'), '.'), $w * 0.12, 'R'],
                    ['$' . number_format($p['revenue'], 2), $w * 0.16, 'R'],
                    [($p['profit'] < 0 ? '-$' : '$') . number_format(abs($p['profit']), 2), $w * 0.16, 'R'],
                    [$p['marginPct'] !== null ? number_format($p['marginPct'], 1) . '%' : '-', $w * 0.16, 'R'],
                ]);
            }
            $pdf->down(8);
        }

        // ---- Expenses by category ----
        if ($expenseCats !== []) {
            $pdf->line('Expenses by Category', $m, 13.0, true, 6.0);
            $pdf->row([
                ['Category', $w * 0.52, 'L'],
                ['Amount', $w * 0.24, 'R'],
                ['Share', $w * 0.24, 'R'],
            ], 16.0, true);
            foreach ($expenseCats as $c) {
                $pdf->row([
                    [$c['category'], $w * 0.52, 'L'],
                    ['$' . number_format($c['amount'], 2), $w * 0.24, 'R'],
                    [number_format($c['sharePct'], 1) . '%', $w * 0.24, 'R'],
                ]);
            }
            $pdf->down(8);
        }

        // ---- Transactions ----
        $pdf->line('Transactions', $m, 13.0, true, 6.0);
        if ($txns === []) {
            $pdf->line('No transactions in the selected range.', $m, 10.0, false, 8.0);
        } else {
            $pdf->row([
                ['Date', $w * 0.16, 'L'],
                ['Type', $w * 0.12, 'L'],
                ['Category', $w * 0.20, 'L'],
                ['Amount', $w * 0.14, 'R'],
                ['', $w * 0.04, 'L'], // spacer so Amount/Note headers don't abut
                ['Note', $w * 0.34, 'L'],
            ], 14.0, true);
            foreach ($txns as $t) {
                $pdf->row([
                    [$t->date, $w * 0.16, 'L'],
                    [ucfirst($t->type), $w * 0.12, 'L'],
                    [$t->category, $w * 0.20, 'L'],
                    ['$' . number_format($t->amount, 2), $w * 0.14, 'R'],
                    ['', $w * 0.04, 'L'],
                    [mb_strlen($t->note) > 38 ? mb_substr($t->note, 0, 37) . '…' : $t->note, $w * 0.34, 'L'],
                ]);
            }
        }

        return $pdf->output();
    }
}
