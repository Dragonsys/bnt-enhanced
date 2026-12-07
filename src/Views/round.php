<?php
/** @var array $round GameRules::summary() @var ?array $ship */
?>
<h2>This Round: <?= htmlspecialchars($round['label']) ?></h2>
<p style="color:#95a5a6; margin-bottom: 15px;"><?= htmlspecialchars($round['tagline']) ?></p>

<div class="alert alert-info" style="margin-bottom: 20px;">
    <?= htmlspecialchars($round['description']) ?><br>
    <strong>How to win:</strong> <?= htmlspecialchars($round['win']) ?> Teams win together: a team's score is the sum of its
    members' scores, and a captain without a team competes alone.
</div>

<table style="margin-bottom: 25px;">
    <tbody>
        <?php if ($round['round_id'] !== null): ?>
        <tr><th style="width: 40%;">Round</th><td><?= (int)$round['round_id'] ?></td></tr>
        <tr><th>Started</th><td><?= htmlspecialchars(substr((string)$round['started_at'], 0, 16)) ?></td></tr>
        <tr><th>Ends</th><td><?= $round['ends_at'] ? htmlspecialchars(substr((string)$round['ends_at'], 0, 16)) . ' (' . htmlspecialchars($round['time_left']) . ' left)' : 'No end set' ?></td></tr>
        <tr><th>Map</th><td><?= htmlspecialchars((string)$round['layout_label']) ?></td></tr>
        <tr><th>Modifiers</th><td><?= htmlspecialchars((string)$round['modifiers']) ?></td></tr>
        <?php foreach ($round['settings'] as $s): ?>
        <?php if ($s['key'] === 'round_hours') { continue; } ?>
        <tr><th><?= htmlspecialchars($s['label']) ?></th><td><?= htmlspecialchars($s['text']) ?></td></tr>
        <?php endforeach; ?>
        <?php else: ?>
        <tr><td>This universe was built before game modes existed: it plays as a Standard round with no end date.</td></tr>
        <?php endif; ?>
    </tbody>
</table>

<?php if ($ship): ?>
<a href="/main" class="btn">Back to Main</a>
<?php else: ?>
<a href="/" class="btn">Log in or sign up</a>
<?php endif; ?>
