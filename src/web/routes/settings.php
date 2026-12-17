<?php
declare(strict_types=1);
/**
 * Settings: password, reset, categories, restock defaults, API token.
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

if ($uri === '/settings') {
    return view('settings', [
        'title' => 'Settings', 'user' => $user, 'isAdmin' => $isAdmin,
        'configured' => $app->auth->isConfigured(),
        'categoryUsage' => $isAdmin ? $app->categories->usage() : [],
        'stockCategory' => $app->categories->stockCategory(),
        'restockDefaults' => $app->restock->settings(),
        'apiToken' => (string) ($app->storage->getSetting('apiToken') ?? ''),
    ]);
}

if ($uri === '/settings/password' && $method === 'POST') {
    if (csrfValid($_POST['csrf'] ?? null)) {
        // The current password is required, so someone at an unattended
        // session can't lock the owner out. Wrong guesses count towards the
        // login lockout, so this form can't be used to guess it either.
        $check = $app->auth->checkPassword($user, (string) ($_POST['current'] ?? ''));
        if (is_int($check)) {
            setFlash('Too many wrong passwords. Try again after ' . date('H:i', $check) . '.');
        } elseif ($check === false) {
            setFlash('Your current password is not right, so nothing was changed.');
        } elseif (strlen((string) ($_POST['pass'] ?? '')) < 8) {
            setFlash('The new password must be at least 8 characters.');
        } else {
            $app->auth->setPassword($user, $_POST['pass']);
            $app->auth->refreshCredentialStamp(); // keep this session; end the others
            setFlash('Password changed.');
        }
    }
    header('Location: /settings'); return;
}

if ($uri === '/settings/reset' && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /settings'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $app->txns->deleteAll();
        setFlash('All transactions deleted.');
    }
    header('Location: /settings'); return;
}

// ---- Categories (admin): add, rename / merge, remove ----
if (str_starts_with($uri, '/settings/categories/') && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /settings'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $name = (string) ($_POST['name'] ?? '');
        try {
            if ($uri === '/settings/categories/add') {
                $clean = \Monster\Categories::clean($name);
                if ($clean === '') {
                    setFlash('Enter a category name.');
                } elseif (($existing = $app->categories->match($clean)) !== null && in_array($existing, $app->categories->saved(), true)) {
                    setFlash('"' . $existing . '" is already a category.');
                } else {
                    setFlash('Added "' . $app->categories->ensure($clean) . '".');
                }
            } elseif ($uri === '/settings/categories/rename') {
                $to = \Monster\Categories::clean((string) ($_POST['to'] ?? ''));
                if ($to === '' || $to === $name) {
                    setFlash('Enter a new name.');
                } else {
                    // These change many transactions at once: snapshot first so it can be undone.
                    $app->backup->create('pre-category');
                    $merge = $app->categories->match($to);
                    $merging = $merge !== null && strcasecmp($merge, $name) !== 0;
                    $n = $app->categories->rename($name, $to);
                    setFlash(($merging ? 'Merged "' . $name . '" into "' . $merge . '"' : 'Renamed "' . $name . '" to "' . $to . '"')
                        . ' (' . $n . ' transaction' . ($n === 1 ? '' : 's') . ' updated). A backup was taken first.');
                }
            } elseif ($uri === '/settings/categories/remove') {
                $moveTo = (string) ($_POST['moveTo'] ?? '');
                $used = ($app->categories->usage()[$name]['count'] ?? 0) > 0;
                if ($used && \Monster\Categories::clean($moveTo) !== '') {
                    $app->backup->create('pre-category');
                }
                $n = $app->categories->remove($name, $moveTo);
                setFlash($n > 0
                    ? 'Removed "' . $name . '"; ' . $n . ' transaction' . ($n === 1 ? '' : 's') . ' moved to "' . $app->categories->match($moveTo) . '". A backup was taken first.'
                    : 'Removed "' . $name . '".');
            }
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            setFlash($e->getMessage());
        }
    }
    header('Location: /settings#categories'); return;
}

if ($uri === '/settings/restock-defaults' && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /settings'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $app->restock->save((int) ($_POST['safetyDays'] ?? 7), (int) ($_POST['coverageDays'] ?? 30), (int) ($_POST['lookbackDays'] ?? 30));
        setFlash('Restock defaults saved.');
    }
    header('Location: /settings'); return;
}

if ($uri === '/settings/api-token/regenerate' && $method === 'POST') {
    if (!$isAdmin) { http_response_code(403); header('Location: /settings'); return; }
    if (csrfValid($_POST['csrf'] ?? null)) {
        $token = bin2hex(random_bytes(32));
        $app->storage->setSetting('apiToken', $token);
        setFlash('API token regenerated.');
    }
    header('Location: /settings'); return;
}

return false;
