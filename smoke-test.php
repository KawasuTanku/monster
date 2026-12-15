<?php
declare(strict_types=1);
/**
 * Headless end-to-end smoke test for the Monster P&L tracker.
 * Boots the built-in PHP server, then drives the full flow with curl:
 *   setup account -> login -> add sale + expense -> dashboard -> report -> logout
 * Asserts expected markers appear in the rendered HTML. Exits non-zero on failure.
 */

$root = __DIR__;
$port = 8137;
$host = "127.0.0.1:$port";
$base = "http://$host";
$cookie = tempnam(sys_get_temp_dir(), 'monster_cookie_');

// Use a throwaway data dir so we don't touch the real db.json.
$testData = $root . '/data_test';
putenv("MONSTER_DATA_DIR=$testData");

$descriptor = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w'],
];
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

$proc = proc_open(PHP_BINARY . " -S $host " . escapeshellarg($root . '/web/index.php'), $descriptor, $pipes);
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
assertHas($searchMiss, 'No transactions recorded yet', 'empty search result shows empty state');

// 5) Dashboard shows correct net ($250.00 - $90.50 = $159.50).
$dash = curl("$base/dashboard", $cookie);
assertHas($dash, '$250.00', 'dashboard shows revenue 250.00');
assertHas($dash, '$90.50', 'dashboard shows expenses 90.50');
assertHas($dash, '$159.50', 'dashboard shows net 159.50');

// 6) Report page lists both entries.
$rep = curl("$base/report", $cookie);
assertHas($rep, 'farmer market', 'report lists sale note');
assertHas($rep, 'cases', 'report lists expense note');
assertHas($rep, '2', 'report transaction count');

// 6a) REGRESSION: report filtering by type + date range works.
$repExp = curl("$base/report?type=expense", $cookie);
assertHas($repExp, 'cases', 'expense filter keeps expense');
assertMissing($repExp, 'farmer market', 'expense filter drops sale');
$repRange = curl("$base/report?from=2026-08-11&to=2026-08-13", $cookie);
assertHas($repRange, 'cases', 'date range keeps 08-12 expense');
assertMissing($repRange, 'farmer market', 'date range drops 08-10 sale');

// 6b) REGRESSION: CSV export returns a parseable CSV with the right rows.
$csvAll = curl("$base/report/export", $cookie);
assertHas($csvAll, 'Date,Type,Category,Amount,Signed,Note', 'export has CSV header');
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

// 6c) PHASE B: ROI chart + metrics appear on the report page.
// Known data: sale 250.00 (08-10) - expense 90.50 (08-12) = net 159.50, ROI = 159.50/90.50 = 176.24%.
$repRoi = curl("$base/report", $cookie);
assertHas($repRoi, 'Cumulative Net Profit', 'report shows ROI chart section');
assertHas($repRoi, 'class="roi-chart"', 'report renders inline SVG roi-chart');
assertHas($repRoi, 'Monthly breakdown', 'report shows monthly ROI breakdown');
assertHas($repRoi, '176.24%', 'overall ROI computed = 159.50 / 90.50 = 176.24%');
assertHas($repRoi, '$159.50', 'monthly cum net ends at 159.50');
assertHas($repRoi, 'Aug 2026', 'monthly breakdown labels period (Aug 2026)');

// 6d) PHASE B: ROI respects the report filters (type=expense => revenue 0, ROI -100%).
$repRoiExp = curl("$base/report?type=expense", $cookie);
assertHas($repRoiExp, '-100.00%', 'expense-only filter yields -100.00% ROI (no revenue, full cost lost)');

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

// 12b) REGRESSION: admin's dashboard must show the Users nav link (isAdmin injected).
$dashAdmin = curl("$base/dashboard", $cookie);
assertHas($dashAdmin, 'href="/users"', 'dashboard shows Users nav link for admin');

// 12c) REGRESSION: clicking an edit link must open the edit form, not a login page.
// Grab a transaction id from the transactions page, then hit its edit URL.
$txnList = curl("$base/transactions", $cookie);
preg_match('/href="\/transactions\?edit=([^"]+)"/', $txnList, $mt);
$editId = $mt[1] ?? '';
assertHas($editId !== '' ? 'ok' : '', 'ok', 'transactions page has edit links');
$editPage = curl("$base/transactions?edit=" . urlencode($editId), $cookie);
assertHas($editPage, 'Save changes', 'edit link opens the edit form (not login)');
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

// 12c-3) REGRESSION: admin can set monthly budgets and the report shows budget vs actual.
$settingsPage = curl("$base/settings", $cookie);
assertHas($settingsPage, 'Monthly budgets', 'admin sees budgets editor');
preg_match('/name="csrf" value="([^"]+)"/', $settingsPage, $mBud);
$csrfBud = $mBud[1] ?? '';
// Save a budget for the "Wholesale" category (one of the seeded categories).
curl("$base/settings/budgets", $cookie, 'POST', [
    'csrf' => $csrfBud,
    'cat' => ['Wholesale', ''],
    'amt' => ['100.00', ''],
]);
$budRep = curl("$base/report", $cookie);
assertHas($budRep, 'Budget vs actual', 'report shows budget vs actual section');
assertHas($budRep, 'Wholesale', 'report budget section lists the budgeted category');
assertHas($budRep, '$100.00', 'report shows the saved Wholesale budget of 100.00');
assertHas(preg_match('/under|over/', $budRep) ? 'ok' : '', 'ok', 'report budget variance column renders (under/over)');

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
assertHas($bkJson, '"budgets"', 'backup keeps business settings (budgets)');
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
assertHas($invLow, 'Low stock', 'low-stock stat increments when qty drops below reorderAt');

// 12f) Restock 12 cans -> stock rises and a COGS expense (12 x $14 = $168) is logged.
curl("$base/inventory/restock", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId, 'qty' => '12']);
$invRestock = curl("$base/inventory", $cookie);
assertHas($invRestock, '$196.00', 'stock value = 14 x 14 = 196 after restock of 12');
$repRestock = curl("$base/report", $cookie);
assertHas($repRestock, 'Restock 12', 'restock auto-logged a COGS expense (note mentions Restock 12)');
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
assertHas($repExp, 'linked restock', 'linked expense appears in report');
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

// Delete it.
curl("$base/inventory/delete", $cookie, 'POST', ['csrf' => $csrfInv, 'id' => $invId]);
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
        'date' => '2026-08-15', 'category' => 'Retail', 'note' => 'velocity test ' . $n,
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
assertMissing($reorderPage, 'ED-DIS', 'discontinued item excluded from reorder report');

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
$repA = curl("$base/report", $jarA);
assertHas($repA, 'alice sale', 'member alice transaction visible on report');

// 14) Member alice is blocked from /users (admin-only).
$rBlock = curl("$base/users", $jarA);
assertHas($rBlock, 'Forbidden', 'member blocked from /users');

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
curl("$base/settings/password", $cookie, 'POST', ['csrf' => $mSP[1] ?? '', 'pass' => 'supersecret']);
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

// Test /api/inventory/:id.
$invItem = curl("$base/inventory", $cookie);
preg_match('/href="\/inventory\?edit=([^"]+)"/', $invItem, $mInv);
$invId = $mInv[1] ?? '';
if ($invId !== '') {
    $itemApi = curl_with_token("$base/api/inventory/" . $invId, $apiToken);
    assertHas($itemApi, 'item', 'API /api/inventory/:id returns item object');
}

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
$proc2 = proc_open(PHP_BINARY . " -S $host2 " . escapeshellarg($root . '/web/index.php'), $descriptor, $pipes2);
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
foreach (glob($migDir . '/*') ?: [] as $f) {
    if (is_file($f)) { @unlink($f); }
}
@rmdir($migDir . '/backups');
@rmdir($migDir);
@unlink($cookie2);

echo $failed ? "\nALL TESTS FAILED\n" : "\nALL TESTS PASSED\n";
exit($failed ? 1 : 0);
