<?php
declare(strict_types=1);
/** Read-only JSON API (bearer token). Called from handle_request() for /api/* paths. */
use Monster\Account;
use Monster\Customer;
use Monster\Report;
use Monster\Transaction;
use Monster\InventoryItem;
use function Monster\itemLabel;
use function Monster\jsonResponse;

/** A request the API refuses with 400 (bad query parameter). */
final class ApiBadRequest extends \RuntimeException {}

/** Every endpoint, for GET /api. */
const API_ENDPOINTS = [
    'GET /api' => 'this list',
    'GET /api/stats' => 'headline figures: this month so far, cash on hand, who owes what, low stock',
    'GET /api/inventory' => 'all items with velocity / reorder metrics',
    'GET /api/inventory/low' => 'items that need reordering, with how many to order',
    'GET /api/inventory/{id}' => 'one item, with its lifetime sales',
    'GET /api/transactions' => 'sales and expenses, newest first; filters + q, customer_id, item_id, account_id, page, per_page',
    'GET /api/transactions/{id}' => 'one transaction',
    'GET /api/customers' => 'tab customers and what each owes; owing=1 for only those who owe',
    'GET /api/customers/{id}' => 'one customer with their statement (charges and payments)',
    'GET /api/report/summary' => 'revenue, expenses, profit, product margin and the previous period, for a date range',
    'GET /api/report/monthly' => 'revenue, expenses and profit per month, with running profit',
    'GET /api/report/products' => 'item-linked sales per product: units, revenue, cost, profit, margin',
    'GET /api/report/expenses' => 'expenses per category with each one\'s share',
    'GET /api/cash' => 'balance of each money account and the total',
    'GET /api/cash/flow' => 'month-by-month money in and out (cash basis)',
    'GET /api/cash/{id}' => 'one account with its history and running balance',
    'GET /api/categories' => 'categories with how many transactions use them and their totals',
];

/** Query parameters shared by the report and transaction endpoints. */
const API_FILTER_HELP = 'preset (this-month, last-month, last-3-months, this-year, last-year, all), from, to (YYYY-MM-DD), type (sale, expense, all), category';

/**
 * Dispatch read-only API routes. Bearer token auth, JSON responses.
 */
function handle_api_request(Monster\App $app, string $uri, string $method): void
{
    // Business figures: never cache them anywhere along the way.
    header('Cache-Control: no-store');

    $token = (string) ($app->storage->getSetting('apiToken') ?? '');
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $provided = preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $m) ? $m[1] : '';

    if ($token === '' || !hash_equals($token, $provided)) {
        echo jsonResponse(['error' => 'Unauthorized'], 401);
        return;
    }

    if ($method !== 'GET') {
        header('Allow: GET');
        echo jsonResponse(['error' => 'Method not allowed'], 405);
        return;
    }

    $uri = rtrim($uri, '/');
    try {
        $data = api_route($app, $uri);
    } catch (ApiBadRequest $e) {
        echo jsonResponse(['error' => $e->getMessage()], 400);
        return;
    }
    if ($data === null) {
        echo jsonResponse(['error' => 'Not found'], 404);
        return;
    }
    echo jsonResponse($data);
}

/**
 * The payload for one GET route, or null when nothing matches (404).
 * @return array<string, mixed>|null
 */
function api_route(Monster\App $app, string $uri): ?array
{
    $id = '([a-zA-Z0-9_-]+)';

    switch ($uri) {
        case '/api':
            return ['endpoints' => API_ENDPOINTS, 'filters' => API_FILTER_HELP];

        case '/api/stats':
            return api_stats($app);

        case '/api/inventory':
            return api_inventory($app, false);

        case '/api/inventory/low':
            return api_inventory($app, true);

        case '/api/transactions':
            return api_transactions($app);

        case '/api/customers':
            return api_customers($app);

        case '/api/report/summary':
            return api_report_summary($app);

        case '/api/report/monthly':
            $filters = api_filters();
            return ['period' => api_period($filters), 'months' => $app->txns->roiSeries($filters)];

        case '/api/report/products':
            $filters = api_filters();
            $report = new Report($app->txns, $app->inv);
            return ['period' => api_period($filters), 'products' => $report->products($filters)];

        case '/api/report/expenses':
            $filters = api_filters();
            $report = new Report($app->txns, $app->inv);
            return ['period' => api_period($filters), 'categories' => $report->expensesByCategory($filters)];

        case '/api/cash':
            return api_cash($app);

        case '/api/cash/flow':
            $filters = api_filters();
            return ['period' => api_period($filters)] + $app->cash->cashFlow($filters);

        case '/api/categories':
            $out = [];
            foreach ($app->categories->usage() as $name => $u) {
                $out[] = ['name' => (string) $name, 'count' => $u['count'], 'sales' => round($u['sales'], 2), 'expenses' => round($u['expenses'], 2)];
            }
            return ['categories' => $out, 'stock_category' => $app->categories->stockCategory()];
    }

    if (preg_match("#^/api/inventory/$id$#", $uri, $m)) {
        $item = $app->inv->find($m[1]);
        if ($item === null) {
            return null;
        }
        $pnl = $app->txns->perItemPnl()[$item->id] ?? ['revenue' => 0.0, 'cogs' => 0.0, 'net' => 0.0, 'unitsSold' => 0.0, 'unitsBought' => 0.0];
        return [
            'item' => api_item($app, $item),
            'lifetime' => [
                'units_sold' => $pnl['unitsSold'],
                'revenue' => $pnl['revenue'],
                'units_bought' => $pnl['unitsBought'],
                'spent_on_stock' => $pnl['cogs'],
            ],
        ];
    }

    if (preg_match("#^/api/transactions/$id$#", $uri, $m)) {
        $t = $app->txns->find($m[1]);
        return $t === null ? null : ['transaction' => api_txn($app, $t)];
    }

    if (preg_match("#^/api/customers/$id$#", $uri, $m)) {
        $c = $app->customers->find($m[1]);
        return $c === null ? null : api_customer_detail($app, $c);
    }

    if (preg_match("#^/api/cash/$id$#", $uri, $m)) {
        $a = $app->accounts->find($m[1]);
        return $a === null ? null : api_account_detail($app, $a);
    }

    return null;
}

// ---------------------------------------------------------------------------
// Query parameters
// ---------------------------------------------------------------------------

/**
 * Report filters from the query string: a preset or from/to, plus type and
 * category. Bad values are refused rather than silently ignored, so a typo
 * never returns all-time figures that look like the range asked for.
 *
 * @return array{type: string, category: string, from: string, to: string, preset: ?string}
 */
function api_filters(): array
{
    $today = date('Y-m-d');
    $from = trim((string) ($_GET['from'] ?? ''));
    $to = trim((string) ($_GET['to'] ?? ''));
    $preset = trim((string) ($_GET['preset'] ?? ''));

    if ($preset !== '') {
        if ($from !== '' || $to !== '') {
            throw new ApiBadRequest('Give either preset or from/to, not both.');
        }
        $presets = Report::presets($today);
        if (!isset($presets[$preset])) {
            throw new ApiBadRequest('Unknown preset. Use one of: ' . implode(', ', array_keys($presets)) . '.');
        }
        ['from' => $from, 'to' => $to] = $presets[$preset];
    }
    foreach (['from' => $from, 'to' => $to] as $name => $value) {
        if ($value !== '' && !api_is_date($value)) {
            throw new ApiBadRequest("$name must be a date as YYYY-MM-DD.");
        }
    }
    if ($from !== '' && $to !== '' && $to < $from) {
        throw new ApiBadRequest('to is before from.');
    }

    $type = trim((string) ($_GET['type'] ?? 'all'));
    if (!in_array($type, ['all', Transaction::TYPE_SALE, Transaction::TYPE_EXPENSE], true)) {
        throw new ApiBadRequest('type must be sale, expense or all.');
    }

    return [
        'type' => $type,
        'category' => trim((string) ($_GET['category'] ?? '')),
        'from' => $from,
        'to' => $to,
        'preset' => $preset !== '' ? $preset : Report::activePreset($from, $to, $today),
    ];
}

/** @param array{from: string, to: string, preset: ?string, type: string, category: string} $f */
function api_period(array $f): array
{
    return [
        'from' => $f['from'] !== '' ? $f['from'] : null,
        'to' => $f['to'] !== '' ? $f['to'] : null,
        'preset' => $f['preset'],
        'type' => $f['type'],
        'category' => $f['category'] !== '' ? $f['category'] : null,
    ];
}

function api_is_date(string $d): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/** A positive whole-number query parameter, clamped to [1, $max]. */
function api_int(string $name, int $default, int $max): int
{
    $raw = $_GET[$name] ?? null;
    if ($raw === null || $raw === '') {
        return $default;
    }
    if (!is_string($raw) || !ctype_digit($raw) || (int) $raw < 1) {
        throw new ApiBadRequest("$name must be a positive whole number.");
    }
    return min((int) $raw, $max);
}

function api_iso(int $ts): string
{
    return date('c', $ts);
}

// ---------------------------------------------------------------------------
// Endpoints
// ---------------------------------------------------------------------------

/** @return array<string, mixed> */
function api_stats(Monster\App $app): array
{
    $today = date('Y-m-d');
    $presets = Report::presets($today);
    $report = new Report($app->txns, $app->inv);
    $month = ['type' => 'all', 'category' => '', 'from' => $presets['this-month']['from'], 'to' => $today];
    $totals = $report->totals($month);

    // By the date of the sale or expense, not when it was typed in, so
    // entering last month's receipts today does not count as this week.
    $weekStart = (new \DateTimeImmutable($today))->modify('-6 days')->format('Y-m-d');
    $recent = count($app->txns->filtered(['from' => $weekStart, 'to' => $today]));

    $owedByCustomers = 0.0;
    $customersOwing = 0;
    foreach ($app->customers->all() as $c) {
        $bal = $c->balance($app->tabs, $app->txns);
        if ($bal > 0.005) {
            $owedByCustomers += $bal;
            $customersOwing++;
        }
    }

    return [
        'date' => $today,
        'low_stock_count' => count($app->restock->toReorder()),
        'total_stock_value' => $app->inv->totalStockValue(),
        'recent_transactions_7d' => $recent,
        'month_to_date' => [
            'from' => $month['from'],
            'to' => $today,
            'revenue' => $totals['revenue'],
            'expenses' => $totals['expenses'],
            'net' => $totals['net'],
            'sales' => $totals['sales'],
            'gross_profit' => $totals['grossProfit'],
            'margin_pct' => $totals['marginPct'],
        ],
        'cash_total' => $app->cash->totalCash(),
        'owed_to_owner' => $app->cash->owedToOwner(),
        'owed_by_customers' => round($owedByCustomers, 2),
        'customers_owing' => $customersOwing,
    ];
}

/**
 * Inventory list. total_stock_value is always the value of all stock on hand;
 * for the low list, order_cost is what the suggested orders would cost.
 * @return array<string, mixed>
 */
function api_inventory(Monster\App $app, bool $lowOnly): array
{
    $unitsSold = $app->restock->unitsSold();
    $items = [];
    $lowCount = 0;
    $orderCost = 0.0;

    foreach ($app->inv->all() as $item) {
        $row = api_item($app, $item, $unitsSold[$item->id] ?? 0);
        if ($row['needs_reorder']) {
            $lowCount++;
            $orderCost += $row['order_cost'];
        }
        if ($lowOnly && !$row['needs_reorder']) {
            continue;
        }
        $items[] = $row;
    }

    $meta = [
        'count' => count($items),
        'low_count' => $lowCount,
        'total_stock_value' => $app->inv->totalStockValue(),
        'order_cost' => round($orderCost, 2),
    ] + array_combine(['safety_days', 'coverage_days', 'lookback_days'], array_values($app->restock->settings()));

    return ['items' => $items, 'meta' => $meta];
}

/**
 * One inventory item with its velocity and reorder figures, computed the same
 * way as the Inventory page and the reorder list.
 * @return array<string, mixed>
 */
function api_item(Monster\App $app, InventoryItem $item, ?int $unitsSold = null): array
{
    $s = $app->restock->settings();
    $lookback = $s['lookbackDays'];
    $u = $unitsSold ?? ($app->restock->unitsSold()[$item->id] ?? 0);
    $needs = $app->restock->needsReorder($item, $u);
    $orderQty = $needs ? $app->restock->orderQty($item, $u) : 0;
    $days = $item->daysOfStock($u, $lookback);
    $manual = $item->reorderAt > 0;

    return [
        'id' => $item->id,
        'label' => itemLabel($item),
        'name' => $item->name,
        'variant' => $item->variant,
        'sku' => $item->sku,
        'supplier' => $item->supplier,
        'qty_on_hand' => $item->qtyOnHand,
        'unit_cost' => round($item->unitCost, 4),
        'unit_price' => $item->unitPrice,
        'unit_margin' => $item->margin(),
        'stock_value' => $item->stockValue(),
        'units_sold_lookback' => $u,
        'lookback_days' => $lookback,
        'velocity_per_day' => $item->salesVelocity($u, $lookback),
        'days_of_stock' => is_finite($days) ? $days : null,
        'reorder_point' => $manual ? $item->reorderAt : $item->dynamicReorderPoint($u, $lookback, $s['safetyDays']),
        'reorder_rule' => $manual ? 'manual' : 'velocity',
        'needs_reorder' => $needs,
        'order_qty' => $orderQty,
        'order_cost' => round($orderQty * $item->unitCost, 2),
        'discontinued' => $item->discontinued,
    ];
}

/**
 * Summary for a range: the Report page's figures. Without a range it covers
 * all time, as before. by_category is signed (sales add, expenses subtract).
 * @return array<string, mixed>
 */
function api_report_summary(Monster\App $app): array
{
    $filters = api_filters();
    $report = new Report($app->txns, $app->inv);
    $totals = $report->totals($filters);

    $byCategory = [];
    foreach ($app->txns->filtered($filters) as $t) {
        $byCategory[$t->category] = ($byCategory[$t->category] ?? 0.0) + $t->signed();
    }

    $shape = static fn(array $t): array => [
        'revenue' => $t['revenue'],
        'expenses' => $t['expenses'],
        'net' => $t['net'],
        'sales' => $t['sales'],
        'product' => [
            'linked_sales' => $t['linkedSales'],
            'revenue' => $t['productRevenue'],
            'cost' => $t['productCost'],
            'gross_profit' => $t['grossProfit'],
            'margin_pct' => $t['marginPct'],
        ],
    ];

    $out = ['period' => api_period($filters)] + $shape($totals) + [
        'transactions' => count($app->txns->filtered($filters)),
        'by_category' => array_map(static fn(float $v): float => round($v, 2), $byCategory),
    ];

    // The same figures for the period before, as the Report page compares.
    $prev = Report::previousPeriod($filters['from'], $filters['to'], date('Y-m-d'));
    $out['previous'] = $prev === null ? null
        : ['from' => $prev['from'], 'to' => $prev['to']] + $shape($report->totals(['from' => $prev['from'], 'to' => $prev['to']] + $filters));

    return $out;
}

/** @return array<string, mixed> */
function api_transactions(Monster\App $app): array
{
    $filters = api_filters();
    $q = strtolower(trim((string) ($_GET['q'] ?? '')));
    $customerId = trim((string) ($_GET['customer_id'] ?? ''));
    $itemId = trim((string) ($_GET['item_id'] ?? ''));
    $accountId = trim((string) ($_GET['account_id'] ?? ''));
    $perPage = api_int('per_page', 50, 200);
    $page = api_int('page', 1, PHP_INT_MAX);

    $rows = array_values(array_filter($app->txns->filtered($filters), static function (Transaction $t) use ($q, $customerId, $itemId, $accountId): bool {
        return ($customerId === '' || $t->customerId === $customerId)
            && ($itemId === '' || $t->itemId === $itemId)
            && ($accountId === '' || $t->accountId === $accountId)
            && ($q === '' || str_contains(strtolower($t->note), $q) || str_contains(strtolower($t->category), $q));
    }));

    $total = count($rows);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($page, $pages);
    $ctx = api_lookup($app);
    $items = array_map(static fn(Transaction $t): array => api_txn($app, $t, $ctx), array_slice($rows, ($page - 1) * $perPage, $perPage));

    return [
        'period' => api_period($filters),
        'transactions' => $items,
        'page' => $page,
        'per_page' => $perPage,
        'pages' => $pages,
        'total' => $total,
    ];
}

/**
 * Name lookups for serializing transactions in bulk.
 * @return array{items: array<string, InventoryItem>, customers: array<string, Customer>, accounts: array<string, Account>}
 */
function api_lookup(Monster\App $app): array
{
    $items = [];
    foreach ($app->inv->all() as $i) {
        $items[$i->id] = $i;
    }
    $customers = [];
    foreach ($app->customers->all() as $c) {
        $customers[$c->id] = $c;
    }
    return ['items' => $items, 'customers' => $customers, 'accounts' => $app->accounts->map()];
}

/** @return array<string, mixed> */
function api_txn(Monster\App $app, Transaction $t, ?array $ctx = null): array
{
    $ctx ??= api_lookup($app);
    $item = $ctx['items'][$t->itemId] ?? null;
    $customer = $ctx['customers'][$t->customerId] ?? null;
    $account = $ctx['accounts'][$t->accountId] ?? null;

    return [
        'id' => $t->id,
        'date' => $t->date,
        'type' => $t->type,
        'amount' => round($t->amount, 2),
        'signed' => round($t->signed(), 2),
        'category' => $t->category,
        'note' => $t->note,
        'item' => $t->itemId === '' ? null : ['id' => $t->itemId, 'label' => itemLabel($item, '(deleted item)'), 'qty' => round($t->qty, 4), 'unit_cost' => $t->unitCost],
        'customer' => $t->customerId === '' ? null : ['id' => $t->customerId, 'name' => $customer?->name ?? '(deleted customer)'],
        // Tab charges move no money until they are paid, so they have no account.
        'paid_with' => $t->customerId !== '' ? 'tab' : ($account !== null ? 'account' : 'untracked'),
        'account' => $account === null ? null : ['id' => $account->id, 'name' => $account->name],
        'created_at' => api_iso($t->createdAt),
    ];
}

/** @return array<string, mixed> */
function api_customers(Monster\App $app): array
{
    $owingOnly = in_array((string) ($_GET['owing'] ?? ''), ['1', 'true', 'yes'], true);
    $out = [];
    $total = 0.0;
    foreach ($app->customers->all() as $c) {
        $row = api_customer_totals($app, $c);
        if ($owingOnly && $row['balance'] <= 0.005) {
            continue;
        }
        $total += max(0.0, $row['balance']);
        $out[] = $row;
    }
    return ['customers' => $out, 'count' => count($out), 'total_owed' => round($total, 2)];
}

/** @return array<string, mixed> */
function api_customer_totals(Monster\App $app, Customer $c): array
{
    $charged = 0.0;
    $last = '';
    foreach ($app->txns->forCustomer($c->id) as $t) {
        if ($t->type === Transaction::TYPE_SALE) {
            $charged += $t->amount;
            $last = max($last, $t->date);
        }
    }
    $paid = 0.0;
    foreach ($app->tabs->forCustomer($c->id) as $p) {
        $paid += $p->amount;
        $last = max($last, $p->date);
    }
    return [
        'id' => $c->id,
        'name' => $c->name,
        'note' => $c->note,
        'charged' => round($charged, 2),
        'paid' => round($paid, 2),
        'balance' => round($charged - $paid, 2),
        'last_activity' => $last !== '' ? $last : null,
    ];
}

/**
 * A customer's statement, newest first, with what they owed after each line:
 * the same as their page in the app.
 * @return array<string, mixed>
 */
function api_customer_detail(Monster\App $app, Customer $c): array
{
    $ctx = api_lookup($app);
    $lines = [];
    foreach ($app->txns->forCustomer($c->id) as $t) {
        if ($t->type !== Transaction::TYPE_SALE) {
            continue;
        }
        $item = $ctx['items'][$t->itemId] ?? null;
        $lines[] = [
            'date' => $t->date, 'created' => $t->createdAt, 'kind' => 'charge', 'id' => $t->id,
            'amount' => round($t->amount, 2),
            'description' => $t->itemId !== '' ? itemLabel($item, '(deleted item)') . ' × ' . round($t->qty, 4) : $t->category,
            'note' => $t->note, 'account' => null,
        ];
    }
    foreach ($app->tabs->forCustomer($c->id) as $p) {
        $account = $ctx['accounts'][$p->accountId] ?? null;
        $lines[] = [
            'date' => $p->date, 'created' => $p->createdAt, 'kind' => 'payment', 'id' => $p->id,
            'amount' => -round($p->amount, 2), 'description' => 'Payment',
            'note' => $p->note, 'account' => $account === null ? null : ['id' => $account->id, 'name' => $account->name],
        ];
    }
    usort($lines, static fn(array $a, array $b): int => $a['date'] <=> $b['date'] ?: $a['created'] <=> $b['created']);
    $bal = 0.0;
    foreach ($lines as &$l) {
        $bal += $l['amount'];
        $l['balance'] = round($bal, 2);
        unset($l['created']);
    }
    unset($l);

    return ['customer' => api_customer_totals($app, $c), 'statement' => array_reverse($lines)];
}

/** @return array<string, mixed> */
function api_cash(Monster\App $app): array
{
    $accounts = [];
    foreach ($app->cash->balances() as $b) {
        $accounts[] = api_account($b['account'], $b['balance']) + ['last_count_date' => $b['lastCount']?->date];
    }
    return [
        'accounts' => $accounts,
        'total' => $app->cash->totalCash(),
        'owed_to_owner' => $app->cash->owedToOwner(),
        // Sales, expenses and tab payments with no account are in no balance.
        'unassigned_entries' => $app->cash->unassignedCount(),
    ];
}

/** @return array<string, mixed> */
function api_account(Account $a, float $balance): array
{
    return [
        'id' => $a->id,
        'name' => $a->name,
        'kind' => $a->kind,
        'balance' => $balance,
        // "Owed to owner" accounts are the owner's money: left out of the total.
        'in_total' => !$a->isOwed(),
        'archived' => $a->archived,
        'opening_balance' => round($a->openingBalance, 2),
        'opening_date' => $a->openingDate !== '' ? $a->openingDate : null,
    ];
}

/**
 * One account's history, newest first, each line with the balance after it.
 * from/to narrow the lines shown; balances always run from the opening one.
 * @return array<string, mixed>
 */
function api_account_detail(Monster\App $app, Account $a): array
{
    $filters = api_filters();
    $rows = [];
    foreach ($app->cash->ledger($a) as $r) {
        if (($filters['from'] !== '' && $r['date'] < $filters['from']) || ($filters['to'] !== '' && $r['date'] > $filters['to'])) {
            continue;
        }
        $rows[] = [
            'date' => $r['date'],
            'kind' => $r['kind'],
            'label' => $r['label'],
            'note' => $r['note'],
            'amount' => $r['amount'],
            'balance' => $r['balance'],
            'ref' => $r['ref'],
        ];
    }
    return [
        'account' => api_account($a, $app->cash->balance($a)),
        'period' => ['from' => $filters['from'] !== '' ? $filters['from'] : null, 'to' => $filters['to'] !== '' ? $filters['to'] : null],
        'entries' => array_reverse($rows),
    ];
}
