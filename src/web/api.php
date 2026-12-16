<?php
declare(strict_types=1);
/** Read-only JSON API (bearer token). Called from handle_request() for /api/* paths. */
use Monster\Transaction;
use Monster\InventoryItem;
use Monster\CashEntry;
use function Monster\jsonResponse;
use function Monster\money;

/**
 * Dispatch read-only API routes. Bearer <REDACTED> auth, JSON responses.
 */
function handle_api_request(Monster\App $app, string $uri, string $method): void
{
    $token = (string) ($app->storage->getSetting('apiToken') ?? '');
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $provided = preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $m) ? $m[1] : '';

    if ($token === '' || !hash_equals($token, $provided)) {
        echo jsonResponse(['error' => 'Unauthorized'], 401);
        return;
    }

    if ($method !== 'GET') {
        echo jsonResponse(['error' => 'Method not allowed'], 405);
        return;
    }

    // GET /api/inventory
    if ($uri === '/api/inventory') {
        echo jsonResponse(buildInventoryPayload($app, false));
        return;
    }

    // GET /api/inventory/low
    if ($uri === '/api/inventory/low') {
        echo jsonResponse(buildInventoryPayload($app, true));
        return;
    }

    // GET /api/inventory/:id
    if (preg_match('#^/api/inventory/([a-zA-Z0-9_-]+)$#', $uri, $m)) {
        $item = $app->inv->find($m[1]);
        if ($item === null) {
            echo jsonResponse(['error' => 'Not found'], 404);
            return;
        }
        echo jsonResponse(['item' => serializeInventoryItem($app, $item)]);
        return;
    }

    // GET /api/report/summary
    if ($uri === '/api/report/summary') {
        echo jsonResponse($app->txns->summary());
        return;
    }

    // GET /api/report/monthly
    if ($uri === '/api/report/monthly') {
        echo jsonResponse(['months' => $app->txns->roiSeries()]);
        return;
    }

    // GET /api/cash
    if ($uri === '/api/cash') {
        $accounts = [];
        foreach ($app->cash->balances() as $b) {
            $accounts[] = [
                'id' => $b['account']->id,
                'name' => $b['account']->name,
                'kind' => $b['account']->kind,
                'balance' => $b['balance'],
                'last_count_date' => $b['lastCount']?->date,
            ];
        }
        echo jsonResponse(['accounts' => $accounts, 'total' => $app->cash->totalCash(), 'owed_to_owner' => $app->cash->owedToOwner()]);
        return;
    }

    // GET /api/stats
    if ($uri === '/api/stats') {
        $now = time();
        $lowCount = count($app->restock->toReorder());
        $recentCount = 0;
        $weekAgo = $now - (7 * 86400);
        foreach ($app->txns->all() as $t) {
            if ($t->createdAt >= $weekAgo) $recentCount++;
        }
        echo jsonResponse([
            'low_stock_count' => $lowCount,
            'total_stock_value' => $app->inv->totalStockValue(),
            'recent_transactions_7d' => $recentCount,
        ]);
        return;
    }

    echo jsonResponse(['error' => 'Not found'], 404);
}

/**
 * Build the inventory payload for /api/inventory and /api/inventory/low.
 * @return array{items: list<array<string, mixed>>, meta: array{count: int, low_count: int, total_stock_value: float}}
 */
function buildInventoryPayload(Monster\App $app, bool $lowOnly): array
{
    $unitsSold = $app->restock->unitsSold();
    $items = [];
    $lowCount = 0;
    $totalStockValue = 0.0;

    foreach ($app->inv->all() as $item) {
        $u = $unitsSold[$item->id] ?? 0;
        $needsReorder = $app->restock->needsReorder($item, $u);
        if ($needsReorder) $lowCount++;
        if ($lowOnly && !$needsReorder) continue;
        $totalStockValue += $item->stockValue();
        $items[] = serializeInventoryItem($app, $item, $u);
    }

    return [
        'items' => $items,
        'meta' => [
            'count' => count($items),
            'low_count' => $lowCount,
            'total_stock_value' => round($totalStockValue, 2),
        ],
    ];
}

/**
 * Serialize a single inventory item with computed velocity metrics.
 * @return array<string, mixed>
 */
function serializeInventoryItem(Monster\App $app, Monster\InventoryItem $item, ?int $unitsSold = null): array
{
    ['safetyDays' => $safetyDays, 'lookbackDays' => $lookbackDays] = $app->restock->settings();
    $u = $unitsSold ?? ($app->restock->unitsSold()[$item->id] ?? 0);

    return [
        'id' => $item->id,
        'name' => $item->name,
        'variant' => $item->variant,
        'sku' => $item->sku,
        'qty_on_hand' => $item->qtyOnHand,
        'unit_cost' => $item->unitCost,
        'unit_price' => $item->unitPrice,
        'stock_value' => $item->stockValue(),
        'velocity_per_day' => $item->salesVelocity($u, $lookbackDays),
        'days_of_stock' => is_finite($item->daysOfStock($u, $lookbackDays)) ? $item->daysOfStock($u, $lookbackDays) : null,
        'reorder_point' => $item->reorderAt > 0 ? $item->reorderAt : $item->dynamicReorderPoint($u, $lookbackDays, $safetyDays),
        'needs_reorder' => $app->restock->needsReorder($item, $u),
        'discontinued' => $item->discontinued,
    ];
}
