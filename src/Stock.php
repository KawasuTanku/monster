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
     *
     * Stock may go below zero (a sale recorded before its restock). It is not
     * clamped at 0, so reversing an entry always restores exactly what was
     * there. Returns the item it changed, or null.
     */
    public function apply(Transaction $t, int $sign = 1, bool $averageCost = false): ?InventoryItem
    {
        if ($t->itemId === '') {
            return null;
        }
        $item = $this->inv->find($t->itemId);
        $units = (int) round($t->qty);
        if ($item === null || $units === 0) {
            return null;
        }
        $change = ($t->type === Transaction::TYPE_SALE ? -$units : $units) * $sign;
        if ($averageCost && $sign > 0 && $t->type === Transaction::TYPE_EXPENSE && $t->qty > 0) {
            // Blend BEFORE adding the units so they aren't counted twice.
            $item->unitCost = $item->averageCost((float) $units, round($t->amount / $t->qty, 4));
        }
        $item->qtyOnHand += $change;
        $this->inv->save($item);
        return $item;
    }

    /**
     * A warning for items whose stock went below zero, or ''. Appended to the
     * flash message after a save so a missing restock or a miscount shows up.
     * @param list<?InventoryItem> $items
     */
    public static function shortWarning(array $items): string
    {
        $short = [];
        foreach ($items as $i) {
            if ($i !== null && $i->qtyOnHand < 0) {
                $short[$i->id] = itemLabel($i) . ' is at ' . $i->qtyOnHand;
            }
        }
        if ($short === []) {
            return '';
        }
        return ' Stock below zero: ' . implode(', ', $short) . '. Record the restock or correct the count.';
    }

    /** Whether an edit changed anything that moves stock. */
    public static function changed(Transaction $before, Transaction $after): bool
    {
        return $before->itemId !== $after->itemId
            || (int) round($before->qty) !== (int) round($after->qty)
            || ($before->itemId !== '' && $before->type !== $after->type);
    }
}
