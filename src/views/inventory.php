<?php
declare(strict_types=1);
/** @var list<\Monster\InventoryItem> $items */
/** @var \Monster\InventoryItem|null $edit */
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
<h1>Inventory</h1>
<p class="muted">Units are per can. Stock value = on-hand × unit cost.</p>

<section class="cards">
    <div class="stat"><div class="label">SKUs</div><div class="value"><?= count($items) ?></div></div>
    <div class="stat"><div class="label">Units on hand</div><div class="value"><?= array_sum(array_map(static fn($i) => $i->qtyOnHand, $items)) ?></div></div>
    <div class="stat"><div class="label">Stock value</div><div class="value">$<?= money($totalValue) ?></div></div>
    <div class="stat<?= $lowCount > 0 ? ' danger' : '' ?>"><div class="label">Low stock</div><div class="value"><?= $lowCount ?></div></div>
</section>

<form method="post" action="/inventory/save" class="card form inline-form" id="inv-form">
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
            <input type="number" min="0" step="1" name="qtyOnHand" required value="<?= $edit ? e((string) $edit->qtyOnHand) : '0' ?>">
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

<?php if (empty($items)): ?>
    <p class="muted">No inventory tracked yet.</p>
<?php else: ?>
<?php
$activeItems = [];
$hiddenItems = [];
foreach ($items as $i) {
    if ($i->discontinued && $i->qtyOnHand === 0) {
        $hiddenItems[] = $i;
    } else {
        $activeItems[] = $i;
    }
}
?>
<?php if (count($hiddenItems) > 0): ?>
    <button type="button" id="toggle-discontinued" class="btn" data-count="<?= count($hiddenItems) ?>">Show discontinued (<?= count($hiddenItems) ?>)</button>
<?php endif; ?>
    <div class="table-wrap">
    <table class="table">
        <thead><tr><th>Name</th><th>Variant</th><th class="num">Qty</th><th class="num">Cost</th><th class="num">Price</th><th class="num">Stock $</th><th class="num">Revenue</th><th class="num">COGS</th><th class="num">Profit</th><th class="num">Days</th><th class="num">Vel.</th><th class="num">Reorder at</th><th class="num">Order qty</th><th class="num">Restock Cost</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($activeItems as $i): ?>
            <?php
            $u = $unitsSold[$i->id] ?? 0;
            $daysOfStock = $i->daysOfStock($u, $lookbackDays);
            $velocity = $i->salesVelocity($u, $lookbackDays);
            $suggestedQty = $i->suggestedRestockQty($u, $lookbackDays, $safetyDays, $coverageDays);
            $needsReorder = $i->needsReorder($u, $lookbackDays, $safetyDays);
            $restockQty = $i->reorderAt > 0 ? $i->reorderQty() : $suggestedQty;
            ?>
            <tr<?= $needsReorder ? ' class="low"' : '' ?>>
                <td data-label="Name"><?= e($i->name) ?><?= $i->sku !== '' ? ' <span class="muted">(' . e($i->sku) . ')</span>' : '' ?><?= $i->discontinued ? ' <span class="muted">(discontinued)</span>' : '' ?></td>
                <td class="muted" data-label="Variant"><?= e($i->variant) ?></td>
                <td class="num" data-label="Qty"><?= e((string) $i->qtyOnHand) ?><?= $needsReorder ? ' ⚠' : '' ?></td>
                <td class="num" data-label="Cost">$<?= money($i->unitCost) ?></td>
                <td class="num" data-label="Price">$<?= money($i->unitPrice) ?></td>
                <td class="num" data-label="Stock $">$<?= money($i->stockValue()) ?></td>
                <?php $p = $pnl[$i->id] ?? null; ?>
                <td class="num" data-label="Revenue"><?= $p ? '$' . money($p['revenue']) : '—' ?></td>
                <td class="num" data-label="COGS"><?= $p ? '$' . money($p['cogs']) : '—' ?></td>
                <td class="num <?= $p ? moneyClass($p['net']) : '' ?>" data-label="Profit"><strong><?= $p ? '$' . money($p['net']) : '—' ?></strong></td>
                <td class="num" data-label="Days"><?= is_finite($daysOfStock) ? $daysOfStock . 'd' : '—' ?></td>
                <td class="num" data-label="Vel."><?= $velocity > 0 ? number_format($velocity, 2) . '/d' : '—' ?></td>
                <td class="num" data-label="Reorder at"><?= $i->reorderAt > 0 ? e((string) $i->reorderAt) : ($i->dynamicReorderPoint($u, $lookbackDays, $safetyDays) > 0 ? e((string) $i->dynamicReorderPoint($u, $lookbackDays, $safetyDays)) . ' (auto)' : '—') ?></td>
                <td class="num" data-label="Order qty"><?= $restockQty > 0 ? e((string) $restockQty) : '—' ?></td>
                <?php $rf = 'restock-' . e($i->id); ?>
                <td class="num restock-cost">
                    <input type="number" min="0" step="0.01" name="cost" form="<?= $rf ?>" value="<?= money($i->unitCost) ?>" class="cost" title="Cost per can for this restock (defaults to current cost)" aria-label="Restock cost per can">
                    <?= \Monster\accountSelect($accounts, $restockAccount, false, 'form="' . $rf . '" class="restock-account" title="Paid from" aria-label="Restock paid from"') ?>
                </td>
                <td class="row-actions">
                    <a href="/inventory?edit=<?= e($i->id) ?>">edit</a>
                    <form method="post" action="/inventory/adjust" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="delta" value="-1">
                        <button type="submit" class="link" title="Sell one">−1</button>
                    </form>
                    <form method="post" action="/inventory/adjust" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="delta" value="1">
                        <button type="submit" class="link" title="Restock one">+1</button>
                    </form>
                    <form id="<?= $rf ?>" method="post" action="/inventory/restock" class="inline restock">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="qty" value="<?= e((string) $restockQty) ?>">
                        <button type="submit" class="link" title="Restock & log cost">restock</button>
                    </form>
                    <form method="post" action="/inventory/delete" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete"><?= trashIcon() ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php foreach ($hiddenItems as $i): ?>
            <?php
            $u = $unitsSold[$i->id] ?? 0;
            $daysOfStock = $i->daysOfStock($u, $lookbackDays);
            $velocity = $i->salesVelocity($u, $lookbackDays);
            $suggestedQty = $i->suggestedRestockQty($u, $lookbackDays, $safetyDays, $coverageDays);
            $needsReorder = $i->needsReorder($u, $lookbackDays, $safetyDays);
            $restockQty = $i->reorderAt > 0 ? $i->reorderQty() : $suggestedQty;
            ?>
            <tr class="hidden-discontinued" hidden>
                <td data-label="Name"><?= e($i->name) ?><?= $i->sku !== '' ? ' <span class="muted">(' . e($i->sku) . ')</span>' : '' ?><?= $i->discontinued ? ' <span class="muted">(discontinued)</span>' : '' ?></td>
                <td class="muted" data-label="Variant"><?= e($i->variant) ?></td>
                <td class="num" data-label="Qty"><?= e((string) $i->qtyOnHand) ?><?= $needsReorder ? ' ⚠' : '' ?></td>
                <td class="num" data-label="Cost">$<?= money($i->unitCost) ?></td>
                <td class="num" data-label="Price">$<?= money($i->unitPrice) ?></td>
                <td class="num" data-label="Stock $">$<?= money($i->stockValue()) ?></td>
                <?php $p = $pnl[$i->id] ?? null; ?>
                <td class="num" data-label="Revenue"><?= $p ? '$' . money($p['revenue']) : '—' ?></td>
                <td class="num" data-label="COGS"><?= $p ? '$' . money($p['cogs']) : '—' ?></td>
                <td class="num <?= $p ? moneyClass($p['net']) : '' ?>" data-label="Profit"><strong><?= $p ? '$' . money($p['net']) : '—' ?></strong></td>
                <td class="num" data-label="Days"><?= is_finite($daysOfStock) ? $daysOfStock . 'd' : '—' ?></td>
                <td class="num" data-label="Vel."><?= $velocity > 0 ? number_format($velocity, 2) . '/d' : '—' ?></td>
                <td class="num" data-label="Reorder at"><?= $i->reorderAt > 0 ? e((string) $i->reorderAt) : ($i->dynamicReorderPoint($u, $lookbackDays, $safetyDays) > 0 ? e((string) $i->dynamicReorderPoint($u, $lookbackDays, $safetyDays)) . ' (auto)' : '—') ?></td>
                <td class="num" data-label="Order qty"><?= $restockQty > 0 ? e((string) $restockQty) : '—' ?></td>
                <?php $rf = 'restock-' . e($i->id); ?>
                <td class="num restock-cost">
                    <input type="number" min="0" step="0.01" name="cost" form="<?= $rf ?>" value="<?= money($i->unitCost) ?>" class="cost" title="Cost per can for this restock (defaults to current cost)" aria-label="Restock cost per can">
                    <?= \Monster\accountSelect($accounts, $restockAccount, false, 'form="' . $rf . '" class="restock-account" title="Paid from" aria-label="Restock paid from"') ?>
                </td>
                <td class="row-actions">
                    <a href="/inventory?edit=<?= e($i->id) ?>">edit</a>
                    <form method="post" action="/inventory/adjust" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="delta" value="-1">
                        <button type="submit" class="link" title="Sell one">−1</button>
                    </form>
                    <form method="post" action="/inventory/adjust" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="delta" value="1">
                        <button type="submit" class="link" title="Restock one">+1</button>
                    </form>
                    <form id="<?= $rf ?>" method="post" action="/inventory/restock" class="inline restock">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <input type="hidden" name="qty" value="<?= e((string) $restockQty) ?>">
                        <button type="submit" class="link" title="Restock & log cost">restock</button>
                    </form>
                    <form method="post" action="/inventory/delete" class="inline">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="id" value="<?= e($i->id) ?>">
                        <button type="submit" class="link danger icon-btn" title="Delete" aria-label="Delete"><?= trashIcon() ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <style>
        tr.hidden-discontinued td { opacity: 0.6; }
    </style>
    <script>
        (function() {
            var btn = document.getElementById('toggle-discontinued');
            if (!btn) return;
            btn.addEventListener('click', function() {
                var rows = document.querySelectorAll('tr.hidden-discontinued');
                var showing = btn.dataset.showing === '1';
                rows.forEach(function(r) {
                    if (showing) { r.hidden = true; delete r.dataset.show; }
                    else { r.hidden = false; r.dataset.show = '1'; }
                });
                if (showing) {
                    btn.dataset.showing = '0';
                    btn.textContent = 'Show discontinued (' + btn.dataset.count + ')';
                } else {
                    btn.dataset.showing = '1';
                    btn.textContent = 'Hide discontinued';
                }
            });
        })();
    </script>
<?php endif; ?>

<button class="fab" data-form="inv-form" aria-label="Add item">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
</button>
