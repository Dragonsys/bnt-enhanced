<?php
/** @var bool $enabled @var ?array $active @var array $recent @var array $catalogue */
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, g:i A', strtotime($t))) : '';
?>
<h2>Galactic Events</h2>

<?php if (!$enabled): ?>
    <div class="alert alert-info">Galactic events are turned off on this server.</div>
<?php else: ?>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Now and then the galaxy throws something at its captains: a plague on a crowded planet, a storm, a meteor swarm, pirates after a rich planet, a
    boom. Every so often a server-wide event changes the rules for everyone for a day or two.
    Everything that happens is also reported in the <a href="/news">news</a>.
</p>

<h3>Right now</h3>
<?php if ($active): ?>
    <div class="stat-card" style="margin-bottom: 25px; border-color: #3498db;">
        <div class="stat-label"><?= htmlspecialchars($active['label']) ?></div>
        <div style="margin: 6px 0;"><?= htmlspecialchars($active['description']) ?></div>
        <div style="color:#95a5a6; font-size: 13px;">Started <?= $when($active['starts_at']) ?> &middot; ends <?= $when($active['ends_at']) ?></div>
    </div>
<?php else: ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">No server-wide event is running.</p>
<?php endif; ?>

<h3>Recent events</h3>
<?php if (!$recent): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">Nothing has happened in the last week.</p>
<?php else: ?>
<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>When</th><th>Event</th><th>What happened</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $e): ?>
        <tr>
            <td style="white-space: nowrap;"><?= $when($e['created_at']) ?></td>
            <td><strong><?= htmlspecialchars($e['label']) ?></strong><?= $e['scope'] === 'global' ? ' <small style="opacity:.7">(galaxy-wide)</small>' : '' ?></td>
            <td style="font-size: 13px;"><?= htmlspecialchars($e['description']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<h3>What can happen</h3>
<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>Event</th><th>Scope</th><th>Effect</th></tr></thead>
    <tbody>
    <?php foreach (['global' => 'Galaxy-wide', 'random' => 'One place'] as $group => $scope): ?>
        <?php foreach ($catalogue[$group] as $k): if ((int)$k['weight'] <= 0) continue; ?>
            <tr><td><?= htmlspecialchars($k['label']) ?></td><td><?= $scope ?></td><td style="font-size: 13px;"><?= htmlspecialchars($k['about']) ?></td></tr>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p style="color:#95a5a6; font-size: 13px;">Plagues, storms and meteor swarms never hit players under newbie protection. Pirate raids do not spare anyone: any planet holding a fortune can be raided, so strong defences and a base help.</p>
<?php endif; ?>

<div style="margin-top: 20px;"><a href="/main" class="btn">← Back to Main</a></div>
