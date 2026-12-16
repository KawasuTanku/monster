<?php
declare(strict_types=1);
/**
 * Report, reorder list and exports.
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

if ($uri === '/report') {
    $filters = reportFilters();
    $today = date('Y-m-d');
    $report = new \Monster\Report($app->txns, $app->inv);
    $prev = \Monster\Report::previousPeriod($filters['from'], $filters['to'], $today);
    return view('report', [
        'title' => 'Report', 'user' => $user, 'isAdmin' => $isAdmin,
        'filters' => $filters,
        'presets' => \Monster\Report::presets($today),
        'activePreset' => \Monster\Report::activePreset($filters['from'], $filters['to'], $today),
        'totals' => $report->totals($filters),
        'prev' => $prev,
        'prevTotals' => $prev !== null ? $report->totals(['from' => $prev['from'], 'to' => $prev['to']] + $filters) : null,
        'monthly' => $app->txns->roiSeries($filters),
        'products' => $report->products($filters),
        'expenseCats' => $report->expensesByCategory($filters),
        'categories' => $app->categories->all(),
        'entryCount' => count($app->txns->filtered($filters)),
    ]);
}

// The reorder list is now a view of Inventory.
if ($uri === '/report/reorder' && $method === 'GET') {
    header('Location: /inventory?view=reorder', true, 301); return;
}

if ($uri === '/report/export' && $method === 'GET') {
    $filters = [
        'type' => $_GET['type'] ?? 'all',
        'category' => $_GET['category'] ?? '',
        'from' => $_GET['from'] ?? '',
        'to' => $_GET['to'] ?? '',
        'q' => trim($_GET['q'] ?? ''),
    ];
    $txns = $app->txns->filtered($filters);
    // Stream a CSV of the currently filtered set.
    $filename = 'monster-transactions-' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    if ($out !== false) {
        // UTF-8 BOM so Excel reads special characters correctly.
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Date', 'Type', 'Category', 'Amount', 'Signed', 'Account', 'Note']);
        $accountMap = $app->accounts->map();
        foreach ($txns as $t) {
            $accountName = $t->customerId !== '' ? 'Tab' : ($accountMap[$t->accountId]->name ?? '');
            // Free-text fields go through csvCell() to block formula injection;
            // the numeric columns are generated here and stay real numbers.
            fputcsv($out, [
                \Monster\csvCell($t->date),
                \Monster\csvCell($t->type),
                \Monster\csvCell($t->category),
                number_format($t->amount, 2, '.', ''),
                number_format($t->signed(), 2, '.', ''),
                \Monster\csvCell($accountName),
                \Monster\csvCell($t->note),
            ]);
        }
        fclose($out);
    }
    return;
}

if ($uri === '/report/export-pdf' && $method === 'GET') {
    $filters = reportFilters();
    $report = new \Monster\Report($app->txns, $app->inv);
    $pdf = \Monster\ReportPdf::build(
        $report->totals($filters),
        $app->txns->roiSeries($filters),
        $report->products($filters),
        $report->expensesByCategory($filters),
        $app->txns->filtered($filters),
        $filters,
        $user
    );
    $filename = 'monster-report-' . date('Ymd') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    return;
}

return false;
