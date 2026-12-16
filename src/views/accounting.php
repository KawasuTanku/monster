<?php
declare(strict_types=1);
/** @var list<array{account: \Monster\Account, balance: float, lastCount: ?\Monster\CashEntry}> $balances */
/** @var float $totalCash real money only */
/** @var float $owedToOwner what the business owes the owner (positive) */
/** @var list<\Monster\Account> $moneyAccounts active accounts that hold real money */
/** @var list<\Monster\Account> $accounts active accounts */
/** @var list<\Monster\Account> $allAccounts every account, archived included */
/** @var array<string, \Monster\Account> $accountMap */
/** @var list<\Monster\CashEntry> $entries most recent cash entries */
/** @var array{months: list<array<string, mixed>>, totals: array<string, float>} $flow */
/** @var array{from: string, to: string} $filters */
/** @var ?\Monster\Account $selected */
/** @var list<array<string, mixed>> $ledger newest first */
/** @var ?\Monster\Account $editAccount */
/** @var int $unassigned */
/** @var bool $isAdmin */
use Monster\Account;
use Monster\CashEntry;
use function Monster\e;
use function Monster\money;
use function Monster\moneyClass;
use function Monster\csrfToken;
use function Monster\accountSelect;
use function Monster\trashIcon;

$acctName = static fn(string $id): string => ($accountMap[$id] ?? null)?->name ?? '?';
$needsSetup = array_reduce($allAccounts, static fn(bool $carry, Account $a): bool =>
    $carry && $a->openingDate === '' && abs($a->openingBalance) < 0.005, true);
$signed = static fn(float $v): string => ($v < 0 ? '−$' : '$') . money(abs($v));
$balanceNow = [];
foreach ($balances as $b) {
    $balanceNow[$b['account']->id] = $b['balance'];
}
// An "Owed to owner" balance is stored negative (the business owes you);
// show it as the positive amount owed.
$owedText = static fn(float $balance): string => $balance <= 0.005
    ? 'owes you $' . money(abs($balance))
    : 'you owe $' . money($balance);
$isOwedId = static fn(string $id): bool => ($accountMap[$id] ?? null)?->isOwed() ?? false;
$entryLabel = static function (CashEntry $c) use ($isOwedId): string {
    if ($c->kind === CashEntry::KIND_TRANSFER) {
        if ($isOwedId($c->toAccountId) && !$isOwedId($c->accountId)) return 'Repaid you';
        if ($isOwedId($c->accountId) && !$isOwedId($c->toAccountId)) return 'Loan from you';
    }
    return $c->label();
};
$hasOwed = array_filter($accounts, static fn(Account $a): bool => $a->isOwed()) !== [];
?>
<h1>Accounting</h1>
<p class="muted">Where your money is right now and how it moved: your accounts, transfers, your own money in and out, and counts. Profit is on the <a href="/report">Report</a>.</p>

<section class="cards">
    <div class="stat highlight">
        <div class="label">Total cash</div>
        <div class="value <?= moneyClass($totalCash) ?>"><?= $signed($totalCash) ?></div>
    </div>
    <?php foreach ($balances as $b): ?>
        <a class="stat stat-link<?= $b['account']->isOwed() ? ' owed' : '' ?><?= $selected && $selected->id === $b['account']->id ? ' selected' : '' ?>" href="/accounting?account=<?= e($b['account']->id) ?>">
            <div class="label"><?= e($b['account']->name) ?><?= $b['account']->archived ? ' (archived)' : '' ?></div>
            <?php if ($b['account']->isOwed()): ?>
                <div class="value"><?= $signed(-$b['balance']) ?></div>
                <div class="muted small"><?= $b['balance'] <= 0.005 ? 'Business owes you · not in total' : 'You owe the business · not in total' ?></div>
            <?php else: ?>
                <div class="value <?= $b['balance'] < 0 ? 'neg' : '' ?>"><?= $signed($b['balance']) ?></div>
                <div class="muted small"><?= $b['lastCount'] ? 'Counted ' . e($b['lastCount']->date) : 'Never counted' ?></div>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
</section>

<?php if ($needsSetup): ?>
    <div class="flash notice-setup">
        <strong>Start here:</strong> set each account's real balance as of today
        <?= $isAdmin ? '(<a href="#accounts">Accounts</a> below)' : '(ask an admin)' ?>.
        Entries dated before that day are treated as already included in it.
    </div>
<?php endif; ?>
<?php if ($unassigned > 0): ?>
    <p class="muted small"><?= $unassigned ?> older sale<?= $unassigned === 1 ? '' : 's' ?>, expense<?= $unassigned === 1 ? '' : 's' ?> or tab payment<?= $unassigned === 1 ? '' : 's' ?> have no account, so they are not in the balances above. They still count in profit and in cash flow.</p>
<?php endif; ?>

<div class="grid-3">
    <section class="card">
        <h2>Count money</h2>
        <p class="muted small">Count the cash box (or check the bank / Venmo app) and enter what is really there. Any difference is recorded and the balance corrected.</p>
        <form method="post" action="/accounting/count" class="form">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <div class="row">
                <label>Account <?= accountSelect($moneyAccounts) ?></label>
                <label>Amount counted ($)
                    <input type="number" step="0.01" name="counted" required inputmode="decimal">
                </label>
            </div>
            <div class="row">
                <label>Date <input type="date" name="date" required value="<?= date('Y-m-d') ?>"></label>
                <label>Note <input type="text" name="note" placeholder="optional"></label>
            </div>
            <div class="actions"><button type="submit">Save count</button></div>
        </form>
    </section>

    <section class="card">
        <h2>Move money</h2>
        <p class="muted small">E.g. deposit cash at the bank, or cash out Venmo. Not income or an expense.<?= $hasOwed ? ' To pay yourself back, move money into your “Owed to owner” account.' : '' ?></p>
        <form method="post" action="/accounting/transfer" class="form">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <div class="row">
                <label>From <?= accountSelect($accounts) ?></label>
                <label>To
                    <select name="toAccountId">
                        <?php foreach ($accounts as $i => $a): ?>
                            <option value="<?= e($a->id) ?>"<?= $i === 1 ? ' selected' : '' ?>><?= e($a->name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="row">
                <label>Amount ($) <input type="number" step="0.01" min="0.01" name="amount" required inputmode="decimal"></label>
                <label>Date <input type="date" name="date" required value="<?= date('Y-m-d') ?>"></label>
            </div>
            <div class="row"><label>Note <input type="text" name="note" placeholder="optional"></label></div>
            <div class="actions"><button type="submit">Move</button></div>
        </form>
    </section>

    <section class="card">
        <h2>Your own money</h2>
        <p class="muted small">Money you put in from your own pocket, or take out for yourself, for good. Not income or an expense. If the business should pay you back, use an “Owed to owner” account instead.</p>
        <form method="post" action="/accounting/owner" class="form">
            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
            <div class="row">
                <label>Type
                    <select name="direction">
                        <option value="in">I put money in</option>
                        <option value="out">I took money out</option>
                    </select>
                </label>
                <label>Account <?= accountSelect($moneyAccounts) ?></label>
            </div>
            <div class="row">
                <label>Amount ($) <input type="number" step="0.01" min="0.01" name="amount" required inputmode="decimal"></label>
                <label>Date <input type="date" name="date" required value="<?= date('Y-m-d') ?>"></label>
            </div>
            <div class="row"><label>Note <input type="text" name="note" placeholder="optional"></label></div>
            <div class="actions"><button type="submit">Save</button></div>
        </form>
    </section>
</div>

<?php if ($selected !== null): ?>
    <?php $flip = $selected->isOwed() ? -1.0 : 1.0; // show "Owed to owner" as amounts owed to you ?>
    <h2 id="ledger"><?= e($selected->name) ?> history <a class="muted small" href="/accounting">close</a></h2>
    <?php if ($selected->isOwed()): ?><p class="muted small">Positive amounts add to what the business owes you; negative ones are repayments.</p><?php endif; ?>
    <?php if ($ledger === []): ?>
        <p class="muted">No entries for this account<?= $selected->openingDate !== '' ? ' since ' . e($selected->openingDate) : '' ?>.</p>
    <?php endif; ?>
    <table class="table">
        <thead><tr><th>Date</th><th>Entry</th><th>Note</th><th class="num">Amount</th><th class="num"><?= $selected->isOwed() ? 'Owed to you' : 'Balance' ?></th></tr></thead>
        <tbody>
        <?php foreach ($ledger as $r): ?>
            <tr>
                <td data-label="Date"><?= e($r['date']) ?></td>
                <td data-label="Entry"><?= e($r['label']) ?></td>
                <td class="muted" data-label="Note"><?= e($r['note']) ?></td>
                <td class="num <?= $selected->isOwed() ? '' : moneyClass($r['amount']) ?>" data-label="Amount"><?= $signed($flip * $r['amount']) ?></td>
                <td class="num" data-label="Balance"><?= $signed($flip * $r['balance']) ?></td>
            </tr>
        <?php endforeach; ?>
            <tr class="opening">
                <td data-label="Date"><?= e($selected->openingDate ?: '—') ?></td>
                <td data-label="Entry">Opening balance</td>
                <td class="muted" data-label="Note"></td>
                <td class="num" data-label="Amount"></td>
                <td class="num" data-label="Balance"><?= $signed($flip * $selected->openingBalance) ?></td>
            </tr>
        </tbody>
    </table>
<?php endif; ?>

<h2>Cash flow by month</h2>
<p class="muted small">Money that actually came in and went out, whatever the account. Tab sales count when they are paid. Moves between accounts cancel out and are not shown. “From you” is money you put in or lent (including purchases you paid for yourself); “Paid to you” is draws and repayments.</p>
<form method="get" action="/accounting" class="filter-bar">
    <?php if ($selected): ?><input type="hidden" name="account" value="<?= e($selected->id) ?>"><?php endif; ?>
    <label>From <input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
    <label>To <input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
    <button type="submit">Apply</button>
    <?php if ($filters['from'] !== '' || $filters['to'] !== ''): ?><a class="link" href="/accounting">Clear</a><?php endif; ?>
</form>
<?php if ($flow['months'] === []): ?>
    <p class="muted">No money in or out in this period.</p>
<?php else: ?>
    <div class="table-wrap">
    <table class="table cash-flow">
        <thead><tr>
            <th>Month</th><th class="num">Sales</th><th class="num">Tab payments</th><th class="num">From you</th>
            <th class="num">Expenses</th><th class="num">Paid to you</th><th class="num">Count adj.</th><th class="num">Net change</th>
        </tr></thead>
        <tbody>
        <?php foreach (array_merge($flow['months'], [['label' => 'Total'] + $flow['totals']]) as $m): ?>
            <tr<?= $m['label'] === 'Total' ? ' class="total"' : '' ?>>
                <td data-label="Month"><?= e($m['label']) ?></td>
                <td class="num" data-label="Sales">$<?= money($m['sales']) ?></td>
                <td class="num" data-label="Tab payments">$<?= money($m['tabPayments']) ?></td>
                <td class="num" data-label="From you">$<?= money($m['ownerIn']) ?></td>
                <td class="num" data-label="Expenses">$<?= money($m['expenses']) ?></td>
                <td class="num" data-label="Paid to you">$<?= money($m['ownerOut']) ?></td>
                <td class="num <?= moneyClass($m['adjustments']) ?>" data-label="Count adj."><?= $signed($m['adjustments']) ?></td>
                <td class="num <?= moneyClass($m['net']) ?>" data-label="Net change"><strong><?= $signed($m['net']) ?></strong></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
<?php endif; ?>

<h2>Recent moves, draws and counts</h2>
<?php if ($entries === []): ?>
    <p class="muted">None yet.</p>
<?php else: ?>
    <table class="table">
        <thead><tr><th>Date</th><th>Type</th><th>Account</th><th class="num">Amount</th><th>Note</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($entries as $c): ?>
            <tr>
                <td data-label="Date"><?= e($c->date) ?></td>
                <td data-label="Type"><?= e($entryLabel($c)) ?></td>
                <td data-label="Account"><?= $c->kind === CashEntry::KIND_TRANSFER
                    ? e($acctName($c->accountId)) . ' → ' . e($acctName($c->toAccountId))
                    : e($acctName($c->accountId)) ?></td>
                <td class="num" data-label="Amount"><?php if ($c->kind === CashEntry::KIND_COUNT): ?>
                    $<?= money((float) $c->counted) ?>
                    <span class="<?= moneyClass($c->amount) ?>"><?= abs($c->amount) < 0.005 ? '(matched)' : '(' . ($c->amount > 0 ? 'over' : 'short') . ' $' . money(abs($c->amount)) . ')' ?></span>
                <?php else: ?>
                    $<?= money($c->amount) ?>
                <?php endif; ?></td>
                <td class="muted" data-label="Note"><?= e($c->note) ?></td>
                <td class="row-actions">
                    <form method="post" action="/accounting/entry/delete" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($c->id) ?>">
                        <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete" data-confirm="Delete this entry? Balances will be recalculated."><?= trashIcon() ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if ($isAdmin): ?>
<h2 id="accounts">Accounts</h2>
<table class="table">
    <thead><tr><th>Name</th><th>Kind</th><th class="num">Starting balance</th><th>As of</th><th class="num">Balance now</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($allAccounts as $a): ?>
        <tr>
            <td data-label="Name"><?= e($a->name) ?></td>
            <td data-label="Kind"><?= e(Account::KINDS[$a->kind] ?? $a->kind) ?></td>
            <td class="num muted" data-label="Starting balance"><?= $a->isOwed() ? $owedText($a->openingBalance) : $signed($a->openingBalance) ?></td>
            <td data-label="As of"><?= e($a->openingDate ?: 'the beginning') ?></td>
            <td class="num" data-label="Balance now"><strong><?= $a->isOwed() ? $owedText($balanceNow[$a->id] ?? 0.0) : $signed($balanceNow[$a->id] ?? 0.0) ?></strong></td>
            <td data-label="Status"><?= $a->archived ? 'Archived' : 'Active' ?></td>
            <td class="row-actions">
                <a href="/accounting?editAccount=<?= e($a->id) ?>#account-form">edit</a>
                <form method="post" action="/accounting/accounts/delete" class="inline">
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                    <input type="hidden" name="id" value="<?= e($a->id) ?>">
                    <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete" data-confirm="Delete this account? Only possible if nothing uses it."><?= trashIcon() ?></button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<form method="post" action="/accounting/accounts/save" class="card form" id="account-form">
    <h2><?= $editAccount ? 'Edit ' . e($editAccount->name) : 'Add an account' ?></h2>
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <input type="hidden" name="id" value="<?= $editAccount ? e($editAccount->id) : '' ?>">
    <div class="row">
        <label>Name <input type="text" name="name" required value="<?= $editAccount ? e($editAccount->name) : '' ?>" placeholder="e.g. Cash App"></label>
        <label>Kind
            <select name="kind">
                <?php foreach (Account::KINDS as $k => $label): ?>
                    <option value="<?= e($k) ?>"<?= $editAccount && $editAccount->kind === $k ? ' selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </div>
    <div class="row">
        <label>Starting balance ($)
            <input type="number" step="0.01" name="openingBalance" value="<?= $editAccount ? e(number_format(($editAccount->isOwed() ? -1 : 1) * $editAccount->openingBalance, 2, '.', '')) : '0.00' ?>" inputmode="decimal">
        </label>
        <label>As of (start of this day)
            <?php // A seeded account that was never set up suggests today, like a new one. ?>
            <input type="date" name="openingDate" value="<?= $editAccount && ($editAccount->openingDate !== '' || abs($editAccount->openingBalance) >= 0.005) ? e($editAccount->openingDate) : date('Y-m-d') ?>">
        </label>
    </div>
    <p class="muted small">The starting balance is what the account held at the start of that day; the current balance is worked out from it. For an <strong>Owed to owner</strong> account, enter what the business owed you that day (e.g. 150 for $150); then record purchases you pay for yourself with that account, and pay yourself back with <em>Move money</em> into it. Entries dated earlier are ignored for this account's balance; leave the date empty to count every entry.</p>
    <?php if ($editAccount): ?>
        <label class="inline-checkbox"><input type="checkbox" name="archived" value="1"<?= $editAccount->archived ? ' checked' : '' ?>> Archived (hidden from new entries)</label>
    <?php endif; ?>
    <div class="actions">
        <button type="submit"><?= $editAccount ? 'Save account' : 'Add account' ?></button>
        <?php if ($editAccount): ?><a class="btn" href="/accounting#accounts">Cancel</a><?php endif; ?>
    </div>
</form>
<?php endif; ?>
