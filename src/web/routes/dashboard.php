<?php
declare(strict_types=1);
/**
 * Dashboard.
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

if ($uri === '/' || $uri === '/dashboard') {
    // Today's view: this month so far against the same days last month, the
    // money on hand, who owes you, what to reorder and the latest entries.
    $today = date('Y-m-d');
    $presets = \Monster\Report::presets($today);
    $report = new \Monster\Report($app->txns, $app->inv);
    $range = static fn(array $p): array => ['type' => 'all', 'category' => '', 'from' => $p['from'], 'to' => $p['to']];
    $month = $range($presets['this-month']);
    $prev = \Monster\Report::previousPeriod($month['from'], $month['to'], $today);

    $owed = [];
    foreach ($app->customers->all() as $c) {
        $bal = $c->balance($app->tabs, $app->txns);
        if ($bal > 0.005) {
            $owed[] = ['customer' => $c, 'balance' => $bal];
        }
    }
    usort($owed, static fn(array $a, array $b): int => $b['balance'] <=> $a['balance']);

    return view('dashboard', [
        'title' => 'Dashboard', 'user' => $user,
        'month' => $report->totals($month),
        'monthRange' => $presets['this-month'],
        'prev' => $prev,
        'prevMonth' => $prev !== null ? $report->totals($range($prev)) : null,
        'year' => $report->totals($range($presets['this-year'])),
        'allTime' => $app->txns->summary(),
        'recent' => array_slice($app->txns->all(), 0, 8),
        'accountMap' => $app->accounts->map(),
        'items' => $app->inv->all(),
        'owed' => $owed,
        'reorder' => $app->restock->toReorder(),
        'stockValue' => $app->inv->totalStockValue(),
        'cashBalances' => $app->cash->balances(),
        'totalCash' => $app->cash->totalCash(),
    ]);
}

return false;
