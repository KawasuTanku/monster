<?php
declare(strict_types=1);
/** @var list<array<string, mixed>> $backups */
/** @var string $storagePath */
use function Monster\e;
use function Monster\csrfToken;
use function Monster\money;
?>
<h1>Backups</h1>
<p class="muted">Snapshots of the business data in <code><?= e($storagePath) ?></code>: transactions, inventory, tabs, money accounts and cash entries, categories and restock settings. User accounts, passwords and the API token are <strong>not</strong> included, and restoring never changes them. A daily snapshot is taken automatically (kept 14 days). Backups are stored outside the web root and are not served directly.</p>

<section class="card">
    <h2>Import backup</h2>
    <p class="muted">Upload a backup JSON from another Monster install to restore its data.</p>
    <form method="post" action="/backup/upload" enctype="multipart/form-data" class="form">
        <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
        <div class="row">
            <label class="wide">Backup file (.json)
                <input type="file" name="backup" accept=".json,application/json" required>
            </label>
        </div>
        <div class="actions"><button type="submit">Upload & import</button></div>
    </form>
</section>

<form method="post" action="/backup/create" class="inline">
    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
    <button type="submit">Create backup snapshot</button>
</form>

<table class="table">
    <thead><tr><th>File</th><th>When</th><th>Size</th><th></th></tr></thead>
    <tbody>
    <?php if (count($backups) === 0): ?>
        <tr><td colspan="4" class="muted">No backups yet.</td></tr>
    <?php endif; ?>
    <?php foreach ($backups as $b): ?>
        <tr>
            <td><?= e($b['name']) ?></td>
            <td class="muted"><?= e(date('Y-m-d H:i', $b['mtime'])) ?></td>
            <td class="muted"><?= e((string) round($b['size'] / 1024, 1)) ?> KB</td>
            <td class="row-actions">
                <a class="link" href="/backup/download?file=<?= e(rawurlencode($b['name'])) ?>">download</a>
                <form method="post" action="/backup/restore" class="inline">
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                    <input type="hidden" name="file" value="<?= e($b['name']) ?>">
                    <button type="submit" class="link" data-confirm="<?= e('Restore from ' . $b['name'] . '? Current data will be snapshotted first.') ?>">restore</button>
                </form>
                <form method="post" action="/backup/delete" class="inline">
                    <input type="hidden" name="csrf" value="<?= csrfToken() ?>">
                    <input type="hidden" name="file" value="<?= e($b['name']) ?>">
                    <button type="submit" class="link danger" data-confirm="<?= e('Delete backup ' . $b['name'] . '? This cannot be undone.') ?>">delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
