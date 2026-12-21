<?php
/**
 * @var bool $available @var array $fights @var bool $chanceOn
 */
$title = $title ?? 'Replays - Admin';
$showHeader = false;
$heading = 'Fight replays';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    A ship fight that used chance in combat stores the seed of its random numbers and the two ships and settings it used. A replay
    plays the fight again from them, roll for roll, and shows the same result; it only reads, so nothing in the game changes.
    Chance in combat is turned on in <a href="/admin/settings#Chance%20in%20combat">Admin &rarr; Settings &rarr; Chance in combat</a>.
</p>

<?php if (!$chanceOn): ?>
<div class="alert alert-info">Chance in combat is switched off, so new fights are the fixed ones and are not stored here. Fights fought while it was on can still be replayed.</div>
<?php endif; ?>
<?php if (!$available): ?>
<div class="alert alert-error">The database update <code>add_combat_replay</code> is not applied yet, so fights are not stored for replay: <a href="/admin/database">apply it in Admin &rarr; Database</a>.</div>
<?php endif; ?>

<?php if ($fights): ?>
<table>
    <thead>
        <tr><th>Fight</th><th>Time</th><th>Attacker</th><th>Defender</th><th>Result</th><th>Damage</th><th>Sector</th><th>Seed</th><th></th></tr>
    </thead>
    <tbody>
        <?php foreach ($fights as $f): ?>
        <tr>
            <td>#<?= (int)$f['log_id'] ?></td>
            <td><?= htmlspecialchars((string)$f['timestamp']) ?></td>
            <td><?= htmlspecialchars((string)$f['attacker_name']) ?></td>
            <td><?= htmlspecialchars((string)$f['defender_name']) ?></td>
            <td><?= htmlspecialchars((string)$f['result']) ?></td>
            <td><?= number_format((int)$f['damage_dealt']) ?></td>
            <td><?= (int)$f['sector'] ?></td>
            <td><?= (int)$f['seed'] ?></td>
            <td><a class="btn" href="/admin/replays/<?= (int)$f['log_id'] ?>">Replay this fight</a></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php elseif ($available): ?>
<div style="text-align: center; padding: 40px;">
    <p style="color: #7f8c8d; font-size: 18px;">No fights have been stored for replay yet.</p>
</div>
<?php endif; ?>

<div style="margin-top: 30px;">
    <a href="/admin" class="btn">Back to Dashboard</a>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
