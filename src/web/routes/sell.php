<?php
declare(strict_types=1);
/**
 * Quick sale: tap the drinks sold, pick how they were paid (an account or a
 * customer's tab), done. Each drink becomes one linked sale, so stock, Best
 * sellers and Product margin stay complete.
 *
 * Included from handle_request() in web/index.php, so $app, $uri, $method,
 * $user and $isAdmin are in scope. A matched route returns (null); the file
 * ends by returning false so the dispatcher tries the next one.
 */
use Monster\Transaction;
use function Monster\csrfValid;
use function Monster\setFlash;
use function Monster\itemLabel;
use function Monster\money;

/** @var Monster\App $app */
/** @var string $uri */
/** @var string $method */
/** @var string $user */
/** @var bool $isAdmin */

if ($uri === '/sell' && $method === 'GET') {
    // Drinks on offer: anything not discontinued, plus discontinued ones still in stock.
    $items = array_values(array_filter($app->inv->all(), static fn($i): bool => !$i->discontinued || $i->qtyOnHand > 0));
    usort($items, static fn($a, $b): int => strcasecmp(itemLabel($a), itemLabel($b)));
    $accounts = array_values(array_filter($app->accounts->active(), static fn($a): bool => !$a->isOwed()));
    $customers = $app->customers->all();
    usort($customers, static fn($a, $b): int => strcasecmp($a->name, $b->name));
    $last = (string) ($_SESSION['sellPayTo'] ?? '');
    // From a customer's page: start with their tab chosen.
    $tab = isset($_GET['tab']) ? $app->customers->find((string) $_GET['tab']) : null;
    if ($tab !== null) {
        $last = 'tab:' . $tab->id;
    }
    return view('sell', [
        'title' => 'Sell', 'user' => $user, 'isAdmin' => $isAdmin,
        'items' => $items,
        'accounts' => $accounts,
        'customers' => $customers,
        'preselect' => (string) ($_GET['item'] ?? ''),
        // Default to how the last sale was paid, else the first cash account.
        'payTo' => $last !== '' ? $last : 'acct:' . ((array_values(array_filter($accounts, static fn($a): bool => $a->kind === \Monster\Account::KIND_CASH))[0] ?? $accounts[0] ?? null)?->id),
    ]);
}

if ($uri === '/sell/record' && $method === 'POST') {
    if (!csrfValid($_POST['csrf'] ?? null)) {
        setFlash('Your session expired, so nothing was saved. Please try again.');
        header('Location: /sell'); return;
    }
    // What was sold: qty[itemId] => cans.
    $lines = [];
    $listTotal = 0.0;
    foreach ((array) ($_POST['qty'] ?? []) as $id => $qty) {
        $qty = (int) $qty;
        $item = $qty > 0 ? $app->inv->find((string) $id) : null;
        if ($item !== null) {
            $amount = round($qty * $item->unitPrice, 2);
            $lines[] = ['item' => $item, 'qty' => $qty, 'amount' => $amount];
            $listTotal += $amount;
        }
    }
    if ($lines === []) {
        setFlash('Pick at least one drink.');
        header('Location: /sell'); return;
    }

    // Paid into an account, or put on a customer's tab.
    $payTo = (string) ($_POST['payTo'] ?? '');
    $accountId = '';
    $customer = null;
    if (str_starts_with($payTo, 'tab:')) {
        $customer = $app->customers->find(substr($payTo, 4));
    } elseif (str_starts_with($payTo, 'acct:')) {
        $acct = $app->accounts->findActive(substr($payTo, 5));
        $accountId = $acct !== null && !$acct->isOwed() ? $acct->id : '';
    }
    if ($customer === null && $accountId === '') {
        setFlash('Choose how it was paid.');
        header('Location: /sell'); return;
    }

    // A different total (a deal, a discount) is spread across the drinks in
    // proportion to their list price; the last one takes the rounding.
    $total = isset($_POST['total']) && $_POST['total'] !== '' ? max(0.0, round((float) $_POST['total'], 2)) : $listTotal;
    if (abs($total - $listTotal) >= 0.005) {
        $left = $total;
        foreach ($lines as $n => &$line) {
            $line['amount'] = $n === count($lines) - 1
                ? round($left, 2)
                : round($listTotal > 0 ? $total * $line['amount'] / $listTotal : $total / count($lines), 2);
            $left -= $line['amount'];
        }
        unset($line);
    }

    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['date'] ?? '')) ? (string) $_POST['date'] : date('Y-m-d');
    $note = trim((string) ($_POST['note'] ?? ''));
    $category = $app->categories->ensure('Retail');
    $units = 0;
    $touched = [];
    // Every line and its stock change are saved together, or not at all.
    $app->storage->transaction(static function () use ($app, $lines, $category, $note, $date, $accountId, $customer, &$units, &$touched): void {
        foreach ($lines as $line) {
            $t = new Transaction();
            $t->id = bin2hex(random_bytes(12));
            $t->type = Transaction::TYPE_SALE;
            $t->amount = $line['amount'];
            $t->category = $category;
            $t->note = $note;
            $t->date = $date;
            $t->createdAt = time();
            $t->itemId = $line['item']->id;
            $t->qty = (float) $line['qty'];
            $t->accountId = $accountId;
            $t->customerId = $customer?->id ?? '';
            $touched[] = $app->stock->apply($t);
            $app->txns->save($t);
            $units += $line['qty'];
        }
    });
    $_SESSION['sellPayTo'] = $payTo;
    $where = $customer !== null ? 'on ' . $customer->name . "'s tab" : 'to ' . ($app->accounts->find($accountId)?->name ?? 'the account');
    setFlash('Sold ' . $units . ' unit' . ($units === 1 ? '' : 's') . ' for $' . money($total) . ', ' . $where . '.' . \Monster\Stock::shortWarning($touched));
    header('Location: /sell'); return;
}

return false;
