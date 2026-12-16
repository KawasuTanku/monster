<?php
declare(strict_types=1);
/** @var \Monster\Customer $customer */
/** @var list<\Monster\Transaction> $charges */
/** @var list<\Monster\TabPayment> $payments */
/** @var float $balance */
/** @var list<\Monster\InventoryItem> $items */
/** @var list<\Monster\Account> $accounts accounts a payment can go into */
/** @var array<string, \Monster\Account> $accountMap every account by id */
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
use function Monster\csrfToken;
use function Monster\itemLabel;
use function Monster\trashIcon;
use function Monster\accountSelect;

$itemMap = [];
foreach ($items as $it) {
    $itemMap[$it->id] = $it;
}
// One statement, oldest first to work out the running balance, shown newest first.
$rows = [];
foreach ($charges as $t) {
    $what = $t->itemId !== '' ? itemLabel($itemMap[$t->itemId] ?? null, 'deleted item') . ' × ' . rtrim(rtrim(number_format($t->qty, 2, '.', ''), '0'), '.') : ($t->category !== '' ? $t->category : 'Charge');
    $rows[] = ['date' => $t->date, 'at' => $t->createdAt, 'kind' => 'charge', 'what' => $what, 'note' => $t->note, 'amount' => $t->amount, 'id' => $t->id];
}
foreach ($payments as $p) {
    $rows[] = ['date' => $p->date, 'at' => $p->createdAt, 'kind' => 'payment', 'what' => 'Payment' . (($accountMap[$p->accountId] ?? null) ? ' · ' . $accountMap[$p->accountId]->name : ''), 'note' => $p->note, 'amount' => -$p->amount, 'id' => $p->id];
}
usort($rows, static fn(array $a, array $b): int => [$a['date'], $a['at']] <=> [$b['date'], $b['at']]);
$running = 0.0;
foreach ($rows as &$r) {
    $running += $r['amount'];
    $r['balance'] = $running;
}
unset($r);
$rows = array_reverse($rows);
?>
<h1><?= e($customer->name) ?></h1>
<?php if ($customer->note !== ''): ?><p class="muted"><?= e($customer->note) ?></p><?php endif; ?>

<section class="cards">
    <div class="stat highlight">
        <div class="label">Owes you</div>
        <div class="value <?= moneyClass(-$balance) ?>">$<?= money($balance) ?></div>
    </div>
    <div class="stat">
        <div class="label">Total charged</div>
        <div class="value">$<?= money(array_sum(array_map(static fn($t) => $t->amount, $charges))) ?></div>
    </div>
    <div class="stat">
        <div class="label">Total paid</div>
        <div class="value">$<?= money(array_sum(array_map(static fn($p) => $p->amount, $payments))) ?></div>
    </div>
</section>

<div class="grid-2">
<section class="card" id="payment-form-section">
    <h2>Record payment</h2>
    <form method="post" action="/tabs/<?= e($customer->id) ?>/payment" class="form" id="payment-form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="row">
            <label>Amount ($)
                <span class="amount-fill">
                    <input type="number" step="0.01" min="0" name="amount" id="payment-amount" required inputmode="decimal">
                    <?php if ($balance > 0.005): ?><button type="button" class="small-btn" data-fill="<?= e(number_format($balance, 2, '.', '')) ?>">Paid in full</button><?php endif; ?>
                </span>
            </label>
            <label>Paid into
                <?= accountSelect($accounts) ?>
            </label>
        </div>
        <details class="sell-more">
            <summary>Date or note</summary>
            <div class="row">
                <label>Date <input type="date" name="date" required value="<?= date('Y-m-d') ?>"></label>
                <label class="wide">Note <input type="text" name="note" placeholder="optional"></label>
            </div>
        </details>
        <div class="actions"><button type="submit">Record payment</button></div>
    </form>
</section>

<section class="card">
    <h2>New sale on this tab</h2>
    <p class="muted">Pick the drinks on Sell; it goes on <?= e($customer->name) ?>'s tab and comes off stock.</p>
    <a class="btn primary" href="/sell?tab=<?= e($customer->id) ?>">Sell on this tab</a>
</section>
</div>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-fill]');
    if (!b) return;
    var input = b.closest('form').querySelector('input[name="amount"]');
    input.value = b.getAttribute('data-fill');
    input.focus();
});
</script>

<h2>Statement</h2>
<?php if ($rows === []): ?>
    <p class="muted">Nothing on this tab yet.</p>
<?php else: ?>
    <table class="table statement">
        <thead><tr><th>Date</th><th>What</th><th class="num">Amount</th><th class="num">Owes you</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td data-label="Date"><?= e($r['date']) ?></td>
                <td data-label="What"><?= e($r['what']) ?><?= $r['note'] !== '' ? ' <span class="muted">· ' . e($r['note']) . '</span>' : '' ?></td>
                <td class="num <?= $r['kind'] === 'payment' ? 'pos' : '' ?>" data-label="Amount"><?= $r['kind'] === 'payment' ? '−' : '+' ?>$<?= money(abs($r['amount'])) ?></td>
                <td class="num" data-label="Owes you">$<?= money($r['balance']) ?></td>
                <td class="row-actions">
                    <?php if ($r['kind'] === 'charge'): ?>
                        <a href="/transactions?edit=<?= e($r['id']) ?>">edit</a>
                    <?php else: ?>
                        <form method="post" action="/tabs/<?= e($customer->id) ?>/payment/delete" class="inline">
                            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                            <input type="hidden" name="id" value="<?= e($r['id']) ?>">
                            <button type="submit" class="link danger icon-btn" title="Delete payment" aria-label="Delete payment" data-confirm="Delete this $<?= e(money(abs($r['amount']))) ?> payment? The balance goes back up."><?= trashIcon() ?></button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<form method="post" action="/tabs/<?= e($customer->id) ?>/delete" class="inline delete-customer">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <button type="submit" class="danger" data-confirm="Delete this customer? Their sales stay in your records.">Delete customer</button>
</form>
