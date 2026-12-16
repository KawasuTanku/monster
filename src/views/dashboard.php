<?php
declare(strict_types=1);
/** @var array{revenue: float, expenses: float, net: float, by_category: array<string,float>} $summary */
/** @var list<\Monster\Transaction> $recent */
/** @var float $stockValue */
/** @var list<array{account: \Monster\Account, balance: float, lastCount: ?\Monster\CashEntry}> $cashBalances */
/** @var float $totalCash */
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
?>
<h1>Dashboard</h1>
<section class="cards">
    <div class="stat">
        <div class="label">Revenue</div>
        <div class="value <?= moneyClass($summary['revenue']) ?>">$<?= money($summary['revenue']) ?></div>
    </div>
    <div class="stat">
        <div class="label">Expenses</div>
        <div class="value <?= moneyClass(-$summary['expenses']) ?>">$<?= money($summary['expenses']) ?></div>
    </div>
    <div class="stat highlight">
        <div class="label">Net Profit</div>
        <div class="value <?= moneyClass($summary['net']) ?>">$<?= money($summary['net']) ?></div>
    </div>
    <div class="stat">
        <div class="label">Stock value</div>
        <div class="value">$<?= money($stockValue) ?></div>
    </div>
    <div class="stat<?= $receivables > 0 ? ' danger' : '' ?>">
        <div class="label">Receivables <span class="muted">· <a href="/tabs">tabs</a></span></div>
        <div class="value">$<?= money($receivables) ?></div>
    </div>
</section>

<h2>Cash on hand <span class="muted small">· <a href="/accounting">accounting</a></span></h2>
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
</section>

<?php if (!empty($lowItems)): ?>
<section class="card">
    <h2>⚠ Low Stock</h2>
    <p><?= count($lowItems) ?> item(s) need reordering. <a href="/inventory">View details →</a></p>
</section>
<?php endif; ?>

<h2>By category</h2>
<?php if (empty($summary['by_category'])): ?>
    <p class="muted">No transactions yet.</p>
<?php else: ?>
    <table class="table">
        <thead><tr><th>Category</th><th class="num">Net</th></tr></thead>
        <tbody>
        <?php foreach ($summary['by_category'] as $cat => $val): ?>
            <tr><td data-label="Category"><?= e($cat ?: '(uncategorized)') ?></td>
                <td class="num <?= moneyClass($val) ?>" data-label="Net">$<?= money($val) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<h2>Recent activity</h2>
<?php if (empty($recent)): ?>
    <p class="muted">Nothing recorded yet. <a href="/transactions">Add your first entry →</a></p>
<?php else: ?>
    <table class="table">
        <thead><tr><th>Date</th><th>Type</th><th>Category</th><th class="num">Amount</th><th>Note</th></tr></thead>
        <tbody>
        <?php foreach (array_slice($recent, 0, 8) as $t): ?>
            <tr>
                <td data-label="Date"><?= e($t->date) ?></td>
                <td data-label="Type"><?= e($t->type) ?></td>
                <td data-label="Category"><?= e($t->category) ?></td>
                <td class="num" data-label="Amount"><span class="<?= moneyClass($t->signed()) ?>">$<?= money($t->amount) ?></span></td>
                <td class="muted" data-label="Note"><?= e($t->note) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
