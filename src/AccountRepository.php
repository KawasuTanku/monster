<?php

declare(strict_types=1);

namespace Monster;

/**
 * Read/write layer for money accounts, backed by Storage.
 */
final class AccountRepository
{
    private const KEY = 'accounts';

    /** Cache of all() for the lifetime of this request. */
    private ?array $allCache = null;

    public function __construct(private Storage $storage) {}

    /** @return list<Account> All accounts, archived included, in display order. */
    public function all(): array
    {
        if ($this->allCache !== null) {
            return $this->allCache;
        }
        $out = [];
        foreach ($this->storage->getList(self::KEY) as $row) {
            $out[] = Account::fromArray($row);
        }
        usort($out, static fn(Account $a, Account $b): int =>
            $a->sortOrder <=> $b->sortOrder ?: strcasecmp($a->name, $b->name));
        $this->allCache = $out;
        return $out;
    }

    /** @return list<Account> Accounts that can receive new entries. */
    public function active(): array
    {
        return array_values(array_filter($this->all(), static fn(Account $a): bool => !$a->archived));
    }

    /** @return array<string, Account> id => account, archived included. */
    public function map(): array
    {
        $out = [];
        foreach ($this->all() as $a) {
            $out[$a->id] = $a;
        }
        return $out;
    }

    public function find(string $id): ?Account
    {
        if ($id === '') {
            return null;
        }
        $row = $this->storage->find(self::KEY, $id);
        return $row === null ? null : Account::fromArray($row);
    }

    /** An active account by id, or null (used to validate submitted form values). */
    public function findActive(string $id): ?Account
    {
        $a = $this->find($id);
        return $a !== null && !$a->archived ? $a : null;
    }

    public function save(Account $a): void
    {
        $this->storage->put(self::KEY, $a->toArray());
        $this->allCache = null;
    }

    public function delete(string $id): bool
    {
        $ok = $this->storage->delete(self::KEY, $id);
        if ($ok) {
            $this->allCache = null;
        }
        return $ok;
    }

    /** Next sortOrder value, so a new account goes to the end of the list. */
    public function nextSortOrder(): int
    {
        $max = 0;
        foreach ($this->all() as $a) {
            $max = max($max, $a->sortOrder);
        }
        return $max + 1;
    }

    public function clearCache(): void
    {
        $this->allCache = null;
    }
}
