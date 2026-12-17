<?php
declare(strict_types=1);
/** @var list<\Monster\InventoryItem> $items */
/** @var \Monster\InventoryItem|null $edit */
/** @var bool $onlyReorder showing only the items to reorder */
/** @var list<array{item: \Monster\InventoryItem, qty: int, cost: float}> $reorder */
/** @var array<string, int> $unitsSold */
/** @var \Monster\Restock $restock */
/** @var int $safetyDays */
/** @var int $coverageDays */
/** @var int $lookbackDays */
use function Monster\e;
use function Monster\itemLabel;
use function Monster\trashIcon;
use function Monster\money;
use function Monster\csrfToken;
use function Monster\moneyClass;
/** @var list<\Monster\Account> $accounts active accounts */
// Restocks are usually paid by bank: preselect the first bank account, if any.
$restockAccount = '';
foreach ($accounts as $acct) {
    if ($acct->kind === \Monster\Account::KIND_BANK) { $restockAccount = $acct->id; break; }
}
?>
<?php
$reorderIds = array_flip(array_map(static fn(array $r): string => $r['item']->id, $reorder));
$reorderCost = array_sum(array_column($reorder, 'cost'));
?>
<h1>Inventory</h1>
<p class="muted">Quantities are in units (a can, a bottle). Stock value = on-hand × unit cost. To sell, use <a href="/sell">Sell</a>; <strong>count</strong> corrects what's on the shelf without recording a sale.</p>

<section class="cards">
    <div class="stat"><div class="label">Items</div><div class="value"><?= count($items) ?></div></div>
    <div class="stat"><div class="label">Units on hand</div><div class="value"><?= array_sum(array_map(static fn($i) => max(0, $i->qtyOnHand), $items)) ?></div></div>
    <div class="stat"><div class="label">Stock value</div><div class="value">$<?= money($totalValue) ?></div></div>
    <a class="stat stat-link<?= $reorder !== [] ? ' danger' : '' ?><?= $onlyReorder ? ' selected' : '' ?>" href="<?= $onlyReorder ? '/inventory' : '/inventory?view=reorder' ?>">
        <div class="label">Needs reorder</div>
        <div class="value"><?= count($reorder) ?></div>
        <?php if ($reorder !== []): ?><div class="muted small">about $<?= money($reorderCost) ?> to restock</div><?php endif; ?>
    </a>
</section>

<nav class="presets" aria-label="Show">
    <a href="/inventory"<?= !$onlyReorder ? ' class="active" aria-current="true"' : '' ?>>All items</a>
    <a href="/inventory?view=reorder"<?= $onlyReorder ? ' class="active" aria-current="true"' : '' ?>>Needs reorder (<?= count($reorder) ?>)</a>
</nav>

<?php if (!$onlyReorder || $edit): ?>
<form method="post" action="/inventory/save" class="card form inline-form" id="inv-form"<?= $edit ? ' data-autoopen' : '' ?>>
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <input type="hidden" name="id" value="<?= $edit ? e($edit->id) : '' ?>">
    <h2><?= $edit ? 'Edit item' : 'Add item' ?></h2>
    <div class="row">
        <label>Name
            <input type="text" name="name" required value="<?= $edit ? e($edit->name) : '' ?>" placeholder="e.g. Original">
        </label>
        <label>Variant / flavor
            <input type="text" name="variant" value="<?= $edit ? e($edit->variant) : '' ?>" placeholder="e.g. 12-pack">
        </label>
        <label>SKU
            <input type="text" name="sku" value="<?= $edit ? e($edit->sku) : '' ?>" placeholder="optional code">
        </label>
    </div>
    <div class="row">
        <label>Qty on hand
            <input type="number" min="<?= $edit ? min(0, $edit->qtyOnHand) : 0 ?>" step="1" name="qtyOnHand" required value="<?= $edit ? e((string) $edit->qtyOnHand) : '0' ?>">
        </label>
        <label>Unit cost ($)
            <input type="number" min="0" step="0.01" name="unitCost" required value="<?= $edit ? money($edit->unitCost) : '' ?>">
        </label>
        <label>Unit price ($)
            <input type="number" min="0" step="0.01" name="unitPrice" value="<?= $edit ? money($edit->unitPrice) : '' ?>">
        </label>
        <label>Reorder at
            <input type="number" min="0" step="1" name="reorderAt" value="<?= $edit ? e((string) $edit->reorderAt) : '0' ?>" placeholder="low-stock threshold">
        </label>
        <label class="inline-checkbox">
            <input type="checkbox" name="discontinued" value="1" <?= $edit && $edit->discontinued ? 'checked' : '' ?>> Discontinued
        </label>
    </div>
    <div class="row">
        <label class="wide">Supplier
            <input type="text" name="supplier" value="<?= $edit ? e($edit->supplier) : '' ?>" placeholder="optional">
        </label>
    </div>
    <div class="actions">
        <button type="submit"><?= $edit ? 'Save changes' : 'Add item' ?></button>
        <?php if ($edit): ?><a class="btn" href="/inventory">Cancel</a><?php endif; ?>
    </div>
</form>
<?php endif; ?>

<?php
// Rows to show: everything (discontinued items with no stock behind a toggle),
// or only what needs reordering.
$rows = [];
foreach ($items as $i) {
    if ($onlyReorder && !isset($reorderIds[$i->id])) {
        continue;
    }
    $rows[] = ['item' => $i, 'hidden' => !$onlyReorder && $i->discontinued && $i->qtyOnHand === 0];
}
$hiddenCount = count(array_filter($rows, static fn(array $r): bool => $r['hidden']));
$back = $onlyReorder ? '<input type="hidden" name="back" value="reorder">' : '';
?>
<?php if ($items === []): ?>
    <p class="muted">No inventory tracked yet.</p>
<?php elseif ($rows === []): ?>
    <p class="muted">Nothing to reorder: everything is above its reorder point. 🎉</p>
<?php else: ?>
<?php if ($onlyReorder): ?>
    <p class="muted">Items at or below their reorder point. <strong>Order qty</strong> is the manual reorder amount, or enough for <?= (int) $coverageDays ?> days at the recent selling rate. Restocking logs the cost as a stock purchase.</p>
<?php endif; ?>
<?php if ($hiddenCount > 0): ?>
    <button type="button" id="toggle-discontinued" class="btn" data-count="<?= $hiddenCount ?>">Show discontinued (<?= $hiddenCount ?>)</button>
<?php endif; ?>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th>Name</th><?php if (!$onlyReorder): ?><th>Variant</th><?php endif; ?><th class="num">Qty</th><th class="num">Cost</th><?php if (!$onlyReorder): ?><th class="num">Price</th><?php endif; ?><?php if (!$onlyReorder): ?><th class="num">Stock $</th><th class="num">Revenue</th><th class="num">COGS</th><th class="num">Profit</th><?php endif; ?><th class="num">Days</th><th class="num">Vel.</th><th class="num">Reorder at</th><th class="num">Order qty</th><th class="num">Restock Cost</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($rows as ['item' => $i, 'hidden' => $isHidden]): ?>
            <?php
            $u = $unitsSold[$i->id] ?? 0;
            $daysOfStock = $i->daysOfStock($u, $lookbackDays);
            $velocity = $i->salesVelocity($u, $lookbackDays);
            $needsReorder = isset($reorderIds[$i->id]);
            $restockQty = $restock->orderQty($i, $u);
            $autoPoint = $i->dynamicReorderPoint($u, $lookbackDays, $safetyDays);
            $p = $pnl[$i->id] ?? null;
            $rf = 'restock-' . $i->id;
            $cf = 'count-' . $i->id;
            ?>
            <tr<?= $isHidden ? ' class="hidden-discontinued" hidden' : ($needsReorder ? ' class="low"' : '') ?>>
                <td data-label="Name"><?= e($i->name) ?><?= $onlyReorder && $i->variant !== '' ? ' <span class="muted">' . e($i->variant) . '</span>' : '' ?><?= $i->sku !== '' ? ' <span class="muted">(' . e($i->sku) . ')</span>' : '' ?><?= $i->discontinued ? ' <span class="muted">(discontinued)</span>' : '' ?></td>
                <?php if (!$onlyReorder): ?><td class="muted" data-label="Variant"><?= e($i->variant) ?></td><?php endif; ?>
                <td class="num<?= $i->qtyOnHand < 0 ? ' neg' : '' ?>" data-label="Qty"<?= $i->qtyOnHand < 0 ? ' title="More sold than recorded on hand: record the restock or correct the count"' : '' ?>><?= e((string) $i->qtyOnHand) ?><?= $needsReorder ? ' ⚠' : '' ?></td>
                <td class="num" data-label="Cost">$<?= money($i->unitCost) ?></td>
                <?php if (!$onlyReorder): ?><td class="num" data-label="Price">$<?= money($i->unitPrice) ?></td><?php endif; ?>
                <?php if (!$onlyReorder): ?>
                <td class="num" data-label="Stock $">$<?= money($i->stockValue()) ?></td>
                <td class="num" data-label="Revenue"><?= $p ? '$' . money($p['revenue']) : '—' ?></td>
                <td class="num" data-label="COGS"><?= $p ? '$' . money($p['cogs']) : '—' ?></td>
                <td class="num <?= $p ? moneyClass($p['net']) : '' ?>" data-label="Profit"><strong><?= $p ? '$' . money($p['net']) : '—' ?></strong></td>
                <?php endif; ?>
                <td class="num" data-label="Days"><?= is_finite($daysOfStock) ? $daysOfStock . 'd' : '—' ?></td>
                <td class="num" data-label="Vel."><?= $velocity > 0 ? number_format($velocity, 2) . '/d' : '—' ?></td>
                <td class="num" data-label="Reorder at"><?= $i->reorderAt > 0 ? e((string) $i->reorderAt) : ($autoPoint > 0 ? e((string) $autoPoint) . ' (auto)' : '—') ?></td>
                <td class="num" data-label="Order qty"><?= $restockQty > 0 ? e((string) $restockQty) : '—' ?></td>
                <td class="num restock-cost">
                    <input type="number" min="0" step="0.01" name="cost" form="<?= e($rf) ?>" value="<?= money($i->unitCost) ?>" class="cost" title="Cost per unit for this restock (defaults to current cost)" aria-label="Restock cost per unit">
                    <?= \Monster\accountSelect($accounts, $restockAccount, false, 'form="' . e($rf) . '" class="restock-account" title="Paid from" aria-label="Restock paid from"') ?>
                </td>
                <td class="row-actions">
                    <a href="/inventory?edit=<?= e($i->id) ?>">edit</a>
                    <?php if (!$onlyReorder): ?>
                    <?php if ($i->qtyOnHand > 0): ?><a href="/sell?item=<?= e($i->id) ?>" title="Record a sale">sell</a><?php endif; ?>
                    <details class="count-fix">
                        <summary class="link" title="Correct the count on hand (records no sale)">count</summary>
                        <form id="<?= e($cf) ?>" method="post" action="/inventory/adjust" class="inline">
                            <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                            <input type="hidden" name="id" value="<?= e($i->id) ?>">
                            <?= $back ?>
                            <label class="sr-only" for="<?= e($cf) ?>-n">Units actually on hand</label>
                            <input id="<?= e($cf) ?>-n" type="number" min="0" step="1" name="set" value="<?= (int) $i->qtyOnHand ?>" class="count-input">
                            <button type="submit" class="small-btn">Set</button>
                        </form>
                    </details>
                    <?php endif; ?>
                    <form id="<?= e($rf) ?>" method="post" action="/inventory/restock" class="inline restock">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="qty" value="<?= e((string) $restockQty) ?>">
                        <?= $back ?>
                        <button type="submit" class="link" title="Restock <?= (int) $restockQty ?> & log the cost"<?= $restockQty > 0 ? '' : ' disabled' ?>>restock<?= $restockQty > 0 ? ' ' . (int) $restockQty : '' ?></button>
                    </form>
                    <?php if (!$onlyReorder): ?>
                    <form method="post" action="/inventory/delete" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete" data-confirm="Delete <?= e(itemLabel($i)) ?>? Its sales history stays."><?= trashIcon() ?></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <script>
        (function() {
            var btn = document.getElementById('toggle-discontinued');
            if (!btn) return;
            btn.addEventListener('click', function() {
                var showing = btn.dataset.showing === '1';
                document.querySelectorAll('tr.hidden-discontinued').forEach(function(r) { r.hidden = showing; });
                btn.dataset.showing = showing ? '0' : '1';
                btn.textContent = showing ? 'Show discontinued (' + btn.dataset.count + ')' : 'Hide discontinued';
            });
        })();
    </script>
<?php endif; ?>

<button class="fab" data-form="inv-form" aria-label="Add item">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
</button>
