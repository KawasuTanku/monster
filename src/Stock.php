<?php

declare(strict_types=1);

namespace Monster;

/**
 * Keeps stock in step with transactions linked to an inventory item. A linked
 * sale takes its cans off the shelf and a linked expense (a stock purchase)
 * puts them on. Every path that creates, edits or deletes a linked entry goes
 * through here, so stock, sales and profit cannot drift apart.
 */
final class Stock
{
    public function __construct(private InventoryRepository $inv) {}

    /**
     * Apply ($sign = 1) or reverse ($sign = -1) a transaction's stock effect.
     * With $averageCost, a purchase also blends its per-can cost into the item's
     * unit cost (only when it is first recorded: an average cannot be undone).
     */
    public function apply(Transaction $t, int $sign = 1, bool $averageCost = false): void
    {
        if ($t->itemId === '') {
            return;
        }
        $item = $this->inv->find($t->itemId);
        $units = (int) round($t->qty);
        if ($item === null || $units === 0) {
            return;
        }
        $change = ($t->type === Transaction::TYPE_SALE ? -$units : $units) * $sign;
        if ($averageCost && $sign > 0 && $t->type === Transaction::TYPE_EXPENSE && $t->qty > 0) {
            // Blend BEFORE adding the units so they aren't counted twice.
            $item->unitCost = $item->averageCost((float) $units, round($t->amount / $t->qty, 4));
        }
        $item->qtyOnHand = max(0, $item->qtyOnHand + $change);
        $this->inv->save($item);
    }

    /** Whether an edit changed anything that moves stock. */
    public static function changed(Transaction $before, Transaction $after): bool
    {
        return $before->itemId !== $after->itemId
            || (int) round($before->qty) !== (int) round($after->qty)
            || ($before->itemId !== '' && $before->type !== $after->type);
    }
}
