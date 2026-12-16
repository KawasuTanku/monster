<?php
declare(strict_types=1);
/**
 * Backups (admin only).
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

// ---- Admin-only: backups ----
if (str_starts_with($uri, '/backup')) {
    if (!$isAdmin) {
        http_response_code(403);
        echo "<!doctype html><html><head><meta charset=\"utf-8\"><title>Forbidden</title></head>"
            . "<body><h1>403 Forbidden</h1><p>Admin access required.</p></body></html>";
        return;
    }
    if ($uri === '/backup' && $method === 'GET') {
        return view('backup', [
            'title' => 'Backups', 'user' => $user, 'isAdmin' => $isAdmin,
            'backups' => $app->backup->list(),
            'storagePath' => $app->storage->path(),
        ]);
    }
    if ($uri === '/backup/upload' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null) && isset($_FILES['backup']) && is_uploaded_file($_FILES['backup']['tmp_name'] ?? '')) {
            $tmp = $_FILES['backup']['tmp_name'];
            $raw = file_get_contents($tmp);
            if ($raw !== false) {
                try {
                    $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                    if (is_array($data) && isset($data['transactions']) && isset($data['inventory'])) {
                        // Snapshot current before importing.
                        $app->backup->create();
                        $app->storage->loadDump($data);
                        setFlash('Backup imported successfully.');
                    } else {
                        setFlash('Invalid backup file: missing expected data.');
                    }
                } catch (\JsonException) {
                    setFlash('Invalid backup file: not valid JSON.');
                }
            }
        }
        header('Location: /backup'); return;
    }
    if ($uri === '/backup/download' && $method === 'GET') {
        // Download the most recent backup (or a specific one via ?file=).
        $file = $_GET['file'] ?? null;
        $path = $file !== null
            ? $app->backup->dir() . '/' . basename($file)
            : $app->backup->latest();
        if ($path === null || !is_file($path)) {
            http_response_code(404);
            echo 'No backup available.';
            return;
        }
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        readfile($path);
        return;
    }
    if ($uri === '/backup/create' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null)) {
            try {
                $p = $app->backup->create();
                setFlash('Backup created: ' . basename($p));
            } catch (\RuntimeException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /backup'); return;
    }
    if ($uri === '/backup/restore' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null)) {
            $src = $_POST['file'] ?? '';
            try {
                $app->backup->restore($app->storage, $app->backup->dir() . '/' . basename($src));
                setFlash('Restored from ' . basename($src) . '.');
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /backup'); return;
    }
    if ($uri === '/backup/delete' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null)) {
            $name = basename($_POST['file'] ?? '');
            try {
                $app->backup->delete($name);
                setFlash('Deleted backup ' . $name . '.');
            } catch (\InvalidArgumentException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /backup'); return;
    }
}

return false;
