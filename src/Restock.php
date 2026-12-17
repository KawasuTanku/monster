<?php

declare(strict_types=1);

namespace Monster;

/**
 * Reorder planning: the restock settings (safety, coverage and look-back days)
 * and which items need reordering, in one place for the dashboard, inventory,
 * settings and API.
 */
final class Restock
{
    public const DEFAULTS = ['safetyDays' => 7, 'coverageDays' => 30, 'lookbackDays' => 30];

    public function __construct(
        private Storage $storage,
        private InventoryRepository $inv,
        private TransactionRepository $txns,
    ) {}

    /** @return array{safetyDays: int, coverageDays: int, lookbackDays: int} */
    public function settings(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $out[$key] = max(1, (int) ($this->storage->getSetting($key) ?? $default));
        }
        /** @var array{safetyDays: int, coverageDays: int, lookbackDays: int} $out */
        return $out;
    }

    public function save(int $safetyDays, int $coverageDays, int $lookbackDays): void
    {
        $this->storage->setSetting('safetyDays', max(1, $safetyDays));
        $this->storage->setSetting('coverageDays', max(1, $coverageDays));
        $this->storage->setSetting('lookbackDays', max(1, $lookbackDays));
    }

    /**
     * Units sold per item id over the look-back window: the last lookbackDays
     * days by sale date, today included. Sales dated in the future are not
     * counted. @return array<string, int>
     */
    public function unitsSold(?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $from = (new \DateTimeImmutable($today))->modify('-' . ($this->settings()['lookbackDays'] - 1) . ' days')->format('Y-m-d');
        $sold = $this->txns->unitsSoldBetween($from, $today);
        $out = [];
        foreach ($this->inv->all() as $item) {
            $out[$item->id] = $sold[$item->id] ?? 0;
        }
        return $out;
    }

    /** Whether an item (not discontinued) is at or below its reorder point. */
    public function needsReorder(InventoryItem $item, int $unitsSold): bool
    {
        $s = $this->settings();
        return !$item->discontinued && $item->needsReorder($unitsSold, $s['lookbackDays'], $s['safetyDays']);
    }

    /** How many to order: the manual reorder quantity, else the velocity suggestion. */
    public function orderQty(InventoryItem $item, int $unitsSold): int
    {
        if ($item->reorderAt > 0) {
            return $item->reorderQty();
        }
        $s = $this->settings();
        return $item->suggestedRestockQty($unitsSold, $s['lookbackDays'], $s['safetyDays'], $s['coverageDays']);
    }

    /**
     * Items that need reordering, with their order quantity and its cost.
     * @param array<string, int>|null $unitsSold from unitsSold(), to avoid recounting
     * @return list<array{item: InventoryItem, qty: int, cost: float}>
     */
    public function toReorder(?array $unitsSold = null): array
    {
        $unitsSold ??= $this->unitsSold();
        $out = [];
        foreach ($this->inv->all() as $item) {
            $u = $unitsSold[$item->id] ?? 0;
            if ($this->needsReorder($item, $u)) {
                $qty = $this->orderQty($item, $u);
                $out[] = ['item' => $item, 'qty' => $qty, 'cost' => round($qty * $item->unitCost, 2)];
            }
        }
        return $out;
    }
}
