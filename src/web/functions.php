<?php
declare(strict_types=1);
/** Helpers for the web front controller (web/index.php): request parsing and view rendering. */
use Monster\Transaction;
use Monster\InventoryItem;
use Monster\CashEntry;
use function Monster\jsonResponse;
use function Monster\money;

/**
 * Report filters from the query string. Dates must be YYYY-MM-DD; anything
 * else is dropped rather than compared as a string.
 * @return array{type: string, category: string, from: string, to: string}
 */
function reportFilters(): array
{
    $date = static fn(string $k): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET[$k] ?? '')) ? (string) $_GET[$k] : '';
    $type = (string) ($_GET['type'] ?? 'all');
    return [
        'type' => in_array($type, ['sale', 'expense'], true) ? $type : 'all',
        'category' => (string) ($_GET['category'] ?? ''),
        'from' => $date('from'),
        'to' => $date('to'),
    ];
}

/**
 * The money account submitted as `accountId`, if it is an active account.
 * Keeps $current when it is resubmitted unchanged, so editing an old entry
 * whose account was archived since does not drop it. '' means no account.
 */
function postedAccountId(Monster\App $app, string $current = ''): string
{
    $id = trim((string) ($_POST['accountId'] ?? ''));
    if ($id === '') {
        return '';
    }
    if ($id === $current || $app->accounts->findActive($id) !== null) {
        return $id;
    }
    return '';
}

/** A new cash entry dated from the posted `date` (today by default) and `note`. */
function newCashEntry(string $kind, string $accountId, float $amount): CashEntry
{
    $c = new CashEntry();
    $c->id = 'cash_' . bin2hex(random_bytes(8));
    $c->kind = $kind;
    $c->accountId = $accountId;
    $c->amount = $amount;
    $c->date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : date('Y-m-d');
    $c->note = trim((string) ($_POST['note'] ?? ''));
    $c->createdAt = time();
    return $c;
}

/** Is any sale, expense, tab payment or cash entry tagged with this account? */
function accountInUse(Monster\App $app, string $id): bool
{
    foreach ($app->txns->all() as $t) {
        if ($t->accountId === $id) return true;
    }
    foreach ($app->tabs->all() as $p) {
        if ($p->accountId === $id) return true;
    }
    foreach ($app->cashEntries->all() as $c) {
        if ($c->accountId === $id || $c->toAccountId === $id) return true;
    }
    return false;
}

/**
 * Render a view inside the layout and terminate.
 * @param array<string, mixed> $vars
 */
function view(string $name, array $vars)
{
    $vars['user'] ??= null;
    // Inject isAdmin automatically so the layout's Users link works everywhere.
    if (!array_key_exists('isAdmin', $vars) && isset($GLOBALS['app']) && $vars['user'] !== null) {
        $vars['isAdmin'] = $GLOBALS['app']->auth->isAdmin($vars['user']);
    }
    $vars['isAdmin'] ??= false;

    // Capture the inner view body.
    ob_start();
    extract($vars, EXTR_SKIP);
    require __DIR__ . '/../views/' . $name . '.php';
    $body = ob_get_clean();

    // Capture the layout wrapping the body.
    ob_start();
    extract($vars + ['body' => $body], EXTR_SKIP);
    require __DIR__ . '/../views/layout.php';
    echo ob_get_clean();
    return;
}
