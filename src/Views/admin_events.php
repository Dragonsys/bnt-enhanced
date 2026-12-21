<?php
/** @var ?array $active @var array $recent @var array $catalogue @var array $switches */
$title = $title ?? 'Events - Admin';
$showHeader = false;
$heading = 'Galactic events';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$labels = ['events.enabled' => 'Random and server-wide events'];
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, g:i A', strtotime($t))) : '';
?>
<p style="margin-bottom: 15px;">
<?php foreach ($switches as $switchKey => $switchOn): $switchLabel = $labels[$switchKey]; include __DIR__ . '/admin_switch.php'; endforeach; ?>
    <span style="color:#95a5a6;">Each hour: <?= (int)($config['events']['random_chance_pct'] ?? 25) ?>% chance of a random event,
        <?= (int)($config['events']['global_chance_pct'] ?? 4) ?>% chance of a server-wide one (when none is running).
        Pirate raids only target planets holding at least <?= number_format((int)($config['events']['pirate_min_credits'] ?? 1000000000)) ?> credits
        (change it under Admin -> Settings -> Events and combat).</span>
</p>

<h3>Server-wide event</h3>
<?php if ($active): ?>
    <p><strong><?= htmlspecialchars($active['label']) ?></strong>: <?= htmlspecialchars($active['description']) ?>
        Ends <?= $when($active['ends_at']) ?>.</p>
    <form method="POST" action="/admin/events/end" style="margin-bottom: 20px;">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <button class="btn" type="submit" onclick="return confirm('End it now?');">End now</button>
    </form>
<?php else: ?>
    <p style="color:#95a5a6;">None running.</p>
    <form method="POST" action="/admin/events/start" class="npc-form" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom: 20px;">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <select aria-label="Server-wide event kind" name="kind">
            <option value="">Random kind</option>
            <?php foreach ($catalogue['global'] as $k => $d): ?><option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($d['label']) ?></option><?php endforeach; ?>
        </select>
        <label style="margin:0;">Hours <input type="number" name="hours" min="1" max="336" placeholder="random" style="width: 100px;"></label>
        <button class="btn" type="submit">Start</button>
    </form>
<?php endif; ?>

<h3>Random event</h3>
<form method="POST" action="/admin/events/random" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom: 20px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <select aria-label="Random event kind" name="kind">
        <option value="">Any kind</option>
        <?php foreach ($catalogue['random'] as $k => $d): ?><option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($d['label']) ?></option><?php endforeach; ?>
    </select>
    <button class="btn" type="submit" onclick="return confirm('Fire a random event now? It changes the game for real.');">Fire now</button>
</form>

<h3>Kinds</h3>
<table style="margin-bottom: 20px;">
    <thead><tr><th>Kind</th><th>Scope</th><th>Weight</th><th>Effect</th></tr></thead>
    <tbody>
    <?php foreach (['global' => 'server-wide', 'random' => 'local'] as $group => $scope): foreach ($catalogue[$group] as $k => $d): ?>
        <tr><td><?= htmlspecialchars($d['label']) ?> <small style="opacity:.6"><?= htmlspecialchars($k) ?></small></td><td><?= $scope ?></td>
            <td><?= (int)$d['weight'] ?></td><td style="font-size: 13px;"><?= htmlspecialchars($d['about']) ?></td></tr>
    <?php endforeach; endforeach; ?>
    </tbody>
</table>

<h3>Last 30 days</h3>
<table>
    <thead><tr><th>When</th><th>Event</th><th>By</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $e): ?>
        <tr>
            <td style="white-space: nowrap;"><?= $when($e['created_at']) ?></td>
            <td><?= htmlspecialchars($e['label']) ?><?= $e['scope'] === 'global' ? ' (until ' . $when($e['ends_at']) . ')' : '' ?></td>
            <td><?= htmlspecialchars($e['created_by']) ?></td>
            <td style="font-size: 13px;"><?= htmlspecialchars($e['description']) ?> <small style="opacity:.6"><?= htmlspecialchars(json_encode($e['effects'])) ?></small></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="4" style="color:#95a5a6;">No events yet.</td></tr><?php endif; ?>
    </tbody>
</table>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
