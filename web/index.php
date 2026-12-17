<?php
declare(strict_types=1);

// Run the app in US Central so transaction dates, daily snapshots, and backups
// are stamped in the owner's local time regardless of the server's default TZ.
date_default_timezone_set('America/Chicago');

use Monster\App;
use Monster\Auth;
use Monster\Transaction;
use Monster\TransactionRepository;
use Monster\InventoryItem;
use Monster\Customer;
use Monster\TabPayment;
use Monster\Account;
use Monster\CashEntry;

// Session persistence. In FrankenPHP worker mode the default (per-process in-memory)
// session handler does NOT survive across requests — a session written by one worker
// is invisible to the next request. Route sessions to a shared, on-disk files handler
// at a writable path so login state is consistent regardless of which worker serves
// a request. Harmless in traditional (per-request) SAPIs too.
if (session_status() === PHP_SESSION_NONE) {
    // Strict mode: PHP refuses session IDs it did not generate itself and issues
    // a fresh one instead, so an attacker cannot plant a chosen ID in a victim's
    // browser (session fixation). PHP's default is off.
    ini_set('session.use_strict_mode', '1');
    $sessDir = __DIR__ . '/../data/sessions';
    if (!is_dir($sessDir)) {
        @mkdir($sessDir, 0o750, true);
    }
    if (is_dir($sessDir) && is_writable($sessDir)) {
        session_save_path($sessDir);
        // 'files' is the safe, dependency-free shared handler; Redis/etc. would need ext.
        ini_set('session.save_handler', 'files');
        // Clean up our own expired session files. Debian/Ubuntu ship
        // session.gc_probability = 0 and rely on a cron job that only cleans the
        // php.ini save_path, never this custom directory, so without this the
        // files would pile up forever. Run GC on ~1% of session starts and drop
        // files idle for more than 8h: that is the app's absolute session cap
        // (and well past the 30-min idle timeout), so no live session is removed.
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.gc_maxlifetime', '28800');
    }
}

// Hardened session cookie defaults are applied per request inside handle_request()
// (not here) because in FrankenPHP worker mode $_SERVER is populated per request;
// setting them once at boot would pin the 'secure' flag to the first request.
use Monster\InventoryRepository;
use function Monster\e;
use function Monster\jsonResponse;
use function Monster\csrfToken;
use function Monster\csrfValid;
use function Monster\setFlash;
use function Monster\itemLabel;
use function Monster\money;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/web/functions.php';
require_once __DIR__ . '/../src/web/api.php';

$app = new App(__DIR__ . '/..');
$GLOBALS['app'] = $app;

/**
 * Handle a single HTTP request. In traditional (per-request) SAPIs this runs
 * once per hit; in FrankenPHP worker mode the app boots once and this is called
 * once per request, reusing the same $app (and its SQLite PDO connection).
 */
function handle_request(Monster\App $app)
{
// ---- API routes (read-only, bearer <REDACTED> auth) ----
$apiUri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($apiUri === '/api' || str_starts_with($apiUri, '/api/')) {
    $apiMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    handle_api_request($app, $apiUri, $apiMethod);
    return;
}

// Hardened session cookie defaults. MUST run before the first session_start()
// within a request (which happens the moment a view calls csrfToken()/takeFlash(),
// often while rendering a form) — otherwise the session is created with PHP's
// insecure defaults. Computing 'secure' from the request mirrors
// Auth::startSession() but runs early so every session benefits. Per-request (not
// boot) so worker mode picks up the correct $_SERVER each hit.
if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// Hardened security headers on every response (HSTS, nosniff, frame-deny, CSP…).
\Monster\securityHeaders();

// Per-request cache reset. The repositories memoize all() for the request
// lifetime; in worker mode the same instance spans requests, so clear it here
// to avoid serving store state written by a preceding request.
$app->txns->clearCache();
$app->inv->clearCache();
$app->customers->clearCache();
$app->tabs->clearCache();
$app->accounts->clearCache();
$app->cashEntries->clearCache();

// Keep a daily snapshot so no cron job is required. This MUST run per request
// (not at worker boot) or it would fire only once per worker process and go
// stale for the life of the process under worker mode. maybeDailySnapshot() is
// idempotent (guarded by an is_file() check) so the cost is a single stat.
$app->backup->maybeDailySnapshot();

// Resolve route from the original request URI (FrankenPHP php_server rewrites here).
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ---- Public routes ----
if ($uri === '/setup' && !$app->auth->isConfigured()) {
    if ($method === 'POST') {
        $user = trim($_POST['user'] ?? '');
        $pass = $_POST['pass'] ?? '';
        if ($user === '' || strlen($pass) < 8) {
            return view('login', ['title' => 'Set up', 'error' => 'Username required and password must be at least 8 characters.', 'setup' => true]);
        }
        $app->auth->createUser($user, $pass, Auth::ROLE_ADMIN); // first user = admin
        $app->auth->login($user, $pass);
        header('Location: /dashboard');
        return;
    }
    return view('login', ['title' => 'Set up', 'setup' => true]);
}

if ($uri === '/login') {
    if ($app->auth->check()) { header('Location: /dashboard'); return; }
    if ($method === 'POST') {
        $u = trim($_POST['user'] ?? '');
        $locked = $app->auth->isLocked($u);
        if ($locked !== null) {
            $msg = 'Too many failed attempts. Try again after ' . date('H:i', $locked) . '.';
            return view('login', ['title' => 'Sign in', 'error' => $msg, 'setup' => false]);
        }
        if ($app->auth->login($u, $_POST['pass'] ?? '')) {
            $_SESSION['csrf'] = bin2hex(random_bytes(24)); // rotate token on login
            header('Location: /dashboard'); return;
        }
        return view('login', ['title' => 'Sign in', 'error' => 'Invalid credentials.', 'setup' => false]);
    }
    return view('login', ['title' => 'Sign in', 'setup' => false]);
}

if ($uri === '/logout' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        $app->auth->logout();
    }
    header('Location: /login'); return;
}

// ---- Guard everything else ----
if (!$app->auth->check()) {
    if ($uri === '/') { header('Location: /login'); return; }
    http_response_code(401);
    return view('login', ['title' => 'Sign in', 'setup' => $app->auth->isConfigured() === false]);
}

// ---- Authenticated routes ----
$user = $app->auth->user();
$isAdmin = $app->auth->isAdmin($user);

// Route files, tried in order. Each returns false when no route matched.
foreach (['dashboard', 'sell', 'transactions', 'report', 'settings', 'users', 'backup', 'tabs', 'accounting', 'inventory'] as $routes) {
    $file = __DIR__ . '/../src/web/routes/' . $routes . '.php';
    if (is_file($file) && (require $file) !== false) {
        return;
    }
}

http_response_code(404);
return view('login', ['title' => 'Not found', 'user' => $user]);
}

/**
 * FrankenPHP worker-mode dispatch. The app boots once (see the top-level $app)
 * and the same instance — including its SQLite connection and repository caches
 * — is reused across requests. In any other SAPI we just handle the one request.
 *
 * v1.12+ API: frankenphp_handle_request($callback) returns false when the server
 * is stopping, giving the worker a clean exit. The callable runs once per request
 * with $_SERVER/$_GET/etc. reset to that request's values.
 */
if (function_exists('frankenphp_handle_request')) {
    frankenphp_handle_request(static function () use ($app): void {
        handle_request($app);
    });
} else {
    handle_request($app);
}
