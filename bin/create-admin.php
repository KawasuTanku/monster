#!/usr/bin/env php
<?php
/**
 * CLI: create an admin account, or reset an existing one, without the web UI.
 *
 * Backups no longer contain user accounts, so this is the recovery path after a
 * total data loss (or a forgotten admin password):
 *   1. sudo -u frankenphp php bin/create-admin.php <username>
 *   2. sign in, then restore a backup from the Backups page.
 *
 * Usage (from the deploy root, as the app user so it can write data/):
 *   sudo -u frankenphp php bin/create-admin.php <username>           create a new admin
 *   sudo -u frankenphp php bin/create-admin.php <username> --reset   set a new password on an
 *                                                                    existing user, make it admin
 *                                                                    and clear its login lockout
 *
 * The password is read from the terminal without echo (or from stdin when piped),
 * never from the command line, so it doesn't end up in shell history or `ps`.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$baseDir = dirname(__DIR__);
require $baseDir . '/vendor/autoload.php';

$args = array_slice($argv, 1);
$reset = in_array('--reset', $args, true);
$positional = array_values(array_filter($args, static fn($a) => !str_starts_with($a, '--')));
$username = strtolower(trim($positional[0] ?? ''));

if ($username === '') {
    fwrite(STDERR, "Usage: php bin/create-admin.php <username> [--reset]\n");
    exit(2);
}

/** Read a line from stdin, hiding input when attached to a terminal. */
function readSecret(string $prompt): string
{
    $tty = function_exists('posix_isatty') ? posix_isatty(STDIN) : stream_isatty(STDIN);
    fwrite(STDERR, $prompt);
    if ($tty) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($tty) {
        shell_exec('stty echo');
        fwrite(STDERR, PHP_EOL);
    }
    return rtrim((string) $line, "\r\n");
}

$pass = readSecret('New password (min 8 chars): ');
if (stream_isatty(STDIN)) {
    if (readSecret('Repeat password: ') !== $pass) {
        fwrite(STDERR, "Passwords do not match.\n");
        exit(1);
    }
}
if (strlen($pass) < 8) {
    fwrite(STDERR, "Password must be at least 8 characters.\n");
    exit(1);
}

$app = new Monster\App($baseDir);
$auth = $app->auth;

try {
    if ($auth->findUser($username) !== null) {
        if (!$reset) {
            fwrite(STDERR, "User '$username' already exists. Re-run with --reset to set a new password and make it admin.\n");
            exit(1);
        }
        $auth->adminResetPassword($username, $pass);
        $auth->setRole($username, Monster\Auth::ROLE_ADMIN);
        fwrite(STDOUT, "Password reset; '$username' is now an admin. Existing sessions for this user were signed out.\n");
    } else {
        $auth->createUser($username, $pass, Monster\Auth::ROLE_ADMIN);
        fwrite(STDOUT, "Admin '$username' created.\n");
    }
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
