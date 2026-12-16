<?php

declare(strict_types=1);

namespace Monster;

/**
 * Read/write layer for cash entries (transfers, owner money, counts).
 */
final class CashEntryRepository
{
    private const KEY = 'cash_entries';

    /** Cache of all() for the lifetime of this request. */
    private ?array $allCache = null;

    public function __construct(private Storage $storage) {}

    /** @return list<CashEntry> Newest first by date, then by creation time. */
    public function all(): array
    {
        if ($this->allCache !== null) {
            return $this->allCache;
        }
        $out = [];
        foreach ($this->storage->getList(self::KEY) as $row) {
            $out[] = CashEntry::fromArray($row);
        }
        usort($out, static fn(CashEntry $a, CashEntry $b): int =>
            $b->date <=> $a->date ?: $b->createdAt <=> $a->createdAt);
        $this->allCache = $out;
        return $out;
    }

    public function find(string $id): ?CashEntry
    {
        $row = $this->storage->find(self::KEY, $id);
        return $row === null ? null : CashEntry::fromArray($row);
    }

    public function save(CashEntry $c): void
    {
        $this->storage->put(self::KEY, $c->toArray());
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

    public function clearCache(): void
    {
        $this->allCache = null;
    }
}
