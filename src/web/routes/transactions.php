<?php
declare(strict_types=1);
/**
 * Transactions: list, save, delete, duplicate.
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

if ($uri === '/transactions') {
    $edit = null;
    if (isset($_GET['edit'])) {
        $edit = $app->txns->find($_GET['edit']);
    }
    $today = date('Y-m-d');
    $filters = reportFilters() + [
        'q' => trim((string) ($_GET['q'] ?? '')),
        'page' => max(1, (int) ($_GET['page'] ?? 1)),
    ];
    $paged = $app->txns->paged($filters);
    $items = $app->inv->all();
    return view('transactions', [
        'title' => 'Transactions', 'user' => $user,
        'txns' => $paged['items'], 'edit' => $edit, 'items' => $items,
        'filters' => $filters, 'pager' => $paged,
        'accounts' => $app->accounts->active(), 'accountMap' => $app->accounts->map(),
        'categoryList' => $app->categories->all(),
        'stockCategory' => $app->categories->stockCategory(),
        'presets' => \Monster\Report::presets($today),
        'activePreset' => \Monster\Report::activePreset($filters['from'], $filters['to'], $today),
    ]);
}

if ($uri === '/transactions/save' && $method === 'POST') {
    if (!csrfValid($_POST['csrf'] ?? null)) { setFlash('Your session expired, so nothing was saved. Please try again.'); header('Location: /transactions'); return; }
    $isEdit = ($_POST['id'] ?? '') !== '';
    $t = $isEdit ? ($app->txns->find($_POST['id']) ?? new Transaction()) : new Transaction();
    $before = $isEdit ? clone $t : null;
    $t->id = ($_POST['id'] ?? '') ?: bin2hex(random_bytes(12));
    $t->type = in_array($_POST['type'] ?? '', [Transaction::TYPE_SALE, Transaction::TYPE_EXPENSE], true) ? $_POST['type'] : Transaction::TYPE_SALE;
    $t->amount = max(0.0, (float) ($_POST['amount'] ?? 0));
    // A new name joins the category list; "retail" lands in an existing "Retail".
    $t->category = $app->categories->ensure((string) ($_POST['category'] ?? ''));
    $t->note = trim($_POST['note'] ?? '');
    $t->date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : date('Y-m-d');
    if (!$isEdit) {
        $t->createdAt = time();
    }
    // A tab charge moves no cash until it is paid, so it never has an account.
    $t->accountId = $t->customerId !== '' ? '' : postedAccountId($app, $t->accountId);

    // Optional inventory link. A linked sale takes cans off the shelf and a
    // linked expense (a stock purchase) puts them on. An edit that changes the
    // item, quantity or type (or a purchase's amount) undoes the old effect and
    // applies the new one, so stock and the item's average cost stay in step.
    $t->itemId = trim((string) ($_POST['itemId'] ?? ''));
    $t->qty = $t->itemId !== '' ? max(0.0, (float) ($_POST['qty'] ?? 1)) : 1.0;
    // An unknown item is dropped, unless it is the entry's existing link (an
    // item deleted since keeps its history).
    if ($t->itemId !== '' && $app->inv->find($t->itemId) === null && $t->itemId !== $before?->itemId) {
        $t->itemId = '';
    }
    // The entry and its stock change are saved together, or not at all.
    $touched = $app->storage->transaction(static function () use ($app, $t, $before, $isEdit): array {
        $touched = [];
        if (!$isEdit) {
            $touched[] = $app->stock->apply($t, 1);
        } elseif ($before !== null && \Monster\Stock::changed($before, $t)) {
            // Another item, or a sale that was an expense, takes the cost of the
            // item it now sells; a changed quantity keeps the cost it was sold at.
            if ($t->itemId !== $before->itemId || $t->type !== $before->type || $t->type !== Transaction::TYPE_SALE) {
                $t->unitCost = null;
            }
            $touched[] = $app->stock->apply($before, -1);
            $touched[] = $app->stock->apply($t, 1);
        }
        $app->txns->save($t);
        return $touched;
    });
    // The item's latest state: an edit may touch the same item twice.
    $touched = array_map(static fn($i) => $i === null ? null : $app->inv->find($i->id), $touched);
    setFlash('Saved.' . \Monster\Stock::shortWarning($touched));
    header('Location: /transactions'); return;
}

if ($uri === '/transactions/delete' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $t = $app->txns->find($_POST['id'] ?? '');
        // Deleting a linked entry reverses its stock effect.
        $touched = $app->storage->transaction(static function () use ($app, $t): array {
            $touched = $t !== null ? [$app->stock->apply($t, -1)] : [];
            $app->txns->delete($_POST['id'] ?? '');
            return $touched;
        });
        setFlash('Deleted.' . \Monster\Stock::shortWarning($touched));
    }
    header('Location: /transactions'); return;
}

if ($uri === '/transactions/duplicate' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $src = $app->txns->find($_POST['id'] ?? '');
        if ($src !== null) {
            // Clone as a NEW entry dated today. Inventory linkage is deliberately
            // cleared so a duplicate of a linked sale/expense does not re-touch
            // stock — it's a pure financial copy (ideal for recurring costs).
            $copy = new Transaction();
            $copy->id = bin2hex(random_bytes(12));
            $copy->type = $src->type;
            $copy->amount = $src->amount;
            $copy->category = $src->category;
            $copy->note = $src->note;
            $copy->date = date('Y-m-d');
            $copy->createdAt = time();
            $copy->itemId = '';
            $copy->qty = 1.0;
            $copy->accountId = $app->accounts->findActive($src->accountId) !== null ? $src->accountId : '';
            $app->txns->save($copy);
            setFlash('Duplicated as a new entry.');
        }
    }
    header('Location: /transactions'); return;
}

return false;
