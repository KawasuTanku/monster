<?php
declare(strict_types=1);
/**
 * Inventory.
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

// ---- Inventory (all authenticated users) ----
if ($uri === '/inventory') {
    $edit = isset($_GET['edit']) ? $app->inv->find((string) $_GET['edit']) : null;
    $unitsSold = $app->restock->unitsSold();
    $reorder = $app->restock->toReorder($unitsSold);
    return view('inventory', [
        'title' => 'Inventory', 'user' => $user, 'isAdmin' => $isAdmin,
        'items' => $app->inv->all(),
        'edit' => $edit,
        'onlyReorder' => ($_GET['view'] ?? '') === 'reorder',
        'reorder' => $reorder,
        'accounts' => $app->accounts->active(),
        'totalValue' => $app->inv->totalStockValue(),
        'pnl' => $app->txns->perItemPnl(),
        'unitsSold' => $unitsSold,
        'restock' => $app->restock,
    ] + $app->restock->settings());
}

if ($uri === '/inventory/save' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $id = trim($_POST['id'] ?? '');
        $item = $id !== '' ? ($app->inv->find($id) ?? new InventoryItem()) : new InventoryItem();
        if ($id === '') {
            $item->id = 'inv_' . bin2hex(random_bytes(8));
            $item->createdAt = time();
        }
        $item->sku = trim($_POST['sku'] ?? '');
        $item->name = trim($_POST['name'] ?? '');
        $item->variant = trim($_POST['variant'] ?? '');
        // Never below zero, except an item already short keeps its figure
        // when it is saved for another change (price, name...).
        $item->qtyOnHand = max(min(0, $item->qtyOnHand), (int) ($_POST['qtyOnHand'] ?? 0));
        $item->unitCost = (float) ($_POST['unitCost'] ?? 0);
        $item->unitPrice = (float) ($_POST['unitPrice'] ?? 0);
        $item->reorderAt = (int) ($_POST['reorderAt'] ?? 0);
        $item->discontinued = isset($_POST['discontinued']) && $_POST['discontinued'] === '1';
        $item->supplier = trim($_POST['supplier'] ?? '');
        if ($item->name !== '') {
            $app->inv->save($item);
            setFlash('Saved.');
        }
    }
    header('Location: /inventory'); return;
}

// Correct the count on hand (a miscount, breakage, a can you drank). This
// records no sale or expense: selling goes through /sell, buying through restock.
// `set` gives the counted number; `delta` (+/-) is still accepted.
if ($uri === '/inventory/adjust' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $item = $app->inv->find($_POST['id'] ?? '');
        if ($item !== null) {
            $was = $item->qtyOnHand;
            $item->qtyOnHand = isset($_POST['set']) && $_POST['set'] !== ''
                ? max(0, (int) $_POST['set'])
                : max(0, $was + (int) ($_POST['delta'] ?? 0));
            if ($item->qtyOnHand !== $was) {
                $app->inv->save($item);
                setFlash('Count for ' . itemLabel($item) . " corrected: $was → {$item->qtyOnHand}. No sale or expense was recorded.");
            }
        }
    }
    $back = ($_POST['back'] ?? '') === 'reorder' ? '/inventory?view=reorder' : '/inventory';
    header('Location: ' . $back); return;
}

if ($uri === '/inventory/restock' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $item = $app->inv->find($_POST['id'] ?? '');
        $qty = max(0, (int) ($_POST['qty'] ?? 0));
        if ($item !== null && $qty > 0) {
            // Cost per unit for THIS batch; defaults to the item's current
            // cost. Logged as a stock expense linked to the item, which puts
            // the units on the shelf and averages the batch into the item's
            // cost (Stock::apply), so deleting it later takes both back out.
            $batchCost = (float) ($_POST['cost'] ?? $item->unitCost);
            $cost = round($batchCost * $qty, 2);
            $t = new Transaction();
            $t->id = bin2hex(random_bytes(12));
            $t->type = Transaction::TYPE_EXPENSE;
            $t->amount = $cost;
            $t->category = $app->categories->ensure($app->categories->stockCategory());
            $t->note = 'Restock ' . $qty . ' × ' . itemLabel($item);
            $t->date = date('Y-m-d');
            $t->createdAt = time();
            $t->itemId = $item->id;
            $t->qty = (float) $qty;
            $t->accountId = postedAccountId($app);
            $app->storage->transaction(static function () use ($app, $t): void {
                $app->stock->apply($t);
                $app->txns->save($t);
            });
            setFlash('Restocked ' . $qty . ' — cost of $' . money($cost) . ' logged.');
        }
    }
    header('Location: ' . (($_POST['back'] ?? '') === 'reorder' ? '/inventory?view=reorder' : '/inventory')); return;
}

if ($uri === '/inventory/delete' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $item = $app->inv->find((string) ($_POST['id'] ?? ''));
        $used = $item !== null ? $app->txns->countForItem($item->id) : 0;
        if ($used > 0) {
            // Deleting it would drop its sales out of Report -> Products while
            // they still count in revenue. Discontinuing keeps the history.
            setFlash(itemLabel($item) . ' has ' . $used . ' sale' . ($used === 1 ? '' : 's') . ' or restock' . ($used === 1 ? '' : 's')
                . ', so it can\'t be deleted. Edit it and tick Discontinued instead: it leaves Sell and the reorder list and keeps its history.');
        } elseif ($item !== null) {
            $app->inv->delete($item->id);
            setFlash(itemLabel($item) . ' deleted.');
        }
    }
    header('Location: /inventory'); return;
}

return false;
