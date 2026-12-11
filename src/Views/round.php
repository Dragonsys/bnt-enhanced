<?php
/** @var array $round GameRules::summary() @var ?array $ship @var ?array $results @var array $standings */
$results ??= null;
$standings ??= [];
$reasons = ['target' => 'held the target score until the countdown ran out', 'time' => 'had the highest score when time ran out',
    'admin' => 'led when the administrators closed the round', 'citadel' => 'held sector 1 long enough to win',
    'hives' => 'destroyed every Xenobe hive together', 'swarm' => 'outlasted the captains: hives still stood when time ran out',
    'planets' => 'took every planet the captains held', 'gate' => 'finished a tier-10 Stellar Gate first',
    'infamy' => 'reached the target Infamy first', 'infamy_time' => 'were the most infamous when time ran out',
    'capital' => 'took the enemy Capital', 'overrun' => 'overran the core around sector 1', 'held_out' => 'held out against every Xenobe wave',
    'bounty' => 'had the target price on their heads first', 'bounty_time' => 'were the most wanted when time ran out',
    'ascension' => 'raised their ships to the target upgrade level first', 'ascension_time' => 'had the most upgrade levels when time ran out'];
?>
<h2>This Round: <?= htmlspecialchars($round['label']) ?></h2>
<p style="color:#95a5a6; margin-bottom: 15px;"><?= htmlspecialchars($round['tagline']) ?></p>

<div class="alert alert-info" style="margin-bottom: 20px;">
    <?= htmlspecialchars($round['description']) ?><br>
    <strong>How to win:</strong> <?= htmlspecialchars($round['win']) ?>
    <?php if (in_array($round['win_condition'], ['exterminate_hives', 'survive_waves'], true)): ?>Every captain plays on the same side: no captain can attack another.
    <?php elseif ($round['win_condition'] === 'destroy_enemy_capital'): ?>Every captain flies for one of the two sides, which win together; a side's score is the sum of its captains' scores.
    <?php elseif ($round['win_condition'] === 'infamy_target'): ?>Teams win together: a team's Infamy is the sum of its members', and a captain without a team competes alone.
    <?php elseif ($round['win_condition'] === 'ascension_level'): ?>Teams win together: a team's upgrade levels are the sum of its members' ships', and a captain without a team competes alone.
    <?php elseif ($round['win_condition'] === 'bounty_target'): ?>Teams win together: a team's bounty is the sum of the bounties on its members, and a captain without a team competes alone.
    <?php else: ?>Teams win together: a team's score is the sum of its members' scores, and a captain without a team competes alone.<?php endif; ?>
</div>

<?php if (!empty($round['rules'])): ?>
<div id="rules" style="margin-bottom: 20px;">
    <h3>Rules this round</h3>
    <ul style="margin-left: 20px;">
        <?php foreach ($round['rules'] as $rule): ?>
        <li><?= htmlspecialchars($rule['text']) ?>
            <?php if ($rule['pages']): ?><small style="color: #95a5a6;">(shown on <?= htmlspecialchars(implode(', ', array_map(fn($p) => \BNT\Services\RuleNotices::PAGES[$p] ?? $p, $rule['pages']))) ?>)</small><?php endif; ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if ($round['over']): ?>
<div class="alert alert-success" style="margin-bottom: 20px;">
    <strong>The round is over.</strong>
    <?php if (!empty($round['winner']['name'])): ?>
        <?= htmlspecialchars($round['winner']['name']) ?> won: they <?= htmlspecialchars($reasons[$round['winner']['reason']] ?? 'won') ?><?php if ($round['winner']['members']): ?>,
        with a score of <?= number_format((int)$round['winner']['score']) ?><?= count($round['winner']['members']) > 1 ? ' (' . htmlspecialchars(implode(', ', $round['winner']['members'])) . ')' : '' ?><?php endif; ?>.
    <?php else: ?>
        Nobody won.
    <?php endif; ?>
    The game is locked until the next round starts. <a href="/hall-of-fame">Hall of Fame</a>
</div>
<?php elseif ($round['countdown']): ?>
<div class="alert alert-error" style="margin-bottom: 20px;">
    <strong>Countdown:</strong> <?= htmlspecialchars((string)$round['countdown']['team']) ?> reached the target score and wins in
    <?= htmlspecialchars($round['countdown']['time_left']) ?> (at <?= htmlspecialchars(substr((string)$round['countdown']['ends_at'], 0, 16)) ?>)
    unless their score drops below it.
</div>
<?php endif; ?>

<table style="margin-bottom: 25px;">
    <tbody>
        <?php if ($round['round_id'] !== null): ?>
        <tr><th style="width: 40%;">Round</th><td><?= (int)$round['round_id'] ?></td></tr>
        <tr><th>Started</th><td><?= htmlspecialchars(substr((string)$round['started_at'], 0, 16)) ?></td></tr>
        <?php if ($round['over']): ?>
        <tr><th>Ended</th><td><?= htmlspecialchars(substr((string)$round['ended_at'], 0, 16)) ?></td></tr>
        <?php else: ?>
        <tr><th>Ends</th><td><?= $round['ends_at'] ? htmlspecialchars(substr((string)$round['ends_at'], 0, 16)) . ' (' . htmlspecialchars($round['time_left']) . ' left)' : 'No end set' ?></td></tr>
        <?php endif; ?>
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

<?php if (!empty($round['citadel']) && !$round['over']): $cit = $round['citadel']; ?>
<h3>Sector <?= (int)$cit['sector'] ?></h3>
<p style="margin-bottom: 10px;">Held by <strong><?= htmlspecialchars($cit['holder'] ?? 'nobody') ?></strong>.
    A team needs <?= htmlspecialchars($cit['target']) ?> in total to win.</p>
<?php if ($cit['teams']): ?>
<table style="margin-bottom: 25px;">
    <thead><tr><th>Team</th><th>Time held</th><th>Of the target</th></tr></thead>
    <tbody>
        <?php foreach ($cit['teams'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td><?= htmlspecialchars($t['time']) ?></td><td><?= (int)$t['percent'] ?>%</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($round['factions']) && !$round['over']): ?>
<h3>The two sides</h3>
<p style="margin-bottom: 10px;">Take the enemy Capital to win. A Capital cannot be attacked while its side holds any of its relays.</p>
<table class="factions-table" style="margin-bottom: 25px;">
    <thead><tr><th>Side</th><th>Captains</th><th>Capital</th><th>Relays held</th></tr></thead>
    <tbody>
        <?php foreach ($round['factions'] as $side): ?>
        <tr><td><?= htmlspecialchars($side['name']) ?></td><td><?= (int)$side['players'] ?></td>
            <td><?php if ($side['capital']): ?><?= htmlspecialchars($side['capital']['name']) ?> (sector <?= (int)$side['capital']['sector'] ?>), <?= $side['shielded'] ? 'shielded' : '<strong>open to attack</strong>' ?><?php else: ?>gone<?php endif; ?></td>
            <td><?= count($side['relays']) ?> of <?= (int)$side['relays_total'] ?><?= $side['relays'] ? ': ' . htmlspecialchars(implode(', ', array_map(fn($r) => $r['name'] . ' (sector ' . $r['sector'] . ')', $side['relays']))) : '' ?></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if (!empty($round['bounty']) && !$round['over']): $bt = $round['bounty']; ?>
<h3>Bounty Target</h3>
<p style="margin-bottom: 10px;">The first team with <?= number_format((int)$bt['target']) ?> credits of bounty on its captains' heads wins.
    Piracy earns Infamy and the Havens' price grows with it; a captain who is destroyed loses their price. Bounties placed by a captain's own team do not count.</p>
<?php if ($bt['teams']): ?>
<table class="bounty-target" style="margin-bottom: 25px;">
    <thead><tr><th>Team</th><th>Bounty</th><th>Of the target</th></tr></thead>
    <tbody>
        <?php foreach ($bt['teams'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td><?= number_format((int)$t['bounty']) ?> credits</td><td><?= (int)$t['percent'] ?>%</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<h3>Most Wanted</h3>
<?php if ($bt['most_wanted']): ?>
<table class="most-wanted" style="margin-bottom: 25px;">
    <thead><tr><th>#</th><th>Captain</th><th>Team</th><th>Infamy</th><th>Bounty</th></tr></thead>
    <tbody>
        <?php foreach ($bt['most_wanted'] as $i => $wnt): ?>
        <tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($wnt['name']) ?></td><td><?= htmlspecialchars((string)($wnt['team'] ?? '-')) ?></td>
            <td><?= number_format($wnt['infamy']) ?></td><td><?= number_format($wnt['bounty']) ?> credits</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p style="margin-bottom: 25px; color:#95a5a6;">Nobody has earned any Infamy yet.</p>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($round['infamy']) && !$round['over']): $inf = $round['infamy']; ?>
<h3>Infamy</h3>
<p style="margin-bottom: 10px;">The first team to <?= number_format((int)$inf['target']) ?> Infamy wins. Infamy comes from destroying ships,
    raiding planets and claiming bounties; trading earns none.</p>
<?php if ($inf['teams']): ?>
<table style="margin-bottom: 25px;">
    <thead><tr><th>Team</th><th>Infamy</th><th>Of the target</th></tr></thead>
    <tbody>
        <?php foreach ($inf['teams'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td><?= number_format((int)$t['infamy']) ?></td><td><?= (int)$t['percent'] ?>%</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<h3>Most Wanted</h3>
<?php if ($inf['most_wanted']): ?>
<table class="most-wanted" style="margin-bottom: 25px;">
    <thead><tr><th>#</th><th>Captain</th><th>Team</th><th>Infamy</th><th>Bounty</th></tr></thead>
    <tbody>
        <?php foreach ($inf['most_wanted'] as $i => $wnt): ?>
        <tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($wnt['name']) ?></td><td><?= htmlspecialchars((string)($wnt['team'] ?? '-')) ?></td>
            <td><?= number_format($wnt['infamy']) ?></td><td><?= number_format($wnt['bounty']) ?> credits</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p style="margin-bottom: 25px; color:#95a5a6;">Nobody has earned any Infamy yet.</p>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($round['ascension']) && !$round['over']): $asc = $round['ascension']; ?>
<h3>Ascension</h3>
<p style="margin-bottom: 10px;"><?= $asc['ceasefire'] ? 'Ceasefire: captains cannot attack each other for another ' . htmlspecialchars($asc['ceasefire_left']) . '.' : 'The ceasefire is over: a destroyed captain starts over in a new ship.' ?>
    The first team whose ships reach <?= number_format((int)$asc['target']) ?> upgrade levels (every component of every member's ship) wins.</p>
<?php if ($asc['teams']): ?>
<table class="ascension" style="margin-bottom: 25px;">
    <thead><tr><th>Team</th><th>Upgrade levels</th><th>Of the target</th></tr></thead>
    <tbody>
        <?php foreach ($asc['teams'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td><?= number_format((int)$t['levels']) ?></td><td><?= (int)$t['percent'] ?>%</td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p style="margin-bottom: 25px; color:#95a5a6;">No captain is playing yet.</p>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($round['wonder']) && !$round['over']): $w = $round['wonder']; ?>
<h3>Stellar Gates</h3>
<p style="margin-bottom: 10px;"><?= $w['ceasefire'] ? 'Ceasefire: captains cannot attack each other for another ' . htmlspecialchars($w['ceasefire_left']) . '.' : 'The ceasefire is over: planets and their gates can be taken.' ?>
    The first team to finish tier <?= (int)$w['tiers'] ?> wins.</p>
<?php if ($w['gates']): ?>
<table style="margin-bottom: 25px;">
    <thead><tr><th>Planet</th><th>Sector</th><th>Owner</th><th>Tier</th><th>Building</th></tr></thead>
    <tbody>
        <?php foreach ($w['gates'] as $g): ?>
        <tr><td><?= htmlspecialchars($g['planet']) ?></td><td><?= (int)$g['sector'] ?></td>
            <td><?= htmlspecialchars((string)($g['owner'] ?? 'nobody')) ?><?= $g['team'] ? ' (' . htmlspecialchars($g['team']) . ')' : '' ?></td>
            <td><?= (int)$g['tier'] ?> / <?= (int)$w['tiers'] ?></td>
            <td><?= $g['building'] ? 'tier ' . ((int)$g['tier'] + 1) . ', done in ' . htmlspecialchars((string)$g['time_left']) : '-' ?></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p style="margin-bottom: 25px; color:#95a5a6;">No gate has been started yet.</p>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($round['last_stand']) && !$round['over']): $ls = $round['last_stand']; ?>
<h3>The last stand</h3>
<p class="last-stand-status" style="margin-bottom: 25px;"><?= $ls['wave'] ? 'Wave ' . (int)$ls['wave'] . ' has come in' : 'No wave has come in yet' ?><?= $ls['next_wave'] !== null ? '; the next arrives in ' . htmlspecialchars($ls['next_wave']) . ' with ' . (int)$ls['next_size'] . ' raiders' : '' ?>.
    <?= (int)$ls['raiders'] ?> swarm raider<?= $ls['raiders'] === 1 ? ' is' : 's are' ?> out and <?= number_format((int)$ls['killed']) ?> destroyed so far.
    The core is sectors <?= htmlspecialchars(implode(', ', $ls['core'])) ?>: <?= (int)$ls['in_core'] ?> raider<?= $ls['in_core'] === 1 ? '' : 's' ?> there now, <?= (int)$ls['limit'] ?> at once overrun it.
    The captains hold <?= number_format((int)$ls['planets']) ?> planet<?= $ls['planets'] === 1 ? '' : 's' ?>.</p>
<?php endif; ?>

<?php if (!empty($round['swarm']) && !$round['over']): $sw = $round['swarm']; ?>
<h3>The Xenobe hives</h3>
<p style="margin-bottom: 10px;"><?= (int)$sw['alive'] ?> of <?= (int)$sw['total'] ?> hives still stand; capture them all to win.
    <?= (int)$sw['raiders'] ?> swarm raider<?= $sw['raiders'] === 1 ? ' is' : 's are' ?> hunting the captains' planets<?= $sw['next_wave'] !== null && $sw['alive'] ? '; the next wave launches in ' . htmlspecialchars($sw['next_wave']) : '' ?>.</p>
<?php if ($sw['hives']): ?>
<table style="margin-bottom: 25px;">
    <thead><tr><th>Hive</th><th>Sector</th></tr></thead>
    <tbody>
        <?php foreach ($sw['hives'] as $h): ?>
        <tr><td><?= htmlspecialchars($h['name']) ?></td><td><?= (int)$h['sector'] ?></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php endif; ?>

<?php $table = $results['standings'] ?? $standings; ?>
<?php if ($table): ?>
<h3><?= $results ? 'Final standings' : 'Standings' ?></h3>
<p style="color:#95a5a6; margin-bottom: 10px;">Teams by total score<?= $results ? '' : ' (updated every minute)' ?>; a captain without a team is listed alone.</p>
<table style="margin-bottom: 25px;">
    <thead><tr><th>#</th><th>Team</th><th>Score</th><th>Members</th></tr></thead>
    <tbody>
        <?php foreach ($table as $i => $team): ?>
        <?php $members = isset($team['members'][0]['name']) ? array_column($team['members'], 'name') : $team['members']; ?>
        <tr><td><?= $i + 1 ?></td><td><?= htmlspecialchars($team['name']) ?></td><td><?= number_format((int)$team['score']) ?></td>
            <td><?= htmlspecialchars(implode(', ', $members)) ?></td></tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<?php if ($ship): ?>
<a href="/main" class="btn">Back to Main</a>
<?php else: ?>
<a href="/" class="btn">Log in or sign up</a>
<?php endif; ?>
