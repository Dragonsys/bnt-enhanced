<?php
/** @var array $backups @var string $dir @var ?string $dirError @var int $autoHours @var int $keep @var string $uploadLimit @var string $confirmWord */
use BNT\Services\PerformanceMetrics;

$title = $title ?? 'Backups - Admin';
$showHeader = false;
$heading = 'Backups';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$kinds = ['manual' => 'By hand', 'auto' => 'Automatic', 'before-restore' => 'Before a restore', 'upload' => 'Uploaded'];
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    A backup is the whole game database (players, universe, planets, news, settings...) in one gzipped file, made while the
    game runs. Restoring one puts the game back exactly as it was then: everything since is replaced, so a backup of the game
    as it is now is made first. Players stay signed in, but anything they did after the backup is gone.
    Backups are kept in <code><?= htmlspecialchars($dir) ?></code> (<code>BACKUP_DIR</code>); download them to keep a copy somewhere else.
    From a terminal: <code>php scripts/backup.php</code>.
</p>
<?php if ($dirError !== null): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;"><?= htmlspecialchars($dirError) ?>. Backups cannot be made until it is fixed.</div>
<?php endif; ?>
<p style="margin-bottom: 20px;">
    <?= $autoHours > 0
        ? 'Automatic backups: every ' . ($autoHours === 1 ? 'hour' : $autoHours . ' hours') . " by the scheduler, keeping the newest $keep (<code>backup.auto_hours</code>, <code>backup.keep</code>). Other backups are only deleted by hand."
        : 'Automatic backups are off (<code>backup.auto_hours</code> is 0).' ?>
</p>

<div style="display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 25px;">
    <form method="POST" action="/admin/backups" class="npc-form" style="flex: 1; min-width: 280px;">
        <h3>Make a backup now</h3>
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <label for="f-note">Note (optional)</label>
        <input id="f-note" type="text" name="note" maxlength="200" placeholder="e.g. before the round 4 reset">
        <div style="margin-top: 12px;"><button class="btn" type="submit" <?= $dirError !== null ? 'disabled' : '' ?>>Back up the game</button></div>
    </form>
    <form method="POST" action="/admin/backups/upload" enctype="multipart/form-data" class="npc-form" style="flex: 1; min-width: 280px;">
        <h3>Upload a backup</h3>
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <label for="f-backup">A <code>.bnt.gz</code> file downloaded from this page (largest this server accepts: <?= htmlspecialchars($uploadLimit) ?>)</label>
        <input id="f-backup" type="file" name="backup" accept=".gz,application/gzip">
        <div style="margin-top: 12px;"><button class="btn" type="submit" <?= $dirError !== null ? 'disabled' : '' ?>>Upload</button></div>
    </form>
</div>

<h3>Backups</h3>
<?php if (!$backups): ?>
<p style="color:#95a5a6;">No backups yet.</p>
<?php else: ?>
<table class="backups">
    <thead><tr><th>Backup</th><th>Made</th><th>Kind</th><th>Size</th><th>Note</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($backups as $bk): $n = htmlspecialchars($bk['name']); ?>
        <tr>
            <td><code><?= $n ?></code><?= $bk['error'] ? '<div class="bad" style="color:#e74c3c;">' . htmlspecialchars($bk['error']) . '</div>' : '' ?></td>
            <td><?= $bk['created_at'] ? htmlspecialchars(date('M j, Y g:i A', strtotime($bk['created_at']))) : '-' ?></td>
            <td><?= htmlspecialchars($kinds[$bk['kind']] ?? $bk['kind']) ?></td>
            <td><?= htmlspecialchars(PerformanceMetrics::bytes($bk['size'])) ?></td>
            <td><?= htmlspecialchars($bk['note']) ?></td>
            <td style="min-width: 260px;">
                <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                    <a class="btn" href="/admin/backups/<?= rawurlencode($bk['name']) ?>/download">Download</a>
                    <form method="POST" action="/admin/backups/<?= rawurlencode($bk['name']) ?>/delete" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <button class="btn" type="submit" onclick="return confirm('Delete <?= $n ?>? This cannot be undone.');">Delete</button>
                    </form>
                </div>
                <?php if (!$bk['error']): ?>
                <details style="margin-top: 6px;">
                    <summary style="cursor: pointer; color: #e74c3c;">Restore this backup…</summary>
                    <form method="POST" action="/admin/backups/<?= rawurlencode($bk['name']) ?>/restore" class="npc-form" style="margin-top: 8px; max-width: 360px;">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <p style="margin: 0 0 6px;">This replaces the whole game with this backup. The game as it is now is backed up first.
                            Type <strong><?= htmlspecialchars($confirmWord) ?></strong> to confirm.</p>
                        <input aria-label="Type the confirmation word" type="text" name="confirm" autocomplete="off" required pattern="<?= htmlspecialchars($confirmWord) ?>">
                        <div style="margin-top: 8px;"><button class="btn" type="submit" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">Restore</button></div>
                    </form>
                </details>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
