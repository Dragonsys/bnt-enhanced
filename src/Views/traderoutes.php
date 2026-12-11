<?php
/** @var array $ship @var array $routes @var ?array $lastRun @var float $turnCost @var int $holds @var array $planets */
$endLabel = function (array $r, string $p): string {
    $sector = '<strong>' . (int)$r[$p . '_sector'] . '</strong> ';
    return !empty($r[$p . '_planet_id'])
        ? $sector . '🪐 ' . htmlspecialchars((string)$r[$p . '_planet_name'])
        : $sector . htmlspecialchars(ucfirst((string)$r[$p . '_port']))
            . (!empty($r[$p . '_prices_ago']) ? ' <small style="color:' . (!empty($r[$p . '_prices_stale']) ? '#7f8c8d' : '#95a5a6') . ';">(prices '
                . htmlspecialchars((string)$r[$p . '_prices_ago']) . ')</small>' : '');
};
$csrf = htmlspecialchars($session->getCsrfToken());
$here = (int)$ship['sector'];
$fmtCredits = fn(int $n): string => ($n >= 0 ? '+' : '-') . number_format(abs($n));
?>
<h2>Trade Routes</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    A trade route links two trading ports that sell different goods, or a trading port and a planet: one of yours, or one a
    teammate shares with your team.
    Each run trades at the end you are at (sells what you brought from the other end, then fills your free holds with
    this port's product), flies to the other end along the shortest warp path, and sells there. Run it again to fly back.
    From a planet, a run loads the planet's ore, organics, goods and energy that the port buys and sells them there;
    the way back is empty unless the route supplies the planet with the port's product.
    Routes only trade their two goods and stop early for mines, sector fighters, hostile ships, a lack of turns,
    or when a load would not make a profit.
</p>

<div class="stat-grid" style="margin-bottom: 25px;">
    <div class="stat-card"><div class="stat-label">Current sector</div><div class="stat-value"><?= $here ?></div></div>
    <div class="stat-card"><div class="stat-label">Turns</div><div class="stat-value"><?= number_format((int)$ship['turns']) ?></div></div>
    <div class="stat-card"><div class="stat-label">Turns per jump</div><div class="stat-value"><?= rtrim(rtrim(number_format($turnCost, 2), '0'), '.') ?></div></div>
    <div class="stat-card"><div class="stat-label">Cargo holds</div><div class="stat-value"><?= number_format($holds) ?></div></div>
    <div class="stat-card"><div class="stat-label">Credits</div><div class="stat-value"><?= number_format((int)$ship['credits']) ?></div></div>
</div>

<?php if ($lastRun && !empty($lastRun['runs'])): ?>
<h3>Last run</h3>
<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>#</th><th>Trip</th><th>Trades</th><th>Turns</th><th>Profit</th><th>Result</th></tr></thead>
    <tbody>
    <?php foreach ($lastRun['runs'] as $i => $run): ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><?= (int)$run['from'] ?> → <?= (int)$run['to'] ?></td>
            <td>
                <?php foreach ($run['trades'] as $t): ?>
                    <div>
                        <?php if ($t['error']): ?>
                            <span style="color:#e74c3c;"><?= htmlspecialchars(ucfirst($t['action']) . ' ' . $t['commodity'] . ': ' . $t['error']) ?></span>
                        <?php else: ?>
                            <?= htmlspecialchars(ucfirst($t['action'])) ?> <?= number_format((int)$t['amount']) ?> <?= htmlspecialchars($t['commodity']) ?>
                            at <?= (int)$t['sector'] ?><?= in_array($t['action'], ['load', 'unload'], true) ? ' (planet)' : ' (' . $fmtCredits((int)$t['credits']) . ')' ?>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <?php if (!$run['trades']): ?><span style="color:#95a5a6;">none</span><?php endif; ?>
            </td>
            <td><?= (int)$run['turns_used'] ?></td>
            <td style="color: <?= $run['profit'] >= 0 ? '#2ecc71' : '#e74c3c' ?>;"><?= $fmtCredits((int)$run['profit']) ?></td>
            <td><?= $run['completed'] ? 'Completed' : '<span style="color:#e74c3c;">' . htmlspecialchars((string)$run['reason']) . '</span>' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<h3>Your routes (<?= count($routes) ?> of <?= $maxRoutes ?>)</h3>
<?php if (!$routes): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">You have no trade routes yet. Create one below.</p>
<?php else: ?>
<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>Route</th><th>Ends</th><th>Travel (turns)</th><th>Runs</th><th>Total profit</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($routes as $r): ?>
        <?php
        $a = (int)$r['source_sector'];
        $b = (int)$r['dest_sector'];
        $next = $here === $a ? $r['turns_out'] : ($here === $b ? $r['turns_back'] : null);
        ?>
        <tr>
            <td><?= htmlspecialchars((string)($r['name'] ?? '')) ?: '<span style="color:#95a5a6;">Route ' . (int)$r['traderoute_id'] . '</span>' ?></td>
            <td>
                <?= $endLabel($r, 'source') ?>
                ↔
                <?= $endLabel($r, 'dest') ?>
                <?php if (!empty($r['supply_planet'])): ?><div><small style="color:#95a5a6;">Supplies the planet</small></div><?php endif; ?>
            </td>
            <td>
                <?php if ($r['move_type'] === 'realspace'): ?>
                    <?php if ($r['turns_out'] === null): ?>
                        <span style="color:#e74c3c;">Realspace off</span>
                    <?php else: ?>
                        Realspace, <?= number_format((float)$r['distance'], 1) ?> ly (<?= (int)$r['turns_out'] ?> each way)
                    <?php endif; ?>
                <?php elseif ($r['hops_out'] === null || $r['hops_back'] === null): ?>
                    <span style="color:#e74c3c;">No warp path</span>
                <?php else: ?>
                    <?= (int)$r['hops_out'] ?> out (<?= (int)$r['turns_out'] ?>), <?= (int)$r['hops_back'] ?> back (<?= (int)$r['turns_back'] ?>)
                <?php endif; ?>
            </td>
            <td><?= number_format((int)$r['times_run']) ?></td>
            <td style="color: <?= (int)$r['total_profit'] >= 0 ? '#2ecc71' : '#e74c3c' ?>;"><?= $fmtCredits((int)$r['total_profit']) ?></td>
            <td style="white-space: nowrap;">
                <?php if ($r['at_endpoint'] && $next !== null): ?>
                    <form method="POST" action="/traderoutes/<?= (int)$r['traderoute_id'] ?>/run" style="display:inline-flex; gap:6px; align-items:center;">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <select aria-label="Number of runs" name="times" title="Number of runs">
                            <?php for ($n = 1; $n <= $maxRuns; $n++): ?>
                                <option value="<?= $n ?>"><?= $n ?>×</option>
                            <?php endfor; ?>
                        </select>
                        <button type="submit" class="btn">Run</button>
                    </form>
                    <div><small style="color:#95a5a6;">Next trip: <?= (int)$next ?> turns</small></div>
                <?php else: ?>
                    <small style="color:#95a5a6;">Fly to sector <?= $a ?> or <?= $b ?> to run</small>
                <?php endif; ?>
                <form method="POST" action="/traderoutes/<?= (int)$r['traderoute_id'] ?>/delete" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button type="submit" class="btn" style="color:#e74c3c; border-color: rgba(231,76,60,.5);" onclick="return confirm('Delete this trade route?');">Delete</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?php if (isset($ranking)): ?>
<h3 id="ranking">Best routes from the prices you saw</h3>
<?php if (!$ranking['enabled']): ?>
<p style="color:#95a5a6;"><?= htmlspecialchars((string)$ranking['off_reason']) ?> Use your <a href="/known-ports">known ports</a> to plan routes yourself.</p>
<?php else: ?>
<p style="color:#95a5a6; margin-bottom: 10px;">
    Ranked by credits per turn for one round trip with your <?= number_format($holds) ?> holds, from the prices your ship saved
    when it docked or traded at each port. Prices may have changed since; ports you have only seen from a distance are not
    included, and neither are prices older than <?= (int)$ranking['stale_hours'] ?> hours<?= $ranking['stale'] > 0 ? ' (' . (int)$ranking['stale'] . ' port' . ($ranking['stale'] === 1 ? '' : 's') . ' left out)' : '' ?>.
</p>
<?php if (!$ranking['routes']): ?>
<p style="color:#95a5a6;">No profitable loop yet among the <?= (int)$ranking['ports'] ?> port<?= $ranking['ports'] === 1 ? '' : 's' ?> with fresh prices. Dock at more ports to learn their prices.</p>
<?php else: ?>
<div style="overflow-x:auto; margin-bottom: 25px;">
<table>
    <thead><tr><th>Ports</th><th>Out</th><th>Back</th><th>Turns</th><th>Per trip</th><th>Per turn</th><th>Prices</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($ranking['routes'] as $rr): ?>
    <?php $legText = fn(?array $l): string => $l === null ? 'empty' : htmlspecialchars(ucfirst($l['commodity'])) . ' ' . number_format($l['buy']) . ' &rarr; ' . number_format($l['sell']); ?>
        <tr>
            <td><strong><?= (int)$rr['source'] ?></strong> <?= htmlspecialchars(ucfirst($rr['source_port'])) ?> &harr; <strong><?= (int)$rr['dest'] ?></strong> <?= htmlspecialchars(ucfirst($rr['dest_port'])) ?></td>
            <td><?= $legText($rr['outbound']) ?></td>
            <td><?= $legText($rr['return']) ?></td>
            <td><?= (int)$rr['turns'] ?></td>
            <td><?= number_format($rr['profit']) ?></td>
            <td><strong><?= number_format($rr['profit_per_turn']) ?></strong></td>
            <td><small style="color:#95a5a6;"><?= htmlspecialchars($rr['prices_ago']) ?></small></td>
            <td>
                <?php if (count($routes) < $maxRoutes): ?>
                <form method="POST" action="/traderoutes" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="source" value="<?= (int)$rr['source'] ?>">
                    <input type="hidden" name="destination" value="<?= (int)$rr['dest'] ?>">
                    <input type="hidden" name="source_planet" value=""><input type="hidden" name="destination_planet" value="">
                    <button type="submit" class="btn" style="padding: 4px 10px;">Create route</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<?php if (count($routes) < $maxRoutes): ?>
<?php
$planetSelect = function (string $name) use ($planets): string {
    if (!$planets) {
        return '<input type="hidden" name="' . $name . '" value="">port in';
    }
    $html = '<select name="' . $name . '"><option value="">port in</option>';
    foreach ($planets as $p) {
        $html .= '<option value="' . (int)$p['planet_id'] . '">planet ' . htmlspecialchars((string)$p['planet_name']) . ' (' . (int)$p['sector_id'] . ')'
            . (!empty($p['shared']) ? ' - team, ' . htmlspecialchars((string)$p['owner_name']) : '') . '</option>';
    }
    return $html . '</select>';
};
?>
<h3>Create a route</h3>
<p style="color:#95a5a6; margin-bottom: 10px;">
    Pick two sectors with trading ports that sell different goods, or a port and a planet (yours, or one shared with your team), at most <?= $maxHops ?> jumps apart.
    Team planets are shared by their owners from the planet's management page.
    <?php if ($realspaceOn): ?>A realspace route flies straight between its ends, whatever the warp links, for turns set by the distance and your engines.<?php endif; ?>
    Port types are shown on the <a href="/galaxy" style="color:#3498db;">galaxy map</a>.
</p>
<form method="POST" action="/traderoutes" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 30px; align-items:center;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label>From <?= $planetSelect('source_planet') ?> sector <input type="number" name="source" min="1" value="<?= $here ?>" style="width: 110px;"></label>
    <label>To <?= $planetSelect('destination_planet') ?> sector <input type="number" name="destination" min="1" style="width: 110px;"></label>
    <?php if ($planets): ?><label title="On the way to the planet, buy the port's product and unload it at the planet"><input type="checkbox" name="supply" value="1"> supply the planet</label><?php endif; ?>
    <?php if ($realspaceOn): ?>
    <label>by <select name="move_type"><option value="warp">warp</option><option value="realspace">realspace</option></select></label>
    <?php endif; ?>
    <input aria-label="Name (optional)" type="text" name="name" placeholder="Name (optional)" maxlength="40">
    <button type="submit" class="btn">Create route</button>
</form>
<?php endif; ?>

<div style="margin-top: 20px;"><a href="/main" class="btn">← Back to Main</a></div>
