<?php
declare(strict_types=1);
/** @var array{type: string, category: string, from: string, to: string} $filters */
/** @var array<string, array{label: string, from: string, to: string}> $presets */
/** @var ?string $activePreset */
/** @var array{revenue: float, expenses: float, net: float, sales: int, linkedSales: int, productRevenue: float, productCost: float, grossProfit: float, marginPct: ?float} $totals */
/** @var ?array{from: string, to: string, label: string} $prev */
/** @var ?array{revenue: float, expenses: float, net: float, sales: int, linkedSales: int, productRevenue: float, productCost: float, grossProfit: float, marginPct: ?float} $prevTotals */
/** @var list<array{period: string, label: string, revenue: float, cost: float, net: float, roiPct: float, cumNet: float, count: int}> $monthly */
/** @var list<array{id: string, label: string, units: float, sales: int, revenue: float, cost: float, profit: float, marginPct: ?float}> $products */
/** @var list<array{category: string, amount: float, count: int, sharePct: float}> $expenseCats */
/** @var list<string> $categories */
/** @var list<\Monster\Transaction> $txns */
/** @var list<\Monster\InventoryItem> $items */
use Monster\Charts;
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
use function Monster\itemLabel;
use function Monster\roiChartSvg;

$query = static fn(array $over = []): string => http_build_query(array_filter(
    $over + $filters,
    static fn($v) => $v !== '' && $v !== 'all'
));
$signed = static fn(float $v): string => Charts::signed($v);

/** "▲ 14% · was $720.00"; arrow and colour say whether the change is good. */
$delta = static function (float $cur, float $was, bool $upIsGood) use ($signed): string {
    if (abs($cur - $was) < 0.005) {
        return 'No change · was ' . e($signed($was));
    }
    $up = $cur > $was;
    $cls = $up === $upIsGood ? 'pos' : 'neg';
    $pct = abs($was) >= 0.005 ? number_format(abs($cur - $was) / abs($was) * 100, 0) . '%' : 'new';
    return '<span class="' . $cls . '">' . ($up ? '▲ ' : '▼ ') . $pct . '</span> · was ' . e($signed($was));
};
$unitsText = static fn(float $u): string => rtrim(rtrim(number_format($u, 2, '.', ','), '0'), '.') . ' can' . (abs($u - 1) < 1e-9 ? '' : 's');
?>
<h1>Report</h1>

<nav class="presets" aria-label="Date range">
    <?php foreach ($presets as $key => $p): ?>
        <a href="/report<?= ($q = $query(['from' => $p['from'], 'to' => $p['to']])) !== '' ? '?' . e($q) : '' ?>"<?= $activePreset === $key ? ' class="active" aria-current="true"' : '' ?>><?= e($p['label']) ?></a>
    <?php endforeach; ?>
</nav>

<form method="get" action="/report" class="filter-bar">
    <label>Type
        <select name="type">
            <option value="all"<?= $filters['type'] === 'all' ? ' selected' : '' ?>>All</option>
            <option value="sale"<?= $filters['type'] === 'sale' ? ' selected' : '' ?>>Sales</option>
            <option value="expense"<?= $filters['type'] === 'expense' ? ' selected' : '' ?>>Expenses</option>
        </select>
    </label>
    <label>Category
        <select name="category">
            <option value=""<?= $filters['category'] === '' ? ' selected' : '' ?>>All</option>
            <?php foreach ($categories as $c): ?>
                <option value="<?= e($c) ?>"<?= $filters['category'] === $c ? ' selected' : '' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>From <input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
    <label>To <input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
    <button type="submit">Filter</button>
    <a class="link" href="/report">Clear</a>
    <a class="link" href="/report/export?<?= e($query()) ?>">Export CSV</a>
    <a class="link" href="/report/export-pdf?<?= e($query()) ?>">Export PDF</a>
</form>

<section class="cards">
    <div class="stat">
        <div class="label">Revenue</div>
        <div class="value <?= moneyClass($totals['revenue']) ?>">$<?= money($totals['revenue']) ?></div>
        <?php if ($prevTotals): ?><div class="delta"><?= $delta($totals['revenue'], $prevTotals['revenue'], true) ?></div><?php endif; ?>
    </div>
    <div class="stat">
        <div class="label">Expenses</div>
        <div class="value <?= moneyClass(-$totals['expenses']) ?>">$<?= money($totals['expenses']) ?></div>
        <?php if ($prevTotals): ?><div class="delta"><?= $delta($totals['expenses'], $prevTotals['expenses'], false) ?></div><?php endif; ?>
    </div>
    <div class="stat highlight">
        <div class="label">Net profit</div>
        <div class="value <?= moneyClass($totals['net']) ?>"><?= e($signed($totals['net'])) ?></div>
        <?php if ($prevTotals): ?><div class="delta"><?= $delta($totals['net'], $prevTotals['net'], true) ?></div><?php endif; ?>
    </div>
    <div class="stat">
        <div class="label">Product margin</div>
        <div class="value"><?= $totals['marginPct'] !== null ? e(number_format($totals['marginPct'], 1)) . '%' : '—' ?></div>
        <div class="delta">
            <?php if ($totals['marginPct'] !== null): ?>
                <?= e($signed($totals['grossProfit'])) ?> on <?= $totals['linkedSales'] ?> of <?= $totals['sales'] ?> sales
                <?php if ($prevTotals && $prevTotals['marginPct'] !== null):
                    $pts = $totals['marginPct'] - $prevTotals['marginPct']; ?>
                    <br><?= abs($pts) < 0.05 ? 'No change' : '<span class="' . ($pts > 0 ? 'pos' : 'neg') . '">' . ($pts > 0 ? '▲ ' : '▼ ') . e(number_format(abs($pts), 1)) . ' pts</span>' ?> · was <?= e(number_format($prevTotals['marginPct'], 1)) ?>%
                <?php endif; ?>
            <?php else: ?>
                No sales linked to products
            <?php endif; ?>
        </div>
    </div>
</section>
<?php if ($prev): ?>
    <p class="muted small period-note">Compared with <?= e($prev['label']) ?><?= $filters['to'] > date('Y-m-d') && $filters['from'] <= date('Y-m-d') ? ' (the same point in the previous period)' : '' ?>.</p>
<?php endif; ?>
<p class="muted small period-note">Product margin = what item-linked sales earned minus those cans' average cost, as a share of their revenue. Unlike net profit, stock you bought but haven't sold yet doesn't count against it.</p>

<section class="card">
    <h2>Month by month</h2>
    <?php if ($monthly === []): ?>
        <p class="muted">No data in this period.</p>
    <?php else: ?>
        <div class="legend" aria-hidden="true">
            <span><i class="sw s1"></i>Revenue</span>
            <span><i class="sw s2"></i>Expenses</span>
            <span><i class="ln s3"></i>Profit</span>
        </div>
        <?= Charts::monthly($monthly) ?>
        <p class="muted small">Hover or tap a month for its numbers; the table below has them all.</p>
    <?php endif; ?>
</section>

<div class="grid-2 report-lists">
<section class="card">
    <h2>Best sellers</h2>
    <?php if ($products === []): ?>
        <p class="muted">No sales linked to products in this period. Link a sale to an inventory item to see it here.</p>
    <?php else:
        $maxP = max(array_map(static fn($p) => abs($p['profit']), $products)) ?: 1.0; ?>
        <p class="muted small">Profit per product: sales minus the cans' average cost.</p>
        <ol class="barlist">
        <?php foreach ($products as $p): ?>
            <li tabindex="0" data-tip="<?= e((string) json_encode(['title' => $p['label'], 'rows' => [
                    ['Profit', $signed($p['profit']), 's3'],
                    ['Revenue', '$' . money($p['revenue']), 'none'],
                    ['Cost of cans', '$' . money($p['cost']), 'none'],
                    ['Sold', $unitsText($p['units']), 'none'],
                    ['Margin', $p['marginPct'] !== null ? number_format($p['marginPct'], 1) . '%' : '—', 'none'],
                ]])) ?>">
                <span class="name"><?= e($p['label']) ?>
                    <span class="sub"><?= e($unitsText($p['units'])) ?><?= $p['marginPct'] !== null ? ' · ' . e(number_format($p['marginPct'], 0)) . '% margin' : '' ?></span>
                </span>
                <span class="track"><span class="fill <?= $p['profit'] < 0 ? 'loss' : 's3' ?>" style="width: <?= number_format(abs($p['profit']) / $maxP * 100, 1, '.', '') ?>%"></span></span>
                <span class="val"><?= e($signed($p['profit'])) ?></span>
            </li>
        <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Where the money goes</h2>
    <?php if ($expenseCats === []): ?>
        <p class="muted">No expenses in this period.</p>
    <?php else:
        $maxE = $expenseCats[0]['amount'] ?: 1.0; ?>
        <p class="muted small">Expenses by category, largest first.</p>
        <ol class="barlist">
        <?php foreach ($expenseCats as $c): ?>
            <li tabindex="0" data-tip="<?= e((string) json_encode(['title' => $c['category'], 'rows' => [
                    ['Spent', '$' . money($c['amount']), 's2'],
                    ['Share of expenses', number_format($c['sharePct'], 1) . '%', 'none'],
                    ['Entries', (string) $c['count'], 'none'],
                ]])) ?>">
                <span class="name"><?= e($c['category']) ?>
                    <span class="sub"><?= e(number_format($c['sharePct'], 0)) ?>% · <?= $c['count'] ?> entr<?= $c['count'] === 1 ? 'y' : 'ies' ?></span>
                </span>
                <span class="track"><span class="fill s2" style="width: <?= number_format($c['amount'] / $maxE * 100, 1, '.', '') ?>%"></span></span>
                <span class="val">$<?= money($c['amount']) ?></span>
            </li>
        <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</section>
</div>

<section class="card">
    <h2>Profit over time</h2>
    <?php $chart = roiChartSvg($monthly); ?>
    <?= $chart !== '' ? $chart : '<p class="muted">No data to chart yet.</p>' ?>
    <?php if ($chart !== ''): ?><p class="muted small">Running total of net profit, month by month.</p><?php endif; ?>
</section>

<?php if ($monthly !== []): ?>
    <h2>Monthly breakdown</h2>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th>Month</th><th class="num">Revenue</th><th class="num">Expenses</th><th class="num">Profit</th><th class="num">Net margin</th><th class="num">Entries</th><th class="num">Running profit</th></tr></thead>
        <tbody>
        <?php foreach ($monthly as $r): ?>
            <tr>
                <td data-label="Month"><?= e($r['label']) ?></td>
                <td class="num" data-label="Revenue">$<?= money($r['revenue']) ?></td>
                <td class="num" data-label="Expenses">$<?= money($r['cost']) ?></td>
                <td class="num <?= moneyClass($r['net']) ?>" data-label="Profit"><?= e($signed($r['net'])) ?></td>
                <td class="num" data-label="Net margin"><?= $r['revenue'] > 0 ? e(number_format($r['net'] / $r['revenue'] * 100, 1)) . '%' : '—' ?></td>
                <td class="num" data-label="Entries"><?= (int) $r['count'] ?></td>
                <td class="num <?= moneyClass($r['cumNet']) ?>" data-label="Running profit"><?= e($signed($r['cumNet'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>

<?php if ($txns !== []): ?>
    <?php $itemMap = []; foreach ($items as $it) { $itemMap[$it->id] = $it; } ?>
    <h2>All entries <span class="muted small">(<?= count($txns) ?>)</span></h2>
    <table class="table">
        <thead><tr><th>Date</th><th>Type</th><th>Category</th><th class="num">Amount</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach ($txns as $t): ?>
            <tr>
                <td data-label="Date"><?= e($t->date) ?></td>
                <td data-label="Type"><?= e($t->type) ?></td>
                <td data-label="Category"><?= e($t->category) ?></td>
                <td class="num" data-label="Amount"><span class="<?= moneyClass($t->signed()) ?>">$<?= money($t->amount) ?></span></td>
                <td class="muted" data-label="Note"><?= e($t->note) ?><?= $t->itemId !== '' ? ' · ' . e(itemLabel($itemMap[$t->itemId] ?? null)) : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php else: ?>
    <p class="muted">No entries in this period.</p>
<?php endif; ?>
