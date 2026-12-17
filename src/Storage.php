<?php

declare(strict_types=1);

namespace Monster;

/**
 * SQLite-backed storage for Monster.
 *
 * This class is the ONLY thing that knows data lives on disk, so the rest of the
 * app is insulated from the storage format. It exposes the same collection-style
 * API the app was written against (getList/find/put/delete over collections, plus
 * a settings namespace), implemented on top of a single SQLite file.
 *
 * Why SQLite instead of the old JSON file: PHP ships pdo_sqlite (on the
 * current PHP-FPM 8.3 host and on FrankenPHP alike), so a real database is
 * available without extra setup. SQLite gives us transactional writes, real
 * aggregation, and JOINs that the JSON layer used to fake in PHP.
 *
 * Migration: if a legacy db.json exists next to the target sqlite file, it is
 * imported automatically on first construction (idempotent — a filled DB is
 * never re-imported).
 */
final class Storage
{
    private \PDO $pdo;
    private string $file;

    public function __construct(string $file)
    {
        $this->file = $file;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0o750, true);
        }
        // The database holds password hashes and the API token: owner-only (0600).
        // A new file is created empty and locked down BEFORE SQLite opens it, and
        // an existing file with looser permissions is tightened. SQLite gives its
        // -wal/-shm side files the same mode as the main file. (umask() is avoided:
        // it is process-wide and unsafe in threaded SAPIs.)
        if (!is_file($file)) {
            @touch($file);
        }
        if (is_file($file) && (fileperms($file) & 0o077) !== 0) {
            @chmod($file, 0o600);
        }
        $this->pdo = new \PDO('sqlite:' . $file);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        // busy_timeout makes SQLite *wait* under contention instead of immediately
        // throwing "database is locked" — essential when multiple FrankenPHP worker
        // processes open the same file concurrently (worker mode) or when a backup/
        // restore holds a write lock. 5s is plenty for this app's tiny transactions.
        $this->pdo->exec('PRAGMA busy_timeout=5000');
        // WAL allows concurrent readers + a single writer and survives crashes.
        // Applying it at boot can race when several worker processes start at once
        // (each grabbing a write lock on the same file), so retry a few times with a
        // short backoff instead of failing hard. If it truly can't be applied we
        // proceed anyway — the app still works in the default rollback journal mode.
        $applied = false;
        for ($i = 0; $i < 10 && !$applied; $i++) {
            try {
                $this->pdo->exec('PRAGMA journal_mode=WAL');
                $applied = true;
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'database is locked')) {
                    usleep(50_000); // 50ms
                    continue;
                }
                throw $e;
            }
        }
        $this->ensureSchema();
    }

    /** Path to the backing file (used by Backup and to report storage location). */
    public function path(): string
    {
        return $this->file;
    }

    private bool $inTransaction = false;

    /**
     * Run $fn as one unit: every write it makes is saved, or none is. Used
     * where one action writes several rows (a sale's lines and their stock),
     * so a failure partway through cannot leave half of it recorded. Nested
     * calls join the outer unit. BEGIN IMMEDIATE takes the write lock up
     * front, so another writer makes this wait (busy_timeout) instead of
     * failing when it later turns from reading to writing.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->inTransaction) {
            return $fn();
        }
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->inTransaction = true;
        try {
            $result = $fn();
            $this->pdo->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // Already rolled back by SQLite; report the original error.
            }
            throw $e;
        } finally {
            $this->inTransaction = false;
        }
    }

    /** Expose the underlying PDO for the repositories' SQL queries. */
    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    private function ensureSchema(): void
    {
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS transactions (
    id          TEXT PRIMARY KEY,
    type        TEXT NOT NULL,
    amount      REAL NOT NULL,
    category    TEXT NOT NULL DEFAULT '',
    note        TEXT NOT NULL DEFAULT '',
    date        TEXT NOT NULL,
    createdAt   INTEGER NOT NULL,
    itemId      TEXT NOT NULL DEFAULT '',
    qty         REAL NOT NULL DEFAULT 1,
    customerId  TEXT NOT NULL DEFAULT ''
);
CREATE TABLE IF NOT EXISTS inventory (
    id          TEXT PRIMARY KEY,
    sku         TEXT NOT NULL DEFAULT '',
    name        TEXT NOT NULL DEFAULT '',
    variant     TEXT NOT NULL DEFAULT '',
    qtyOnHand   INTEGER NOT NULL DEFAULT 0,
    unitCost    REAL NOT NULL DEFAULT 0,
    unitPrice   REAL NOT NULL DEFAULT 0,
    reorderAt   INTEGER NOT NULL DEFAULT 0,
    discontinued INTEGER NOT NULL DEFAULT 0,
    supplier    TEXT NOT NULL DEFAULT '',
    createdAt   INTEGER NOT NULL DEFAULT 0,
    updatedAt   INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS users (
    id           TEXT PRIMARY KEY,
    username     TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    role         TEXT NOT NULL,
    createdAt    INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS settings (
    key   TEXT PRIMARY KEY,
    value TEXT
);
CREATE TABLE IF NOT EXISTS customers (
    id          TEXT PRIMARY KEY,
    name        TEXT NOT NULL DEFAULT '',
    note        TEXT NOT NULL DEFAULT '',
    createdAt   INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS tab_payments (
    id          TEXT PRIMARY KEY,
    customerId  TEXT NOT NULL DEFAULT '',
    amount      REAL NOT NULL DEFAULT 0,
    date        TEXT NOT NULL,
    note        TEXT NOT NULL DEFAULT '',
    createdAt   INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS accounts (
    id             TEXT PRIMARY KEY,
    name           TEXT NOT NULL DEFAULT '',
    kind           TEXT NOT NULL DEFAULT 'cash',
    openingBalance REAL NOT NULL DEFAULT 0,
    openingDate    TEXT NOT NULL DEFAULT '',
    archived       INTEGER NOT NULL DEFAULT 0,
    sortOrder      INTEGER NOT NULL DEFAULT 0,
    createdAt      INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE IF NOT EXISTS cash_entries (
    id          TEXT PRIMARY KEY,
    kind        TEXT NOT NULL,
    accountId   TEXT NOT NULL DEFAULT '',
    toAccountId TEXT NOT NULL DEFAULT '',
    amount      REAL NOT NULL DEFAULT 0,
    counted     REAL,
    date        TEXT NOT NULL,
    note        TEXT NOT NULL DEFAULT '',
    createdAt   INTEGER NOT NULL DEFAULT 0
);
SQL);

        // Idempotent migrations for columns added after the first release.
        $this->addColumnIfMissing('transactions', 'customerId', "TEXT NOT NULL DEFAULT ''");
        $this->addColumnIfMissing('inventory', 'discontinued', 'INTEGER NOT NULL DEFAULT 0');
        // Money accounts: existing rows get '' (no account), so entries recorded
        // before accounts existed never change an account's balance.
        $this->addColumnIfMissing('transactions', 'accountId', "TEXT NOT NULL DEFAULT ''");
        $this->addColumnIfMissing('tab_payments', 'accountId', "TEXT NOT NULL DEFAULT ''");
        // Cost per unit of a linked sale when it was made. Existing sales take
        // the item's cost today, which is what the Report already showed for
        // them, so nothing moves on upgrade and later restocks no longer do.
        if ($this->addColumnIfMissing('transactions', 'unitCost', 'REAL')) {
            $this->pdo->exec("UPDATE transactions SET unitCost = (SELECT unitCost FROM inventory WHERE inventory.id = transactions.itemId)
                WHERE type = 'sale' AND itemId <> ''");
        }

        // Import a legacy JSON store if present and the DB is empty.
        $legacyJson = dirname($this->file) . '/db.json';
        if (is_file($legacyJson) && $this->isEmpty()) {
            $this->importLegacyJson($legacyJson);
        }

        $this->seedDefaultAccounts();
    }

    /** Add a column unless it exists. Returns whether it was added. */
    private function addColumnIfMissing(string $table, string $column, string $definition): bool
    {
        foreach ($this->pdo->query("PRAGMA table_info($table)")->fetchAll() as $col) {
            if ($col['name'] === $column) {
                return false;
            }
        }
        $this->pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
        return true;
    }

    /**
     * Give a store with no money accounts the three the business uses. They
     * start at a zero opening balance; the owner sets the real amounts on the
     * Cash page. Runs again only if every account is gone.
     */
    private function seedDefaultAccounts(): void
    {
        if ((int) $this->pdo->query('SELECT COUNT(*) FROM accounts')->fetchColumn() > 0) {
            return;
        }
        $stmt = $this->pdo->prepare('INSERT INTO accounts (id, name, kind, openingBalance, openingDate, archived, sortOrder, createdAt)
            VALUES (?, ?, ?, 0, \'\', 0, ?, ?)');
        $defaults = [['acct_cashbox', 'Cash box', 'cash'], ['acct_bank', 'Bank', 'bank'], ['acct_venmo', 'Venmo', 'app']];
        foreach ($defaults as $i => [$id, $name, $kind]) {
            $stmt->execute([$id, $name, $kind, $i + 1, time()]);
        }
    }

    /** Backup file format marker and version written by exportDump(). */
    public const DUMP_FORMAT = 'monster-backup';
    public const DUMP_VERSION = 3;

    /**
     * Settings that are business data and travel with a backup. Everything else
     * (apiToken, login throttle state, legacy credentials) is deliberately left
     * out of backups and never overwritten by a restore. This is an allowlist so
     * a newly added sensitive setting is excluded by default.
     */
    public const BACKUP_SETTINGS = ['categories', 'stockCategory', 'safetyDays', 'coverageDays', 'lookbackDays'];

    /**
     * Serialize the business data as a plain array. Used by Backup to produce
     * portable, human-readable snapshots.
     *
     * Accounts are intentionally NOT included: no users, password hashes, API
     * token, or throttle state ever land in a backup file. After a total loss,
     * create an admin with /setup or bin/create-admin.php, then restore.
     * @return array<string, mixed>
     */
    public function exportDump(): array
    {
        $settings = [];
        foreach (self::BACKUP_SETTINGS as $key) {
            $value = $this->getSetting($key);
            if ($value !== null) {
                $settings[$key] = $value;
            }
        }
        return [
            'format' => self::DUMP_FORMAT,
            'version' => self::DUMP_VERSION,
            'transactions' => $this->getList('transactions'),
            'inventory' => $this->getList('inventory'),
            'settings' => $settings,
            'customers' => $this->getList('customers'),
            'tab_payments' => $this->getList('tab_payments'),
            'accounts' => $this->getList('accounts'),
            'cash_entries' => $this->getList('cash_entries'),
        ];
    }

    /**
     * Replace the business data with the given dump. Runs in a single
     * transaction so a half-written restore can never leave the store corrupted.
     *
     * Users and non-business settings (API token, throttle) are never touched,
     * so restoring cannot lock anyone out. Older full backups that still carry
     * a `users` list or an apiToken are accepted, but those parts are ignored.
     *
     * A backup from before money accounts existed (no `accounts` key) keeps the
     * current accounts and their opening balances, and clears cash entries,
     * which are newer than anything in that backup.
     * @param array<string, mixed> $dump
     */
    public function loadDump(array $dump): void
    {
        $txCols = self::TX_COLS;
        $invCols = ['id', 'sku', 'name', 'variant', 'qtyOnHand', 'unitCost', 'unitPrice', 'reorderAt', 'discontinued', 'supplier', 'createdAt', 'updatedAt'];
        $custCols = ['id', 'name', 'note', 'createdAt'];
        $payCols = self::PAY_COLS;
        $hasAccounts = is_array($dump['accounts'] ?? null);

        $settings = is_array($dump['settings'] ?? null) ? $dump['settings'] : [];

        $this->pdo->exec('BEGIN');
        try {
            $this->pdo->exec('DELETE FROM transactions');
            $this->pdo->exec('DELETE FROM inventory');
            $this->pdo->exec('DELETE FROM customers');
            $this->pdo->exec('DELETE FROM tab_payments');
            $this->insertRows('transactions', $txCols, $dump['transactions'] ?? []);
            $this->insertRows('inventory', $invCols, $dump['inventory'] ?? []);
            $this->insertRows('customers', $custCols, $dump['customers'] ?? []);
            $this->insertRows('tab_payments', $payCols, $dump['tab_payments'] ?? []);
            $this->pdo->exec('DELETE FROM cash_entries');
            if ($hasAccounts) {
                $this->pdo->exec('DELETE FROM accounts');
                $this->insertRows('accounts', self::ACCOUNT_COLS, $dump['accounts']);
            }
            $this->insertRows('cash_entries', self::CASH_COLS, $dump['cash_entries'] ?? []);
            $del = $this->pdo->prepare('DELETE FROM settings WHERE key = ?');
            foreach (self::BACKUP_SETTINGS as $key) {
                if (array_key_exists($key, $settings)) {
                    $this->setSetting($key, $settings[$key]);
                } else {
                    $del->execute([$key]); // back to the built-in default
                }
            }
            $this->pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $this->pdo->exec('ROLLBACK');
            throw $e;
        }
        $this->seedDefaultAccounts();
    }

    private const TX_COLS = ['id', 'type', 'amount', 'category', 'note', 'date', 'createdAt', 'itemId', 'qty', 'customerId', 'accountId', 'unitCost'];
    private const PAY_COLS = ['id', 'customerId', 'amount', 'date', 'note', 'createdAt', 'accountId'];
    private const ACCOUNT_COLS = ['id', 'name', 'kind', 'openingBalance', 'openingDate', 'archived', 'sortOrder', 'createdAt'];
    private const CASH_COLS = ['id', 'kind', 'accountId', 'toAccountId', 'amount', 'counted', 'date', 'note', 'createdAt'];

    private function isEmpty(): bool
    {
        $count = (int) $this->pdo->query(
            'SELECT (SELECT COUNT(*) FROM transactions) + (SELECT COUNT(*) FROM inventory) + (SELECT COUNT(*) FROM users) + (SELECT COUNT(*) FROM settings) + (SELECT COUNT(*) FROM customers) + (SELECT COUNT(*) FROM tab_payments)'
        )->fetchColumn();
        return $count === 0;
    }

    /**
     * Import a db.json written by the old JSON Storage format.
     * Collections (transactions/inventory/users) become rows; top-level
     * `settings` keys (user / password_hash / throttle) become settings rows.
     */
    private function importLegacyJson(string $legacyJson): void
    {
        $raw = file_get_contents($legacyJson);
        if ($raw === false) {
            return;
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        if (!is_array($data)) {
            return;
        }

        $txCols = self::TX_COLS;
        $invCols = ['id', 'sku', 'name', 'variant', 'qtyOnHand', 'unitCost', 'unitPrice', 'reorderAt', 'discontinued', 'supplier', 'createdAt', 'updatedAt'];
        $userCols = ['id', 'username', 'password_hash', 'role', 'createdAt'];
        $custCols = ['id', 'name', 'note', 'createdAt'];
        $payCols = self::PAY_COLS;

        $this->insertRows('transactions', $txCols, $data['transactions'] ?? []);
        $this->insertRows('inventory', $invCols, $data['inventory'] ?? []);
        $this->insertRows('users', $userCols, $data['users'] ?? []);
        $this->insertRows('customers', $custCols, $data['customers'] ?? []);
        $this->insertRows('tab_payments', $payCols, $data['tab_payments'] ?? []);

        foreach (($data['settings'] ?? []) as $k => $v) {
            $this->setSetting((string) $k, $v);
        }

        // Rename the consumed JSON so a re-run never double-imports it.
        @rename($legacyJson, $legacyJson . '.imported');
    }

    /**
     * @param list<string> $cols
     * @param mixed $rows
     */
    private function insertRows(string $table, array $cols, $rows): void
    {
        if (!is_array($rows) || $rows === []) {
            return;
        }
        // Only the columns a row actually carries are written, so a row from an
        // older backup that lacks a newer column (e.g. accountId) gets the
        // column's default instead of a NULL that NOT NULL would reject.
        $stmts = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $present = array_values(array_filter($cols, static fn(string $c): bool => array_key_exists($c, $row) && $row[$c] !== null));
            if ($present === []) {
                continue;
            }
            $sig = implode(',', $present);
            if (!isset($stmts[$sig])) {
                $placeholders = implode(', ', array_fill(0, count($present), '?'));
                $stmts[$sig] = $this->pdo->prepare("INSERT OR REPLACE INTO $table ($sig) VALUES ($placeholders)");
            }
            $stmts[$sig]->execute(array_map(static fn(string $c) => $row[$c], $present));
        }
    }

    /**
     * Read a collection by key (e.g. "transactions"). Always returns a list.
     * @return list<array<string, mixed>>
     */
    public function getList(string $key): array
    {
        $table = $this->tableFor($key);
        $rows = $this->pdo->query("SELECT * FROM $table ORDER BY rowid")->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->normalize($row);
        }
        return $out;
    }

    /**
     * Read a single record by id within a collection.
     * @return array<string, mixed>|null
     */
    public function find(string $key, string $id): ?array
    {
        $table = $this->tableFor($key);
        $stmt = $this->pdo->prepare("SELECT * FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->normalize($row);
    }

    /**
     * Insert or update a record by id. The full row is (re)written so columns
     * not present in the record keep their previous value rather than nulling —
     * matching the JSON put() contract where the whole record is replaced.
     * @param array<string, mixed> $record Must contain an "id" key.
     */
    public function put(string $key, array $record): void
    {
        if (!isset($record['id'])) {
            throw new \InvalidArgumentException('Record must contain an "id" key');
        }
        $table = $this->tableFor($key);
        $existing = $this->find($key, (string) $record['id']) ?? [];
        $merged = array_merge($existing, $record);

        $cols = array_keys($merged);
        $colList = implode(', ', $cols);
        $placeholderList = implode(', ', array_fill(0, count($cols), '?'));
        $updateList = implode(', ', array_map(static fn($c) => "$c = excluded.$c", $cols));
        $sql = "INSERT INTO $table ($colList) VALUES ($placeholderList)
                ON CONFLICT(id) DO UPDATE SET $updateList";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($merged));
    }

    /**
     * Delete a record by id. Returns true if something was removed.
     */
    public function delete(string $key, string $id): bool
    {
        $table = $this->tableFor($key);
        $stmt = $this->pdo->prepare("DELETE FROM $table WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Delete every record in a collection (used by bulk reset). A single
     * statement, not one DELETE per row.
     */
    public function deleteAll(string $key): void
    {
        $table = $this->tableFor($key);
        $this->pdo->exec("DELETE FROM $table");
    }

    /** Read a scalar setting (stored JSON-encoded so any type round-trips). */
    public function getSetting(string $key, mixed $default = null): mixed
    {
        $stmt = $this->pdo->prepare('SELECT value FROM settings WHERE key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        if ($row === false || $row['value'] === null) {
            return $default;
        }
        return json_decode($row['value'], true);
    }

    /** Write a scalar setting. */
    public function setSetting(string $key, mixed $value): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO settings (key, value) VALUES (?, ?)
            ON CONFLICT(key) DO UPDATE SET value = excluded.value');
        $stmt->execute([$key, json_encode($value)]);
    }

    /** Map a collection key to its SQLite table. */
    private function tableFor(string $key): string
    {
        return match ($key) {
            'transactions', 'inventory', 'users', 'customers', 'tab_payments', 'accounts', 'cash_entries' => $key,
            default => throw new \InvalidArgumentException("Unknown collection: $key"),
        };
    }

    /** Cast SQLite numeric columns back to the int/float the app expects. */
    private function normalize(array $row): array
    {
        foreach (['amount', 'unitCost', 'unitPrice', 'qty', 'openingBalance', 'counted'] as $f) {
            if (isset($row[$f]) && is_numeric($row[$f])) {
                $row[$f] = (float) $row[$f];
            }
        }
        foreach (['createdAt', 'updatedAt', 'qtyOnHand', 'reorderAt', 'archived', 'sortOrder'] as $i) {
            if (isset($row[$i]) && is_numeric($row[$i])) {
                $row[$i] = (int) $row[$i];
            }
        }
        return $row;
    }
}
