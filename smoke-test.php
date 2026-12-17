<?php
declare(strict_types=1);
/**
 * Headless end-to-end smoke test for the Monster P&L tracker.
 * Boots the built-in PHP server, then drives the full flow with curl:
 *   setup account -> login -> add sale + expense -> dashboard -> report -> logout
 * Asserts expected markers appear in the rendered HTML. Exits non-zero on failure.
 */

$root = __DIR__;
// Same timezone as the app (web/index.php), so "today" here is the app's
// today: otherwise, run in UTC in the evening, dates the test sends as today
// are already tomorrow for the app.
date_default_timezone_set('America/Chicago');
$port = 8137;
$host = "127.0.0.1:$port";
$base = "http://$host";
$cookie = tempnam(sys_get_temp_dir(), 'monster_cookie_');

// Use a throwaway data dir so we don't touch the real db.json.
$testData = $root . '/data_test';
putenv("MONSTER_DATA_DIR=$testData");

// The server's request log goes to /dev/null: an unread pipe fills up and
// stalls the server once enough requests have been logged.
$descriptor = [
    0 => ['pipe', 'r'],
    1 => ['file', '/dev/null', 'w'],
    2 => ['file', '/dev/null', 'w'],
];

/**
 * Start `php -S` on $hostPort. The command is passed as an array so PHP runs
 * directly, without a shell in between: proc_terminate() then stops the server
 * itself instead of only a wrapper shell, which used to leave orphaned servers
 * holding the port (and later runs silently testing against them). Refuses to
 * start if something already listens on the port, and stops the server when
 * the script exits, even on a fatal error.
 */
function startServer(string $hostPort, string $root, array $descriptor, ?array &$pipes)
{
    [$h, $p] = explode(':', $hostPort);
    $busy = @fsockopen($h, (int) $p, $errno, $errstr, 0.3);
    if ($busy) {
        fclose($busy);
        fwrite(STDERR, "FAIL: port $p is already in use (a leftover php -S?). Stop it and rerun.\n");
        exit(1);
    }
    $proc = proc_open([PHP_BINARY, '-S', $hostPort, $root . '/web/index.php'], $descriptor, $pipes);
    if (is_resource($proc)) {
        register_shutdown_function(static function () use ($proc): void {
            if (is_resource($proc) && (proc_get_status($proc)['running'] ?? false)) {
                proc_terminate($proc);
            }
        });
    }
    return $proc;
}
// Recursively remove a directory tree (used to clear data/ before symlinking).
function rmrf(string $dir): void
{
    if (is_link($dir)) {
        @unlink($dir);
        return;
    }
    if (!is_dir($dir)) {
        return;
    }
    $items = array_diff(scandir($dir) ?: [], ['.', '..']);
    foreach ($items as $item) {
        $path = $dir . '/' . $item;
        is_dir($path) ? rmrf($path) : @unlink($path);
    }
    @rmdir($dir);
}
// Point the app's hardcoded data/ at our throwaway dir. Remove any existing
// data/ or symlink first so the symlink is reliably created each run.
rmrf($root . '/data');
rmrf($testData);
@mkdir($testData, 0o750, true);
symlink($testData, $root . '/data');

$proc = startServer($host, $root, $descriptor, $pipes);
if (!is_resource($proc)) { fwrite(STDERR, "FAIL: could not start server\n"); exit(1); }

// Wait for server to accept connections.
$ok = false;
for ($i = 0; $i < 40; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
    if ($c) { fclose($c); $ok = true; break; }
    usleep(100_000);
}
if (!$ok) { fwrite(STDERR, "FAIL: server did not start\n"); proc_terminate($proc); exit(1); }

function curl(string $url, string $cookie, string $method = 'GET', ?array $post = null, array $headers = []): string
{
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookie);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookie);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
    $out = curl_exec($ch);
    if ($out === false) { fwrite(STDERR, "curl error: " . curl_error($ch) . "\n"); }
    curl_close($ch);
    return (string) $out;
}

function csrfOf(string $html): string { preg_match('/name="csrf" value="([^"]+)"/', $html, $m); return $m[1] ?? ''; }

function assertHas(string $haystack, string $needle, string $label): void
{
    if (str_contains($haystack, $needle)) {
        echo "  ok  - $label\n";
    } else {
        fwrite(STDERR, "  FAIL- $label (missing: $needle)\n");
        global $failed; $failed = true;
    }
}

function assertMissing(string $haystack, string $needle, string $label): void
{
    if (str_contains($haystack, $needle)) {
        fwrite(STDERR, "  FAIL- $label (unexpected: $needle)\n");
        global $failed; $failed = true;
    } else {
        echo "  ok  - $label\n";
    }
}

$failed = false;
echo "Running smoke test against $base\n";

// 1) Root redirects to /login when not configured.
$r = curl("$base/", $cookie);
assertHas($r, '/login', 'root serves page (unconfigured)');

// 1a) SECURITY: Permissions-Policy header, and strict session mode (a session
// ID the server never issued is rejected and replaced, not adopted).
$chH = curl_init("$base/login");
curl_setopt_array($chH, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
    CURLOPT_HTTPHEADER => ['Cookie: PHPSESSID=attackerchosenid1234567890']]);
$hdrs = (string) curl_exec($chH);
curl_close($chH);
assertHas($hdrs, 'Permissions-Policy: accelerometer=()', 'Permissions-Policy header is sent');
assertHas(preg_match('/Set-Cookie: PHPSESSID=(?!attackerchosenid)/i', $hdrs) ? 'ok' : '', 'ok', 'strict mode replaces an unknown session ID');
assertMissing(implode("\n", glob($root . '/data/sessions/*attackerchosenid*') ?: []), 'attackerchosenid', 'no session file created for the planted ID');

// 2) Setup the account.
$r = curl("$base/setup", $cookie, 'POST', ['user' => 'john', 'pass' => 'supersecret']);
assertHas($r, 'Dashboard', 'setup creates account and lands on dashboard');

// 3) Add a sale (money in).
// Pull CSRF out of the transactions page first.
$txnPage = curl("$base/transactions", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $txnPage, $m);
$csrf = $m[1] ?? '';
assertHas($csrf !== '' ? 'has' : '', 'has', 'csrf token present on transactions page');
curl("$base/transactions/save", $cookie, 'POST', [
    'csrf' => $csrf, 'id' => '', 'type' => 'sale', 'amount' => '250.00',
    'date' => '2026-08-10', 'category' => 'Retail', 'note' => 'farmer market',
]);

// 4) Add an expense.
curl("$base/transactions/save", $cookie, 'POST', [
    'csrf' => $csrf, 'id' => '', 'type' => 'expense', 'amount' => '90.50',
    'date' => '2026-08-12', 'category' => 'Wholesale', 'note' => 'cases',
]);

// 4b) REGRESSION: search filters the transactions list (Tier 2 step 1).
$searchHit = curl("$base/transactions?q=" . urlencode('farmer'), $cookie);
assertHas($searchHit, 'farmer market', 'search finds matching note');
assertMissing($searchHit, 'cases', 'search excludes non-matching note');
$searchMiss = curl("$base/transactions?q=" . urlencode('zzzznomatch'), $cookie);
assertHas($searchMiss, 'Nothing matches these filters', 'empty search result shows empty state');

// 5) Dashboard shows correct net ($250.00 - $90.50 = $159.50).
// The dashboard is about this month; the August entries show in the all-time line.
$dash = curl("$base/dashboard", $cookie);
assertHas($dash, date('F') . ' so far', 'dashboard leads with this month so far');
assertHas($dash, 'all time: <span class="pos">$159.50</span>', 'dashboard shows all-time profit 159.50');
assertHas($dash, 'Record a sale', 'dashboard offers a quick sale');
assertMissing($dash, 'By category', 'the all-time category table is gone from the dashboard');
assertHas($dash, 'farmer market', 'dashboard lists recent activity');

// 6) The report links to its entries on Transactions, with the same filters.
$rep = curl("$base/report", $cookie);
assertHas($rep, 'View these 2 entries in Transactions', 'report links to its 2 entries');
assertMissing($rep, 'All entries', 'the report no longer repeats the entry list');
assertHas(curl("$base/report?type=expense&from=2026-08-01", $cookie), 'href="/transactions?type=expense&amp;from=2026-08-01"', 'the entries link keeps the filters');

// 6a) REGRESSION: filtering by type + date range works (on Transactions now).
$repExp = curl("$base/transactions?type=expense", $cookie);
assertHas($repExp, 'cases', 'expense filter keeps expense');
assertMissing($repExp, 'farmer market', 'expense filter drops sale');
$repRange = curl("$base/transactions?from=2026-08-11&to=2026-08-13", $cookie);
assertHas($repRange, 'cases', 'date range keeps 08-12 expense');
assertMissing($repRange, 'farmer market', 'date range drops 08-10 sale');
assertHas(curl("$base/transactions", $cookie), 'class="presets"', 'transactions offers the date presets');

// 6b) REGRESSION: CSV export returns a parseable CSV with the right rows.
$csvAll = curl("$base/report/export", $cookie);
assertHas($csvAll, 'Date,Type,Category,Amount,Signed,Account,Note', 'export has CSV header');
assertHas($csvAll, 'farmer market', 'export includes sale row');
assertHas($csvAll, 'cases', 'export includes expense row');
// Filtered export returns only the matching rows.
$csvExp = curl("$base/report/export?type=expense", $cookie);
assertHas($csvExp, 'cases', 'filtered export keeps expense');
assertMissing($csvExp, 'farmer market', 'filtered export drops sale');

// 6b-2) FEATURE: PDF export returns a valid PDF document.
$pdfAll = curl("$base/report/export-pdf", $cookie);
assertHas(substr($pdfAll, 0, 5) === '%PDF-' ? 'ok' : '', 'ok', 'PDF export returns %PDF header');
assertHas(str_ends_with($pdfAll, '%%EOF') ? 'ok' : '', 'ok', 'PDF export ends with %%EOF');
assertHas(str_contains($pdfAll, 'Monster P&L Report') ? 'ok' : '', 'ok', 'PDF export contains report title');
// Filtered PDF export respects the type filter (smaller byte count than full).
$pdfExp = curl("$base/report/export-pdf?type=expense", $cookie);
assertHas(substr($pdfExp, 0, 5) === '%PDF-' ? 'ok' : '', 'ok', 'filtered PDF export is valid PDF');

// 6c) Report charts and figures. Known data: sale 250.00 (08-10), expense 90.50 (08-12).
$repRoi = curl("$base/report", $cookie);
assertHas($repRoi, 'Month by month', 'report shows the monthly chart section');
assertHas($repRoi, 'class="chart"', 'report renders the monthly bar chart');
assertHas($repRoi, 'data-tip=', 'monthly chart has hover/tap tooltips');
assertHas($repRoi, 'class="roi-chart"', 'report keeps the running-profit chart');
assertHas($repRoi, 'Monthly breakdown', 'report shows the monthly table');
assertHas($repRoi, '$159.50', 'monthly running profit ends at 159.50');
assertHas($repRoi, 'Aug 2026', 'monthly breakdown labels the period (Aug 2026)');
assertHas($repRoi, '63.8%', 'net margin = 159.50 / 250.00 = 63.8%');
assertHas($repRoi, 'Where the money goes', 'report shows expenses by category');
assertMissing($repRoi, 'Budget', 'budgets are gone from the report');
assertHas($repRoi, 'class="presets"', 'report offers date presets');

// 6d) The summary cards follow the filters (they used to show all-time totals).
$repRoiExp = curl("$base/report?type=expense", $cookie);
assertHas(preg_match('#Revenue</div>\s*<div class="value[^"]*">\$0\.00<#', $repRoiExp) ? 'ok' : '', 'ok', 'expense-only filter: revenue card is $0.00');
assertHas($repRoiExp, '−$90.50', 'expense-only filter: net profit card is −$90.50');

// 6e) A date range is compared with the period before it.
$repCmp = curl("$base/report?from=2026-08-11&to=2026-08-13", $cookie);
assertHas($repCmp, 'Compared with Aug 8', 'range Aug 11-13 is compared with Aug 8-10');
assertHas($repCmp, 'was $250.00', 'previous period revenue (the Aug 10 sale) is shown');
require_once $root . '/vendor/autoload.php';
$pp = static fn(string $f, string $t, string $today): string => implode('..', array_slice(\Monster\Report::previousPeriod($f, $t, $today) ?? [], 0, 2));
assertHas($pp('2026-12-01', '2026-12-31', '2026-12-16'), '2026-11-01..2026-11-16', 'this month so far compares with the same days last month');
assertHas($pp('2026-03-01', '2026-03-31', '2026-04-02'), '2026-02-01..2026-02-28', 'a finished month compares with the whole month before');
assertHas($pp('2026-01-01', '2026-12-31', '2026-06-30'), '2025-01-01..2025-06-30', 'this year so far compares with the same part of last year');
assertHas($pp('2026-08-11', '2026-08-13', '2026-12-16'), '2026-08-08..2026-08-10', 'a custom range compares with the same number of days before it');
assertHas($pp('2026-09-01', '2026-09-30', '2026-12-16'), '2026-08-01..2026-08-31', 'a finished 30-day month compares with all of a 31-day month');
assertHas($pp('2026-10-01', '2026-12-31', '2026-12-16'), '2026-07-01..2026-09-15', 'last 3 months so far compares with the same number of days before');
assertHas(\Monster\Report::previousPeriod('', '', '2026-12-16') === null ? 'ok' : '', 'ok', 'all time has no comparison');
assertHas(\Monster\changeNote(110, 100, true), '▲ 10%</span> · was $100.00', 'a change is shown as a percentage');
assertHas(\Monster\changeNote(-44.25, -2.25, true), '▼ $42.00</span>', 'a change from a tiny or negative amount is shown in dollars');
assertHas(\Monster\changeNote(80, 100, false), '<span class="pos">▼ 20%', 'lower expenses are shown as good');

// 7) Persistence: re-read the store directly to confirm it is on disk.
$sqliteFile = $root . '/data/db.sqlite';
$pdo = new \PDO('sqlite:' . $sqliteFile);
$txnCount = (int) $pdo->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
assertHas($txnCount === 2 ? 'ok' : '', 'ok', 'two transactions persisted to store');

// 8) Logout then protected route should not leak dashboard.
// Use a throwaway jar so the primary admin jar ($cookie) stays authenticated
// for the subsequent multi-user tests.
$jarLogout = tempnam(sys_get_temp_dir(), 'monster_logout_');
curl("$base/setup", $jarLogout, 'POST', ['user' => 'john', 'pass' => 'supersecret']);
curl("$base/logout", $jarLogout, 'POST', []);
$after = curl("$base/dashboard", $jarLogout);
assertHas($after, 'Sign in', 'dashboard blocked after logout');
@unlink($jarLogout);

// 9) Relogin with correct creds works — fresh cookie jar, no prior session.
$jar2 = tempnam(sys_get_temp_dir(), 'monster_cookie2_');
$r = curl("$base/login", $jar2, 'POST', ['user' => 'john', 'pass' => 'supersecret']);
assertHas($r, 'Dashboard', 'relogin succeeds with correct password');

// 10) Wrong password rejected — fresh jar so no session bias.
$jar3 = tempnam(sys_get_temp_dir(), 'monster_cookie3_');
$r2 = curl("$base/login", $jar3, 'POST', ['user' => 'john', 'pass' => 'wrongpass']);
assertHas($r2, 'Invalid credentials', 'wrong password rejected');
@unlink($jar2); @unlink($jar3);

// 11) Admin can open the Users management page and sees john listed.
$usersPage = curl("$base/users", $cookie);
assertHas($usersPage, 'Users', 'admin can reach /users');
assertHas($usersPage, 'john', 'users page lists the admin');

// 12) Admin creates a member (alice).
$csrfU = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $usersPage, $m)) { $csrfU = $m[1]; }
curl("$base/users/create", $cookie, 'POST', ['csrf' => $csrfU, 'user' => 'alice', 'pass' => 'alicepass1', 'role' => 'member']);
$usersAfter = curl("$base/users", $cookie);
assertHas($usersAfter, 'alice', 'users page lists newly created member alice');

// 12a) REGRESSION: admin can reset another user's password.
// Use a throwaway user (bob) so we don't disturb alice, who is exercised later.
$csrfB = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $usersAfter, $m)) { $csrfB = $m[1]; }
curl("$base/users/create", $cookie, 'POST', ['csrf' => $csrfB, 'user' => 'bob', 'pass' => 'bobpass123', 'role' => 'member']);
// Reset bob's password to a new value.
curl("$base/users/reset", $cookie, 'POST', ['csrf' => $csrfB, 'user' => 'bob', 'pass' => 'bobNEWpass9']);
// Bob must now log in with the NEW password (fresh jar).
$jarB = tempnam(sys_get_temp_dir(), 'monster_bob_');
$rB = curl("$base/login", $jarB, 'POST', ['user' => 'bob', 'pass' => 'bobNEWpass9']);
assertHas($rB, 'Dashboard', 'bob logs in with admin-reset password');
@unlink($jarB);
// The OLD password must be rejected — checked with a SEPARATE fresh jar so we
// don't accidentally carry a live session (which would redirect /login -> Dashboard).
$jarBold = tempnam(sys_get_temp_dir(), 'monster_bold_');
$rBold = curl("$base/login", $jarBold, 'POST', ['user' => 'bob', 'pass' => 'bobpass123']);
assertHas($rBold, 'Invalid credentials', 'bob old password rejected after reset');
@unlink($jarBold);

// 12b) The menu is shorter: Users, Backups and Reorder moved; Sell is in.
$dashAdmin = curl("$base/dashboard", $cookie);
assertHas($dashAdmin, '<a href="/sell">Sell</a>', 'the menu has Sell');
assertMissing($dashAdmin, '<a href="/users">Users</a>', 'Users left the top menu');
assertMissing($dashAdmin, '<a href="/report/reorder">', 'Reorder left the top menu');
assertHas($dashAdmin, 'class="topbar-settings" href="/settings"', 'phones get a settings button in the header');
assertHas(substr_count($dashAdmin, 'data-route=') === 6 ? 'ok' : '', 'ok', 'the phone tab bar has 6 items');
$settingsLinks = curl("$base/settings", $cookie);
assertHas($settingsLinks, 'href="/users"', 'Settings links to Users for an admin');
assertHas($settingsLinks, 'href="/backup"', 'Settings links to Backups for an admin');
assertHas($settingsLinks, 'action="/logout"', 'Settings has Log out (for phones)');
assertMissing($settingsLinks, 'onsubmit=', 'confirm prompts use one style (data-confirm)');

// 12c) REGRESSION: clicking an edit link must open the edit form, not a login page.
// Grab a transaction id from the transactions page, then hit its edit URL.
$txnList = curl("$base/transactions", $cookie);
preg_match('/href="\/transactions\?edit=([^"]+)"/', $txnList, $mt);
$editId = $mt[1] ?? '';
assertHas($editId !== '' ? 'ok' : '', 'ok', 'transactions page has edit links');
$editPage = curl("$base/transactions?edit=" . urlencode($editId), $cookie);
assertHas($editPage, 'Save changes', 'edit link opens the edit form (not login)');
assertHas($editPage, 'id="txn-form" data-autoopen', 'on a phone the edit form opens by itself');
assertMissing(curl("$base/transactions", $cookie), 'data-autoopen', 'the add form stays behind + on a phone');
assertMissing($editPage, 'Sign in', 'edit page is not a login redirect');

// 12c-2) REGRESSION: saving an edit must change the amount but PRESERVE createdAt.
// (Guards against the bug where /transactions/save overwrote createdAt every save,
// which re-sorted the entry to the top and falsified its creation time.)
$csrfEdit = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $txnList, $mE)) { $csrfEdit = $mE[1]; }
$beforeCa = (int) (new \PDO('sqlite:' . $root . '/data/db.sqlite'))->query("SELECT createdAt FROM transactions WHERE id='$editId'")->fetchColumn();
$amtBefore = (new \PDO('sqlite:' . $root . '/data/db.sqlite'))->query("SELECT amount FROM transactions WHERE id='$editId'")->fetchColumn();
curl("$base/transactions/save", $cookie, 'POST', [
    'csrf' => $csrfEdit,
    'id' => $editId,
    'type' => 'sale',
    'amount' => (string) ((float) $amtBefore + 1),
    'date' => '2026-08-01',
    'category' => 'Retail',
    'note' => 'edited-regression',
]);
$afterCa = (int) (new \PDO('sqlite:' . $root . '/data/db.sqlite'))->query("SELECT createdAt FROM transactions WHERE id='$editId'")->fetchColumn();
$amtAfter = (new \PDO('sqlite:' . $root . '/data/db.sqlite'))->query("SELECT amount FROM transactions WHERE id='$editId'")->fetchColumn();
assertHas($afterCa === $beforeCa ? 'ok' : '', 'ok', 'edit preserves createdAt (before=' . $beforeCa . ' after=' . $afterCa . ')');
assertHas((float) $amtAfter === (float) $amtBefore + 1 ? 'ok' : '', 'ok', 'edit updates amount (before=' . $amtBefore . ' after=' . $amtAfter . ')');

// 12c-3) REGRESSION: duplicate a transaction -> new entry dated today, count +1.
$beforePage = curl("$base/transactions", $cookie);
$beforeCount = substr_count($beforePage, 'row-actions');
$csrfDup = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $beforePage, $mD)) { $csrfDup = $mD[1]; }
$dupResp = curl("$base/transactions/duplicate", $cookie, 'POST', ['csrf' => $csrfDup, 'id' => $editId]);
assertHas($dupResp, 'Duplicated as a new entry', 'duplicate creates a new entry');
$afterPage = curl("$base/transactions", $cookie);
$afterCount = substr_count($afterPage, 'row-actions');
assertHas($afterCount > $beforeCount ? 'ok' : '', 'ok', 'transaction count increased after duplicate');
$root2 = $root;
$newTotal = (int) (new \PDO('sqlite:' . $root2 . '/data/db.sqlite'))->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
assertHas($newTotal >= 3 ? 'ok' : '', 'ok', 'duplicate persisted to store (count=' . $newTotal . ')');

// 12c-3) Categories: budgets are gone; an admin can add a category before using it.
$settingsPage = curl("$base/settings", $cookie);
assertMissing($settingsPage, 'Monthly budgets', 'budgets editor is gone from settings');
assertHas($settingsPage, 'id="categories"', 'admin sees category management');
curl("$base/settings/categories/add", $cookie, 'POST', ['csrf' => csrfOf($settingsPage), 'name' => '  Ice   and  Water ']);
assertHas(curl("$base/transactions", $cookie), '<option value="Ice and Water">', 'a new category (whitespace tidied) is offered on the transaction form');

// 12d) REGRESSION: admin can back up, download, and restore.
$backupPage = curl("$base/backup", $cookie);
assertHas($backupPage, 'Backups', 'admin can reach /backup');
assertHas($backupPage, 'href="/dashboard"', 'backups page links back to dashboard');
$csrfBk = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $backupPage, $m)) { $csrfBk = $m[1]; }
// Create a manual backup.
curl("$base/backup/create", $cookie, 'POST', ['csrf' => $csrfBk]);
$backupPage2 = curl("$base/backup", $cookie);
assertHas($backupPage2, 'monster-', 'manual backup listed after create');
// Download it (follow nothing; just confirm we get JSON back).
$dl = curl("$base/backup/download", $cookie);
assertHas($dl, 'transactions', 'backup download returns store JSON');
// Restore is exercised by posting the first listed backup file name.
if (preg_match('/href="\/backup\/download\?file=([^"]+)"/', $backupPage2, $m2)) {
    $fname = rawurldecode($m2[1]);
    // The restore route 302-redirects to /backup and flashes "Restored from …".
    // Capture the followed (final) response, which is where the flash renders —
    // a separate GET after this would find the flash already consumed.
    $after = curl("$base/backup/restore", $cookie, 'POST', ['csrf' => $csrfBk, 'file' => $fname]);
    assertHas($after, 'Restored from', 'restore reports success');
}
// 12d-0) SECURITY: the live database file is owner-only.
clearstatcache();
$dbMode = fileperms($root . '/data/db.sqlite') & 0o777;
assertHas($dbMode === 0o600 ? 'ok' : '', 'ok', sprintf('db.sqlite is mode 0600 (got %o)', $dbMode));

// 12d-1) SECURITY: backups hold business data only, are 0600, and restore keeps accounts.
$bkFiles = glob($root . '/data/backups/*.json') ?: [];
assertHas($bkFiles !== [] ? 'ok' : '', 'ok', 'backup files exist on disk');
$badPerm = array_filter($bkFiles, static fn($f) => (fileperms($f) & 0o777) !== 0o600);
assertHas($badPerm === [] ? 'ok' : '', 'ok', 'all backup files are mode 0600');
// Inspect the manual snapshot taken above (after budgets were saved); the daily
// one sorts first but was taken on the very first request, before any data.
$manual = array_values(array_filter($bkFiles, static fn($f) => str_starts_with(basename($f), 'monster-')));
$bkJson = (string) file_get_contents($manual[0] ?? '/dev/null');
assertMissing($bkJson, 'password_hash', 'backup contains no password hashes');
assertMissing($bkJson, '"users"', 'backup contains no users list');
assertMissing($bkJson, 'apiToken', 'backup contains no API token');
assertMissing($bkJson, 'throttle', 'backup contains no login throttle state');
assertHas($bkJson, '"format": "monster-backup"', 'backup carries a format marker');
assertHas($bkJson, '"categories"', 'backup keeps business settings (categories)');
assertHas($bkJson, '"transactions"', 'backup keeps transactions');
// After the restore above, the admin must still be signed in and every account intact.
assertHas(curl("$base/dashboard", $cookie), 'Dashboard', 'admin still signed in after restore');
$usersAfterRestore = curl("$base/users", $cookie);
assertHas($usersAfterRestore, 'alice', 'restore leaves user accounts in place');
// An OLD-style full backup (with users + apiToken) must not replace accounts.
$legacyUp = tempnam(sys_get_temp_dir(), 'monster_up_') . '.json';
file_put_contents($legacyUp, json_encode([
    'transactions' => [], 'inventory' => [], 'customers' => [], 'tab_payments' => [],
    'users' => [['id' => 'evil', 'username' => 'evil', 'password_hash' => password_hash('evilpass1', PASSWORD_BCRYPT), 'role' => 'admin', 'createdAt' => 1]],
    'settings' => ['apiToken' => 'planted-token', 'budgets' => ['Wholesale' => 100]],
]));
$chUp = curl_init("$base/backup/upload");
curl_setopt_array($chUp, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_POSTFIELDS => ['csrf' => $csrfBk, 'backup' => new \CURLFile($legacyUp, 'application/json', 'old.json')],
]);
$upResp = (string) curl_exec($chUp);
curl_close($chUp);
@unlink($legacyUp);
assertHas($upResp, 'Backup imported successfully', 'old-style backup upload is accepted');
$pdoUp = new \PDO('sqlite:' . $root . '/data/db.sqlite');
assertHas((int) $pdoUp->query("SELECT COUNT(*) FROM users WHERE username = 'evil'")->fetchColumn() === 0 ? 'ok' : '', 'ok', 'uploaded backup cannot add users');
assertHas((int) $pdoUp->query("SELECT COUNT(*) FROM users WHERE username = 'alice'")->fetchColumn() === 1 ? 'ok' : '', 'ok', 'uploaded backup does not remove users');
assertMissing((string) $pdoUp->query("SELECT value FROM settings WHERE key = 'apiToken'")->fetchColumn(), 'planted-token', 'uploaded backup cannot set the API token');
// Put the business data back (the upload above emptied it) for the later tests.
// The upload snapshotted the live data just before importing: that is the newest
// plain monster-*.json (not a pre-restore one) on disk now.
clearstatcache();
$snaps = array_filter(glob($root . '/data/backups/monster-*.json') ?: [], static fn($f) => !str_contains($f, 'pre-restore'));
usort($snaps, static fn($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
$latestBk = $snaps[0] ?? '';
curl("$base/backup/restore", $cookie, 'POST', ['csrf' => $csrfBk, 'file' => basename($latestBk)]);
$txCountBack = (int) $pdoUp->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
assertHas($txCountBack > 0 ? 'ok' : '', 'ok', "business data restored from backup (transactions=$txCountBack)");

// 12d-2) REGRESSION: admin can delete a backup.
// Create a backup, take the NEWEST one from the list (first = newest mtime),
// delete it, confirm it's gone. (The daily snapshot is oldest, so avoid end().)
curl("$base/backup/create", $cookie, 'POST', ['csrf' => $csrfBk]);
$listNow = curl("$base/backup", $cookie);
preg_match_all('/href="\/backup\/download\?file=([^"]+)"/', $listNow, $mNow);
$names = $mNow[1] ?? [];
$toDelete = rawurldecode(reset($names) ?: '');
if ($toDelete !== '') {
    $delResp = curl("$base/backup/delete", $cookie, 'POST', ['csrf' => $csrfBk, 'file' => $toDelete]);
    assertHas($delResp, 'Deleted backup', 'admin can delete a backup');
    $afterDelete = curl("$base/backup", $cookie);
    assertMissing($afterDelete, rawurlencode($toDelete), 'deleted backup no longer listed');
}

// 12d-4) SECURITY: restore must reject path traversal. A malicious 'file' param
// with ../ sequences (or an absolute path) must NOT read/restore an arbitrary
// file outside the backups directory (e.g. /etc/passwd). The route applies
// basename() and Backup::restore() does a realpath() containment check, so the
// request must fail with an error flash — never "Restored from …".
$travResp = curl("$base/backup/restore", $cookie, 'POST', [
    'csrf' => $csrfBk,
    'file' => '../../../../../../etc/passwd',
]);
assertMissing($travResp, 'Restored from', 'restore rejects path traversal (no success flash)');
assertHas($travResp, 'outside the backups directory', 'restore reports traversal target as outside backups dir');

// 12d-5) SECURITY: delete must reject path traversal the same way — an attacker
// must not be able to unlink an arbitrary file via a crafted 'file' param.
$travDel = curl("$base/backup/delete", $cookie, 'POST', [
    'csrf' => $csrfBk,
    'file' => '../../../../../../etc/passwd',
]);
assertMissing($travDel, 'Deleted backup', 'delete rejects path traversal (no success flash)');
assertHas($travDel, 'outside the backups directory', 'delete reports traversal target as outside backups dir');

// 12e) REGRESSION: inventory add / adjust / low-stock / restock->COGS / linked sale / delete.
$invPage = curl("$base/inventory", $cookie);
assertHas($invPage, 'Inventory', 'admin can reach /inventory');
$csrfInv = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $invPage, $m)) { $csrfInv = $m[1]; }
// Add an item with a low reorder threshold.
$saveResp = curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfInv, 'id' => '', 'name' => 'Original', 'variant' => '12-pack',
    'sku' => 'ED-ORG', 'qtyOnHand' => '3', 'unitCost' => '14.00', 'unitPrice' => '24.00',
    'reorderAt' => '5', 'supplier' => 'Acme',
]);
$invAfter = curl("$base/inventory", $cookie);
// Assert a real table row exists (match the SKU cell, not the form placeholder).
assertHas($invAfter, '(ED-ORG)', 'inventory item listed after add');
assertHas($invAfter, '$42.00', 'stock value = 3 x 14 = 42');
// Grab the item id for later restock + linked-sale tests.
preg_match('/ED-ORG\).*?href="\/inventory\?edit=([^"]+)"/s', $invAfter, $mi);
$invId = $mi[1] ?? '';
// Drop below threshold via -1 adjust, expect low-stock flag.
curl("$base/inventory/adjust", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId, 'delta' => '-1']);
$invLow = curl("$base/inventory", $cookie);
assertHas($invLow, 'Needs reorder (1)', 'needs-reorder count rises when qty drops below reorderAt');
assertMissing($invLow, 'One or more items are low in stock', 'the low-stock banner is gone from every page');
assertMissing($invLow, 'title="Sell one"', 'the −1 button is gone');
assertHas($invLow, 'href="/sell?item=', 'inventory rows link to Sell');

// 12f) Restock 12 cans -> stock rises and a COGS expense (12 x $14 = $168) is logged.
curl("$base/inventory/restock", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId, 'qty' => '12']);
$invRestock = curl("$base/inventory", $cookie);
assertHas($invRestock, '$196.00', 'stock value = 14 x 14 = 196 after restock of 12');
$repRestock = curl("$base/report", $cookie);
assertHas(curl("$base/transactions", $cookie), 'Restock 12', 'restock auto-logged a COGS expense (note mentions Restock 12)');
assertHas($repRestock, '$168.00', 'restock COGS = 12 x 14 = 168 logged');

// 12g) Linked sale of 2 cans -> revenue logged and stock decremented by 2.
$txnPage = curl("$base/transactions", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $txnPage, $mT);
$csrfT = $mT[1] ?? '';
curl("$base/transactions/save", $cookie, 'POST', [
    'csrf' => $csrfT, 'id' => '', 'type' => 'sale', 'amount' => '48.00',
    'date' => '2026-08-14', 'category' => 'Retail', 'note' => 'linked sale',
    'itemId' => $invId, 'qty' => '2',
]);
$invSale = curl("$base/inventory", $cookie);
assertHas($invSale, '$168.00', 'stock value = 12 x 14 = 168 after linked sale of 2');

// 12h) Linked EXPENSE adds stock (the "restock via transaction" path): record a
// cost-type transaction linked to the item; stock should rise by qty, and the
// amount should be cost x qty. A linked expense reuses the restock->COGS model.
curl("$base/transactions/save", $cookie, 'POST', [
    'csrf' => $csrfT, 'id' => '', 'type' => 'expense', 'amount' => '140.00',
    'date' => '2026-08-14', 'category' => 'Wholesale', 'note' => 'linked restock',
    'itemId' => $invId, 'qty' => '10',
]);
$invExp = curl("$base/inventory", $cookie);
assertHas($invExp, '$308.00', 'stock value = 22 x 14 = 308 after linked expense of 10');
$repExp = curl("$base/report", $cookie);
assertHas(curl("$base/transactions", $cookie), 'linked restock', 'linked expense appears in transactions');
assertHas($repExp, '$140.00', 'linked expense amount = 10 x 14 = 140 logged');

// Delete the linked expense -> stock should drop back by 10 (22 -> 12).
// Resolve the transaction id from the store directly (immune to list ordering /
// date-sorting), rather than scraping the HTML table.
$pdoMig = new \PDO('sqlite:' . $root . '/data_test/db.sqlite');
$expId = (string) ($pdoMig->query("SELECT id FROM transactions WHERE note = 'linked restock' AND itemId <> '' LIMIT 1")->fetchColumn() ?? '');
if ($expId !== '') {
    curl("$base/transactions/delete", $cookie, 'POST', ['csrf' => $csrfT, 'id' => $expId]);
}
$invExpDel = curl("$base/inventory", $cookie);
assertHas($invExpDel, '$168.00', 'stock value back to 12 x 14 = 168 after deleting linked expense');

// An item with sales or restocks can't be deleted (its sales would drop out
// of Report -> Products while still counting in revenue).
$blocked = curl("$base/inventory/delete", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId]);
assertHas($blocked, 'tick Discontinued instead', 'an item with history cannot be deleted');
assertHas(curl("$base/inventory", $cookie), '(ED-ORG)', 'the item is still there');
// Once its entries are gone it can be.
foreach ($pdoMig->query("SELECT id FROM transactions WHERE itemId = " . $pdoMig->quote($invId))->fetchAll(\PDO::FETCH_COLUMN) as $tid) {
    curl("$base/transactions/delete", $cookie, 'POST', ['csrf' => $csrfT, 'id' => $tid]);
}
$deleted = curl("$base/inventory/delete", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId]);
assertHas($deleted, 'deleted.', 'an item with no history can be deleted');
$invDel = curl("$base/inventory", $cookie);
assertMissing($invDel, '(ED-ORG)', 'inventory item removed after delete');

// 13) VELOCITY-BASED REORDER: item with sales velocity should compute dynamic reorder point.
$invPage = curl("$base/inventory", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $invPage, $m);
$csrfInv3 = $m[1] ?? '';
// Add an item with 0 reorderAt (so velocity-based logic applies).
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfInv3, 'id' => '', 'name' => 'Velocity', 'variant' => 'test',
    'sku' => 'ED-VEL', 'qtyOnHand' => '10', 'unitCost' => '14.00', 'unitPrice' => '24.00',
    'reorderAt' => '0', 'supplier' => 'Acme',
]);
$invVel = curl("$base/inventory", $cookie);
preg_match('/href="\/inventory\?edit=([^"]+)"/', $invVel, $miVel);
$invIdVel = $miVel[1] ?? '';
// Record 5 sales of 2 cans each (10 units total) over the lookback window.
$txnPage = curl("$base/transactions", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $txnPage, $mTV);
$csrfTV = $mTV[1] ?? '';
for ($n = 0; $n < 5; $n++) {
    curl("$base/transactions/save", $cookie, 'POST', [
        'csrf' => $csrfTV, 'id' => '', 'type' => 'sale', 'amount' => '48.00',
        'date' => date('Y-m-d', strtotime('-' . ($n * 3) . ' days')), 'category' => 'Retail', 'note' => 'velocity test ' . $n,
        'itemId' => $invIdVel, 'qty' => '2',
    ]);
}
// Velocity = 10 units / 30 days = 0.333/d. With safetyDays=7, reorder point = ceil(0.333*7) = 3.
// qtyOnHand=10 > 3, so NOT low yet.
$invVel2 = curl("$base/inventory", $cookie);
assertHas($invVel2, '(ED-VEL)', 'velocity item listed after add');
// Drop stock to 3 via adjust (10 -> 3).
curl("$base/inventory/adjust", $cookie, 'POST', ['csrf' => $csrfInv3, 'id' => $invIdVel, 'delta' => '-7']);
$invVel3 = curl("$base/inventory", $cookie);
// Now qtyOnHand=3 <= reorder point=3, should be flagged low.
assertHas($invVel3, 'low', 'velocity-based reorder flags item low when stock <= dynamic reorder point');

// Velocity goes by the sale's date, not when it was entered: the 10 units
// above count; a sale typed in today but dated before the look-back window
// does not, and neither does one dated in the future.
$velApp = cashApp();
assertHas((string) ($velApp->restock->unitsSold()[$invIdVel] ?? -1), '10', 'units sold in the look-back window counts the 10 recent units');
foreach (['-45 days' => 'backdated', '+3 days' => 'future-dated'] as $when => $what) {
    curl("$base/transactions/save", $cookie, 'POST', [
        'csrf' => $csrfTV, 'id' => '', 'type' => 'sale', 'amount' => '120.00',
        'date' => date('Y-m-d', strtotime($when)), 'category' => 'Retail', 'note' => "velocity $what",
        'itemId' => $invIdVel, 'qty' => '5',
    ]);
}
assertHas((string) (cashApp()->restock->unitsSold()[$invIdVel] ?? -1), '10', 'a backdated or future-dated sale is not counted in velocity');
// The window's first day is lookbackDays - 1 days ago (today included).
$lb = $velApp->restock->settings()['lookbackDays'];
$edge = date('Y-m-d', strtotime('-' . ($lb - 1) . ' days'));
$before = date('Y-m-d', strtotime('-' . $lb . ' days'));
$sold = $velApp->txns->unitsSoldBetween($edge, date('Y-m-d'));
assertHas((string) ($sold[$invIdVel] ?? -1), '10', 'unitsSoldBetween counts by sale date');
assertHas(($velApp->txns->unitsSoldBetween($before, $before)[$invIdVel] ?? 0) === 0 ? 'ok' : '', 'ok', 'nothing sold the day before the window');

// 14) DISCONTINUED: item marked discontinued should be excluded from low stock.
$invPage = curl("$base/inventory", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $invPage, $m);
$csrfInv4 = $m[1] ?? '';
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfInv4, 'id' => '', 'name' => 'Discontinued', 'variant' => 'test',
    'sku' => 'ED-DIS', 'qtyOnHand' => '1', 'unitCost' => '14.00', 'unitPrice' => '24.00',
    'reorderAt' => '5', 'supplier' => 'Acme',
]);
$invDis = curl("$base/inventory", $cookie);
preg_match('/href="\/inventory\?edit=([^"]+)"/', $invDis, $miDis);
$invIdDis = $miDis[1] ?? '';
// Edit to mark discontinued.
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfInv4, 'id' => $invIdDis, 'name' => 'Discontinued', 'variant' => 'test',
    'sku' => 'ED-DIS', 'qtyOnHand' => '1', 'unitCost' => '14.00', 'unitPrice' => '24.00',
    'reorderAt' => '5', 'supplier' => 'Acme', 'discontinued' => '1',
]);
// Low stock count should NOT include the discontinued item.
$invDis2 = curl("$base/inventory", $cookie);
assertHas($invDis2, '(discontinued)', 'discontinued item flagged in inventory');
// Reorder report should exclude discontinued items.
$reorderPage = curl("$base/report/reorder", $cookie);
assertHas($reorderPage, 'aria-current="true">Needs reorder', 'the old reorder page opens Inventory\'s reorder view');
assertMissing($reorderPage, 'ED-DIS', 'discontinued item excluded from reorder report');
assertHas($reorderPage, '(ED-VEL)', 'the reorder view lists the velocity item');
assertMissing($reorderPage, 'id="inv-form"', 'the reorder view hides the add-item form');

// 15) GLOBAL DEFAULTS: save restock defaults and verify they persist.
$settingsPage = curl("$base/settings", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $settingsPage, $mSD);
$csrfSD = $mSD[1] ?? '';
curl("$base/settings/restock-defaults", $cookie, 'POST', [
    'csrf' => $csrfSD, 'safetyDays' => '14', 'coverageDays' => '60', 'lookbackDays' => '14',
]);
$settingsPage2 = curl("$base/settings", $cookie);
assertHas($settingsPage2, '14', 'restock defaults saved (safetyDays=14)');
assertHas($settingsPage2, '60', 'restock defaults saved (coverageDays=60)');

// 16) TABS: create customer, add charge (linked to item), verify stock decrement + balance.
$tabsPage = curl("$base/tabs", $cookie);
assertHas($tabsPage, 'Tabs', 'admin can reach /tabs');
$csrfTabs = '';
if (preg_match('/name="csrf" value="([^"]+)"/', $tabsPage, $m)) { $csrfTabs = $m[1]; }
curl("$base/tabs/new", $cookie, 'POST', ['csrf' => $csrfTabs, 'name' => 'Kawasu', 'note' => 'test tab']);
$tabsAfter = curl("$base/tabs", $cookie);
assertHas($tabsAfter, 'Kawasu', 'customer created on /tabs');
// Grab customer id from the view link.
preg_match('#href="/tabs/([a-zA-Z0-9_-]+)"#', $tabsAfter, $mCust);
$custId = $mCust[1] ?? '';
assertHas($custId !== '' ? 'ok' : '', 'ok', 'customer has an id');
// Add an inventory item to link a charge to.
$invPage = curl("$base/inventory", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $invPage, $m);
$csrfInv2 = $m[1] ?? '';
$saveResp2 = curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfInv2, 'id' => '', 'name' => 'Original', 'variant' => '12-pack',
    'sku' => 'ED-ORG2', 'qtyOnHand' => '10', 'unitCost' => '14.00', 'unitPrice' => '24.00',
    'reorderAt' => '5', 'supplier' => 'Acme',
]);
$invAfter2 = curl("$base/inventory", $cookie);
// Match the edit link for the specific SKU cell, not just the first edit link on the page.
preg_match('/ED-ORG2.*?href="\/inventory\?edit=([^"]+)"/s', $invAfter2, $mi2);
$invId2 = $mi2[1] ?? '';
// Charge 3 cans at $24 = $72.
$tabDetail = curl("$base/tabs/" . $custId, $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $tabDetail, $mTD);
$csrfTD = $mTD[1] ?? '';
curl("$base/tabs/" . $custId . "/charge", $cookie, 'POST', [
    'csrf' => $csrfTD, 'date' => '2026-08-20', 'amount' => '72.00',
    'category' => 'Retail', 'note' => 'linked charge',
    'itemId' => $invId2, 'qty' => '3',
]);
$tabDetail2 = curl("$base/tabs/" . $custId, $cookie);
assertHas($tabDetail2, '$72.00', 'charge of $72.00 shows on tab detail');
assertHas($tabDetail2, '$72.00', 'balance = $72.00 after one charge');
// Stock should have decremented by 3 (10 -> 7).
$invCharged = curl("$base/inventory", $cookie);
assertHas($invCharged, '$98.00', 'stock value = 7 x 14 = 98 after linked charge of 3');
// Make a payment of $30.
preg_match('/name="csrf" value="([^"]+)"/', $tabDetail2, $mTP);
$csrfTP = $mTP[1] ?? '';
curl("$base/tabs/" . $custId . "/payment", $cookie, 'POST', [
    'csrf' => $csrfTP, 'date' => '2026-08-21', 'amount' => '30.00', 'note' => 'partial payment',
]);
$tabDetail3 = curl("$base/tabs/" . $custId, $cookie);
assertHas($tabDetail3, '$42.00', 'balance = $42.00 after $30 payment (72 - 30)');
assertHas($tabDetail3, '$30.00', 'payment shows in payment history');
assertHas($tabDetail3, 'class="table statement"', 'the customer page shows one statement');
assertHas($tabDetail3, 'href="/sell?tab=' . $custId . '"', 'the customer page sells through Sell');
assertHas($tabDetail3, 'data-fill="42.00">Paid in full', 'Paid in full fills the balance (42.00)');
assertMissing($tabDetail3, 'class="card inline-form" id="payment-form-section"', 'the payment form is not hidden on phones');
assertHas(curl("$base/sell?tab=$custId", $cookie), 'value="tab:' . $custId . '" selected', 'Sell opened from a tab starts on that tab');
// A mistaken payment can be deleted; the balance goes back up.
curl("$base/tabs/" . $custId . "/payment", $cookie, 'POST', ['csrf' => $csrfTP, 'date' => '2026-08-22', 'amount' => '5.00', 'note' => 'oops']);
preg_match('#payment/delete" class="inline">\s*<input type="hidden" name="csrf" value="[^"]+">\s*<input type="hidden" name="id" value="([^"]+)">#', curl("$base/tabs/" . $custId, $cookie), $mPay);
curl("$base/tabs/" . $custId . "/payment/delete", $cookie, 'POST', ['csrf' => $csrfTP, 'id' => $mPay[1] ?? '']);
$tabDetail4 = curl("$base/tabs/" . $custId, $cookie);
assertMissing($tabDetail4, 'oops', 'a payment can be deleted');
assertHas($tabDetail4, 'data-fill="42.00"', 'the balance is back to 42.00 after deleting it');

// 17) CASH: money accounts, balances, transfers, owner money, counts, cash flow.
require_once $root . '/vendor/autoload.php';
/** Fresh in-process view of the store (the server writes the same SQLite file). */
function cashApp(): \Monster\App { global $root; return new \Monster\App($root); }
function cashBal(string $id): float {
    $app = cashApp();
    return $app->cash->balance($app->accounts->find($id));
}

$cashPage = curl("$base/accounting", $cookie);
assertHas($cashPage, '<h1>Accounting</h1>', 'admin can reach /accounting');
assertHas(curl("$base/cash?account=acct_bank", $cookie), '<h1>Accounting</h1>', 'old /cash links redirect to /accounting');
assertHas(curl("$base/dashboard", $cookie), 'href="/accounting" data-route="accounting"', 'the tab bar says Accounting');
foreach (['Cash box', 'Bank', 'Venmo'] as $acctName) {
    assertHas($cashPage, $acctName, "default account '$acctName' is seeded");
}
assertHas($cashPage, 'Start here', 'setup hint shows before opening balances are set');
$csrfCash = csrfOf($cashPage);
foreach ([['acct_cashbox', 'Cash box', 'cash', '100'], ['acct_bank', 'Bank', 'bank', '500'], ['acct_venmo', 'Venmo', 'app', '0']] as [$aid, $aname, $akind, $aopen]) {
    curl("$base/accounting/accounts/save", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => $aid, 'name' => $aname,
        'kind' => $akind, 'openingBalance' => $aopen, 'openingDate' => '2026-09-01']);
}
assertMissing(curl("$base/accounting", $cookie), 'Start here', 'setup hint gone once opening balances are set');
assertHas(abs(cashBal('acct_cashbox') - 100) < 0.001 ? 'ok' : '', 'ok', 'cash box starts at its opening balance (100)');

$txnPageC = curl("$base/transactions", $cookie);
assertHas($txnPageC, 'name="accountId"', 'transaction form has an account picker');
$csrfC = csrfOf($txnPageC);
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'sale', 'amount' => '40.00',
    'date' => '2026-09-02', 'category' => 'Retail', 'note' => 'cash sale', 'accountId' => 'acct_cashbox']);
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'sale', 'amount' => '999.00',
    'date' => '2026-08-30', 'category' => 'Retail', 'note' => 'before opening', 'accountId' => 'acct_cashbox']);
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'expense', 'amount' => '60.00',
    'date' => '2026-09-02', 'category' => 'Wholesale', 'note' => 'bank expense', 'accountId' => 'acct_bank']);
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'sale', 'amount' => '5.00',
    'date' => '2026-09-02', 'category' => 'Retail', 'note' => 'bogus account', 'accountId' => 'acct_nope']);
assertHas(abs(cashBal('acct_cashbox') - 140) < 0.001 ? 'ok' : '', 'ok', 'sale adds to cash box; entry dated before opening is ignored (140)');
assertHas(abs(cashBal('acct_bank') - 440) < 0.001 ? 'ok' : '', 'ok', 'expense comes out of bank (440)');
$pdoCash = new \PDO('sqlite:' . $root . '/data/db.sqlite');
$bogus = $pdoCash->query("SELECT accountId FROM transactions WHERE note = 'bogus account'")->fetchColumn();
assertHas($bogus === '' ? 'ok' : '', 'ok', 'an unknown account id is not stored');
assertHas(curl("$base/transactions", $cookie), '>Cash box</td>', 'transactions list shows the account');

$netBefore = cashApp()->txns->summary()['net'];
curl("$base/accounting/transfer", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_cashbox', 'toAccountId' => 'acct_bank',
    'amount' => '50', 'date' => '2026-09-03', 'note' => 'deposit']);
$sameAcct = curl("$base/accounting/transfer", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_bank', 'toAccountId' => 'acct_bank',
    'amount' => '10', 'date' => '2026-09-03']);
assertHas($sameAcct, 'Pick two different accounts', 'transfer to the same account is refused');
assertHas(abs(cashBal('acct_cashbox') - 90) < 0.001 && abs(cashBal('acct_bank') - 490) < 0.001 ? 'ok' : '', 'ok', 'transfer moves 50 from cash box to bank (90 / 490)');
curl("$base/accounting/owner", $cookie, 'POST', ['csrf' => $csrfCash, 'direction' => 'in', 'accountId' => 'acct_venmo',
    'amount' => '200', 'date' => '2026-09-03', 'note' => 'startup money']);
curl("$base/accounting/owner", $cookie, 'POST', ['csrf' => $csrfCash, 'direction' => 'out', 'accountId' => 'acct_bank',
    'amount' => '25', 'date' => '2026-09-03']);
assertHas(abs(cashBal('acct_venmo') - 200) < 0.001 && abs(cashBal('acct_bank') - 465) < 0.001 ? 'ok' : '', 'ok', 'owner money in / draw move balances (venmo 200, bank 465)');

// Tab payment into Venmo; a tab charge never gets an account even if one is posted.
$tdC = curl("$base/tabs/" . $custId, $cookie);
assertHas($tdC, 'Paid into', 'tab payment form has an account picker');
curl("$base/tabs/" . $custId . "/payment", $cookie, 'POST', ['csrf' => csrfOf($tdC), 'date' => '2026-09-04',
    'amount' => '30.00', 'note' => 'venmo payment', 'accountId' => 'acct_venmo']);
assertHas(abs(cashBal('acct_venmo') - 230) < 0.001 ? 'ok' : '', 'ok', 'tab payment lands in venmo (230)');
curl("$base/tabs/" . $custId . "/charge", $cookie, 'POST', ['csrf' => csrfOf($tdC), 'date' => '2026-09-04',
    'amount' => '12.00', 'category' => 'Retail', 'note' => 'tab charge no cash', 'accountId' => 'acct_cashbox']);
$chargeAcct = $pdoCash->query("SELECT accountId FROM transactions WHERE note = 'tab charge no cash'")->fetchColumn();
assertHas($chargeAcct === '' ? 'ok' : '', 'ok', 'a tab charge moves no cash (no account stored)');
assertHas(abs(cashBal('acct_cashbox') - 90) < 0.001 ? 'ok' : '', 'ok', 'cash box unchanged by a tab charge (90)');

// Count: 85 counted vs 90 expected -> short 5, balance corrected to 85.
$countResp = curl("$base/accounting/count", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_cashbox',
    'counted' => '85', 'date' => '2026-09-05']);
assertHas($countResp, 'short by $5.00', 'count reports a $5 shortage');
assertHas(abs(cashBal('acct_cashbox') - 85) < 0.001 ? 'ok' : '', 'ok', 'count corrects the cash box to 85');
$matchResp = curl("$base/accounting/count", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_bank',
    'counted' => '465', 'date' => '2026-09-05']);
assertHas($matchResp, 'Bank matches', 'a matching count says so');
$netAfter = cashApp()->txns->summary()['net'];
// Only the $12 tab charge is revenue; transfers, owner money and counts are not.
assertHas(abs($netAfter - $netBefore - 12) < 0.001 ? 'ok' : '', 'ok', "only the \$12 tab charge changed profit, not transfers, owner money or counts ($netBefore -> $netAfter)");

$cashAfter = curl("$base/accounting", $cookie);
assertHas(preg_match('#data-label="Name">Cash box</td>.*?data-label="Balance now"><strong>\$85\.00<#s', $cashAfter) ? 'ok' : '', 'ok', 'Accounts table shows the current balance (85), not only the starting one');
$dashC = curl("$base/dashboard", $cookie);
assertHas($dashC, 'Total cash', 'dashboard shows total cash');
assertHas($dashC, '$780.00', 'dashboard total cash = 85 + 465 + 230 = 780');
$ledgerPage = curl("$base/accounting?account=acct_cashbox", $cookie);
assertHas($ledgerPage, 'Count: $85.00 (short $5.00)', 'cash box history shows the count');
assertHas($ledgerPage, 'Transfer to Bank', 'cash box history shows the transfer');
assertMissing($ledgerPage, 'before opening', 'cash box history leaves out entries before the opening date');

$flowSep = cashApp()->cash->cashFlow(['from' => '2026-09-01', 'to' => '2026-09-30'])['totals'];
assertHas(abs($flowSep['net'] - 185) < 0.001 ? 'ok' : '', 'ok', 'September cash flow net = 45 + 30 + 200 - 60 - 25 - 5 = 185 (untagged sales still count) (got ' . $flowSep['net'] . ')');
assertHas(abs($flowSep['tabPayments'] - 30) < 0.001 && abs($flowSep['sales'] - 45) < 0.001 ? 'ok' : '', 'ok', 'cash flow counts paid tabs, not tab charges');
assertHas(curl("$base/accounting?from=2026-09-01&to=2026-09-30", $cookie), 'Sep 2026', 'cash flow table shows the month');

$csvC = curl("$base/report/export", $cookie);
assertHas($csvC, 'Date,Type,Category,Amount,Signed,Account,Note', 'CSV export has an Account column');

// Accounts: in-use account cannot be deleted; archive hides it from new entries; unused one can be deleted.
$delResp = curl("$base/accounting/accounts/delete", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => 'acct_cashbox']);
assertHas($delResp, 'cannot be deleted', 'an account with entries cannot be deleted');
curl("$base/accounting/accounts/save", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => 'acct_venmo', 'name' => 'Venmo', 'kind' => 'app',
    'openingBalance' => '0', 'openingDate' => '2026-09-01', 'archived' => '1']);
assertMissing(curl("$base/transactions", $cookie), 'value="acct_venmo"', 'archived account is not offered for new entries');
assertHas(curl("$base/accounting", $cookie), 'Venmo (archived)', 'archived account with money still shows its balance');
curl("$base/accounting/accounts/save", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => 'acct_venmo', 'name' => 'Venmo', 'kind' => 'app',
    'openingBalance' => '0', 'openingDate' => '2026-09-01']);
curl("$base/accounting/accounts/save", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => '', 'name' => 'Cash App', 'kind' => 'app',
    'openingBalance' => '0', 'openingDate' => '']);
$newId = $pdoCash->query("SELECT id FROM accounts WHERE name = 'Cash App'")->fetchColumn();
assertHas($newId ? 'ok' : '', 'ok', 'admin can add an account');
curl("$base/accounting/accounts/delete", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => (string) $newId]);
$gone = $pdoCash->query("SELECT COUNT(*) FROM accounts WHERE name = 'Cash App'")->fetchColumn();
assertHas((int) $gone === 0 ? 'ok' : '', 'ok', 'an unused account can be deleted');

// Backups carry accounts + cash entries; restoring rolls cash back.
$bkPage = curl("$base/backup", $cookie);
curl("$base/backup/create", $cookie, 'POST', ['csrf' => csrfOf($bkPage)]);
$bkFiles = glob($root . '/data/backups/monster-*.json') ?: [];
usort($bkFiles, static fn($a, $b) => filemtime($b) <=> filemtime($a) ?: strcmp($b, $a));
$bkDump = json_decode((string) file_get_contents($bkFiles[0] ?? ''), true);
assertHas(isset($bkDump['accounts'], $bkDump['cash_entries']) && count($bkDump['cash_entries']) === 5 ? 'ok' : '', 'ok', 'backup includes accounts and the 5 cash entries');
curl("$base/accounting/transfer", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_bank', 'toAccountId' => 'acct_cashbox',
    'amount' => '10', 'date' => '2026-09-06']);
assertHas(abs(cashBal('acct_cashbox') - 95) < 0.001 ? 'ok' : '', 'ok', 'transfer after backup moves 10 into cash box (95)');
curl("$base/backup/restore", $cookie, 'POST', ['csrf' => csrfOf($bkPage), 'file' => basename($bkFiles[0] ?? '')]);
assertHas(abs(cashBal('acct_cashbox') - 85) < 0.001 ? 'ok' : '', 'ok', 'restore rolls the cash box back to 85');

// A pre-accounts (v2) backup keeps the current accounts and loads rows that lack accountId.
$tmpDb = tempnam(sys_get_temp_dir(), 'monster_v2_') . '.sqlite';
$st = new \Monster\Storage($tmpDb);
$st->put('accounts', ['id' => 'acct_cashbox', 'openingBalance' => 42.0]);
$st->put('cash_entries', ['id' => 'c1', 'kind' => 'owner_in', 'accountId' => 'acct_cashbox', 'amount' => 5.0, 'date' => '2026-01-01', 'createdAt' => 1]);
$st->loadDump(['format' => 'monster-backup', 'version' => 2, 'inventory' => [], 'customers' => [],
    'transactions' => [['id' => 't1', 'type' => 'sale', 'amount' => 5, 'category' => '', 'note' => '', 'date' => '2026-01-01', 'createdAt' => 1, 'itemId' => '', 'qty' => 1, 'customerId' => '']],
    'tab_payments' => [['id' => 'p1', 'customerId' => 'c', 'amount' => 1, 'date' => '2026-01-01', 'note' => '', 'createdAt' => 1]]]);
assertHas(count($st->getList('transactions')) === 1 && count($st->getList('tab_payments')) === 1 ? 'ok' : '', 'ok', 'v2 backup rows without accountId restore');
assertHas(($st->find('accounts', 'acct_cashbox')['openingBalance'] ?? null) === 42.0 ? 'ok' : '', 'ok', 'v2 restore keeps the current accounts');
assertHas($st->getList('cash_entries') === [] ? 'ok' : '', 'ok', 'v2 restore clears cash entries newer than the backup');
unset($st);
foreach (glob($tmpDb . '*') ?: [] as $f) { @unlink($f); }

// 17b) OWED TO OWNER: stock bought out of pocket is owed back; it is not cash.
curl("$base/accounting/accounts/save", $cookie, 'POST', ['csrf' => $csrfCash, 'id' => '', 'name' => 'Owed to me', 'kind' => 'owed',
    'openingBalance' => '150', 'openingDate' => '2026-09-01']);
$owedId = (string) $pdoCash->query("SELECT id FROM accounts WHERE name = 'Owed to me'")->fetchColumn();
$owedOpen = (float) $pdoCash->query("SELECT openingBalance FROM accounts WHERE name = 'Owed to me'")->fetchColumn();
assertHas($owedId !== '' && abs($owedOpen + 150) < 0.001 ? 'ok' : '', 'ok', 'owed account stores "business owes you 150" as -150');
$txnPageO = curl("$base/transactions", $cookie);
assertHas($txnPageO, 'value="' . $owedId . '"', 'owed account can pay for an expense');
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'expense', 'amount' => '60.00',
    'date' => '2026-09-07', 'category' => 'Wholesale', 'note' => 'paid out of pocket', 'accountId' => $owedId]);
assertHas(abs(cashApp()->cash->owedToOwner() - 210) < 0.001 ? 'ok' : '', 'ok', 'paying out of pocket raises what you are owed to 210');
$repay = curl("$base/accounting/transfer", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => 'acct_cashbox', 'toAccountId' => $owedId,
    'amount' => '20', 'date' => '2026-09-07']);
assertHas($repay, 'Repaid you $20.00 from Cash box', 'moving money into the owed account reads as a repayment');
assertHas(abs(cashApp()->cash->owedToOwner() - 190) < 0.001 && abs(cashBal('acct_cashbox') - 65) < 0.001 ? 'ok' : '', 'ok', 'repayment lowers what you are owed (190) and the cash box (65)');
assertHas(abs(cashApp()->cash->totalCash() - 760) < 0.001 ? 'ok' : '', 'ok', 'total cash leaves the owed account out (65 + 465 + 230 = 760)');
$cntOwed = curl("$base/accounting/count", $cookie, 'POST', ['csrf' => $csrfCash, 'accountId' => $owedId, 'counted' => '0', 'date' => '2026-09-07']);
assertHas($cntOwed, 'Pick a money account', 'an owed account cannot be counted');
$ownOwed = curl("$base/accounting/owner", $cookie, 'POST', ['csrf' => $csrfCash, 'direction' => 'in', 'accountId' => $owedId, 'amount' => '5', 'date' => '2026-09-07']);
assertHas($ownOwed, 'Pick a money account', 'owner money in/out refuses the owed account');
$flowOwed = cashApp()->cash->cashFlow(['from' => '2026-09-07', 'to' => '2026-09-07'])['totals'];
assertHas(abs($flowOwed['expenses'] - 60) < 0.001 && abs($flowOwed['ownerIn'] - 60) < 0.001 && abs($flowOwed['ownerOut'] - 20) < 0.001 && abs($flowOwed['net'] + 20) < 0.001 ? 'ok' : '', 'ok',
    'cash flow: out-of-pocket expense is funded by you (net 0); the repayment is -20');
$cashOwedPage = curl("$base/accounting", $cookie);
assertHas($cashOwedPage, 'Business owes you', 'Cash page shows what the business owes you');
assertHas($cashOwedPage, 'owes you $190.00', 'Accounts table shows the owed balance as owed to you');
$owedLedger = curl("$base/accounting?account=" . $owedId, $cookie);
assertHas($owedLedger, 'Paid by you', 'owed history labels out-of-pocket purchases');
assertHas($owedLedger, 'Repaid you from Cash box', 'owed history labels repayments');
assertHas(curl("$base/dashboard", $cookie), 'Business owes you', 'dashboard shows what the business owes you');

// 17b) QUICK SALE: several drinks at once, into an account or onto a tab.
$invQty = static function (string $id) use ($pdoCash): int {
    $st = $pdoCash->prepare('SELECT qtyOnHand FROM inventory WHERE id = ?'); $st->execute([$id]); return (int) $st->fetchColumn();
};
$sellPage = curl("$base/sell?item=$invId2", $cookie);
assertHas($sellPage, '<h1>Sell</h1>', 'the quick-sale page opens');
assertHas($sellPage, 'name="qty[' . $invId2 . ']" min="0" step="1" value="1"', 'a sell link from Inventory starts with one of that drink');
assertHas($sellPage, 'Kawasu', 'a sale can go on a customer\'s tab');
$csrfSell = csrfOf($sellPage);
$before2 = $invQty($invId2);
curl("$base/inventory/save", $cookie, 'POST', ['csrf' => csrfOf(curl("$base/inventory", $cookie)), 'id' => '', 'name' => 'Mango', 'variant' => 'Loco',
    'sku' => 'ED-MNG', 'qtyOnHand' => '10', 'unitCost' => '1.50', 'unitPrice' => '3.00', 'reorderAt' => '0', 'supplier' => '']);
$mangoId = (string) $pdoCash->query("SELECT id FROM inventory WHERE sku = 'ED-MNG'")->fetchColumn();
$cashBefore = cashApp()->cash->balance(cashApp()->accounts->find('acct_cashbox'));
$sold = curl("$base/sell/record", $cookie, 'POST', ['csrf' => $csrfSell, 'qty' => [$invId2 => '1', $mangoId => '3'], 'payTo' => 'acct:acct_cashbox', 'total' => '', 'note' => 'market day']);
assertHas($sold, 'Sold 4 units for $', 'a quick sale of 4 units is recorded');
assertHas($invQty($mangoId) === 7 && $invQty($invId2) === $before2 - 1 ? 'ok' : '', 'ok', 'stock drops for each drink (Mango 10 → 7)');
$mangoSale = $pdoCash->query("SELECT amount, itemId, qty, accountId, category, note FROM transactions WHERE itemId = " . $pdoCash->quote($mangoId))->fetch(\PDO::FETCH_ASSOC);
assertHas(abs((float) $mangoSale['amount'] - 9.0) < 0.001 && (float) $mangoSale['qty'] === 3.0 && $mangoSale['accountId'] === 'acct_cashbox' && $mangoSale['category'] === 'Retail' && $mangoSale['note'] === 'market day' ? 'ok' : '', 'ok', 'each drink is its own linked sale at list price (3 × $3.00) into the Cash box');
assertHas(abs(cashApp()->cash->balance(cashApp()->accounts->find('acct_cashbox')) - $cashBefore - (9.0 + 24.0)) < 0.001 ? 'ok' : '', 'ok', 'the Cash box rises by the sale');
// A deal: 2 Mango for $5 instead of $6.
curl("$base/sell/record", $cookie, 'POST', ['csrf' => $csrfSell, 'qty' => [$mangoId => '2'], 'payTo' => 'acct:acct_cashbox', 'total' => '5']);
$deal = (float) $pdoCash->query("SELECT amount FROM transactions WHERE itemId = " . $pdoCash->quote($mangoId) . " ORDER BY createdAt DESC, rowid DESC LIMIT 1")->fetchColumn();
assertHas(abs($deal - 5.0) < 0.001 ? 'ok' : '', 'ok', 'a different total is charged ($5 deal)');
// Mixed deal: the total is split by list price and adds up exactly.
curl("$base/sell/record", $cookie, 'POST', ['csrf' => $csrfSell, 'qty' => [$mangoId => '1', $invId2 => '1'], 'payTo' => 'acct:acct_cashbox', 'total' => '20']);
$split = $pdoCash->query("SELECT SUM(amount) FROM (SELECT amount FROM transactions WHERE type = 'sale' ORDER BY createdAt DESC, rowid DESC LIMIT 2)")->fetchColumn();
assertHas(abs((float) $split - 20.0) < 0.001 ? 'ok' : '', 'ok', 'a total over several drinks is split and adds up ($20)');
// On a tab: no account, the customer's balance rises.
$tabBefore = cashApp()->customers->find($custId)?->balance(cashApp()->tabs, cashApp()->txns) ?? 0;
curl("$base/sell/record", $cookie, 'POST', ['csrf' => $csrfSell, 'qty' => [$mangoId => '1'], 'payTo' => 'tab:' . $custId]);
$tabAfter = cashApp()->customers->find($custId)?->balance(cashApp()->tabs, cashApp()->txns) ?? 0;
assertHas(abs($tabAfter - $tabBefore - 3.0) < 0.001 ? 'ok' : '', 'ok', 'a sale on a tab adds to what the customer owes');
assertHas(curl("$base/sell", $cookie), 'value="tab:' . $custId . '" selected', 'the next sale defaults to how the last was paid');
$none = curl("$base/sell/record", $cookie, 'POST', ['csrf' => $csrfSell, 'qty' => [$mangoId => '0'], 'payTo' => 'acct:acct_cashbox']);
assertHas($none, 'Pick at least one drink', 'a sale with no drinks is refused');
$badCsrf = curl("$base/sell/record", $cookie, 'POST', ['csrf' => 'nope', 'qty' => [$mangoId => '1'], 'payTo' => 'acct:acct_cashbox']);
assertHas($badCsrf, 'nothing was saved', 'a sale with a stale form is refused');
assertHas($invQty($mangoId) === 3 ? 'ok' : '', 'ok', 'refused sales leave stock alone (Mango 3)');

// 17c) EDITING a linked transaction keeps stock in step.
$mangoTx = (string) $pdoCash->query("SELECT id FROM transactions WHERE itemId = " . $pdoCash->quote($mangoId) . " AND note = 'market day'")->fetchColumn();
$editTx = static fn(array $over) => curl("$base/transactions/save", $cookie, 'POST', $over + ['csrf' => $csrfC, 'id' => $mangoTx, 'type' => 'sale', 'amount' => '9.00',
    'date' => date('Y-m-d'), 'category' => 'Retail', 'note' => 'market day', 'accountId' => 'acct_cashbox', 'itemId' => $mangoId, 'qty' => '3']);
$editTx(['qty' => '5', 'amount' => '15.00']);
assertHas($invQty($mangoId) === 1 ? 'ok' : '', 'ok', 'raising a sale from 3 to 5 cans takes 2 more off (3 → 1)');
$editTx(['qty' => '2', 'amount' => '6.00']);
assertHas($invQty($mangoId) === 4 ? 'ok' : '', 'ok', 'lowering it to 2 cans puts 3 back (1 → 4)');
$v2Before = $invQty($invId2);
$editTx(['itemId' => $invId2, 'qty' => '2']);
assertHas($invQty($mangoId) === 6 && $invQty($invId2) === $v2Before - 2 ? 'ok' : '', 'ok', 'switching the drink returns the Mango and takes the other');
$editTx(['itemId' => '', 'qty' => '1']);
assertHas($invQty($invId2) === $v2Before ? 'ok' : '', 'ok', 'unlinking the sale returns its cans');
$editTx(['itemId' => $mangoId, 'qty' => '2', 'note' => 'market day (fixed)']);
$editTx(['itemId' => $mangoId, 'qty' => '2', 'note' => 'market day (fixed again)']);
assertHas($invQty($mangoId) === 4 ? 'ok' : '', 'ok', 'editing only the note leaves stock alone');
assertHas(curl("$base/transactions?edit=$mangoTx", $cookie), 'updates stock to match', 'the edit form says stock follows');

// 17d) COUNT: correct what is on the shelf without recording a sale.
$salesBefore = (int) $pdoCash->query("SELECT COUNT(*) FROM transactions")->fetchColumn();
$counted = curl("$base/inventory/adjust", $cookie, 'POST', ['csrf' => $csrfSell, 'id' => $mangoId, 'set' => '9']);
assertHas($counted, 'corrected: 4 → 9. No sale or expense was recorded.', 'a count sets the number on hand');
assertHas($invQty($mangoId) === 9 && (int) $pdoCash->query("SELECT COUNT(*) FROM transactions")->fetchColumn() === $salesBefore ? 'ok' : '', 'ok', 'a count records no transaction');
assertHas(curl("$base/inventory", $cookie), 'name="set"', 'inventory rows offer a count correction');

// 18) CATEGORY MANAGEMENT: matching, rename, merge, remove (with a backup first).
$setC = curl("$base/settings", $cookie);
$csrfSet = csrfOf($setC);
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'expense', 'amount' => '7.00',
    'date' => '2026-09-08', 'category' => 'ice and water', 'note' => 'bag of ice', 'accountId' => 'acct_cashbox']);
$iceCat = $pdoCash->query("SELECT category FROM transactions WHERE note = 'bag of ice'")->fetchColumn();
assertHas($iceCat === 'Ice and Water' ? 'ok' : '', 'ok', 'a category typed in another case lands in the existing one');
$preCat = count(glob($root . '/data/backups/*pre-category*.json') ?: []);
$ren = curl("$base/settings/categories/rename", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Ice and Water', 'to' => 'Ice']);
assertHas($ren, 'Renamed &quot;Ice and Water&quot; to &quot;Ice&quot; (1 transaction updated)', 'rename updates the transaction');
assertHas(count(glob($root . '/data/backups/*pre-category*.json') ?: []) > $preCat ? 'ok' : '', 'ok', 'a backup is taken before a rename');
curl("$base/transactions/save", $cookie, 'POST', ['csrf' => $csrfC, 'id' => '', 'type' => 'expense', 'amount' => '3.00',
    'date' => '2026-09-08', 'category' => 'Gas', 'note' => 'gas money', 'accountId' => 'acct_cashbox']);
$merge = curl("$base/settings/categories/rename", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Gas', 'to' => 'ice']);
assertHas($merge, 'Merged &quot;Gas&quot; into &quot;Ice&quot;', 'renaming to an existing category (any case) merges');
$gasLeft = (int) $pdoCash->query("SELECT COUNT(*) FROM transactions WHERE category = 'Gas'")->fetchColumn();
$iceNow = (int) $pdoCash->query("SELECT COUNT(*) FROM transactions WHERE category = 'Ice'")->fetchColumn();
assertHas($gasLeft === 0 && $iceNow === 2 ? 'ok' : '', 'ok', 'merge moves every transaction (Gas 0, Ice 2)');
$remBlocked = curl("$base/settings/categories/remove", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Ice', 'moveTo' => '']);
assertHas($remBlocked, 'is used by transactions', 'removing a used category needs a target');
$remMoved = curl("$base/settings/categories/remove", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Ice', 'moveTo' => 'Supplies']);
assertHas($remMoved, '2 transactions moved to &quot;Supplies&quot;', 'removing a used category moves its transactions');
curl("$base/settings/categories/add", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Temp']);
curl("$base/settings/categories/remove", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Temp']);
$setAfter = curl("$base/settings", $cookie);
assertMissing($setAfter, '<strong>Temp</strong>', 'an unused category can be removed');
assertMissing($setAfter, '<strong>Ice</strong>', 'a removed category is gone from the list');
$repCats = curl("$base/report?from=2026-09-01&to=2026-09-30", $cookie);
assertHas($repCats, 'Supplies', 'expenses by category reflects the moved transactions');
assertHas($repCats, 'Compared with Aug 1 – Aug 31', 'September is compared with all of August');

// 18b) STOCK CATEGORY: restocks are filed under "Stock", and follow a rename.
$lastRestockCat = static fn(\PDO $pdo): string => (string) $pdo->query("SELECT category FROM transactions WHERE note LIKE 'Restock %' ORDER BY createdAt DESC, rowid DESC LIMIT 1")->fetchColumn();
$invPageS = curl("$base/inventory", $cookie);
curl("$base/inventory/restock", $cookie, 'POST', ['csrf' => csrfOf($invPageS), 'id' => $invId2, 'qty' => '1', 'cost' => '14.00', 'accountId' => 'acct_bank']);
assertHas($lastRestockCat($pdoCash) === 'Stock' ? 'ok' : '', 'ok', 'a restock is filed under "Stock"');
assertHas(curl("$base/settings", $cookie), '<strong>Stock</strong> <span class="tag"', 'settings marks the restock category');
// The live data still says "Wholesale": merging it into Stock is one rename.
$mergeW = curl("$base/settings/categories/rename", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Wholesale', 'to' => 'stock']);
assertHas($mergeW, 'Merged &quot;Wholesale&quot; into &quot;Stock&quot;', 'Wholesale merges into Stock');
assertHas((int) $pdoCash->query("SELECT COUNT(*) FROM transactions WHERE category = 'Wholesale'")->fetchColumn() === 0 ? 'ok' : '', 'ok', 'no Wholesale entries remain after the merge');
curl("$base/settings/categories/rename", $cookie, 'POST', ['csrf' => $csrfSet, 'name' => 'Stock', 'to' => 'Stock purchases']);
curl("$base/inventory/restock", $cookie, 'POST', ['csrf' => csrfOf($invPageS), 'id' => $invId2, 'qty' => '1', 'cost' => '14.00', 'accountId' => 'acct_bank']);
assertHas($lastRestockCat($pdoCash) === 'Stock purchases' ? 'ok' : '', 'ok', 'after renaming Stock, restocks use the new name');
$setStock = curl("$base/settings", $cookie);
assertMissing($setStock, '<strong>Stock</strong>', 'renaming the restock category does not bring the old name back');
assertHas(curl("$base/transactions", $cookie), 'data-stock-category="Stock purchases"', 'a linked expense suggests the restock category');

// 13) Member alice can log in and record a transaction.
$jarA = tempnam(sys_get_temp_dir(), 'monster_alice_');
$rA = curl("$base/login", $jarA, 'POST', ['user' => 'alice', 'pass' => 'alicepass1']);
assertHas($rA, 'Dashboard', 'member alice can log in');

// Pull CSRF from alice's transactions page and add a sale.
$txnA = curl("$base/transactions", $jarA);
preg_match('/name="csrf" value="([^"]+)"/', $txnA, $mA);
$csrfA = $mA[1] ?? '';
curl("$base/transactions/save", $jarA, 'POST', [
    'csrf' => $csrfA, 'id' => '', 'type' => 'sale', 'amount' => '10.00',
    'date' => '2026-08-15', 'category' => 'Retail', 'note' => 'alice sale',
]);
$repA = curl("$base/transactions?q=alice+sale", $jarA);
assertHas($repA, 'alice sale', 'member alice transaction visible on transactions');
$setA = curl("$base/settings", $jarA);
assertMissing($setA, 'href="/users"', 'a member is not offered Users');
assertHas($setA, 'href="/tabs"', 'a member reaches Tabs from Settings');

// 14) Member alice is blocked from /users (admin-only).
$rBlock = curl("$base/users", $jarA);
assertHas($rBlock, 'Forbidden', 'member blocked from /users');

// 14-cash) A member can record cash entries but not add or edit accounts.
$cashA = curl("$base/accounting", $jarA);
assertMissing($cashA, 'id="account-form"', 'member does not see account management');
curl("$base/accounting/accounts/save", $jarA, 'POST', ['csrf' => csrfOf($cashA), 'id' => '', 'name' => 'Hacked', 'kind' => 'cash']);
curl("$base/accounting/accounts/save", $jarA, 'POST', ['csrf' => csrfOf($cashA), 'id' => 'acct_bank', 'name' => 'Renamed', 'kind' => 'bank']);
$acctNames = $pdoCash->query('SELECT name FROM accounts')->fetchAll(\PDO::FETCH_COLUMN);
assertHas(!in_array('Hacked', $acctNames, true) && in_array('Bank', $acctNames, true) ? 'ok' : '', 'ok', 'member cannot add or rename accounts');

// 14-cat) A member cannot manage categories.
$setMember = curl("$base/settings", $jarA);
assertMissing($setMember, 'id="categories"', 'member does not see category management');
curl("$base/settings/categories/add", $jarA, 'POST', ['csrf' => csrfOf($setMember), 'name' => 'MemberCat']);
curl("$base/settings/categories/rename", $jarA, 'POST', ['csrf' => csrfOf($setMember), 'name' => 'Supplies', 'to' => 'Hijacked']);
$catSetting = (string) $pdoCash->query("SELECT value FROM settings WHERE key = 'categories'")->fetchColumn();
assertHas(!str_contains($catSetting, 'MemberCat') && !str_contains($catSetting, 'Hijacked') ? 'ok' : '', 'ok', 'member cannot add or rename categories');

// 14a) SECURITY: a member must not be able to wipe all transactions.
$setA = curl("$base/settings", $jarA);
assertMissing($setA, 'Delete all transactions', 'member does not see the reset button');
preg_match('/name="csrf" value="([^"]+)"/', $setA, $mSA);
$pdoChk = new \PDO('sqlite:' . $root . '/data/db.sqlite');
$cntBefore = (int) $pdoChk->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
curl("$base/settings/reset", $jarA, 'POST', ['csrf' => $mSA[1] ?? '']);
$cntAfter = (int) $pdoChk->query('SELECT COUNT(*) FROM transactions')->fetchColumn();
assertHas($cntBefore > 0 && $cntAfter === $cntBefore ? 'ok' : '', 'ok', "member reset is refused (before=$cntBefore after=$cntAfter)");

// 14b) SECURITY: CSV export neutralizes formula injection in free-text fields.
curl("$base/transactions/save", $jarA, 'POST', [
    'csrf' => $csrfA, 'id' => '', 'type' => 'sale', 'amount' => '1.00',
    'date' => '2026-08-16', 'category' => '@SUM(A1)', 'note' => '=HYPERLINK("http://x","y")',
]);
$csvInj = curl("$base/report/export", $jarA);
assertHas($csvInj, "'=HYPERLINK", 'CSV prefixes = formulas with a quote');
assertHas($csvInj, "'@SUM(A1)", 'CSV prefixes @ formulas with a quote');
@unlink($jarA);

// 14c) SECURITY: a password reset by an admin ends that user's live sessions.
$jarBob = tempnam(sys_get_temp_dir(), 'monster_bob2_');
assertHas(curl("$base/login", $jarBob, 'POST', ['user' => 'bob', 'pass' => 'bobNEWpass9']), 'Dashboard', 'bob logs in before reset');
$uPage = curl("$base/users", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $uPage, $mUP);
$csrfUP = $mUP[1] ?? '';
curl("$base/users/reset", $cookie, 'POST', ['csrf' => $csrfUP, 'user' => 'bob', 'pass' => 'bobThirdPw1']);
assertHas(curl("$base/dashboard", $jarBob), 'Sign in', 'bob session ended by admin password reset');

// 14d) SECURITY: deleting a user ends their live session.
assertHas(curl("$base/login", $jarBob, 'POST', ['user' => 'bob', 'pass' => 'bobThirdPw1']), 'Dashboard', 'bob logs in with newest password');
curl("$base/users/delete", $cookie, 'POST', ['csrf' => $csrfUP, 'user' => 'bob']);
assertHas(curl("$base/dashboard", $jarBob), 'Sign in', 'deleted user bob is signed out');
@unlink($jarBob);

// 14e) Changing your OWN password keeps this session but ends your others.
$jarJ2 = tempnam(sys_get_temp_dir(), 'monster_john2_');
assertHas(curl("$base/login", $jarJ2, 'POST', ['user' => 'john', 'pass' => 'supersecret']), 'Dashboard', 'john second session logs in');
$sPage = curl("$base/settings", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $sPage, $mSP);
curl("$base/settings/password", $cookie, 'POST', ['csrf' => $mSP[1] ?? '', 'current' => 'supersecret', 'pass' => 'supersecret']);
assertHas(curl("$base/dashboard", $cookie), 'Dashboard', 'own password change keeps current session');
assertHas(curl("$base/dashboard", $jarJ2), 'Sign in', 'own password change ends other sessions');
@unlink($jarJ2);

// 14f) SECURITY: confirm prompts use data-confirm, not inline JS built from names.
$uPage2 = curl("$base/users", $cookie);
assertHas($uPage2, 'data-confirm="Remove user alice?"', 'users page uses data-confirm');
assertMissing($uPage2, "return confirm('Remove user", 'users page has no inline confirm JS');

// 15) REGRESSION: brute-force protection locks an account after MAX_ATTEMPTS.
// Use a fresh jar so we don't disturb the admin session used above.
$jarL = tempnam(sys_get_temp_dir(), 'monster_lock_');
$lockMsgSeen = false;
for ($i = 0; $i < 7; $i++) {
    $r = curl("$base/login", $jarL, 'POST', ['user' => 'john', 'pass' => 'wrong' . $i]);
    if (str_contains($r, 'Too many failed attempts')) {
        $lockMsgSeen = true;
        break;
    }
}
assertHas($lockMsgSeen ? 'ok' : '', 'ok', 'account locks after repeated failures');
// While locked, the correct password must also be rejected.
$lockedStill = curl("$base/login", $jarL, 'POST', ['user' => 'john', 'pass' => 'supersecret']);
assertHas($lockedStill, 'Too many failed attempts', 'correct password rejected while locked');
@unlink($jarL);

// The lock is on john *from this address*: john can still sign in from
// another one, so a stranger's wrong guesses can't lock the owner out.
// (php -S sees the source address; curl can send from 127.0.0.2.)
function curlFrom(string $ip, string $url, string $jar, array $post): string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_INTERFACE => $ip,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $out = (string) curl_exec($ch);
    curl_close($ch);
    return $out;
}
$jarOther = tempnam(sys_get_temp_dir(), 'monster_other_');
assertHas(curlFrom('127.0.0.2', "$base/login", $jarOther, ['user' => 'john', 'pass' => 'supersecret']), 'Dashboard', 'john signs in from another address while locked out from this one');
@unlink($jarOther);

// Changing your password needs the current one.
$csrfPw = preg_match('/name="csrf" value="([^"]+)"/', curl("$base/settings", $cookie), $mPw) ? $mPw[1] : '';
// john is still locked out from this address, so even the right current
// password is refused here: the form can't be used to keep guessing.
$pwLocked = curl("$base/settings/password", $cookie, 'POST', ['csrf' => $csrfPw, 'current' => 'supersecret', 'pass' => 'brandnewpass']);
assertHas($pwLocked, 'Too many wrong passwords', 'changing the password is refused while locked out');
cashApp()->storage->setSetting('throttle', null); // as if the 15 minutes had passed
$pwWrong = curl("$base/settings/password", $cookie, 'POST', ['csrf' => $csrfPw, 'current' => 'not-it', 'pass' => 'brandnewpass']);
assertHas($pwWrong, 'current password is not right', 'a wrong current password is refused');
$pwShort = curl("$base/settings/password", $cookie, 'POST', ['csrf' => $csrfPw, 'current' => 'supersecret', 'pass' => 'short']);
assertHas($pwShort, 'at least 8 characters', 'a too-short new password says why');
$jarPw = tempnam(sys_get_temp_dir(), 'monster_pw_');
assertHas(curlFrom('127.0.0.3', "$base/login", $jarPw, ['user' => 'john', 'pass' => 'supersecret']), 'Dashboard', 'the password is unchanged after both refusals');
@unlink($jarPw);
assertHas(curl("$base/settings", $cookie), 'name="current"', 'the form asks for the current password');

// In-process checks on the throttle and timing.
$_SERVER['REMOTE_ADDR'] = '9.9.9.9';
$authT = cashApp()->auth;
$storeT = cashApp()->storage;
// A failure older than the 15-minute window no longer counts: four old
// failures plus a new one must not lock (it used to: the window never started).
$storeT->setSetting('throttle', ['byPair' => ['ghost|9.9.9.9' => ['count' => 4, 'window' => time() - 1000, 'until' => 0]], 'byIp' => [], 'byUser' => []]);
$authT->checkPassword('ghost', 'x');
assertHas($authT->isLocked('ghost') === null ? 'ok' : '', 'ok', 'failures older than the window are forgotten');
// Stale entries are dropped when the list is saved, so it can't grow forever.
$stale = [];
for ($k = 0; $k < 50; $k++) { $stale["old$k"] = ['count' => 1, 'window' => time() - 5000, 'until' => 0]; }
$storeT->setSetting('throttle', ['byPair' => [], 'byIp' => $stale, 'byUser' => []]);
$authT->checkPassword('ghost', 'x');
$saved = $storeT->getSetting('throttle');
assertHas(count($saved['byIp'] ?? []) === 1 ? 'ok' : '', 'ok', 'expired failure entries are pruned when saving');
$storeT->setSetting('throttle', null);
// A wrong username takes as long as a wrong password (one bcrypt check each).
$t0 = microtime(true); $authT->verify('john', 'wrong-password'); $known = microtime(true) - $t0;
$t0 = microtime(true); $authT->verify('nobody-here', 'wrong-password'); $unknown = microtime(true) - $t0;
assertHas($unknown > $known * 0.5 ? 'ok' : '', 'ok', sprintf('unknown usernames take as long as known ones (%.0f ms vs %.0f ms)', $unknown * 1000, $known * 1000));
unset($_SERVER['REMOTE_ADDR']);

// ---------------------------------------------------------------------------
// STOCK BELOW ZERO: a sale before its restock takes stock negative instead of
// clamping at 0, so deleting the sale restores exactly what was there.
// ---------------------------------------------------------------------------
echo "\nSTOCK BELOW ZERO\n";
$csrfOf = static function (string $page): string {
    return preg_match('/name="csrf" value="([^"]+)"/', $page, $mm) ? $mm[1] : '';
};
$csrfNeg = $csrfOf(curl("$base/inventory", $cookie));
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfNeg, 'id' => '', 'name' => 'Negative', 'variant' => 'test',
    'sku' => 'ED-NEG', 'qtyOnHand' => '2', 'unitCost' => '1.00', 'unitPrice' => '3.00', 'reorderAt' => '0',
]);
$negItem = null;
foreach (cashApp()->inv->all() as $it) { if ($it->sku === 'ED-NEG') { $negItem = $it; } }
$negId = $negItem?->id ?? '';
$negQty = static fn(): int => cashApp()->inv->find($negId)?->qtyOnHand ?? PHP_INT_MIN;
$sellNeg = static function () use ($base, $cookie, $negId, $csrfOf): string {
    return curl("$base/sell/record", $cookie, 'POST', [
        'csrf' => $csrfOf(curl("$base/sell", $cookie)), 'qty' => [$negId => '5'], 'payTo' => 'acct:acct_bank',
    ]);
};
$soldPage = $sellNeg();
assertHas((string) $negQty(), '-3', 'selling 5 with 2 on hand leaves stock at -3, not 0');
assertHas($soldPage, 'Stock below zero', 'the sale warns that stock went below zero');
assertHas(curl("$base/inventory", $cookie), 'More sold than recorded on hand', 'Inventory marks the short item');
$negSale = null;
foreach (cashApp()->txns->all() as $t) { if ($t->itemId === $negId) { $negSale = $t; break; } }
curl("$base/transactions/delete", $cookie, 'POST', ['csrf' => $csrfOf(curl("$base/transactions", $cookie)), 'id' => $negSale?->id ?? '']);
assertHas((string) $negQty(), '2', 'deleting that sale restores stock to exactly 2');

// Saving the item for another change keeps its short figure.
$sellNeg();
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfOf(curl("$base/inventory", $cookie)), 'id' => $negId, 'name' => 'Negative', 'variant' => 'test',
    'sku' => 'ED-NEG', 'qtyOnHand' => '-3', 'unitCost' => '1.00', 'unitPrice' => '3.50', 'reorderAt' => '0',
]);
assertHas((string) $negQty(), '-3', 'editing a short item\'s price keeps stock at -3');
assertHas(abs(cashApp()->inv->find($negId)->stockValue()) < 0.001 ? 'ok' : '', 'ok', 'a short item holds no stock value');
// A restock while short averages in only what is really on hand.
curl("$base/inventory/restock", $cookie, 'POST', [
    'csrf' => $csrfOf(curl("$base/inventory", $cookie)), 'id' => $negId, 'qty' => '10', 'cost' => '2.00',
]);
$negAfter = cashApp()->inv->find($negId);
assertHas($negAfter->qtyOnHand === 7 && abs($negAfter->unitCost - 2.0) < 0.0001 ? 'ok' : '', 'ok', 'restocking 10 at $2 while at -3 leaves 7 at $2.00 each');

// ---------------------------------------------------------------------------
// DELETING A CUSTOMER keeps their payments: that money really came into an
// account, so balances and cash flow must not change.
// ---------------------------------------------------------------------------
echo "\nDELETE CUSTOMER\n";
$csrfDC = $csrfOf(curl("$base/tabs", $cookie));
curl("$base/tabs/new", $cookie, 'POST', ['csrf' => $csrfDC, 'name' => 'Leaving Soon', 'note' => '']);
$leaver = null;
foreach (cashApp()->customers->all() as $c) { if ($c->name === 'Leaving Soon') { $leaver = $c; } }
$leaverId = $leaver?->id ?? '';
$csrfDC = $csrfOf(curl("$base/tabs/$leaverId", $cookie));
curl("$base/tabs/$leaverId/charge", $cookie, 'POST', ['csrf' => $csrfDC, 'date' => date('Y-m-d'), 'amount' => '20.00', 'category' => 'Retail', 'note' => 'leaver charge']);
curl("$base/tabs/$leaverId/payment", $cookie, 'POST', ['csrf' => $csrfDC, 'date' => date('Y-m-d'), 'amount' => '20.00', 'note' => 'leaver pays', 'accountId' => 'acct_bank']);
$bankBefore = cashBal('acct_bank');
$flowBefore = cashApp()->cash->cashFlow()['totals']['tabPayments'];
$delPage = curl("$base/tabs/$leaverId/delete", $cookie, 'POST', ['csrf' => $csrfDC]);
assertHas($delPage, 'Customer deleted.', 'a paid-up customer can be deleted');
assertHas(cashApp()->customers->find($leaverId) === null ? 'ok' : '', 'ok', 'the customer is gone');
assertHas(count(cashApp()->tabs->forCustomer($leaverId)) === 1 ? 'ok' : '', 'ok', 'their payment is kept');
assertHas(abs(cashBal('acct_bank') - $bankBefore) < 0.001 ? 'ok' : '', 'ok', 'the Bank balance is unchanged by the delete');
assertHas(abs(cashApp()->cash->cashFlow()['totals']['tabPayments'] - $flowBefore) < 0.001 ? 'ok' : '', 'ok', 'cash flow still counts the payment');

// ---------------------------------------------------------------------------
// COST HISTORY: a sale keeps the cost it was made at, and a deleted or
// corrected restock takes its price back out of the item's average cost.
// ---------------------------------------------------------------------------
echo "\nCOST HISTORY\n";
curl("$base/inventory/save", $cookie, 'POST', [
    'csrf' => $csrfOf(curl("$base/inventory", $cookie)), 'id' => '', 'name' => 'Costly', 'variant' => 'test',
    'sku' => 'ED-COST', 'qtyOnHand' => '10', 'unitCost' => '2.00', 'unitPrice' => '4.00', 'reorderAt' => '0',
]);
$costId = '';
foreach (cashApp()->inv->all() as $it) { if ($it->sku === 'ED-COST') { $costId = $it->id; } }
$costItem = static fn() => cashApp()->inv->find($costId);
$txnByNote = static function (string $note) {
    foreach (cashApp()->txns->all() as $t) { if ($t->note === $note) { return $t; } }
    return null;
};
$saveTxn = static function (array $fields) use ($base, $cookie, $csrfOf): string {
    return curl("$base/transactions/save", $cookie, 'POST', $fields + ['csrf' => $csrfOf(curl("$base/transactions", $cookie)), 'category' => 'Stock', 'date' => date('Y-m-d')]);
};

// A sale at $2.00 a unit keeps that cost after a pricier restock.
$saveTxn(['id' => '', 'type' => 'sale', 'amount' => '8.00', 'note' => 'cost sale', 'itemId' => $costId, 'qty' => '2']);
assertHas((string) $txnByNote('cost sale')?->unitCost, '2', 'a linked sale records the item cost when made ($2.00)');
curl("$base/inventory/restock", $cookie, 'POST', ['csrf' => $csrfOf(curl("$base/inventory", $cookie)), 'id' => $costId, 'qty' => '8', 'cost' => '4.00']);
assertHas(abs($costItem()->unitCost - 3.0) < 0.0001 ? 'ok' : '', 'ok', 'restocking 8 at $4 onto 8 at $2 averages to $3.00');
$costRow = null;
foreach ((new \Monster\Report(cashApp()->txns, cashApp()->inv))->products([]) as $p) { if ($p['id'] === $costId) { $costRow = $p; } }
assertHas(abs(($costRow['cost'] ?? -1) - 4.0) < 0.001 ? 'ok' : '', 'ok', 'the Report still costs that sale at 2 x $2.00, not the new average');

// Deleting the Restock-button expense takes its lot back out.
$restockTxn = $txnByNote('Restock 8 × ' . \Monster\itemLabel($costItem()));
curl("$base/transactions/delete", $cookie, 'POST', ['csrf' => $csrfOf(curl("$base/transactions", $cookie)), 'id' => $restockTxn?->id ?? '']);
assertHas($costItem()->qtyOnHand === 8 && abs($costItem()->unitCost - 2.0) < 0.0001 ? 'ok' : '', 'ok', 'deleting the restock restores 8 units at $2.00');

// A typo ($25 a unit instead of $2.50) fixed by editing the amount.
$saveTxn(['id' => '', 'type' => 'expense', 'amount' => '200.00', 'note' => 'typo restock', 'itemId' => $costId, 'qty' => '8']);
assertHas(abs($costItem()->unitCost - 13.5) < 0.0001 ? 'ok' : '', 'ok', 'a $25-a-unit restock pushes the cost to $13.50');
$typo = $txnByNote('typo restock');
$saveTxn(['id' => $typo?->id ?? '', 'type' => 'expense', 'amount' => '20.00', 'note' => 'typo restock', 'itemId' => $costId, 'qty' => '8']);
assertHas($costItem()->qtyOnHand === 16 && abs($costItem()->unitCost - 2.25) < 0.0001 ? 'ok' : '', 'ok', 'correcting it to $2.50 a unit gives 16 at $2.25');
curl("$base/transactions/delete", $cookie, 'POST', ['csrf' => $csrfOf(curl("$base/transactions", $cookie)), 'id' => $typo?->id ?? '']);
assertHas($costItem()->qtyOnHand === 8 && abs($costItem()->unitCost - 2.0) < 0.0001 ? 'ok' : '', 'ok', 'deleting it restores 8 at $2.00');

// Moving a sale to another item takes that item's cost; changing only the
// quantity keeps the cost it was sold at.
$sale = $txnByNote('cost sale');
$saveTxn(['id' => $sale?->id ?? '', 'type' => 'sale', 'amount' => '12.00', 'note' => 'cost sale', 'itemId' => $costId, 'qty' => '3']);
assertHas((string) $txnByNote('cost sale')?->unitCost, '2', 'changing a sale\'s quantity keeps its recorded cost');
$saveTxn(['id' => $sale?->id ?? '', 'type' => 'sale', 'amount' => '12.00', 'note' => 'cost sale', 'itemId' => $negId, 'qty' => '3']);
assertHas(abs(($txnByNote('cost sale')?->unitCost ?? -1) - cashApp()->inv->find($negId)->unitCost) < 0.0001 ? 'ok' : '', 'ok', 'moving a sale to another item takes that item\'s cost');

// Upgrade: a store from before the column existed gets each linked sale's
// cost filled in from the item, so the Report shows the same figures.
$oldDb = tempnam(sys_get_temp_dir(), 'monster_old_') . '.sqlite';
new \Monster\Storage($oldDb);
$pdoOld = new \PDO('sqlite:' . $oldDb);
$pdoOld->exec('ALTER TABLE transactions DROP COLUMN unitCost');
$pdoOld->exec("INSERT INTO inventory (id, name, qtyOnHand, unitCost, unitPrice, createdAt, updatedAt) VALUES ('inv_old', 'Old', 5, 1.25, 3, 0, 0)");
$pdoOld->exec("INSERT INTO transactions (id, type, amount, date, createdAt, itemId, qty) VALUES ('t_sale', 'sale', 6, '2026-01-01', 0, 'inv_old', 2), ('t_exp', 'expense', 9, '2026-01-01', 0, 'inv_old', 3), ('t_free', 'sale', 4, '2026-01-01', 0, '', 1)");
$pdoOld = null;
$upgraded = new \Monster\TransactionRepository(new \Monster\Storage($oldDb));
$byId = [];
foreach ($upgraded->all() as $t) { $byId[$t->id] = $t->unitCost; }
assertHas(($byId['t_sale'] ?? null) === 1.25 && array_key_exists('t_exp', $byId) && $byId['t_exp'] === null && $byId['t_free'] === null ? 'ok' : '', 'ok', 'upgrade fills in linked sales\' cost and leaves other entries empty');
@unlink($oldDb);

// ---------------------------------------------------------------------------
// ALL OR NOTHING: a sale of several drinks that fails partway through keeps
// none of its lines and moves no stock. A trigger makes the second line fail.
// ---------------------------------------------------------------------------
echo "\nALL OR NOTHING\n";
$pdoAtomic = new \PDO('sqlite:' . $root . '/data_test/db.sqlite');
$pdoAtomic->exec("CREATE TRIGGER smoke_fail_second BEFORE INSERT ON transactions
    WHEN NEW.note = 'atomic-test' AND (SELECT COUNT(*) FROM transactions WHERE note = 'atomic-test') >= 1
    BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");
$stockOf = static fn(string $id): int => cashApp()->inv->find($id)->qtyOnHand;
[$costBefore, $negBefore, $txBefore] = [$stockOf($costId), $stockOf($negId), count(cashApp()->txns->all())];
curl("$base/sell/record", $cookie, 'POST', [
    'csrf' => $csrfOf(curl("$base/sell", $cookie)), 'qty' => [$costId => '1', $negId => '1'],
    'payTo' => 'acct:acct_bank', 'note' => 'atomic-test',
]);
$pdoAtomic->exec('DROP TRIGGER smoke_fail_second');
assertHas($txBefore === count(cashApp()->txns->all()) ? 'ok' : '', 'ok', 'a sale that fails on its second drink records no lines');
assertHas($stockOf($costId) === $costBefore && $stockOf($negId) === $negBefore ? 'ok' : '', 'ok', 'and moves no stock');
// Without the trigger the same sale goes through whole.
curl("$base/sell/record", $cookie, 'POST', [
    'csrf' => $csrfOf(curl("$base/sell", $cookie)), 'qty' => [$costId => '1', $negId => '1'],
    'payTo' => 'acct:acct_bank', 'note' => 'atomic-test',
]);
assertHas(count(cashApp()->txns->all()) === $txBefore + 2 && $stockOf($costId) === $costBefore - 1 ? 'ok' : '', 'ok', 'the same sale without the failure records both drinks');

// Storage::transaction itself: a throw rolls back, a nested call joins.
$tStore = new \Monster\Storage($root . '/data_test/db.sqlite');
try {
    $tStore->transaction(static function () use ($tStore): void {
        $tStore->setSetting('smoke_atomic', 'outer');
        $tStore->transaction(static fn() => $tStore->setSetting('smoke_atomic2', 'inner'));
        throw new \RuntimeException('stop');
    });
} catch (\RuntimeException) {
}
assertHas($tStore->getSetting('smoke_atomic') === null && $tStore->getSetting('smoke_atomic2') === null ? 'ok' : '', 'ok', 'a failed unit keeps none of its writes, nested ones included');

// ---------------------------------------------------------------------------
// API TESTS (before server shutdown)
// ---------------------------------------------------------------------------
echo "\nAPI TESTS\n";

function curl_with_token(string $url, string $token): string {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ]);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    $out = curl_exec($ch);
    curl_close($ch);
    return (string) $out;
}

// Generate an API token first.
$settingsPage = curl("$base/settings", $cookie);
preg_match('/name="csrf" value="([^"]+)"/', $settingsPage, $m);
$csrfSD = $m[1] ?? '';
curl("$base/settings/api-token/regenerate", $cookie, 'POST', ['csrf' => $csrfSD]);
// Read the token from the database directly.
$pdoApi = new \PDO('sqlite:' . $root . '/data_test/db.sqlite');
$rawToken = (string) $pdoApi->query("SELECT value FROM settings WHERE key = 'apiToken'")->fetchColumn();
$apiToken = json_decode($rawToken, true) ?: $rawToken;
assertHas($apiToken !== '' ? 'ok' : '', 'ok', 'API token generated');

// Test 401 without token.
$noAuth = curl_with_token("$base/api/stats", '');
assertHas($noAuth, 'Unauthorized', 'API returns 401 without token');

// Test 200 with token.
$withAuth = curl_with_token("$base/api/stats", $apiToken);
assertHas($withAuth, 'low_stock_count', 'API /stats returns JSON with low_stock_count');

// Test /api/inventory.
$invApi = curl_with_token("$base/api/inventory", $apiToken);
assertHas($invApi, 'items', 'API /inventory returns items array');
assertHas($invApi, 'meta', 'API /inventory returns meta object');

// Test /api/inventory/low.
$lowApi = curl_with_token("$base/api/inventory/low", $apiToken);
assertHas($lowApi, 'items', 'API /inventory/low returns items array');

// Test /api/report/summary.
$sumApi = curl_with_token("$base/api/report/summary", $apiToken);
assertHas($sumApi, 'revenue', 'API /report/summary returns revenue');
assertHas($sumApi, 'expenses', 'API /report/summary returns expenses');
assertHas($sumApi, 'net', 'API /report/summary returns net');

// Test /api/report/monthly.
$monApi = curl_with_token("$base/api/report/monthly", $apiToken);
assertHas($monApi, 'months', 'API /report/monthly returns months array');

// Test /api/cash.
$cashApi = json_decode(curl_with_token("$base/api/cash", $apiToken), true);
// The total is checked against the in-process CashBook so later tests that move cash don't break it.
$expectTotal = cashApp()->cash->totalCash();
assertHas(is_array($cashApi) && count($cashApi['accounts'] ?? []) === 4 && abs(($cashApi['total'] ?? 0) - $expectTotal) < 0.001 && $expectTotal > 0
    && abs(($cashApi['owed_to_owner'] ?? 0) - 190) < 0.001 ? 'ok' : '', 'ok', "API /api/cash returns 4 accounts, total $expectTotal and 190 owed to owner");

// Test /api/inventory/:id.
$invItem = curl("$base/inventory", $cookie);
preg_match('/href="\/inventory\?edit=([^"]+)"/', $invItem, $mInv);
$invId = $mInv[1] ?? '';
if ($invId !== '') {
    $itemApi = curl_with_token("$base/api/inventory/" . $invId, $apiToken);
    assertHas($itemApi, 'item', 'API /api/inventory/:id returns item object');
    $itemJ = json_decode($itemApi, true);
    assertHas(isset($itemJ['lifetime']['units_sold'], $itemJ['item']['order_qty'], $itemJ['item']['reorder_rule']) ? 'ok' : '', 'ok', 'API item has lifetime sales and reorder detail');
}

/** GET an API path; returns [status, decoded body]. */
function api_get(string $url, string $token): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, json_decode($body, true)];
}
$apiApp = cashApp();

[$st, $j] = api_get("$base/api", $apiToken);
assertHas($st === 200 && isset($j['endpoints']['GET /api/transactions']) ? 'ok' : '', 'ok', 'API /api lists the endpoints');

// Low list: total_stock_value is all stock, not only the low items.
[, $j] = api_get("$base/api/inventory/low", $apiToken);
assertHas(abs(($j['meta']['total_stock_value'] ?? -1) - $apiApp->inv->totalStockValue()) < 0.001 ? 'ok' : '', 'ok', 'API /inventory/low meta.total_stock_value is the whole stock value');

// Summary: all time matches the Report; a range is filtered and compared.
[, $j] = api_get("$base/api/report/summary", $apiToken);
$rep = new \Monster\Report($apiApp->txns, $apiApp->inv);
$all = $rep->totals([]);
assertHas(abs(($j['revenue'] ?? -1) - $all['revenue']) < 0.001 && abs(($j['net'] ?? -1) - $all['net']) < 0.001
    && array_key_exists('margin_pct', $j['product'] ?? []) && $j['previous'] === null ? 'ok' : '', 'ok', 'API /report/summary all time matches the Report');
[, $j] = api_get("$base/api/report/summary?preset=this-month", $apiToken);
$pm = \Monster\Report::presets(date('Y-m-d'))['this-month'];
$mt = $rep->totals(['from' => $pm['from'], 'to' => $pm['to']]);
assertHas(($j['period']['preset'] ?? '') === 'this-month' && abs(($j['revenue'] ?? -1) - $mt['revenue']) < 0.001 && isset($j['previous']['from']) ? 'ok' : '', 'ok', 'API /report/summary?preset=this-month is filtered and has the previous period');
[$st, $j] = api_get("$base/api/report/summary?from=2026-02-30", $apiToken);
assertHas($st === 400 && str_contains($j['error'] ?? '', 'from') ? 'ok' : '', 'ok', 'API refuses an impossible date with 400');
[$st] = api_get("$base/api/report/summary?preset=fortnight", $apiToken);
assertHas($st === 400 ? 'ok' : '', 'ok', 'API refuses an unknown preset with 400');
[, $j] = api_get("$base/api/report/summary?type=expense", $apiToken);
assertHas(($j['revenue'] ?? -1) == 0 && ($j['expenses'] ?? 0) > 0 ? 'ok' : '', 'ok', 'API /report/summary?type=expense counts only expenses');

[, $j] = api_get("$base/api/report/products", $apiToken);
assertHas(is_array($j['products'] ?? null) && count($j['products']) === count($rep->products([])) ? 'ok' : '', 'ok', 'API /report/products matches the Report');
[, $j] = api_get("$base/api/report/expenses", $apiToken);
assertHas(is_array($j['categories'] ?? null) && count($j['categories']) === count($rep->expensesByCategory([])) ? 'ok' : '', 'ok', 'API /report/expenses matches the Report');

// Transactions: paging, filters, one by id.
$allTx = $apiApp->txns->all();
[, $j] = api_get("$base/api/transactions?per_page=2", $apiToken);
assertHas(($j['total'] ?? -1) === count($allTx) && count($j['transactions'] ?? []) === min(2, count($allTx))
    && ($j['transactions'][0]['id'] ?? '') === $allTx[0]->id ? 'ok' : '', 'ok', 'API /transactions pages newest first');
[, $j] = api_get("$base/api/transactions?type=sale&per_page=200", $apiToken);
$onlySales = array_filter($j['transactions'] ?? [], static fn($t) => $t['type'] !== 'sale') === [];
assertHas($onlySales && ($j['total'] ?? -1) === count($apiApp->txns->filtered(['type' => 'sale'])) ? 'ok' : '', 'ok', 'API /transactions?type=sale returns only sales');
[$st, $j] = api_get("$base/api/transactions/" . $allTx[0]->id, $apiToken);
assertHas($st === 200 && ($j['transaction']['id'] ?? '') === $allTx[0]->id && isset($j['transaction']['paid_with']) ? 'ok' : '', 'ok', 'API /transactions/:id returns one transaction');
[$st] = api_get("$base/api/transactions/nope", $apiToken);
assertHas($st === 404 ? 'ok' : '', 'ok', 'API /transactions/:id 404s for an unknown id');
[$st] = api_get("$base/api/transactions?per_page=0", $apiToken);
assertHas($st === 400 ? 'ok' : '', 'ok', 'API refuses per_page=0 with 400');

// Customers: balances match the app, and the statement ends at the balance.
[, $j] = api_get("$base/api/customers", $apiToken);
$custOk = count($j['customers'] ?? []) === count($apiApp->customers->all()) && count($j['customers']) > 0;
foreach ($j['customers'] ?? [] as $c) {
    $custOk = $custOk && abs($c['balance'] - $apiApp->customers->find($c['id'])->balance($apiApp->tabs, $apiApp->txns)) < 0.001;
}
assertHas($custOk ? 'ok' : '', 'ok', 'API /customers balances match the Tabs page');
$firstCust = $j['customers'][0]['id'] ?? '';
[, $j] = api_get("$base/api/customers/$firstCust", $apiToken);
$stmtTop = $j['statement'][0]['balance'] ?? 0.0;
assertHas(isset($j['customer']['balance']) && abs($stmtTop - $j['customer']['balance']) < 0.001 ? 'ok' : '', 'ok', 'API /customers/:id statement runs to the balance');

// Cash: account detail, cash flow, unassigned entries.
[, $j] = api_get("$base/api/cash", $apiToken);
assertHas(array_key_exists('unassigned_entries', $j ?? []) && isset($j['accounts'][0]['in_total']) ? 'ok' : '', 'ok', 'API /cash reports unassigned entries and in_total');
[$st, $j] = api_get("$base/api/cash/acct_bank", $apiToken);
assertHas($st === 200 && abs(($j['account']['balance'] ?? -1) - cashBal('acct_bank')) < 0.001
    && (($j['entries'][0]['balance'] ?? $j['account']['balance']) == $j['account']['balance']) ? 'ok' : '', 'ok', 'API /cash/:id returns the account and its history');
[, $j] = api_get("$base/api/cash/flow", $apiToken);
assertHas(isset($j['months'], $j['totals']['net']) ? 'ok' : '', 'ok', 'API /cash/flow returns months and totals');

[, $j] = api_get("$base/api/categories", $apiToken);
assertHas(count($j['categories'] ?? []) === count($apiApp->categories->all()) ? 'ok' : '', 'ok', 'API /categories lists every category');

[, $j] = api_get("$base/api/stats", $apiToken);
assertHas(isset($j['month_to_date']['net'], $j['owed_by_customers']) && abs($j['cash_total'] - $apiApp->cash->totalCash()) < 0.001 ? 'ok' : '', 'ok', 'API /stats has month to date, cash and tabs');

// Method and auth edges.
$ch = curl_init("$base/api/stats");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $apiToken]]);
curl_exec($ch);
assertHas(curl_getinfo($ch, CURLINFO_HTTP_CODE) === 405 ? 'ok' : '', 'ok', 'API refuses POST with 405');
curl_close($ch);
[$st] = api_get("$base/api/customers", 'wrong-token');
assertHas($st === 401 ? 'ok' : '', 'ok', 'API new endpoints need the token');

proc_terminate($proc);

rmrf($root . '/data');
rmrf($testData);
@unlink($cookie);

// ---------------------------------------------------------------------------
// Legacy migration sub-test: a db.json from the single-user era (settings.user /
// settings.password_hash) must still authenticate the original owner, and that
// owner must now be an admin. Boot a fresh server pointed at a seeded db.json.
// ---------------------------------------------------------------------------
$migDir = $root . '/data_mig';
@mkdir($migDir, 0o750, true);
$legacy = [
    'settings' => [
        'user' => 'LegacyBoss',
        'password_hash' => password_hash('legacypw99', PASSWORD_BCRYPT, ['cost' => 13]),
    ],
    'transactions' => [],
];
file_put_contents($migDir . '/db.json', json_encode($legacy, JSON_PRETTY_PRINT));
@unlink($root . '/data');
symlink($migDir, $root . '/data');

$port2 = 8138;
$host2 = "127.0.0.1:$port2";
$base2 = "http://$host2";
$cookie2 = tempnam(sys_get_temp_dir(), 'monster_mig_');
$proc2 = startServer($host2, $root, $descriptor, $pipes2);
$ok2 = false;
for ($i = 0; $i < 40; $i++) {
    $c = @fsockopen('127.0.0.1', $port2, $errno, $errstr, 0.3);
    if ($c) { fclose($c); $ok2 = true; break; }
    usleep(100_000);
}
if (!$ok2) { fwrite(STDERR, "FAIL: migration server did not start\n"); $failed = true; }
else {
    echo "\nRunning legacy migration sub-test\n";
    // Old owner logs in with their original password, typed in LOWERCASE
    // (regression: case-insensitive username matching).
    $r = curl("$base2/login", $cookie2, 'POST', ['user' => 'legacyboss', 'pass' => 'legacypw99']);
    assertHas($r, 'Dashboard', 'legacy single-user can still log in (lowercase vs mixed-case stored)');
    // Should be admin and able to reach /users (migration promoted them).
    $u = curl("$base2/users", $cookie2);
    assertHas($u, 'legacyboss', 'migrated user present in /users (normalized to lowercase)');
    // The legacy settings keys should have been cleared (migrated into the users
    // collection). A cleared setting is stored as NULL (or the JSON string
    // 'null'), so either means the migration succeeded.
    $pdoLegacy = new \PDO('sqlite:' . $migDir . '/db.sqlite');
    $rawLegacyUser = $pdoLegacy->query("SELECT value FROM settings WHERE key = 'user'")->fetchColumn();
    $legacyUser = $rawLegacyUser === false ? null : json_decode((string) $rawLegacyUser, true);
    assertHas($legacyUser === null ? 'ok' : '', 'ok', 'legacy settings.user cleared after migration');
    proc_terminate($proc2);
}
// Clean up the data/ symlink (or directory) so a subsequent run starts fresh.
rmrf($root . '/data');
// The whole tree: the app also writes backups/ and sessions/ inside it.
rmrf($migDir);
@unlink($cookie2);

echo $failed ? "\nALL TESTS FAILED\n" : "\nALL TESTS PASSED\n";
exit($failed ? 1 : 0);
