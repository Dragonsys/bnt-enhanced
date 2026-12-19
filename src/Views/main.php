<?php
// $title and $showHeader should be set by controller
ob_start();
?>

<section class="sector-scene <?= \BNT\Core\GameArtwork::sectorTheme((int)$ship['sector']) ?>" aria-label="Sector overview">
    <div class="sector-scene-copy">
        <p class="space-eyebrow">NAVIGATION / <?= $isStarbaseSector ? 'PROTECTED SPACE' : (!empty($contestedSector) ? 'CONTESTED SPACE' : 'DEEP SPACE') ?></p>
        <h2><?= htmlspecialchars($sector['sector_name'] ?? 'Unknown sector') ?></h2>
        <p>Sector <?= (int)$ship['sector'] ?> · <?= count($links) ?> warp links · <?= count($planets) ?> <?= count($planets) === 1 ? 'planet' : 'planets' ?></p>
        <a class="btn" href="/galaxy">Open galaxy map &rarr;</a>
    </div>
    <img class="scene-ship" src="<?= \BNT\Core\GameArtwork::ship($ship['ship_type'] ?? 'balanced') ?>" alt="Your <?= htmlspecialchars($ship['ship_type'] ?? 'balanced') ?> spacecraft" width="1280" height="1280" fetchpriority="high">
    <?php if ($isStarbaseSector): ?>
    <img class="scene-station" src="<?= \BNT\Core\GameArtwork::starbase() ?>" alt="Orbital starbase" width="1280" height="1280">
    <?php elseif (!empty($contestedSector)): ?>
    <img class="scene-station" src="<?= \BNT\Core\GameArtwork::station() ?>" alt="Contested starbase" width="1280" height="1280">
    <?php elseif (($sector['port_type'] ?? 'none') !== 'none'): ?>
    <img class="scene-station" src="<?= \BNT\Core\GameArtwork::station() ?>" alt="Orbital trading station" width="1280" height="1280">
    <?php elseif ($planets): ?>
    <?php $art = \BNT\Core\GameArtwork::sectorPlanetPicture($planets); ?>
    <img class="scene-planet" src="<?= $art['src'] ?>" alt="<?= htmlspecialchars($art['alt']) ?>" width="1280" height="1280">
    <?php endif; ?>
</section>

<?php if (!empty($round) && $round['round_id'] !== null): ?>
<div class="alert alert-info" style="margin-bottom: 20px;">
    <strong><?= htmlspecialchars($round['label']) ?></strong> round<?= $round['over'] ? ' &middot; over' : ($round['ends_at'] ? ' &middot; ' . htmlspecialchars($round['time_left']) . ' left' : '') ?>.
    <?= htmlspecialchars($round['win']) ?> <a href="/round">Round details</a>
    <?php if (!empty($round['infamy']) && !$round['over']): $inf = $round['infamy']; $mine = null;
        foreach ($inf['teams'] as $t) { if ($t['key'] === ((int)$ship['team'] > 0 ? 'team:' . (int)$ship['team'] : 'ship:' . (int)$ship['ship_id'])) { $mine = $t; } }
        $lead = $inf['teams'][0] ?? null; ?>
    <div class="infamy-bar" style="margin-top: 10px;">
        ☠️ Your Infamy: <strong><?= number_format((int)($ship['infamy'] ?? 0)) ?></strong>; your team: <?= number_format((int)($mine['infamy'] ?? 0)) ?> of <?= number_format((int)$inf['target']) ?>.
        <?php if ($lead && $lead['infamy'] > 0): ?>Most infamous: <?= htmlspecialchars($lead['name']) ?> (<?= (int)$lead['percent'] ?>%).<?php endif; ?>
        <div style="background: rgba(255,255,255,0.15); height: 8px; border-radius: 4px; margin-top: 6px;" title="Your team's Infamy">
            <div style="background: #c0392b; height: 8px; border-radius: 4px; width: <?= (int)($mine['percent'] ?? 0) ?>%;"></div>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($round['bounty']) && !$round['over']): $bt = $round['bounty']; $mine = null;
        foreach ($bt['teams'] as $t) { if ($t['key'] === ((int)$ship['team'] > 0 ? 'team:' . (int)$ship['team'] : 'ship:' . (int)$ship['ship_id'])) { $mine = $t; } }
        $lead = $bt['teams'][0] ?? null; ?>
    <div class="bounty-bar" style="margin-top: 10px;">
        💰 The price on your head: <strong><?= number_format((int)($mine['members'][(int)$ship['ship_id']] ?? 0)) ?></strong> credits (Infamy <?= number_format((int)($ship['infamy'] ?? 0)) ?>);
        your team: <?= number_format((int)($mine['bounty'] ?? 0)) ?> of <?= number_format((int)$bt['target']) ?>.
        <?php if ($lead && $lead['bounty'] > 0): ?>Most wanted: <?= htmlspecialchars($lead['name']) ?> (<?= (int)$lead['percent'] ?>%).<?php endif; ?>
        <div style="background: rgba(255,255,255,0.15); height: 8px; border-radius: 4px; margin-top: 6px;" title="Your team's bounty">
            <div style="background: #f1c40f; height: 8px; border-radius: 4px; width: <?= (int)($mine['percent'] ?? 0) ?>%;"></div>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($round['ascension']) && !$round['over']): $asc = $round['ascension']; $mine = null;
        foreach ($asc['teams'] as $t) { if ($t['key'] === ((int)$ship['team'] > 0 ? 'team:' . (int)$ship['team'] : 'ship:' . (int)$ship['ship_id'])) { $mine = $t; } }
        $lead = $asc['teams'][0] ?? null; ?>
    <div class="ascension-bar" style="margin-top: 10px;">
        <?= $asc['ceasefire'] ? '🕊️ Ceasefire for another ' . htmlspecialchars($asc['ceasefire_left']) . '.' : '⚔️ The ceasefire is over.' ?>
        Your ship: <strong><?= number_format((int)($mine['members'][(int)$ship['ship_id']] ?? 0)) ?></strong> upgrade levels;
        your team: <?= number_format((int)($mine['levels'] ?? 0)) ?> of <?= number_format((int)$asc['target']) ?>.
        <?php if ($lead && $lead['levels'] > 0): ?>Most advanced: <?= htmlspecialchars($lead['name']) ?> (<?= (int)$lead['percent'] ?>%).<?php endif; ?>
        <div style="background: rgba(255,255,255,0.15); height: 8px; border-radius: 4px; margin-top: 6px;" title="Your team's upgrade levels">
            <div style="background: #3498db; height: 8px; border-radius: 4px; width: <?= (int)($mine['percent'] ?? 0) ?>%;"></div>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($round['wonder']) && !$round['over']): $w = $round['wonder']; $top = $w['gates'][0] ?? null; ?>
    <div class="wonder-bar" style="margin-top: 10px;">
        <?= $w['ceasefire'] ? '🕊️ Ceasefire for another ' . htmlspecialchars($w['ceasefire_left']) . '.' : '⚔️ The ceasefire is over.' ?>
        <?php if ($top): ?>Leading Stellar Gate: <?= htmlspecialchars($top['planet']) ?> in sector <?= (int)$top['sector'] ?>, tier <?= (int)$top['tier'] ?> of <?= (int)$w['tiers'] ?>.<?php else: ?>No Stellar Gate started yet.<?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($round['factions']) && !$round['over']): $mySide = null; $enemy = null;
        foreach ($round['factions'] as $f) { if ($f['team'] === (int)$ship['team']) { $mySide = $f; } else { $enemy = $f; } } ?>
    <div class="factions-bar" style="margin-top: 10px;">
        <?php if ($mySide): ?>⚔️ You fly for <strong><?= htmlspecialchars($mySide['name']) ?></strong>; your side holds <?= count($mySide['relays']) ?> of <?= (int)$mySide['relays_total'] ?> relays.<?php endif; ?>
        <?php if ($enemy && $enemy['capital']): ?>The enemy <?= htmlspecialchars($enemy['capital']['name']) ?> is in sector <?= (int)$enemy['capital']['sector'] ?>: <?= $enemy['shielded'] ? 'shielded by ' . count($enemy['relays']) . ' relay' . (count($enemy['relays']) === 1 ? '' : 's') : '<strong>open to attack</strong>' ?>.<?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if (!empty($round['last_stand']) && !$round['over']): $ls = $round['last_stand']; ?>
    <div class="last-stand-bar" style="margin-top: 10px;">
        🛡️ <?= $ls['wave'] ? 'Wave <strong>' . (int)$ls['wave'] . '</strong>' : 'No wave yet' ?>; <?= (int)$ls['raiders'] ?> swarm raider<?= $ls['raiders'] === 1 ? '' : 's' ?> out<?= $ls['next_wave'] !== null ? ', the next wave in ' . htmlspecialchars($ls['next_wave']) : '' ?>.
        The core (sectors <?= htmlspecialchars(implode(', ', $ls['core'])) ?>): <strong><?= (int)$ls['in_core'] ?> of <?= (int)$ls['limit'] ?></strong> raiders to overrun it.
    </div>
    <?php endif; ?>
    <?php if (!empty($round['swarm']) && !$round['over']): $sw = $round['swarm']; ?>
    <div class="swarm-bar" style="margin-top: 10px;">
        🐝 <strong><?= (int)$sw['alive'] ?> of <?= (int)$sw['total'] ?></strong> Xenobe hives still stand;
        <?= (int)$sw['raiders'] ?> swarm raider<?= $sw['raiders'] === 1 ? '' : 's' ?> hunting<?= $sw['next_wave'] !== null && $sw['alive'] ? ', next wave in ' . htmlspecialchars($sw['next_wave']) : '' ?>.
    </div>
    <?php endif; ?>
    <?php if (!empty($round['citadel']) && !$round['over']): $cit = $round['citadel']; $mine = null;
        foreach ($cit['teams'] as $t) { if ($t['key'] === ((int)$ship['team'] > 0 ? 'team:' . (int)$ship['team'] : 'ship:' . (int)$ship['ship_id'])) { $mine = $t; } }
        $lead = $cit['teams'][0] ?? null; ?>
    <div class="citadel-bar" style="margin-top: 10px;">
        Sector <?= (int)$cit['sector'] ?> is held by <strong><?= htmlspecialchars($cit['holder'] ?? 'nobody') ?></strong>.
        Your team: <?= htmlspecialchars($mine['time'] ?? 'no time yet') ?> of <?= htmlspecialchars($cit['target']) ?>.
        <?php if ($lead): ?>Leader: <?= htmlspecialchars($lead['name']) ?> (<?= (int)$lead['percent'] ?>%).<?php endif; ?>
        <div style="background: rgba(255,255,255,0.15); height: 8px; border-radius: 4px; margin-top: 6px;" title="Your team's time holding the sector">
            <div style="background: #e67e22; height: 8px; border-radius: 4px; width: <?= (int)($mine['percent'] ?? 0) ?>%;"></div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($customs)): ?>
<div class="alert alert-error" style="background: rgba(231, 76, 60, 0.25); border-color: #e74c3c; margin-bottom: 20px;">
    <strong>🚨 Customs stop</strong><br>
    <?= htmlspecialchars($customs['message']) ?> You cannot move or deal in <?= htmlspecialchars($contrabandName) ?> until you answer.
    If you have not answered by <?= htmlspecialchars(substr($customs['expires_at'], 11, 5)) ?>, customs treats it as a submission.
    <div style="display: flex; gap: 10px; flex-wrap: wrap; margin-top: 10px;">
        <?php foreach ([
            'submit' => 'Submit: lose ' . number_format($customs['units']) . ' units, fine ' . number_format($customs['fine']) . ' cr',
            'bribe' => 'Bribe: ' . number_format($customs['bribe']) . ' cr, keep the cargo',
            'flee' => 'Flee: ' . $customs['flee_chance'] . '% chance' . ($alignmentService && $alignmentService->enabled() ? ', Wanted if you get away' : ''),
        ] as $choice => $label): ?>
        <form action="/customs/<?= $choice ?>" method="post" style="display: inline;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <button type="submit" class="btn"><?= htmlspecialchars($label) ?></button>
        </form>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($contestedSector)): ?>
<div class="alert alert-error" style="margin-bottom: 20px;">
    <strong>⚔️ Contested Starbase</strong><br>
    Citadel Control: this starbase is no safe zone. Ships and planets here can be attacked and sector defences laid;
    the starbase still trades and sells equipment.
</div>
<?php endif; ?>

<?php if ($isStarbaseSector): ?>
<div class="alert alert-success" style="background: rgba(46, 204, 113, 0.3); border-color: #2ecc71; margin-bottom: 20px;">
    <strong>🛡️ Starbase Sector</strong><br>
    You are in a protected starbase sector. No combat, attacks, or defense deployment is allowed here.
    You are completely safe from enemy attacks while in this sector. Ship upgrades and equipment purchases are available.
    <?php if (!empty($towNote)): ?><br><?= htmlspecialchars($towNote) ?><?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($alignmentService) && $alignmentService->enabled()): ?>
<?php $myTier = $alignmentService->rules()->label((int)$ship['alignment']); $iAmWanted = $alignmentService->isWanted($ship); ?>
<div class="alert alert-info" style="margin-bottom: 20px; display:flex; justify-content:space-between; flex-wrap:wrap; gap:10px;">
    <span>
        Alignment:
        <strong style="color: <?= $alignmentService->rules()->color((int)$ship['alignment']) ?>;"><?= htmlspecialchars($myTier) ?></strong>
        (<?= number_format((int)$ship['alignment']) ?>)
        <?php if ($iAmWanted): ?><span style="background:#c0392b;color:#fff;border-radius:3px;padding:0 6px;margin-left:8px;">WANTED</span><?php endif; ?>
    </span>
    <a href="/alignment">Details &rarr;</a>
</div>
<?php endif; ?>

<?php include __DIR__ . '/turn_cap_notice.php'; ?>

<?php if (!empty($upgradeTarget)): ?>
<div class="alert <?= $upgradeTarget['ready'] ? 'alert-success' : 'alert-info' ?>" id="upgrade-target" style="margin-bottom: 20px;">
    🎯 Saving for <?= htmlspecialchars(\BNT\Services\UpgradeTarget::describe($upgradeTarget)) ?> <a href="/upgrades">Upgrades &rarr;</a>
</div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Turns</div>
        <div class="stat-value"><?= number_format($ship['turns']) ?></div>
        <?php if (isset($turnCap)): ?><small style="color:#95a5a6;">of <?= number_format($turnCap['max']) ?><?= $turnCap['state'] === 'full' ? ', full' : ($turnCap['full_in'] !== null ? ', full in ' . htmlspecialchars($turnCap['full_in']) : '') ?></small><?php endif; ?>
    </div>
    <div class="stat-card">
        <div class="stat-label">Credits</div>
        <div class="stat-value"><?= number_format($ship['credits']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Score</div>
        <div class="stat-value"><?= number_format($ship['score']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Holds</div>
        <div class="stat-value"><?= number_format($usedHolds) ?> / <?= number_format($maxHolds) ?></div>
    </div>
</div>

<?php if ($sector['beacon']): ?>
<div class="alert alert-info">
    <strong>Beacon:</strong> <?= htmlspecialchars($sector['beacon']) ?>
</div>
<?php endif; ?>

<h3>Navigation Links</h3>
<form method="get" action="/navigation" style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-top: 10px;">
    <label for="plot-to">Plot a course (warp or realspace) to sector</label>
    <input id="plot-to" type="number" name="to" min="1" required style="width: 110px;">
    <button type="submit" class="btn">Plot course</button>
    <a href="/scan/long-range" class="btn">Long-range scan</a>
</form>
<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; margin: 20px 0;">
    <?php foreach ($links as $link): ?>
    <form action="/move/<?= (int)$link['sector_id'] ?>" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="width: 100%;">
            Sector <?= (int)$link['sector_id'] ?>
            <?php if ($link['port_type'] !== 'none'): ?>
            <br><small>[<?= htmlspecialchars($link['port_type']) ?>]</small>
            <?php endif; ?>
            <?php if ($link['is_starbase'] ?? false): ?>
            <br><small style="color: #2ecc71;">🛡️ Starbase</small>
            <?php endif; ?>
        </button>
    </form>
    <?php endforeach; ?>
</div>
<?php $hazardItems = $hazardBanner ?? []; include __DIR__ . '/hazard_summary.php'; ?>

<?php if (!empty($salvage)): ?>
<h3>Salvage</h3>
<table>
    <thead>
        <tr>
            <th>Wreck of / debris</th>
            <th>Contents</th>
            <th>Claim</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($salvage as $wreck): ?>
        <tr>
            <td><?= htmlspecialchars((string)$wreck['from_name']) ?></td>
            <td><?= htmlspecialchars(\BNT\Services\SalvageService::describe($wreck, $contrabandName)) ?></td>
            <td>
                <?php if ($wreck['can_claim']): ?>
                <form action="/salvage/<?= (int)$wreck['salvage_id'] ?>/claim" method="post" style="display: inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <button type="submit" class="btn">Scoop (1 turn)</button>
                </form>
                <?php else: ?>
                <span style="color: #95a5a6;"><?= htmlspecialchars((string)($wreck['claim_name'] ?? 'Another ship')) ?> has the first claim until <?= htmlspecialchars(substr((string)$wreck['claim_until'], 11, 5)) ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if (!empty($planets)): ?>
<h3>Planets in This Sector</h3>
<table>
    <thead>
        <tr>
            <th>Name</th>
            <th>Owner</th>
            <th>Base</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($planets as $planet): ?>
        <tr>
            <td><?= htmlspecialchars($planet['planet_name']) ?></td>
            <td><?= $planet['owner'] ? htmlspecialchars($planet['owner_name']) : (!empty($planet['independent_since']) ? 'Independent' : (!empty($planet['derelict']) ? 'Derelict' : 'Unowned')) ?></td>
            <td><?= $planet['base'] ? 'Yes' : 'No' ?></td>
            <td>
                <a href="/planet/<?= (int)$planet['planet_id'] ?>" class="btn">View</a>
                <?php if ($planet['owner'] == 0 || $planet['owner'] == $ship['ship_id']): ?>
                <form action="/land/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <button type="submit" class="btn">Land</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if ($sector['port_type'] !== 'none' || $isStarbaseSector || !empty($contestedSector)): ?>
<div style="margin-top: 30px;">
    <h3>Port<?php if ($sector['port_type'] !== 'none'): ?> - <?= htmlspecialchars(ucfirst($sector['port_type'])) ?> Trade<?php else: ?> - Starbase<?php endif; ?></h3>
    <a href="/port" class="btn">Enter Port</a>
</div>
<?php endif; ?>

<?php if (!empty($shipsInSector)): ?>
<h3>Ships in This Sector</h3>
<table>
    <thead>
        <tr>
            <th>Name</th>
            <th>Score</th>
            <th>Team</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($shipsInSector as $otherShip): ?>
        <tr>
            <td><?= \BNT\Core\ViewHelper::shipName($otherShip, $alignmentService ?? null) ?> <small style="opacity:.7"><?= htmlspecialchars(\BNT\Core\ViewHelper::tierLabel($otherShip, $alignmentService ?? null)) ?></small></td>
            <td><?= number_format($otherShip['score']) ?></td>
            <td><?= $otherShip['team'] ? 'Team #' . $otherShip['team'] : 'None' ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<div style="margin-top: 30px;">
    <h3>Ship Status</h3>
    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px;">
        <div>Ore: <?= number_format($ship['ship_ore']) ?></div>
        <div>Organics: <?= number_format($ship['ship_organics']) ?></div>
        <div>Goods: <?= number_format($ship['ship_goods']) ?></div>
        <div>Energy: <?= number_format($ship['ship_energy']) ?></div>
        <div>Colonists: <?= number_format($ship['ship_colonists']) ?></div>
        <div>Fighters: <?= number_format($ship['ship_fighters']) ?></div>
    </div>
</div>

<?php
$content = ob_get_clean();
// Variables should be in scope from controller's extract(), but ensure they're available
// The layout needs $ship, $session, $title, and $showHeader
include __DIR__ . '/layout.php';
?>
