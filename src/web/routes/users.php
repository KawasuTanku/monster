<?php
declare(strict_types=1);
/**
 * Users (admin only).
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

// ---- Admin-only: user management ----
if (str_starts_with($uri, '/users')) {
    if (!$isAdmin) {
        http_response_code(403);
        echo "<!doctype html><html><head><meta charset=\"utf-8\"><title>Forbidden</title></head>"
            . "<body><h1>403 Forbidden</h1><p>Admin access required.</p></body></html>";
        return;
    }
    if ($uri === '/users' && $method === 'GET') {
        return view('users', [
            'title' => 'Users', 'user' => $user, 'isAdmin' => $isAdmin,
            'users' => $app->auth->users(), 'me' => $user,
        ]);
    }
    if ($uri === '/users/create' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null)) {
            try {
                $app->auth->createUser(
                    $_POST['user'] ?? '',
                    $_POST['pass'] ?? '',
                    ($_POST['role'] ?? Auth::ROLE_MEMBER) === Auth::ROLE_ADMIN ? Auth::ROLE_ADMIN : Auth::ROLE_MEMBER
                );
                setFlash('User created.');
            } catch (\InvalidArgumentException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /users'); return;
    }
    if ($uri === '/users/role' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null)) {
            try {
                $app->auth->setRole($_POST['user'] ?? '', $_POST['role'] ?? Auth::ROLE_MEMBER);
                setFlash('Role updated.');
            } catch (\InvalidArgumentException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /users'); return;
    }
    if ($uri === '/users/delete' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null) && ($_POST['user'] ?? '') !== $user) {
            try {
                $app->auth->deleteUser($_POST['user'] ?? '');
                setFlash('User deleted.');
            } catch (\InvalidArgumentException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /users'); return;
    }
    if ($uri === '/users/reset' && $method === 'POST') {
        if (csrfValid($_POST['csrf'] ?? null) && ($_POST['user'] ?? '') !== $user) {
            try {
                $app->auth->adminResetPassword($_POST['user'] ?? '', $_POST['pass'] ?? '');
                setFlash('Password reset for ' . $_POST['user'] . '.');
            } catch (\InvalidArgumentException $e) {
                setFlash($e->getMessage());
            }
        }
        header('Location: /users'); return;
    }
}

return false;
