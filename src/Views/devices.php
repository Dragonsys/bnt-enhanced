<?php
/** @var array $ship @var ?array $sector @var array $catalogue @var ?string $restriction @var array $links @var int $maxLinks @var int $beaconMax @var array $lastSeen */
$csrf = htmlspecialchars($session->getCsrfToken());
$here = (int)$ship['sector'];
$beacons = (int)($ship['dev_beacon'] ?? 0);
$editors = (int)($ship['dev_warpedit'] ?? 0);
?>
<h2>Special Devices</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Devices are bought at a starbase port. Space beacons, warp editors and genesis torpedoes are used here;
    the others work on their own.
</p>

<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>Device</th><th>You have</th><th>What it does</th></tr></thead>
    <tbody>
    <?php foreach ($catalogue as $dev): ?>
        <tr>
            <td><strong><?= htmlspecialchars($dev['name']) ?></strong></td>
            <td>
                <?php if ($dev['kind'] === 'flag'): ?>
                    <?= $dev['owned'] ? '<span style="color:#2ecc71;">Installed</span>' : '<span style="color:#95a5a6;">No</span>' ?>
                <?php else: ?>
                    <?= number_format((int)$dev['owned']) ?><?= $dev['max'] !== null ? ' / ' . number_format((int)$dev['max']) : '' ?>
                <?php endif; ?>
            </td>
            <td style="font-size: 13px; color:#bdc3c7;"><?= htmlspecialchars($dev['description']) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<?php if ($restriction): ?>
<div class="alert alert-info">Sector <?= $here ?> is <?= htmlspecialchars(preg_replace('/^(in|at) /', '', $restriction)) ?>: beacons, warp editors and genesis torpedoes cannot be used here.</div>
<?php endif; ?>

<h3>Space Beacon</h3>
<?php if (!empty($sector['beacon'])): ?>
    <p>Current beacon in sector <?= $here ?>: <em><?= htmlspecialchars((string)$sector['beacon']) ?></em></p>
<?php endif; ?>
<?php if ($beacons < 1): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">You have no space beacons. Buy them at a starbase.</p>
<?php elseif ($restriction): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">Fly out of Federation space and away from starbases to place a beacon.</p>
<?php else: ?>
<form method="POST" action="/devices/beacon" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 25px; align-items:center;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input aria-label="Space Beacon text" type="text" name="text" required maxlength="<?= $beaconMax ?>" placeholder="Beacon message (up to <?= $beaconMax ?> characters)" style="flex: 1; min-width: 260px;">
    <button type="submit" class="btn">Place beacon in sector <?= $here ?></button>
</form>
<?php endif; ?>

<h3>Warp Editor</h3>
<?php if (!empty($catalogue['warp_editor']['unavailable'])): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;"><?= htmlspecialchars($catalogue['warp_editor']['unavailable']) ?>: they would cut new paths through the corridor.</p>
<?php elseif ($editors < 1): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">You have no warp editors. Buy them at a starbase.</p>
<?php elseif ($restriction): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">Fly out of Federation space and away from starbases to edit warp links.</p>
<?php else: ?>
<p style="color:#95a5a6; margin-bottom: 10px;">
    Each use spends one warp editor. A sector can have at most <?= $maxLinks ?> links, links to Federation space and starbases
    cannot be edited, and a sector always keeps at least one link out.
    Sector <?= $here ?> links to: <?= $links ? implode(', ', array_map(fn($l) => (int)$l['sector_id'], $links)) : 'nothing' ?>.
</p>
<form method="POST" action="/devices/warp-edit" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 25px; align-items:center;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <select aria-label="Warp Editor action" name="action">
        <option value="create">Create a link</option>
        <option value="destroy">Destroy a link</option>
    </select>
    <label>from sector <?= $here ?> to sector <input type="number" name="target" min="1" required style="width: 110px;"></label>
    <label><input type="checkbox" name="both_ways" value="1" checked> both ways</label>
    <button type="submit" class="btn">Use warp editor</button>
</form>
<?php endif; ?>

<h3>Genesis Torpedo</h3>
<p style="color:#95a5a6; margin-bottom: 10px;">
    Sector <?= $here ?> has <?= $planetsHere ?> of at most <?= $maxPlanets ?> planets. A new planet is yours and starts empty:
    bring colonists from a port to make it produce.
</p>
<?php if ($genesisBlocked): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;"><?= htmlspecialchars($genesisBlocked[0]) ?><?= $genesisBlocked[1] === 'NO_DEVICE' ? '. Buy them at a starbase.' : '.' ?></p>
<?php else: ?>
<form method="POST" action="/devices/genesis" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 25px; align-items:center;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input aria-label="New planet name" type="text" name="name" required maxlength="<?= $planetNameMax ?>" placeholder="New planet name" style="min-width: 220px;">
    <button type="submit" class="btn" onclick="return confirm('Launch a genesis torpedo in sector <?= $here ?>?');">Launch genesis torpedo</button>
</form>
<?php endif; ?>

<h3>Survey Probe</h3>
<p class="device-note">
    A probe charts every sector within <?= (int)$surveyRange ?> <?= (int)$surveyRange === 1 ? 'jump' : 'jumps' ?> of the sector you choose: ports, links and defences, as they are now.
    It works from anywhere and is spent when launched. In a Blind Navigation round, choose your own sector or one you have visited, scanned or surveyed.
</p>
<?php if (!empty($catalogue['survey_probe']['unavailable'])): ?>
    <p class="device-note device-note-last"><?= htmlspecialchars($catalogue['survey_probe']['unavailable']) ?>.</p>
<?php elseif ((int)($ship['dev_surveyprobe'] ?? 0) < 1): ?>
    <p class="device-note device-note-last">You have no survey probes. Buy them at a starbase.</p>
<?php else: ?>
<form method="POST" action="/devices/survey" class="device-form">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label>Launch at sector <input type="number" name="sector" min="1" required value="<?= $here ?>" class="device-sector"></label>
    <button type="submit" class="btn">Launch survey probe (<?= (int)$ship['dev_surveyprobe'] ?> left)</button>
</form>
<?php endif; ?>

<?php if (!empty($ship['dev_lssd'])): ?>
<h3>Long-Range Ship Detector</h3>
<div class="table-wrapper">
<table style="margin-bottom: 25px;">
    <thead><tr><th>Sector</th><th>Last ship seen</th><th>When</th></tr></thead>
    <tbody>
    <?php foreach (array_merge([$here], array_map(fn($l) => (int)$l['sector_id'], $links)) as $sid): ?>
        <tr>
            <td><?= $sid ?><?= $sid === $here ? ' (here)' : '' ?></td>
            <?php if (isset($lastSeen[$sid])): ?>
                <td><?= htmlspecialchars($lastSeen[$sid]['character_name']) ?><?= $lastSeen[$sid]['ship_name'] ? ' <small style="opacity:.7">(' . htmlspecialchars((string)$lastSeen[$sid]['ship_name']) . ')</small>' : '' ?></td>
                <td><?= htmlspecialchars(substr($lastSeen[$sid]['time'], 0, 16)) ?></td>
            <?php else: ?>
                <td colspan="2" style="color:#95a5a6;">None recorded</td>
            <?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<div style="margin-top: 20px;"><a href="/main" class="btn">← Back to Main</a></div>
