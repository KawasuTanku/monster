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
     *
     * A purchase (linked expense) also blends its cost per unit into the
     * item's average cost, and reversing it takes that lot back out, so a
     * deleted or corrected restock no longer leaves its price behind. A sale
     * records the item's average cost when it is applied (if not recorded
     * yet), so its margin stays put when later stock costs more or less.
     *
     * Stock may go below zero (a sale recorded before its restock). It is not
     * clamped at 0, so reversing an entry always restores exactly what was
     * there. Returns the item it changed, or null.
     */
    public function apply(Transaction $t, int $sign = 1): ?InventoryItem
    {
        if ($t->itemId === '') {
            return null;
        }
        $item = $this->inv->find($t->itemId);
        $units = (int) round($t->qty);
        if ($item === null || $units === 0) {
            return null;
        }
        if ($t->type === Transaction::TYPE_SALE) {
            if ($sign > 0 && $t->unitCost === null) {
                $t->unitCost = $item->unitCost;
            }
        } elseif ($t->qty > 0) {
            // Blend before adding the units, and take the lot out before
            // removing them, so the lot is never counted twice.
            $lotCost = round($t->amount / $t->qty, 4);
            $item->unitCost = $sign > 0
                ? $item->averageCost((float) $units, $lotCost)
                : $item->withoutLot((float) $units, $lotCost);
        }
        $change = ($t->type === Transaction::TYPE_SALE ? -$units : $units) * $sign;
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
            || ($before->itemId !== '' && $before->type !== $after->type)
            // A purchase's price feeds the item's average cost.
            || ($after->itemId !== '' && $after->type === Transaction::TYPE_EXPENSE
                && abs($before->amount - $after->amount) >= 0.005);
    }
}
