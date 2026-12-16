<?php
declare(strict_types=1);
/** @var list<\Monster\InventoryItem> $items drinks on offer */
/** @var list<\Monster\Account> $accounts accounts a sale can be paid into */
/** @var list<\Monster\Customer> $customers */
/** @var string $preselect item id to start with one of */
/** @var string $payTo "acct:<id>" or "tab:<id>" */
use function Monster\e;
use function Monster\money;
use function Monster\csrfToken;
?>
<h1>Sell</h1>
<?php if ($items === []): ?>
    <p class="muted">Add your drinks on the <a href="/inventory">Inventory</a> page first; then selling is a tap per unit.</p>
<?php else: ?>
<form method="post" action="/sell/record" class="sell" id="sell-form">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <p class="muted">Tap a drink for each unit sold, then record the sale. Stock, sales and profit update together.</p>
    <div class="sell-grid">
        <?php foreach ($items as $i): ?>
            <?php $start = $preselect === $i->id ? 1 : 0; ?>
            <div class="sell-item<?= $start > 0 ? ' picked' : '' ?><?= $i->qtyOnHand <= 0 ? ' out' : '' ?>" data-price="<?= e(money($i->unitPrice)) ?>" data-stock="<?= (int) $i->qtyOnHand ?>">
                <button type="button" class="sell-add" aria-label="Add one <?= e(trim($i->name . ' ' . $i->variant)) ?>">
                    <span class="name"><?= e($i->name) ?></span>
                    <?php if ($i->variant !== ''): ?><span class="variant"><?= e($i->variant) ?></span><?php endif; ?>
                    <span class="price">$<?= money($i->unitPrice) ?></span>
                    <span class="left"><?= $i->qtyOnHand > 0 ? (int) $i->qtyOnHand . ' left' : 'none in stock' ?></span>
                </button>
                <div class="stepper">
                    <button type="button" class="sell-minus" aria-label="One fewer">−</button>
                    <input type="number" name="qty[<?= e($i->id) ?>]" min="0" step="1" value="<?= $start ?>" inputmode="numeric" aria-label="Units of <?= e(trim($i->name . ' ' . $i->variant)) ?>">
                    <button type="button" class="sell-plus" aria-label="One more">+</button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card sell-checkout">
        <div class="sell-summary" aria-live="polite"><strong id="sell-count">0 units</strong> · list price <span id="sell-list">$0.00</span></div>
        <div class="row">
            <label>Total charged ($)
                <input type="number" name="total" id="sell-total" min="0" step="0.01" placeholder="0.00" inputmode="decimal">
            </label>
            <label>Paid with
                <select name="payTo">
                    <optgroup label="Paid now">
                        <?php foreach ($accounts as $a): ?>
                            <option value="acct:<?= e($a->id) ?>"<?= $payTo === 'acct:' . $a->id ? ' selected' : '' ?>><?= e($a->name) ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php if ($customers !== []): ?>
                    <optgroup label="Put on a tab">
                        <?php foreach ($customers as $c): ?>
                            <option value="tab:<?= e($c->id) ?>"<?= $payTo === 'tab:' . $c->id ? ' selected' : '' ?>><?= e($c->name) ?>'s tab</option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endif; ?>
                </select>
            </label>
        </div>
        <details class="sell-more">
            <summary>Date or note</summary>
            <div class="row">
                <label>Date <input type="date" name="date" value="<?= e(date('Y-m-d')) ?>"></label>
                <label class="wide">Note <input type="text" name="note" placeholder="optional, e.g. market day"></label>
            </div>
        </details>
        <p class="muted small">Leave the total blank to charge list price. A different total (a deal or a discount) is split across the drinks.</p>
        <div class="actions">
            <button type="submit" id="sell-submit">Record sale</button>
            <button type="reset" class="btn" id="sell-reset">Clear</button>
        </div>
    </div>
</form>
<script>
(function () {
    var form = document.getElementById('sell-form');
    if (!form) return;
    var count = document.getElementById('sell-count');
    var list = document.getElementById('sell-list');
    var total = document.getElementById('sell-total');
    function qtyOf(tile) { return tile.querySelector('input[type="number"]'); }
    function update() {
        var units = 0, sum = 0;
        form.querySelectorAll('.sell-item').forEach(function (tile) {
            var n = Math.max(0, parseInt(qtyOf(tile).value || '0', 10) || 0);
            units += n;
            sum += n * parseFloat(tile.getAttribute('data-price') || '0');
            tile.classList.toggle('picked', n > 0);
            tile.classList.toggle('over', n > parseInt(tile.getAttribute('data-stock') || '0', 10));
        });
        count.textContent = units + (units === 1 ? ' unit' : ' units');
        list.textContent = '$' + sum.toFixed(2);
        total.placeholder = sum.toFixed(2);
    }
    function bump(tile, by) {
        var input = qtyOf(tile);
        input.value = Math.max(0, (parseInt(input.value || '0', 10) || 0) + by);
        update();
    }
    form.addEventListener('click', function (e) {
        var tile = e.target.closest('.sell-item');
        if (!tile) return;
        if (e.target.closest('.sell-add') || e.target.closest('.sell-plus')) bump(tile, 1);
        else if (e.target.closest('.sell-minus')) bump(tile, -1);
    });
    form.addEventListener('input', update);
    form.addEventListener('reset', function () { setTimeout(update, 0); });
    update();
})();
</script>
<?php endif; ?>
