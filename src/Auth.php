<?php

declare(strict_types=1);

namespace Monster;

/**
 * Session-based authentication for a small side business with multiple operators.
 *
 * Users live in a `users` collection in the storage file, each with a bcrypt-hashed
 * password (PASSWORD_BCRYPT, cost 13) and a role:
 *   - "admin"  : full access, can manage other users
 *   - "member" : can view and record transactions
 *
 * The very first account created (via /setup) becomes the admin. A legacy
 * single-owner account stored under settings (user / password_hash) is migrated
 * into the users collection automatically so an existing install keeps working.
 */
final class Auth
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_MEMBER = 'member';

    private const SESSION_KEY = 'monster_user';
    private const ALGO = PASSWORD_BCRYPT;
    private const COST = 13;
    private const USERS_KEY = 'users';

    // Session lifetime: an absolute cap and a sliding idle window. Either expiry
    // logs the operator out (they just sign back in — no destructive action).
    private const SESSION_ABSOLUTE = 28800; // 8h hard cap from login
    private const SESSION_IDLE = 1800;      // 30m of inactivity before logout
    private const TS_LOGIN = 'monster_login';
    private const TS_LAST = 'monster_last';
    private const CRED_STAMP = 'monster_cred';

    public function __construct(private Storage $storage) {}

    /**
     * Ensure backwards compatibility: if a legacy single-owner account exists
     * under settings but no users collection, migrate it as the admin.
     */
    private function migrateLegacy(): void
    {
        $users = $this->storage->getList(self::USERS_KEY);
        if ($users !== []) {
            return;
        }
        $legacyUser = $this->storage->getSetting('user');
        $legacyHash = $this->storage->getSetting('password_hash');
        if (is_string($legacyUser) && $legacyUser !== '' && is_string($legacyHash)) {
            $this->storage->put(self::USERS_KEY, [
                'id' => strtolower($legacyUser),
                'username' => strtolower($legacyUser),
                'password_hash' => $legacyHash,
                'role' => self::ROLE_ADMIN,
                'createdAt' => time(),
            ]);
            // Drop the now-redundant legacy keys.
            $this->storage->setSetting('user', null);
            $this->storage->setSetting('password_hash', null);
        }
    }

    /** @return list<array<string, mixed>> */
    public function users(): array
    {
        $this->migrateLegacy();
        return $this->storage->getList(self::USERS_KEY);
    }

    /** @return array<string, mixed>|null */
    public function findUser(string $username): ?array
    {
        $this->migrateLegacy();
        $username = strtolower(trim($username));
        foreach ($this->users() as $u) {
            $stored = strtolower(($u['username'] ?? ''));
            if ($stored !== '' && hash_equals($stored, $username)) {
                return $u;
            }
        }
        return null;
    }

    /** Any user exists yet? */
    public function isConfigured(): bool
    {
        return $this->users() !== [];
    }

    /** Create a user. First user is always admin. */
    public function createUser(string $username, string $password, string $role = self::ROLE_MEMBER): void
    {
        $username = strtolower(trim($username));
        if ($username === '' || strlen($password) < 8) {
            throw new \InvalidArgumentException('Username required; password must be at least 8 characters.');
        }
        if ($this->findUser($username) !== null) {
            throw new \InvalidArgumentException('That username already exists.');
        }
        $isFirst = $this->users() === [];
        $this->storage->put(self::USERS_KEY, [
            'id' => $username,
            'username' => $username,
            'password_hash' => password_hash($password, self::ALGO, ['cost' => self::COST]),
            'role' => $isFirst ? self::ROLE_ADMIN : $role,
            'createdAt' => time(),
        ]);
    }

    /** Update a user's password (by username). */
    public function setPassword(string $username, string $password): void
    {
        $u = $this->findUser($username);
        if ($u === null) {
            throw new \InvalidArgumentException('No such user.');
        }
        $u['id'] = $u['username'] ?? $username;
        $u['password_hash'] = password_hash($password, self::ALGO, ['cost' => self::COST]);
        $this->storage->put(self::USERS_KEY, $u);
    }

    /**
     * Admin-initiated password reset for another user. Sets a new password and
     * clears any active login lock so the reset takes effect immediately.
     * @throws \InvalidArgumentException if the user does not exist or password too short.
     */
    public function adminResetPassword(string $username, string $password): void
    {
        if (strlen($password) < 8) {
            throw new \InvalidArgumentException('Password must be at least 8 characters.');
        }
        $this->setPassword($username, $password);
        // Clear any brute-force lock on this user so the freshly set password
        // isn't blocked by a stale lockout.
        $this->clearUserThrottle($username);
    }

    /** Change a user's role (admins only). Cannot demote the last remaining admin. */
    public function setRole(string $username, string $role): void
    {
        $u = $this->findUser($username);
        if ($u === null) {
            throw new \InvalidArgumentException('No such user.');
        }
        if (($u['role'] ?? '') === self::ROLE_ADMIN && $role !== self::ROLE_ADMIN) {
            $admins = array_filter($this->users(), static fn($x) => ($x['role'] ?? '') === self::ROLE_ADMIN);
            if (count($admins) <= 1) {
                throw new \InvalidArgumentException('Cannot remove the last admin.');
            }
        }
        $u['id'] = $u['username'] ?? $username;
        $u['role'] = $role;
        $this->storage->put(self::USERS_KEY, $u);
    }

    public function deleteUser(string $username): void
    {
        $u = $this->findUser($username);
        if ($u === null) {
            return;
        }
        if (($u['role'] ?? '') === self::ROLE_ADMIN) {
            $admins = array_filter($this->users(), static fn($x) => ($x['role'] ?? '') === self::ROLE_ADMIN);
            if (count($admins) <= 1) {
                throw new \InvalidArgumentException('Cannot delete the last admin.');
            }
        }
        $this->storage->delete(self::USERS_KEY, $username);
    }

    // ---- Brute-force protection (login rate limiting) ----
    //
    // Failures are counted in three buckets, each over a 15-minute window:
    //   byPair  this username from this IP: 5 failures lock it. A stranger
    //           guessing your password locks only themselves out, not you.
    //   byIp    any usernames from this IP: 20 failures lock the IP, so one
    //           address can't sweep through many usernames.
    //   byUser  this username from anywhere: 100 failures lock it. Only a
    //           guessing attack spread over many addresses reaches this.
    private const LIMITS = ['byPair' => 5, 'byIp' => 20, 'byUser' => 100];
    private const WINDOW = 900;         // failures older than 15 minutes are forgotten
    private const LOCK = 900;           // lockout duration: 15 minutes
    private const MAX_ENTRIES = 500;    // per bucket, so the stored list can't grow without end

    /** bcrypt hash (same cost as real ones) of a random string nobody knows:
     *  checked when the username doesn't exist, so a wrong username takes as
     *  long as a wrong password and response times don't reveal which
     *  usernames exist. */
    private const DUMMY_HASH = '$2y$13$U1AIfj4uZBDlZOtc96EUw.c56A9CR2tcEA0mYc45RncHH1jfJEmxK';

    /**
     * Best-effort client IP for the brute-force lockout.
     *
     * Caddy talks to PHP-FPM directly on the same host and passes the real client
     * address, with no other proxy in front, so REMOTE_ADDR is the trustworthy value. We deliberately do
     * NOT honor X-Forwarded-For here: a real client can spoof that header, which
     * would let an attacker rotate XFF each attempt and bypass the per-IP lockout.
     * If a trusted reverse proxy is ever added, restrict XFF to that proxy's
     * subnet instead of trusting it blindly.
     */
    private function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    /** @return array{byPair: string, byIp: string, byUser: string} bucket => key */
    private function throttleKeys(string $username): array
    {
        $username = strtolower(trim($username));
        $ip = $this->clientIp();
        return ['byPair' => $username . '|' . $ip, 'byIp' => $ip, 'byUser' => $username];
    }

    /**
     * The stored failure counters, with everything that no longer matters
     * dropped: entries whose lock is over and whose window has passed. Each
     * bucket also keeps at most MAX_ENTRIES (the most recent).
     */
    private function throttle(): array
    {
        $t = $this->storage->getSetting('throttle');
        $t = is_array($t) ? $t : [];
        $now = time();
        $out = [];
        foreach (array_keys(self::LIMITS) as $bucket) {
            $entries = is_array($t[$bucket] ?? null) ? $t[$bucket] : [];
            $entries = array_filter($entries, static fn($e): bool => is_array($e)
                && ((int) ($e['until'] ?? 0) > $now || $now - (int) ($e['window'] ?? 0) <= self::WINDOW));
            if (count($entries) > self::MAX_ENTRIES) {
                uasort($entries, static fn(array $a, array $b): int => ($b['window'] ?? 0) <=> ($a['window'] ?? 0));
                $entries = array_slice($entries, 0, self::MAX_ENTRIES, true);
            }
            $out[$bucket] = $entries;
        }
        return $out;
    }

    private function saveThrottle(array $t): void
    {
        $this->storage->setSetting('throttle', $t);
    }

    /**
     * The Unix time until which this username, from this IP, is locked out,
     * or null if it isn't.
     */
    public function isLocked(string $username): ?int
    {
        $t = $this->throttle();
        $now = time();
        $lockedUntil = null;
        foreach ($this->throttleKeys($username) as $bucket => $key) {
            $until = (int) ($t[$bucket][$key]['until'] ?? 0);
            if ($until > $now) {
                $lockedUntil = max($lockedUntil ?? 0, $until);
            }
        }
        return $lockedUntil;
    }

    private function registerFailure(string $username): void
    {
        $t = $this->throttle();
        $now = time();
        foreach ($this->throttleKeys($username) as $bucket => $key) {
            $entry = $t[$bucket][$key] ?? null;
            // A new entry, or one whose window has passed, starts counting now.
            if ($entry === null || ((int) ($entry['until'] ?? 0) <= $now && $now - (int) ($entry['window'] ?? 0) > self::WINDOW)) {
                $entry = ['count' => 0, 'window' => $now, 'until' => 0];
            }
            $entry['count'] = (int) $entry['count'] + 1;
            if ($entry['count'] >= self::LIMITS[$bucket]) {
                $entry['until'] = $now + self::LOCK;
            }
            $t[$bucket][$key] = $entry;
        }
        $this->saveThrottle($t);
    }

    /** A successful sign-in clears this username-and-IP pair only: the IP and
     *  username totals keep counting, so one valid login can't wipe them. */
    private function registerSuccess(string $username): void
    {
        $t = $this->throttle();
        $key = $this->throttleKeys($username)['byPair'];
        if (isset($t['byPair'][$key])) {
            unset($t['byPair'][$key]);
            $this->saveThrottle($t);
        }
    }

    /** Forget every failure recorded against a username (admin password reset). */
    private function clearUserThrottle(string $username): void
    {
        $username = strtolower(trim($username));
        $t = $this->throttle();
        unset($t['byUser'][$username]);
        foreach (array_keys($t['byPair']) as $key) {
            if (str_starts_with((string) $key, $username . '|')) {
                unset($t['byPair'][$key]);
            }
        }
        $this->saveThrottle($t);
    }

    /**
     * Whether $password is $username's password. Always does one bcrypt check,
     * against a dummy hash when the username doesn't exist, so it takes the
     * same time either way.
     */
    public function verify(string $username, string $password): bool
    {
        $u = $this->findUser($username);
        $ok = password_verify($password, (string) ($u['password_hash'] ?? self::DUMMY_HASH));
        return $u !== null && $ok;
    }

    /**
     * Check a password with the login lockout: refused while locked, and a
     * wrong one counts as a failed attempt. For confirming a password outside
     * the login form (changing it), so that form can't be used to guess it.
     *
     * @return bool|int true if right, false if wrong, or the time the lock ends
     */
    public function checkPassword(string $username, string $password): bool|int
    {
        $locked = $this->isLocked($username);
        if ($locked !== null) {
            return $locked;
        }
        if (!$this->verify($username, $password)) {
            $this->registerFailure($username);
            return false;
        }
        return true;
    }

    public function isAdmin(string $username): bool
    {
        $u = $this->findUser($username);
        return $u !== null && ($u['role'] ?? '') === self::ROLE_ADMIN;
    }

    public function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            // Hardened cookie defaults for a login-protected app.
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
    }

    public function login(string $username, string $password): bool
    {
        $username = strtolower(trim($username));
        // Refused while locked out; a wrong password counts as a failure.
        if ($this->checkPassword($username, $password) !== true) {
            return false;
        }
        $this->registerSuccess($username);
        $this->startSession();
        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = $username;
        $_SESSION[self::TS_LOGIN] = time();
        $_SESSION[self::TS_LAST] = time();
        $_SESSION[self::CRED_STAMP] = self::credentialStamp($this->findUser($username) ?? []);
        $_SESSION['csrf'] = bin2hex(random_bytes(24)); // rotate token on login
        return true;
    }

    /**
     * Fingerprint of a user's current password hash. Stored in the session at
     * login and re-checked on every request, so changing or resetting a password
     * ends every other session of that user. Never exposes the hash itself.
     * @param array<string, mixed> $user
     */
    private static function credentialStamp(array $user): string
    {
        return hash('sha256', 'monster-session|' . (string) ($user['password_hash'] ?? ''));
    }

    /**
     * Re-stamp the current session after the signed-in user changes their own
     * password, so that change does not log *this* session out (other sessions
     * of the same user are still invalidated).
     */
    public function refreshCredentialStamp(): void
    {
        $this->startSession();
        $u = isset($_SESSION[self::SESSION_KEY]) ? $this->findUser((string) $_SESSION[self::SESSION_KEY]) : null;
        if ($u !== null) {
            session_regenerate_id(true);
            $_SESSION[self::CRED_STAMP] = self::credentialStamp($u);
        }
    }

    public function logout(): void
    {
        $this->startSession();
        unset($_SESSION[self::SESSION_KEY]);
        session_destroy();
    }

    public function check(): bool
    {
        $this->startSession();
        if (!isset($_SESSION[self::SESSION_KEY])) {
            return false;
        }
        $now = time();
        $login = (int) ($_SESSION[self::TS_LOGIN] ?? 0);
        $last = (int) ($_SESSION[self::TS_LAST] ?? 0);
        // Either the absolute cap (since login) or the idle window (since last
        // activity) has elapsed -> expire the session and force re-auth.
        if (($login > 0 && $now - $login > self::SESSION_ABSOLUTE)
            || ($last > 0 && $now - $last > self::SESSION_IDLE)) {
            unset($_SESSION[self::SESSION_KEY], $_SESSION[self::TS_LOGIN], $_SESSION[self::TS_LAST], $_SESSION[self::CRED_STAMP]);
            return false;
        }
        // The account must still exist and its password must not have changed
        // since this session logged in. Deleting a user or resetting their
        // password therefore ends their sessions immediately.
        $u = $this->findUser((string) $_SESSION[self::SESSION_KEY]);
        $stamp = $_SESSION[self::CRED_STAMP] ?? null;
        if ($u === null || !is_string($stamp) || !hash_equals(self::credentialStamp($u), $stamp)) {
            unset($_SESSION[self::SESSION_KEY], $_SESSION[self::TS_LOGIN], $_SESSION[self::TS_LAST], $_SESSION[self::CRED_STAMP]);
            return false;
        }
        // Sliding idle window: bump "last activity" on each authenticated request.
        $_SESSION[self::TS_LAST] = $now;
        return true;
    }

    public function user(): ?string
    {
        $this->startSession();
        return $_SESSION[self::SESSION_KEY] ?? null;
    }
}
