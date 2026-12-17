<?php

declare(strict_types=1);

namespace Monster;

/**
 * The list of transaction categories, and the bulk changes to it.
 *
 * A category is a plain label on each transaction. The saved list (setting
 * `categories`, backed up with the business data) holds the categories the
 * pickers offer, including ones not used yet. The full list is the saved one
 * plus any label still used on a transaction, so nothing in use is ever hidden.
 * Until the list is first saved, the six original suggestions stand in for it.
 */
final class Categories
{
    public const SETTING = 'categories';
    /** Setting: the category restocks are filed under. Follows renames. */
    public const STOCK_SETTING = 'stockCategory';
    public const STOCK_DEFAULT = 'Stock';
    public const DEFAULTS = ['Event', 'Fees', 'Retail', 'Shipping', 'Stock', 'Supplies'];
    public const MAX_LENGTH = 60;

    public function __construct(private Storage $storage, private TransactionRepository $txns) {}

    /**
     * The category stock purchases are filed under: what the Restock button
     * uses and what a linked expense suggests. "Stock" unless renamed.
     */
    public function stockCategory(): string
    {
        $v = $this->storage->getSetting(self::STOCK_SETTING);
        $v = is_string($v) ? self::clean($v) : '';
        return $v !== '' ? $v : self::STOCK_DEFAULT;
    }

    /** Trimmed, single-spaced, at most MAX_LENGTH characters. */
    public static function clean(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        return mb_substr($name, 0, self::MAX_LENGTH);
    }

    /** @return list<string> */
    public function saved(): array
    {
        $list = $this->storage->getSetting(self::SETTING);
        if (!is_array($list)) {
            return self::DEFAULTS;
        }
        return array_values(array_filter(array_map(static fn($v): string => self::clean((string) $v), $list), static fn(string $v): bool => $v !== ''));
    }

    /** Saved and used categories, sorted case-insensitively. @return list<string> */
    public function all(): array
    {
        $out = [];
        foreach (array_merge($this->saved(), $this->txns->categories()) as $c) {
            $out[$c] = true;
        }
        $out = array_keys($out);
        usort($out, static fn(string $a, string $b): int => strcasecmp($a, $b) ?: strcmp($a, $b));
        return array_map('strval', $out);
    }

    /**
     * How each category is used: transaction count and totals.
     * @return array<string, array{count: int, sales: float, expenses: float}>
     */
    public function usage(): array
    {
        $out = [];
        foreach ($this->all() as $c) {
            $out[$c] = ['count' => 0, 'sales' => 0.0, 'expenses' => 0.0];
        }
        foreach ($this->txns->all() as $t) {
            if ($t->category === '') {
                continue;
            }
            $out[$t->category] ??= ['count' => 0, 'sales' => 0.0, 'expenses' => 0.0];
            $out[$t->category]['count']++;
            $out[$t->category][$t->type === Transaction::TYPE_EXPENSE ? 'expenses' : 'sales'] += $t->amount;
        }
        return $out;
    }

    /**
     * The existing category matching $name ignoring case, or null. Lets "retail"
     * typed on a sale land in "Retail" instead of starting a near-duplicate.
     */
    public function match(string $name): ?string
    {
        $name = self::clean($name);
        foreach ($this->all() as $c) {
            if (strcasecmp($c, $name) === 0) {
                return $c;
            }
        }
        return null;
    }

    /**
     * Make sure a category is on the saved list and return its name as stored
     * (an existing spelling wins over a different case). '' stays ''.
     */
    public function ensure(string $name): string
    {
        $name = self::clean($name);
        if ($name === '') {
            return '';
        }
        $existing = $this->match($name) ?? $name;
        $saved = $this->saved();
        if (!in_array($existing, $saved, true)) {
            $saved[] = $existing;
            $this->save($saved);
        }
        return $existing;
    }

    /**
     * Rename $from to $to on every transaction and in the list. If $to already
     * exists the two are merged. Returns the number of transactions changed.
     */
    public function rename(string $from, string $to): int
    {
        // Transactions, the Stock setting and the list change together.
        return $this->storage->transaction(fn(): int => $this->doRename($from, $to));
    }

    private function doRename(string $from, string $to): int
    {
        $to = self::clean($to);
        if ($to === '' || $from === $to) {
            return 0;
        }
        // Merge into an existing spelling, unless this is a case-only rename of $from itself.
        $existing = $this->match($to);
        if ($existing !== null && strcasecmp($existing, $from) !== 0) {
            $to = $existing;
        }
        $n = $this->txns->renameCategory($from, $to);
        if ($from === $this->stockCategory()) {
            $this->storage->setSetting(self::STOCK_SETTING, $to); // restocks follow the rename
        }
        $saved = array_values(array_filter($this->saved(), static fn(string $c): bool => $c !== $from));
        if (!in_array($to, $saved, true)) {
            $saved[] = $to;
        }
        $this->save($saved);
        return $n;
    }

    /**
     * Take a category off the list. Transactions using it move to $moveTo,
     * which is required when any do. Returns the number of transactions moved.
     * @throws \InvalidArgumentException when it is in use and $moveTo is empty or itself.
     */
    public function remove(string $name, string $moveTo = ''): int
    {
        return $this->storage->transaction(fn(): int => $this->doRemove($name, $moveTo));
    }

    private function doRemove(string $name, string $moveTo): int
    {
        $used = ($this->usage()[$name]['count'] ?? 0) > 0;
        $moveTo = self::clean($moveTo);
        $n = 0;
        if ($used) {
            if ($moveTo === '' || $moveTo === $name) {
                throw new \InvalidArgumentException('"' . $name . '" is used by transactions: pick a category to move them to.');
            }
            $moveTo = $this->ensure($moveTo);
            $n = $this->txns->renameCategory($name, $moveTo);
            if ($name === $this->stockCategory()) {
                $this->storage->setSetting(self::STOCK_SETTING, $moveTo);
            }
        }
        $this->save(array_values(array_filter($this->saved(), static fn(string $c): bool => $c !== $name)));
        return $n;
    }

    /** @param list<string> $list */
    private function save(array $list): void
    {
        $list = array_values(array_unique($list));
        usort($list, static fn(string $a, string $b): int => strcasecmp($a, $b) ?: strcmp($a, $b));
        $this->storage->setSetting(self::SETTING, $list);
    }
}
