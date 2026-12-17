<?php
declare(strict_types=1);
/** @var string $user */
/** @var bool $configured */
/** @var bool $isAdmin */
/** @var array<string, array{count: int, sales: float, expenses: float}> $categoryUsage */
/** @var string $stockCategory */
use function Monster\e;
use function Monster\money;
use function Monster\csrfToken;
?><h1>Settings</h1>

<nav class="card more-links" aria-label="More pages">
    <a href="/tabs"><strong>Tabs</strong><span class="muted">Customers who owe you</span></a>
    <?php if ($isAdmin): ?>
    <a href="/users"><strong>Users</strong><span class="muted">Who can sign in</span></a>
    <a href="/backup"><strong>Backups</strong><span class="muted">Download or restore your data</span></a>
    <a href="#categories"><strong>Categories</strong><span class="muted">Add, rename or merge</span></a>
    <?php endif; ?>
</nav>

<section class="card">
    <h2>Account</h2>
    <p class="muted">Signed in as <strong><?= e($user) ?></strong>.</p>
    <form method="post" action="/logout" class="signout">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <button type="submit" class="btn">Log out</button>
    </form>
    <form method="post" action="/settings/password" class="form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <label>Current password
            <input type="password" name="current" autocomplete="current-password" required>
        </label>
        <label>New password
            <input type="password" name="pass" autocomplete="new-password" minlength="8" required>
        </label>
        <button type="submit">Change password</button>
    </form>
</section>



<?php if ($isAdmin): ?>
<section class="card" id="categories">
    <h2>Categories</h2>
    <p class="muted">The categories offered when you record a sale or expense. Stock purchases from the Restock button go under the one marked <span class="tag">restocks</span>. Renaming one updates every transaction that uses it; renaming to an existing name merges the two. A backup is taken before any change that touches transactions.</p>
    <table class="table categories">
        <thead><tr><th>Category</th><th class="num">Used by</th><th class="num">Sales</th><th class="num">Expenses</th><th>Rename / merge</th><th>Remove</th></tr></thead>
        <tbody>
        <?php foreach ($categoryUsage as $name => $u): ?>
            <tr>
                <td data-label="Category"><strong><?= e($name) ?></strong><?= $name === $stockCategory ? ' <span class="tag" title="The Restock button files stock purchases here. Renaming this category keeps that link.">restocks</span>' : '' ?></td>
                <td class="num" data-label="Used by"><?= $u['count'] ?></td>
                <td class="num" data-label="Sales"><?= $u['sales'] > 0 ? '$' . money($u['sales']) : '—' ?></td>
                <td class="num" data-label="Expenses"><?= $u['expenses'] > 0 ? '$' . money($u['expenses']) : '—' ?></td>
                <td data-label="Rename / merge">
                    <form method="post" action="/settings/categories/rename" class="inline cat-form">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="name" value="<?= e($name) ?>">
                        <input type="text" name="to" list="all-cats" placeholder="New name" aria-label="New name for <?= e($name) ?>" required maxlength="<?= \Monster\Categories::MAX_LENGTH ?>">
                        <button type="submit" class="small-btn">Rename</button>
                    </form>
                </td>
                <td data-label="Remove">
                    <form method="post" action="/settings/categories/remove" class="inline cat-form">
                        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                        <input type="hidden" name="name" value="<?= e($name) ?>">
                        <?php if ($u['count'] > 0): ?>
                            <select name="moveTo" required aria-label="Move <?= e($name) ?> transactions to">
                                <option value="">Move its <?= $u['count'] ?> to…</option>
                                <?php foreach (array_keys($categoryUsage) as $other): ?>
                                    <?php if ($other !== $name): ?><option value="<?= e($other) ?>"><?= e($other) ?></option><?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                        <button type="submit" class="link danger icon-btn" title="Remove" aria-label="Remove <?= e($name) ?>" data-confirm="Remove this category?<?= $u['count'] > 0 ? ' Its transactions move to the category you picked.' : '' ?>"><?= \Monster\trashIcon() ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <datalist id="all-cats">
        <?php foreach (array_keys($categoryUsage) as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?>
    </datalist>
    <form method="post" action="/settings/categories/add" class="form inline-add">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="row">
            <label>New category <input type="text" name="name" required maxlength="<?= \Monster\Categories::MAX_LENGTH ?>" placeholder="e.g. Gas, Ice, Permits"></label>
        </div>
        <div class="actions"><button type="submit">Add category</button></div>
    </form>
</section>
<?php endif; ?>

<?php if ($isAdmin): ?>
<section class="card">
    <h2>Restock defaults</h2>
    <p class="muted">Default values for sales-driven reorder logic. Applied to all items. Safety days = buffer stock before reordering; coverage days = how many days of sales each restock should cover; lookback days = rolling window to compute sales velocity.</p>
    <form method="post" action="/settings/restock-defaults" class="form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="row">
            <label>Safety Days
                <input type="number" min="1" step="1" name="safetyDays" value="<?= e((string) ($restockDefaults['safetyDays'] ?? 7)) ?>" aria-label="Safety days">
            </label>
            <label>Coverage Days
                <input type="number" min="1" step="1" name="coverageDays" value="<?= e((string) ($restockDefaults['coverageDays'] ?? 30)) ?>" aria-label="Coverage days">
            </label>
            <label>Lookback Days
                <input type="number" min="1" step="1" name="lookbackDays" value="<?= e((string) ($restockDefaults['lookbackDays'] ?? 30)) ?>" aria-label="Lookback days">
            </label>
        </div>
        <div class="actions"><button type="submit">Save restock defaults</button></div>
    </form>
</section>
<?php endif; ?>

<?php if ($isAdmin): ?>
<section class="card">
    <h2>API token</h2>
    <p class="muted">Bearer <REDACTED> for read-only API access. Send as <code>Authorization: Bearer &lt;token&gt;</code>.</p>
    <?php if ($apiToken): ?>
    <p class="muted">Token:</p>
    <p><code class="api-token" id="api-token"><?= e($apiToken) ?></code></p>
    <div class="actions">
        <button type="button" class="btn" onclick="navigator.clipboard.writeText(document.getElementById('api-token').innerText)">Copy</button>
    </div>
    <?php else: ?>
    <p class="muted">No token set.</p>
    <?php endif; ?>
    <form method="post" action="/settings/api-token/regenerate" class="form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="actions"><button type="submit">Regenerate token</button></div>
    </form>
</section>
<?php endif; ?>

<?php if ($configured && $isAdmin): ?>
<section class="card danger-zone">
    <h2>Data</h2>
    <p class="muted">Storage file: <code><?= e($GLOBALS['app']->storage->path()) ?></code></p>
    <form method="post" action="/settings/reset" class="form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <button type="submit" class="danger" data-confirm="Delete ALL transactions? This cannot be undone.">Delete all transactions</button>
    </form>
</section>
<?php endif; ?>
