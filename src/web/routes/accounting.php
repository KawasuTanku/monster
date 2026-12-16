<?php
declare(strict_types=1);
/**
 * Accounting: money accounts, transfers, owner money, counts.
 *
 * Included from handle_request() in web/index.php, so $app, $uri, $method,
 * $user and $isAdmin are in scope. A matched route returns (null); the file
 * ends by returning false so the dispatcher tries the next one.
 */
use Monster\Auth;
use Monster\Transaction;
use Monster\InventoryItem;
use Monster\Customer;
use Monster\TabPayment;
use Monster\Account;
use Monster\CashEntry;
use function Monster\e;
use function Monster\csrfToken;
use function Monster\csrfValid;
use function Monster\setFlash;
use function Monster\itemLabel;
use function Monster\money;

/** @var Monster\App $app */
/** @var string $uri */
/** @var string $method */
/** @var string $user */
/** @var bool $isAdmin */

// ---- Accounting: money accounts, transfers, owner money, counts (all
// authenticated users; adding / editing accounts is admin-only) ----
// The page used to live at /cash: send old links and bookmarks to it.
if (($uri === '/cash' || str_starts_with($uri, '/cash/')) && $method === 'GET') {
    $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: /accounting' . ($qs !== '' ? '?' . $qs : ''), true, 301); return;
}

if ($uri === '/accounting' && $method === 'GET') {
    $filters = [
        'from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : '',
        'to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : '',
    ];
    $selected = $app->accounts->find((string) ($_GET['account'] ?? ''));
    $editAccount = $isAdmin ? $app->accounts->find((string) ($_GET['editAccount'] ?? '')) : null;
    return view('accounting', [
        'title' => 'Accounting', 'user' => $user, 'isAdmin' => $isAdmin,
        'balances' => $app->cash->balances(),
        'totalCash' => $app->cash->totalCash(),
        'owedToOwner' => $app->cash->owedToOwner(),
        'accounts' => $app->accounts->active(),
        // Real money only: an "Owed to owner" account cannot be counted, and
        // the owner's own money in / draws go to and from real accounts.
        'moneyAccounts' => array_values(array_filter($app->accounts->active(), static fn(Account $a): bool => !$a->isOwed())),
        'allAccounts' => $app->accounts->all(),
        'accountMap' => $app->accounts->map(),
        'entries' => array_slice($app->cashEntries->all(), 0, 25),
        'flow' => $app->cash->cashFlow($filters),
        'filters' => $filters,
        'selected' => $selected,
        'ledger' => $selected !== null ? array_reverse($app->cash->ledger($selected)) : [],
        'editAccount' => $editAccount,
        'unassigned' => $app->cash->unassignedCount(),
    ]);
}

if ($uri === '/accounting/transfer' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $from = $app->accounts->findActive((string) ($_POST['accountId'] ?? ''));
        $to = $app->accounts->findActive((string) ($_POST['toAccountId'] ?? ''));
        $amount = round(max(0.0, (float) ($_POST['amount'] ?? 0)), 2);
        if ($from === null || $to === null || $from->id === $to->id) {
            setFlash('Pick two different accounts for a transfer.');
        } elseif ($amount <= 0) {
            setFlash('Enter an amount greater than zero.');
        } else {
            $c = newCashEntry(CashEntry::KIND_TRANSFER, $from->id, $amount);
            $c->toAccountId = $to->id;
            $app->cashEntries->save($c);
            setFlash(match (true) {
                $to->isOwed() && !$from->isOwed() => 'Repaid you $' . money($amount) . ' from ' . $from->name . '.',
                $from->isOwed() && !$to->isOwed() => 'Recorded a $' . money($amount) . ' loan from you into ' . $to->name . '.',
                default => 'Moved $' . money($amount) . ' from ' . $from->name . ' to ' . $to->name . '.',
            });
        }
    }
    header('Location: /accounting'); return;
}

if ($uri === '/accounting/owner' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $account = $app->accounts->findActive((string) ($_POST['accountId'] ?? ''));
        $kind = ($_POST['direction'] ?? '') === 'out' ? CashEntry::KIND_OWNER_OUT : CashEntry::KIND_OWNER_IN;
        $amount = round(max(0.0, (float) ($_POST['amount'] ?? 0)), 2);
        if ($account === null || $account->isOwed() || $amount <= 0) {
            setFlash('Pick a money account and enter an amount greater than zero.');
        } else {
            $app->cashEntries->save(newCashEntry($kind, $account->id, $amount));
            setFlash(($kind === CashEntry::KIND_OWNER_IN ? 'Recorded $' . money($amount) . ' of your money into ' : 'Recorded a $' . money($amount) . ' draw from ') . $account->name . '.');
        }
    }
    header('Location: /accounting'); return;
}

if ($uri === '/accounting/count' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $account = $app->accounts->findActive((string) ($_POST['accountId'] ?? ''));
        $raw = trim((string) ($_POST['counted'] ?? ''));
        if ($account === null || $account->isOwed() || $raw === '' || !is_numeric($raw)) {
            setFlash('Pick a money account and enter the amount you counted.');
        } else {
            $counted = round((float) $raw, 2);
            $c = newCashEntry(CashEntry::KIND_COUNT, $account->id, 0.0);
            // What the app expected on that day, before this count.
            $expected = $app->cash->balance($account, $c->date);
            $c->counted = $counted;
            $c->amount = round($counted - $expected, 2);
            $app->cashEntries->save($c);
            $diff = $c->amount;
            setFlash(abs($diff) < 0.005
                ? $account->name . ' matches: $' . money($counted) . '.'
                : $account->name . ' counted $' . money($counted) . ', expected $' . money($expected)
                    . ' — ' . ($diff > 0 ? 'over' : 'short') . ' by $' . money(abs($diff)) . '. Balance corrected.');
        }
    }
    header('Location: /accounting'); return;
}

if ($uri === '/accounting/entry/delete' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null) && $app->cashEntries->delete((string) ($_POST['id'] ?? ''))) {
        setFlash('Deleted.');
    }
    header('Location: /accounting'); return;
}

if ($uri === '/accounting/accounts/save' && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /accounting'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $id = trim((string) ($_POST['id'] ?? ''));
        $a = $id !== '' ? $app->accounts->find($id) : null;
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($id !== '' && $a === null) {
            setFlash('Account not found.');
        } elseif ($name === '') {
            setFlash('Give the account a name.');
        } else {
            if ($a === null) {
                $a = new Account();
                $a->id = 'acct_' . bin2hex(random_bytes(6));
                $a->createdAt = time();
                $a->sortOrder = $app->accounts->nextSortOrder();
            }
            $a->name = $name;
            $kind = (string) ($_POST['kind'] ?? '');
            $a->kind = array_key_exists($kind, Account::KINDS) ? $kind : Account::KIND_CASH;
            $a->openingBalance = round((float) ($_POST['openingBalance'] ?? 0), 2);
            // For "Owed to owner" the form asks what the business owes you, a
            // positive amount; owing is stored as a negative balance.
            if ($a->isOwed()) {
                $a->openingBalance = -$a->openingBalance;
            }
            $a->openingDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['openingDate'] ?? '') ? $_POST['openingDate'] : '';
            $a->archived = ($_POST['archived'] ?? '') === '1';
            $app->accounts->save($a);
            setFlash('Account saved.');
        }
    }
    header('Location: /accounting'); return;
}

if ($uri === '/accounting/accounts/delete' && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /accounting'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $a = $app->accounts->find((string) ($_POST['id'] ?? ''));
        if ($a !== null) {
            if (accountInUse($app, $a->id)) {
                setFlash($a->name . ' has entries, so it cannot be deleted. Archive it instead.');
            } elseif (count($app->accounts->all()) <= 1) {
                setFlash('Keep at least one account.');
            } else {
                $app->accounts->delete($a->id);
                setFlash('Account deleted.');
            }
        }
    }
    header('Location: /accounting'); return;
}

return false;
