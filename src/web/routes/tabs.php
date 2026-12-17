<?php
declare(strict_types=1);
/**
 * Tabs: customers, charges, payments.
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

// ---- Tabs (all authenticated users) ----
if ($uri === '/tabs' && $method === 'GET') {
    $customerBalances = [];
    foreach ($app->customers->all() as $c) {
        $customerBalances[$c->id] = $c->balance($app->tabs, $app->txns);
    }
    return view('tabs', [
        'title' => 'Tabs', 'user' => $user, 'isAdmin' => $isAdmin,
        'customers' => $app->customers->all(),
        'balances' => $customerBalances,
    ]);
}

if ($uri === '/tabs/new' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $name = trim($_POST['name'] ?? '');
        if ($name !== '') {
            $c = new Customer();
            $c->id = 'cust_' . bin2hex(random_bytes(8));
            $c->name = $name;
            $c->note = trim($_POST['note'] ?? '');
            $c->createdAt = time();
            $app->customers->save($c);
            setFlash('Customer added.');
        }
    }
    header('Location: /tabs'); return;
}

if (preg_match('#^/tabs/([a-zA-Z0-9_-]+)$#', $uri, $m) && $method === 'GET') {
    $customer = $app->customers->find($m[1]);
    if ($customer === null) {
        http_response_code(404);
        return view('tabs', ['title' => 'Not found', 'user' => $user, 'isAdmin' => $isAdmin, 'customers' => $app->customers->all(), 'balances' => []]);
    }
    $charges = $app->txns->forCustomer($customer->id);
    $payments = $app->tabs->forCustomer($customer->id);
    return view('tab-detail', [
        'title' => $customer->name, 'user' => $user, 'isAdmin' => $isAdmin,
        'customer' => $customer,
        'charges' => $charges,
        'payments' => $payments,
        'balance' => $customer->balance($app->tabs, $app->txns),
        'items' => $app->inv->all(),
        'accounts' => array_values(array_filter($app->accounts->active(), static fn($a): bool => !$a->isOwed())),
        'accountMap' => $app->accounts->map(),
    ]);
}

// Delete a tab payment entered by mistake: the balance goes back up and the
// money leaves the account it was paid into.
if (preg_match('#^/tabs/([a-zA-Z0-9_-]+)/payment/delete$#', $uri, $m) && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $p = $app->tabs->find((string) ($_POST['id'] ?? ''));
        if ($p !== null && $p->customerId === $m[1]) {
            $app->tabs->delete($p->id);
            setFlash('Payment of $' . money($p->amount) . ' deleted.');
        }
    }
    header('Location: /tabs/' . $m[1]); return;
}

if (preg_match('#^/tabs/([a-zA-Z0-9_-]+)/charge$#', $uri, $m) && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $customer = $app->customers->find($m[1]);
        if ($customer !== null) {
            $linkedItemId = trim($_POST['itemId'] ?? '');
            $linkedQty = max(0.0, (float) ($_POST['qty'] ?? 1));
            $amount = max(0.0, (float) ($_POST['amount'] ?? 0));
            $t = new Transaction();
            $t->id = bin2hex(random_bytes(12));
            $t->type = Transaction::TYPE_SALE;
            $t->amount = $amount;
            $t->category = $app->categories->ensure((string) ($_POST['category'] ?? 'Retail'));
            $t->note = trim($_POST['note'] ?? '');
            $t->date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : date('Y-m-d');
            $t->createdAt = time();
            $t->customerId = $customer->id;
            $t->itemId = $linkedItemId;
            $t->qty = $linkedQty;
            $touched = $app->storage->transaction(static function () use ($app, $t): array {
                $touched = [$app->stock->apply($t)];
                $app->txns->save($t);
                return $touched;
            });
            setFlash('Charge added.' . \Monster\Stock::shortWarning($touched));
        }
    }
    header('Location: /tabs/' . $m[1]); return;
}

if (preg_match('#^/tabs/([a-zA-Z0-9_-]+)/payment$#', $uri, $m) && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $customer = $app->customers->find($m[1]);
        if ($customer !== null) {
            $amount = max(0.0, (float) ($_POST['amount'] ?? 0));
            if ($amount > 0) {
                $p = new TabPayment();
                $p->id = 'pay_' . bin2hex(random_bytes(8));
                $p->customerId = $customer->id;
                $p->amount = $amount;
                $p->date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : date('Y-m-d');
                $p->note = trim($_POST['note'] ?? '');
                $p->createdAt = time();
                $p->accountId = postedAccountId($app);
                $app->tabs->save($p);
                setFlash('Payment received.');
            }
        }
    }
    header('Location: /tabs/' . $m[1]); return;
}

if (preg_match('#^/tabs/([a-zA-Z0-9_-]+)/delete$#', $uri, $m) && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $customer = $app->customers->find($m[1]);
        if ($customer !== null) {
            $balance = $customer->balance($app->tabs, $app->txns);
            if (abs($balance) > 0.005) {
                setFlash('Cannot delete: customer still has a balance of $' . money($balance) . '.');
            } else {
                // Only the customer goes. Their charges and payments stay as
                // history: the payments are money that really came into an
                // account, so deleting them would change balances and cash flow.
                $app->customers->delete($customer->id);
                setFlash('Customer deleted.');
            }
        }
    }
    header('Location: /tabs'); return;
}

return false;
