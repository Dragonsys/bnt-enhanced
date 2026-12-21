<?php
/**
 * @var array{log: array, result: array, outcome: string, matches: bool} $replay
 */
$title = $title ?? 'Replay - Admin';
$showHeader = false;
$heading = 'Replay of fight #' . (int)$replay['log']['log_id'];
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$log = $replay['log'];
$result = $replay['result'];
$stored = $log['replay'];
$settings = $stored['chance'];
$ships = ['attacker' => $stored['attacker'], 'defender' => $stored['defender']];
$label = ['hit' => 'Hit', 'spread' => 'Damage spread', 'component_damage' => 'Component damage', 'lucky' => 'Lucky return hit',
    'escape' => 'Escape', 'escape_damage' => 'Damage while escaping'];
$pct = static fn($v): string => number_format((float)$v * 100, 1) . '%';
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    This plays the fight again from its stored seed and the ships and settings it used. It reads only: nothing in the game was changed.
</p>

<table>
    <tbody>
        <tr><th>Fight</th><td>#<?= (int)$log['log_id'] ?>, <?= htmlspecialchars((string)$log['timestamp']) ?>, sector <?= (int)$log['sector'] ?></td></tr>
        <tr><th>Seed</th><td><?= (int)$log['seed'] ?></td></tr>
        <tr><th>Attacker</th><td><?= htmlspecialchars((string)($ships['attacker']['character_name'] ?? $log['attacker_name'])) ?></td></tr>
        <tr><th>Defender</th><td><?= htmlspecialchars((string)($ships['defender']['character_name'] ?? $log['defender_name'])) ?></td></tr>
        <tr><th>Logged result</th><td><?= htmlspecialchars((string)$log['result']) ?>, damage <?= number_format((int)$log['damage_dealt']) ?></td></tr>
        <tr><th>Replayed result</th><td><?= htmlspecialchars($replay['outcome']) ?>, damage <?= number_format($result['escaped'] ? 0 : (int)$result['defender_damage']) ?>
            &mdash; <?= $replay['matches'] ? '<strong>same as the log</strong>' : '<strong style="color:#e74c3c">different from the log</strong>' ?></td></tr>
        <tr><th>Message</th><td><?= htmlspecialchars((string)$result['message']) ?></td></tr>
        <tr><th>Damage back to the attacker</th><td><?= number_format((int)$result['attacker_damage']) ?></td></tr>
    </tbody>
</table>

<h3>The rolls, in order</h3>
<table>
    <thead><tr><th>#</th><th>Roll</th><th>By</th><th>Chance</th><th>Rolled</th><th>Result</th></tr></thead>
    <tbody>
        <?php foreach ($result['rolls'] as $i => $r): ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><?= htmlspecialchars($label[$r['roll']] ?? $r['roll']) ?></td>
            <td><?= htmlspecialchars((string)$r['by']) ?></td>
            <td><?= $r['roll'] === 'spread' ? '&mdash;' : $pct($r['chance']) ?></td>
            <td><?= number_format((float)$r['value'], 4) ?></td>
            <td><?= $r['roll'] === 'spread' ? 'damage x ' . htmlspecialchars((string)$r['factor']) : ($r['result'] ? 'yes' : 'no') ?></td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$result['rolls']): ?><tr><td colspan="6">No rolls: every chance setting was off for this fight.</td></tr><?php endif; ?>
    </tbody>
</table>

<?php if ($result['notes']): ?>
<h3>What the report said</h3>
<ul>
    <?php foreach ($result['notes'] as $note): ?><li><?= htmlspecialchars((string)$note) ?></li><?php endforeach; ?>
</ul>
<?php endif; ?>

<h3>Components damaged</h3>
<?php if ($result['damaged']['attacker'] || $result['damaged']['defender']): ?>
<ul>
    <?php foreach ($result['damaged'] as $side => $items): foreach ($items as $component => $levels): ?>
    <li><?= htmlspecialchars((string)($ships[$side]['character_name'] ?? $side)) ?>: <?= htmlspecialchars($component) ?> -<?= (int)$levels ?></li>
    <?php endforeach; endforeach; ?>
</ul>
<?php else: ?>
<p>None.</p>
<?php endif; ?>

<h3>The ships and settings it used</h3>
<details>
    <summary style="cursor: pointer;">Show</summary>
    <pre style="background: rgba(0,0,0,0.3); padding: 10px; border-radius: 5px; overflow-x: auto; font-size: 12px;"><?= htmlspecialchars(json_encode($stored, JSON_PRETTY_PRINT)) ?></pre>
</details>

<div style="margin-top: 30px;">
    <a href="/admin/replays" class="btn">Back to the fights</a>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
