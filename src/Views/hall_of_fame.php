<?php
/** @var array $entries WinConditions::hallOfFame() @var ?array $ship */
$reasons = ['target' => 'held the target score until the countdown ran out', 'time' => 'had the highest score when time ran out',
    'admin' => 'led when the administrators closed the round', 'citadel' => 'held sector 1 long enough to win',
    'hives' => 'destroyed every Xenobe hive together', 'swarm' => 'outlasted the captains: hives still stood when time ran out',
    'planets' => 'took every planet the captains held', 'gate' => 'finished a tier-10 Stellar Gate first',
    'infamy' => 'reached the target Infamy first', 'infamy_time' => 'were the most infamous when time ran out',
    'capital' => 'took the enemy Capital', 'overrun' => 'overran the core around sector 1', 'held_out' => 'held out against every Xenobe wave',
    'bounty' => 'had the target price on their heads first', 'bounty_time' => 'were the most wanted when time ran out',
    'ascension' => 'raised their ships to the target upgrade level first', 'ascension_time' => 'had the most upgrade levels when time ran out'];
?>
<h2>Hall of Fame</h2>
<p style="color:#95a5a6; margin-bottom: 20px;">The winner and final top 10 of every finished round. Kept through every reset.</p>

<?php if (!$entries): ?>
<div class="alert alert-info">No round has finished yet. <a href="/round">This round</a></div>
<?php endif; ?>

<?php foreach ($entries as $e): ?>
<div class="hof-entry" style="margin-bottom: 30px;">
    <h3>Round <?= (int)$e['round_id'] ?>: <?= htmlspecialchars($e['mode_label']) ?></h3>
    <p style="color:#95a5a6; margin-bottom: 8px;">
        <?= htmlspecialchars(substr((string)$e['started_at'], 0, 10)) ?> to <?= htmlspecialchars(substr((string)$e['ended_at'], 0, 10)) ?>
        &middot; <?= htmlspecialchars((string)$e['layout_label']) ?><?= $e['modifiers'] ? ' &middot; ' . htmlspecialchars($e['modifiers']) : '' ?>
    </p>
    <p style="margin-bottom: 10px;">
        <?php if ($e['winner']): ?>
            <strong>Winner: <?= htmlspecialchars($e['winner']['name']) ?></strong>
            <?= $e['winner']['members'] ? '(' . number_format($e['winner']['score']) . ')' : '' ?><?= count($e['winner']['members']) > 1 ? ', ' . htmlspecialchars(implode(', ', $e['winner']['members'])) . ',' : '' ?>
            <?= htmlspecialchars($reasons[$e['reason']] ?? '') ?>.
        <?php else: ?>
            No winner.
        <?php endif; ?>
    </p>
    <?php if ($e['standings']): ?>
    <table>
        <?php $control = isset($e['standings'][0]['control_seconds']); ?>
        <thead><tr><th>#</th><th>Team</th><th>Score</th><?= $control ? '<th>Held sector 1</th>' : '' ?><th>Members</th></tr></thead>
        <tbody>
            <?php foreach ($e['standings'] as $i => $t): ?>
            <tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars((string)$t['name']) ?></td><td><?= number_format((int)$t['score']) ?></td>
                <?= $control ? '<td>' . ((int)$t['control_seconds'] > 0 ? htmlspecialchars(\BNT\Services\GameRules::timeLeft((int)$t['control_seconds'])) : '-') . '</td>' : '' ?>
                <td><?= htmlspecialchars(implode(', ', (array)$t['members'])) ?></td></tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php if ($ship): ?>
<a href="/main" class="btn">Back to Main</a>
<?php else: ?>
<a href="/" class="btn">Log in or sign up</a>
<?php endif; ?>
