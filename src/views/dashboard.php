<?php
declare(strict_types=1);
/** @var array{revenue: float, expenses: float, net: float, sales: int, marginPct: ?float} $month this month so far */
/** @var array{label: string, from: string, to: string} $monthRange */
/** @var ?array{from: string, to: string, label: string} $prev the same days last month */
/** @var ?array{revenue: float, expenses: float, net: float} $prevMonth */
/** @var array{net: float} $year this year so far */
/** @var array{net: float} $allTime */
/** @var list<\Monster\Transaction> $recent */
/** @var array<string, \Monster\Account> $accountMap */
/** @var list<\Monster\InventoryItem> $items */
/** @var list<array{customer: \Monster\Customer, balance: float}> $owed */
/** @var list<array{item: \Monster\InventoryItem, qty: int, cost: float}> $reorder */
/** @var float $stockValue */
/** @var list<array{account: \Monster\Account, balance: float, lastCount: ?\Monster\CashEntry}> $cashBalances */
/** @var float $totalCash */
use Monster\Charts;
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
use function Monster\itemLabel;
use function Monster\changeNote;

$signed = static fn(float $v): string => Charts::signed($v);
$itemMap = [];
foreach ($items as $it) {
    $itemMap[$it->id] = $it;
}
$owedTotal = array_sum(array_column($owed, 'balance'));
?>
<div class="page-head">
    <h1>Dashboard</h1>
    <a class="btn primary" href="/sell">Record a sale</a>
</div>

<h2><?= e(date('F', strtotime($monthRange['from']))) ?> so far <span class="muted small">· <a href="/report?from=<?= e($monthRange['from']) ?>&amp;to=<?= e($monthRange['to']) ?>">full report</a></span></h2>
<section class="cards">
    <div class="stat">
        <div class="label">Revenue</div>
        <div class="value <?= moneyClass($month['revenue']) ?>">$<?= money($month['revenue']) ?></div>
        <?php if ($prevMonth): ?><div class="delta"><?= changeNote($month['revenue'], $prevMonth['revenue'], true) ?></div><?php endif; ?>
    </div>
    <div class="stat">
        <div class="label">Expenses</div>
        <div class="value <?= moneyClass(-$month['expenses']) ?>">$<?= money($month['expenses']) ?></div>
        <?php if ($prevMonth): ?><div class="delta"><?= changeNote($month['expenses'], $prevMonth['expenses'], false) ?></div><?php endif; ?>
    </div>
    <div class="stat highlight">
        <div class="label">Profit</div>
        <div class="value <?= moneyClass($month['net']) ?>"><?= e($signed($month['net'])) ?></div>
        <?php if ($prevMonth): ?><div class="delta"><?= changeNote($month['net'], $prevMonth['net'], true) ?></div><?php endif; ?>
    </div>
</section>
<p class="period-note muted small">
    <?php if ($prev): ?>Compared with <?= e($prev['label']) ?>. <?php endif; ?>
    Profit this year: <span class="<?= moneyClass($year['net']) ?>"><?= e($signed($year['net'])) ?></span> · all time: <span class="<?= moneyClass($allTime['net']) ?>"><?= e($signed($allTime['net'])) ?></span>
</p>

<h2>Money <span class="muted small">· <a href="/accounting">accounting</a></span></h2>
<section class="cards cash-cards">
    <div class="stat highlight">
        <div class="label">Total cash</div>
        <div class="value <?= moneyClass($totalCash) ?>">$<?= money($totalCash) ?></div>
    </div>
    <?php foreach ($cashBalances as $b): ?>
    <a class="stat stat-link<?= $b['account']->isOwed() ? ' owed' : '' ?>" href="/accounting?account=<?= e($b['account']->id) ?>">
        <div class="label"><?= e($b['account']->name) ?></div>
        <?php if ($b['account']->isOwed()): ?>
            <div class="value">$<?= money(abs($b['balance'])) ?></div>
            <div class="muted small"><?= $b['balance'] <= 0.005 ? 'Business owes you' : 'You owe the business' ?></div>
        <?php else: ?>
            <div class="value <?= $b['balance'] < 0 ? 'neg' : '' ?>">$<?= money($b['balance']) ?></div>
        <?php endif; ?>
    </a>
    <?php endforeach; ?>
    <a class="stat stat-link<?= $owedTotal > 0 ? ' danger' : '' ?>" href="/tabs">
        <div class="label">Owed to you</div>
        <div class="value">$<?= money($owedTotal) ?></div>
        <div class="muted small"><?= count($owed) === 0 ? 'No open tabs' : count($owed) . ' open tab' . (count($owed) === 1 ? '' : 's') ?></div>
    </a>
</section>

<div class="dash-lists">
    <section class="card">
        <h2>Owed to you</h2>
        <?php if ($owed === []): ?>
            <p class="muted">Nobody owes you anything. <a href="/tabs">Tabs →</a></p>
        <?php else: ?>
            <ul class="plain-list">
                <?php foreach (array_slice($owed, 0, 5) as $o): ?>
                    <li><a href="/tabs/<?= e($o['customer']->id) ?>"><?= e($o['customer']->name) ?></a><span class="num">$<?= money($o['balance']) ?></span></li>
                <?php endforeach; ?>
            </ul>
            <p class="muted small"><a href="/tabs">All tabs →</a></p>
        <?php endif; ?>
    </section>
    <section class="card">
        <h2>Needs reorder</h2>
        <?php if ($reorder === []): ?>
            <p class="muted">Stock is fine. $<?= money($stockValue) ?> on the shelf. <a href="/inventory">Inventory →</a></p>
        <?php else: ?>
            <ul class="plain-list">
                <?php foreach (array_slice($reorder, 0, 5) as $r): ?>
                    <li><span><?= e(itemLabel($r['item'])) ?> <span class="muted small"><?= $r['item']->qtyOnHand < 0 ? 'short ' . -$r['item']->qtyOnHand : (int) $r['item']->qtyOnHand . ' left' ?></span></span><span class="num"><?= $r['qty'] > 0 ? 'order ' . (int) $r['qty'] : '' ?></span></li>
                <?php endforeach; ?>
            </ul>
            <p class="muted small"><a href="/inventory?view=reorder">Restock <?= count($reorder) ?> item<?= count($reorder) === 1 ? '' : 's' ?>, about $<?= money(array_sum(array_column($reorder, 'cost'))) ?> →</a></p>
        <?php endif; ?>
    </section>
</div>

<h2>Recent activity <span class="muted small">· <a href="/transactions">all transactions</a></span></h2>
<?php if ($recent === []): ?>
    <p class="muted">Nothing recorded yet. <a href="/sell">Record a sale →</a></p>
<?php else: ?>
    <table class="table">
        <thead><tr><th>Date</th><th>What</th><th class="num">Amount</th><th>Account</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $t): ?>
            <?php
            $what = $t->itemId !== '' ? itemLabel($itemMap[$t->itemId] ?? null, 'deleted item') . ' × ' . rtrim(rtrim(number_format($t->qty, 2, '.', ''), '0'), '.') : $t->category;
            $what .= $t->note !== '' ? ' · ' . $t->note : '';
            ?>
            <tr>
                <td data-label="Date"><?= e($t->date) ?></td>
                <td data-label="What"><?= e($t->type === 'sale' ? 'Sale' : 'Expense') ?> <span class="muted"><?= e($what) ?></span></td>
                <td class="num" data-label="Amount"><span class="<?= moneyClass($t->signed()) ?>"><?= e($signed($t->signed())) ?></span></td>
                <td class="muted" data-label="Account"><?= $t->customerId !== '' ? 'Tab' : e(($accountMap[$t->accountId] ?? null)?->name ?? '—') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
