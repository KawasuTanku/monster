<?php
declare(strict_types=1);
/** @var list<\Monster\Transaction> $txns */
/** @var \Monster\Transaction|null $edit */
/** @var list<\Monster\InventoryItem> $items */
/** @var array{type?: string, category?: string, from?: string, to?: string, q?: string, page?: int} $filters */
/** @var array{items: list<\Monster\Transaction>, total: int, page: int, perPage: int, pages: int} $pager */
/** @var list<\Monster\Account> $accounts active accounts */
/** @var array<string, \Monster\Account> $accountMap every account by id */
/** @var list<string> $categoryList */
/** @var string $stockCategory category for stock purchases */
/** @var array<string, array{label: string, from: string, to: string}> $presets */
/** @var string $activePreset */
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
use function Monster\csrfToken;
use function Monster\itemLabel;
use function Monster\trashIcon;
use function Monster\accountSelect;
?>
<h1>Transactions</h1>

<form method="post" action="/transactions/save" class="card form inline-form" id="txn-form"<?= $edit ? ' data-autoopen' : '' ?> data-stock-category="<?= e($stockCategory) ?>">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <input type="hidden" name="id" value="<?= $edit ? e($edit->id) : '' ?>">
    <div class="row">
        <label>Type
            <select name="type">
                <option value="sale"<?= $edit && $edit->type==='sale' ? ' selected' : '' ?>>Sale (money in)</option>
                <option value="expense"<?= $edit && $edit->type==='expense' ? ' selected' : '' ?>>Expense (money out)</option>
            </select>
        </label>
        <label>Amount ($)
            <input type="number" step="0.01" min="0" name="amount" required value="<?= $edit ? money($edit->amount) : '' ?>">
        </label>
        <label>Date
            <input type="date" name="date" required value="<?= $edit ? e($edit->date) : date('Y-m-d') ?>">
        </label>
        <?php if ($edit && $edit->customerId !== ''): ?>
            <label>Account
                <input type="text" value="Tab (cash comes in when paid)" disabled>
            </label>
        <?php else: ?>
            <label>Account
                <?= accountSelect($accounts, $edit ? $edit->accountId : '', $edit !== null, '', $edit ? ($accountMap[$edit->accountId] ?? null) : null) ?>
            </label>
        <?php endif; ?>
    </div>
    <div class="row">
        <label>Category
            <input type="text" name="category" list="cats" value="<?= $edit ? e($edit->category) : '' ?>" placeholder="e.g. <?= e($stockCategory) ?>, Retail, Fees">
        </label>
        <label class="wide">Note
            <input type="text" name="note" value="<?= $edit ? e($edit->note) : '' ?>" placeholder="optional">
        </label>
    </div>
    <details class="link-item">
        <summary>Link to inventory item</summary>
        <div class="row">
            <label>Item
                <select name="itemId" id="itemId">
                    <option value="">— none —</option>
                    <?php foreach ($items as $it): ?>
                        <?php if ($it->discontinued && $it->qtyOnHand === 0 && !($edit && $edit->itemId === $it->id)) continue; ?>
                        <option value="<?= e($it->id) ?>" data-price="<?= e(money($it->unitPrice)) ?>" data-cost="<?= e(money($it->unitCost)) ?>"<?= $edit && $edit->itemId === $it->id ? ' selected' : '' ?>><?= e(itemLabel($it)) ?> — $<?= e(money($it->unitPrice)) ?>/unit</option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Qty (units)
                <input type="number" step="1" min="0" name="qty" id="qty" value="<?= $edit ? e((string) $edit->qty) : '1' ?>">
            </label>
        </div>
        <p class="muted">Linking auto-fills the amount: a sale uses price × qty and takes the units off stock; an expense uses cost × qty and adds them.<?= $edit ? ' Changing the item, quantity or type here updates stock to match.' : '' ?> Selling several drinks at once is quicker on <a href="/sell">Sell</a>.</p>
    </details>
    <div class="actions">
        <button type="submit"><?= $edit ? 'Save changes' : 'Add transaction' ?></button>
        <?php if ($edit): ?><a class="btn" href="/transactions">Cancel</a><?php endif; ?>
    </div>
</form>

<button class="fab" data-form="txn-form" aria-label="Add transaction">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
</button>
<datalist id="cats">
    <?php foreach ($categoryList as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?>
</datalist>

<script>
(function(){
    function refill(form) {
        var sel = form.querySelector('select[name="itemId"]');
        var qty = form.querySelector('input[name="qty"]');
        if (!sel || !qty) return;
        var opt = sel.options[sel.selectedIndex];
        if (!opt || !opt.value) return;
        var n = Math.max(0, parseInt(qty.value || '1', 10) || 0);
        var amt = form.querySelector('input[name="amount"]');
        var type = form.querySelector('select[name="type"]');
        var cat = form.querySelector('input[name="category"]');
        var isExpense = type && type.value === 'expense';
        var unit = isExpense ? parseFloat(opt.getAttribute('data-cost')) : parseFloat(opt.getAttribute('data-price'));
        if (!isNaN(unit) && amt) {
            amt.value = (unit * n).toFixed(2);
        }
        if (cat && cat.value.trim() === '') cat.value = isExpense ? (form.getAttribute('data-stock-category') || 'Stock') : 'Retail';
    }
    document.addEventListener('change', function(e) {
        if (e.target.matches('select[name="itemId"]')) {
            var form = e.target.closest('form');
            if (form) refill(form);
        }
    });
    document.addEventListener('input', function(e) {
        if (e.target.matches('input[name="qty"]')) {
            var form = e.target.closest('form');
            if (form) refill(form);
        }
    });
})();
</script>

<?php
// Query string for the current filters, with overrides; '' and 'all' are dropped.
$query = static function (array $over = []) use ($filters): string {
    $p = array_merge([
        'type' => $filters['type'], 'category' => $filters['category'],
        'from' => $filters['from'], 'to' => $filters['to'], 'q' => $filters['q'],
    ], $over);
    return http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== 'all' && $v !== null));
};
$link = static fn(array $over = []): string => '/transactions' . (($q = $query($over)) !== '' ? '?' . $q : '');
$filtered = $query() !== '';
?>
<nav class="presets" aria-label="Date range">
    <?php foreach ($presets as $key => $p): ?>
        <a href="<?= e($link(['from' => $p['from'], 'to' => $p['to']])) ?>"<?= $activePreset === $key ? ' class="active" aria-current="true"' : '' ?>><?= e($p['label']) ?></a>
    <?php endforeach; ?>
</nav>
<form method="get" action="/transactions" class="filter-bar">
    <label class="grow">Search
        <input type="text" name="q" value="<?= e($filters['q']) ?>" placeholder="Note or category…">
    </label>
    <label>Type
        <select name="type">
            <option value="all"<?= $filters['type'] === 'all' ? ' selected' : '' ?>>All</option>
            <option value="sale"<?= $filters['type'] === 'sale' ? ' selected' : '' ?>>Sales</option>
            <option value="expense"<?= $filters['type'] === 'expense' ? ' selected' : '' ?>>Expenses</option>
        </select>
    </label>
    <label>Category
        <select name="category">
            <option value="">All</option>
            <?php foreach ($categoryList as $c): ?>
                <option value="<?= e($c) ?>"<?= $filters['category'] === $c ? ' selected' : '' ?>><?= e($c) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>From <input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
    <label>To <input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
    <button type="submit">Filter</button>
    <span class="filter-links">
        <?php if ($filtered): ?><a class="link" href="/transactions">Clear</a><?php endif; ?>
        <a class="link" href="/report/export<?= $query() !== '' ? '?' . e($query()) : '' ?>">Export CSV</a>
        <a class="link" href="/report<?= ($rq = $query(['q' => ''])) !== '' ? '?' . e($rq) : '' ?>">Report</a>
    </span>
</form>

<?php if (empty($txns)): ?>
    <p class="muted"><?= $filtered ? 'Nothing matches these filters. <a href="/transactions">Show everything</a>' : 'No transactions recorded yet.' ?></p>
<?php else: ?>
    <?php $itemMap = []; foreach ($items as $it) { $itemMap[$it->id] = $it; } ?>
    <table class="table">
        <thead><tr><th>Date</th><th>Type</th><th>Category</th><th class="num">Amount</th><th>Account</th><th>Note</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($txns as $t): ?>
            <tr>
                <td data-label="Date"><?= e($t->date) ?></td>
                <td data-label="Type"><?= e($t->type) ?></td>
                <td data-label="Category"><?= e($t->category) ?></td>
                <td class="num" data-label="Amount"><span class="<?= moneyClass($t->signed()) ?>">$<?= money($t->amount) ?></span></td>
                <td class="muted" data-label="Account"><?= $t->customerId !== '' ? 'Tab' : e(($accountMap[$t->accountId] ?? null)?->name ?? '—') ?></td>
                <td class="muted" data-label="Note"><?= e($t->note) ?><?= $t->itemId !== '' ? ' · ' . e(itemLabel($itemMap[$t->itemId] ?? null)) : '' ?></td>
                <td class="row-actions">
                    <form method="post" action="/transactions/duplicate" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($t->id) ?>">
                        <button type="submit" class="link" title="Duplicate as new entry" aria-label="Duplicate">dup</button>
                    </form>
                    <a href="/transactions?edit=<?= e($t->id) ?>">edit</a>
                    <form method="post" action="/transactions/delete" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($t->id) ?>">
                        <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete"><?= trashIcon() ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php $qs = static fn(int $p): string => $link(['page' => $p > 1 ? $p : null]); ?>
<div class="pager">
    <span class="muted"><?= e((string) $pager['total']) ?> entr<?= $pager['total'] === 1 ? 'y' : 'ies' ?><?= $pager['pages'] > 1 ? ' · page ' . $pager['page'] . ' of ' . $pager['pages'] : '' ?></span>
    <?php if ($pager['pages'] > 1): ?>
        <span class="pager-nav">
            <?php if ($pager['page'] > 1): ?><a class="link" href="<?= e($qs($pager['page'] - 1)) ?>">← Prev</a><?php endif; ?>
            <?php if ($pager['page'] < $pager['pages']): ?><a class="link" href="<?= e($qs($pager['page'] + 1)) ?>">Next →</a><?php endif; ?>
        </span>
    <?php endif; ?>
</div>
<?php endif; ?>
