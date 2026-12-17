<?php

declare(strict_types=1);

namespace Monster;

/**
 * Figures for the Report page and its PDF: totals for a filtered period, the
 * same totals for the period before it, product performance and where the
 * money went. Every method takes the same filters as the page
 * (type / category / from / to), so all the numbers on screen agree.
 */
final class Report
{
    public function __construct(private TransactionRepository $txns, private InventoryRepository $inv) {}

    /**
     * Date presets for the filter bar, relative to $today (YYYY-MM-DD).
     * @return array<string, array{label: string, from: string, to: string}>
     */
    public static function presets(string $today): array
    {
        $t = new \DateTimeImmutable($today);
        $month = $t->modify('first day of this month');
        $lastMonth = $month->modify('-1 month');
        return [
            'this-month' => ['label' => 'This month', 'from' => $month->format('Y-m-d'), 'to' => $month->format('Y-m-t')],
            'last-month' => ['label' => 'Last month', 'from' => $lastMonth->format('Y-m-d'), 'to' => $lastMonth->format('Y-m-t')],
            'last-3-months' => ['label' => 'Last 3 months', 'from' => $month->modify('-2 months')->format('Y-m-d'), 'to' => $month->format('Y-m-t')],
            'this-year' => ['label' => 'This year', 'from' => $t->format('Y') . '-01-01', 'to' => $t->format('Y') . '-12-31'],
            'last-year' => ['label' => 'Last year', 'from' => ((int) $t->format('Y') - 1) . '-01-01', 'to' => ((int) $t->format('Y') - 1) . '-12-31'],
            'all' => ['label' => 'All time', 'from' => '', 'to' => ''],
        ];
    }

    /** The preset key matching a from/to pair, or null for a custom range. */
    public static function activePreset(string $from, string $to, string $today): ?string
    {
        foreach (self::presets($today) as $key => $p) {
            if ($p['from'] === $from && $p['to'] === $to) {
                return $key;
            }
        }
        return null;
    }

    /**
     * The period to compare [from, to] against, or null when there is no
     * complete range. A range that runs past today is compared up to the same
     * point: this month so far (Dec 1-16) against Nov 1-16, not all of November.
     * Whole calendar months step back by the same number of months; any other
     * range is compared with the same number of days just before it.
     *
     * @return array{from: string, to: string, label: string}|null
     */
    public static function previousPeriod(string $from, string $to, string $today): ?array
    {
        if (!self::isDate($from) || !self::isDate($to) || $to < $from) {
            return null;
        }
        $f = new \DateTimeImmutable($from);
        $t = new \DateTimeImmutable($to);
        $partial = $from <= $today && $today < $to; // the range is still running
        $end = $partial ? new \DateTimeImmutable($today) : $t;
        $days = (int) $f->diff($end)->days; // days after `from` covered so far

        $wholeMonths = $f->format('d') === '01' && $t->format('Y-m-d') === $t->format('Y-m-t');
        if ($wholeMonths) {
            $n = ((int) $t->format('Y') - (int) $f->format('Y')) * 12 + (int) $t->format('n') - (int) $f->format('n') + 1;
            $pFrom = $f->modify("-$n months");
            $pLast = $pFrom->modify("+$n months")->modify('-1 day');
            // A finished range compares with the whole previous one (September
            // with all of August); a running one with the same days so far.
            $pTo = $partial ? min($pFrom->modify("+$days days"), $pLast) : $pLast;
        } else {
            $pTo = $f->modify('-1 day');
            $pFrom = $pTo->modify("-$days days");
        }
        $year = (new \DateTimeImmutable($today))->format('Y');
        $fmt = static fn(\DateTimeImmutable $d): string => $d->format('Y') === $year ? $d->format('M j') : $d->format('M j, Y');
        return [
            'from' => $pFrom->format('Y-m-d'),
            'to' => $pTo->format('Y-m-d'),
            'label' => $fmt($pFrom) . ' – ' . $fmt($pTo),
        ];
    }

    /**
     * Revenue, expenses and profit for the filtered period, plus the product
     * margin: what item-linked sales earned over what those units cost (the
     * item's average cost when each was sold). Unlike counting every restock as a cost, stock that
     * is still on the shelf does not make a period look worse.
     *
     * @param array{type?: string, category?: string, from?: string, to?: string} $filters
     * @return array{revenue: float, expenses: float, net: float, sales: int, linkedSales: int, productRevenue: float, productCost: float, grossProfit: float, marginPct: ?float}
     */
    public function totals(array $filters): array
    {
        $revenue = 0.0;
        $expenses = 0.0;
        $sales = 0;
        foreach ($this->txns->filtered($filters) as $t) {
            if ($t->type === Transaction::TYPE_EXPENSE) {
                $expenses += $t->amount;
            } else {
                $revenue += $t->amount;
                $sales++;
            }
        }
        $pRev = 0.0;
        $pCost = 0.0;
        $linked = 0;
        foreach ($this->products($filters) as $p) {
            $pRev += $p['revenue'];
            $pCost += $p['cost'];
            $linked += $p['sales'];
        }
        return [
            'revenue' => round($revenue, 2),
            'expenses' => round($expenses, 2),
            'net' => round($revenue - $expenses, 2),
            'sales' => $sales,
            'linkedSales' => $linked,
            'productRevenue' => round($pRev, 2),
            'productCost' => round($pCost, 2),
            'grossProfit' => round($pRev - $pCost, 2),
            'marginPct' => $pRev > 0 ? round(($pRev - $pCost) / $pRev * 100, 1) : null,
        ];
    }

    /**
     * Item-linked sales per product, best profit first. Cost is units sold x
     * the item's average cost per unit when each sale was made.
     *
     * @param array{type?: string, category?: string, from?: string, to?: string} $filters
     * @return list<array{id: string, label: string, units: float, sales: int, revenue: float, cost: float, profit: float, marginPct: ?float}>
     */
    public function products(array $filters): array
    {
        $items = [];
        foreach ($this->inv->all() as $it) {
            $items[$it->id] = $it;
        }
        $rows = [];
        foreach ($this->txns->filtered($filters) as $t) {
            if ($t->type !== Transaction::TYPE_SALE || $t->itemId === '' || !isset($items[$t->itemId])) {
                continue;
            }
            $item = $items[$t->itemId];
            $r = $rows[$t->itemId] ?? ['id' => $t->itemId, 'label' => itemLabel($item), 'units' => 0.0, 'sales' => 0, 'revenue' => 0.0, 'cost' => 0.0];
            $r['units'] += $t->qty;
            $r['sales']++;
            $r['revenue'] += $t->amount;
            // The cost recorded with the sale; older rows without one fall
            // back to the item's cost today.
            $r['cost'] += $t->qty * ($t->unitCost ?? $item->unitCost);
            $rows[$t->itemId] = $r;
        }
        $out = [];
        foreach ($rows as $r) {
            $r['revenue'] = round($r['revenue'], 2);
            $r['cost'] = round($r['cost'], 2);
            $r['profit'] = round($r['revenue'] - $r['cost'], 2);
            $r['marginPct'] = $r['revenue'] > 0 ? round($r['profit'] / $r['revenue'] * 100, 1) : null;
            $out[] = $r;
        }
        usort($out, static fn(array $a, array $b): int => $b['profit'] <=> $a['profit'] ?: strcasecmp($a['label'], $b['label']));
        return $out;
    }

    /**
     * Expenses per category, largest first, with each one's share of the total.
     *
     * @param array{type?: string, category?: string, from?: string, to?: string} $filters
     * @return list<array{category: string, amount: float, count: int, sharePct: float}>
     */
    public function expensesByCategory(array $filters): array
    {
        $map = [];
        $total = 0.0;
        foreach ($this->txns->filtered($filters) as $t) {
            if ($t->type !== Transaction::TYPE_EXPENSE) {
                continue;
            }
            $c = $t->category !== '' ? $t->category : '(no category)';
            $map[$c] ??= ['category' => $c, 'amount' => 0.0, 'count' => 0];
            $map[$c]['amount'] += $t->amount;
            $map[$c]['count']++;
            $total += $t->amount;
        }
        $out = [];
        foreach ($map as $row) {
            $row['amount'] = round($row['amount'], 2);
            $row['sharePct'] = $total > 0 ? round($row['amount'] / $total * 100, 1) : 0.0;
            $out[] = $row;
        }
        usort($out, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount'] ?: strcasecmp($a['category'], $b['category']));
        return $out;
    }

    private static function isDate(string $d): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
    }
}
