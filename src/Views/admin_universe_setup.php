<?php
/** Universe creation and reset (included by admin_universe.php). @var ?array $universeStatus @var array $config */
$st = $universeStatus ?? ['sectors' => (int)$sectorCount, 'links' => 0, 'planets' => 0, 'owned_planets' => 0, 'players' => 0, 'npcs' => 0, 'teams' => 0];
$defaults = $config['universe'] ?? [];
$minSectors = (int)($defaults['min_sectors'] ?? 10);
$maxSectors = (int)($config['game']['sector_max'] ?? 5000);
$maxPlanets = (int)($defaults['max_planets'] ?? 10000);
$csrfU = htmlspecialchars($session->getCsrfToken());
$layoutNotes = [
    'random_web' => 'Every sector linked in a loop plus 2-5 random links each: routes everywhere, no centre.',
    'concentric_rings' => 'A rich, dense core around a Super-Port at sector 1 (sells every commodity, always full), an inner ring, a mid ring and a sparse outer rim. Ports are common and restock fast near the core, rare and slow on the rim; a few spokes lead inward.',
    'the_gauntlet' => 'One long corridor from sector 1 to the last sector, with rare short bypasses and dead-end spurs: whoever holds a stretch of it controls who gets past. Warp editors are not sold or usable.',
    'dead_end_tycoon' => 'Isolated clusters of 10-15 sectors (sector 1\'s cluster is Federation space), joined only by one-way exits and one or two two-way wormholes: the way back home can be long. Every sector can still reach sector 1.',
];
$ironmanDefaults = $config['modifiers']['ironman'] ?? [];
$galaxyDefaults = $config['modifiers']['living_galaxy'] ?? [];
$sizeFields = function () use ($defaults, $minSectors, $maxSectors, $maxPlanets, $layoutNotes, $st, $ironmanDefaults, $galaxyDefaults, $config): string {
    $galaxy = $st['modifiers']['living_galaxy'] ?? null;
    // Ticked when NPCs run now (or, before the first universe, when config npc.enabled is on).
    $galaxyOn = $galaxy !== null || (bool)($st['npc_enabled'] ?? ($config['npc']['enabled'] ?? true));
    $galaxyFields = '<label><input type="checkbox" name="modifiers[living_galaxy]" value="1"' . ($galaxyOn ? ' checked' : '') . '> <strong>Living Galaxy</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 8px 22px;">The NPC factions (Merchant Guild, Federation Police, Xenobe Raiders,'
        . ' Free Captains) trade, patrol and raid this round. Unticked, NPCs kept from the last round stand down until a round with'
        . ' Living Galaxy brings them back. The emergency switches on Admin -> NPCs still work during the round.</p>'
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 0 0 12px 22px;">'
        . '<label>NPC population (%)<br><input type="number" name="modifiers[living_galaxy_population_percent]" min="25" max="400" value="'
        . (int)($galaxy['population_percent'] ?? ($galaxyDefaults['population_percent'] ?? 100)) . '" style="width: 100px;"></label>'
        . '<label><input type="hidden" name="modifiers[living_galaxy_llm]" value="0"><input type="checkbox" name="modifiers[living_galaxy_llm]" value="1"'
        . (($galaxy['llm'] ?? ($galaxyDefaults['llm'] ?? false)) ? ' checked' : '') . '> LLM-controlled NPCs may use a model</label>'
        . '</div>';
    $smugglingOn = isset($st['modifiers']['smuggling']) || (bool)($st['smuggling_enabled'] ?? ($config['contraband']['enabled'] ?? false));
    $smugglingFields = '<label><input type="checkbox" name="modifiers[smuggling]" value="1"' . ($smugglingOn ? ' checked' : '') . '> <strong>Smuggling</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 12px 22px;">' . htmlspecialchars((string)($config['contraband']['name'] ?? 'Void Relics'))
        . ' are bought and sold at black markets. Starbase inspectors confiscate them and fine the ship; with alignment on,'
        . ' every deal costs alignment and carrying them in Federation space makes a ship Wanted. Unticked, black markets are closed this round.</p>';
    $current = $st['modifiers']['ironman'] ?? null;
    $penalty = $current['death_penalty'] ?? ($ironmanDefaults['death_penalty'] ?? 'cooldown_reset');
    $penalties = '';
    foreach (\BNT\Services\UniverseModifiers::DEATH_PENALTIES as $key => $label) {
        $penalties .= '<option value="' . $key . '"' . ($key === $penalty ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
    }
    $modifierFields = '<fieldset style="margin: 12px 0; padding: 10px 14px; border: 1px solid rgba(149,165,166,0.4); border-radius: 6px;">'
        . '<legend>Modifiers</legend>'
        . $galaxyFields
        . $smugglingFields
        . '<label><input type="checkbox" name="modifiers[ironman]" value="1"' . ($current ? ' checked' : '') . '> <strong>Sudden Death / Ironman</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 8px 22px;">No escape pods or emergency warp drives (ships kept from the last round lose them).'
        . ' A destroyed player is knocked out and every planet they owned turns derelict: no owner and no production, its defences'
        . ' and goods left for whoever fights through them. Their sector fighters and mines go rogue and attack everyone.'
        . ' A share of every destroyed ship (NPCs too) drops as salvage: the ship that destroyed it has the first claim,'
        . ' then anyone in the sector may scoop it.</p>'
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin-left: 22px;">'
        . '<label>When a player is destroyed<br><select name="modifiers[ironman_death_penalty]">' . $penalties . '</select></label>'
        . '<label>Cooldown (hours)<br><input type="number" name="modifiers[ironman_cooldown_hours]" min="0" max="720" value="'
        . (int)($current['cooldown_hours'] ?? ($ironmanDefaults['cooldown_hours'] ?? 24)) . '" style="width: 100px;"></label>'
        . '<label>Rogue defences last (hours, 0 = until destroyed)<br><input type="number" name="modifiers[ironman_rogue_defence_hours]" min="0" max="720" value="'
        . (int)($current['rogue_defence_hours'] ?? ($ironmanDefaults['rogue_defence_hours'] ?? 24)) . '" style="width: 100px;"></label>'
        . '<label>Salvage (% of the ship, 0 = none)<br><input type="number" name="modifiers[ironman_salvage_percent]" min="0" max="100" value="'
        . (int)($current['salvage_percent'] ?? ($ironmanDefaults['salvage_percent'] ?? 35)) . '" style="width: 100px;"></label>'
        . '<label>First claim (minutes)<br><input type="number" name="modifiers[ironman_salvage_claim_minutes]" min="0" max="1440" value="'
        . (int)($current['salvage_claim_minutes'] ?? ($ironmanDefaults['salvage_claim_minutes'] ?? 30)) . '" style="width: 100px;"></label>'
        . '<label>Salvage lasts (hours)<br><input type="number" name="modifiers[ironman_salvage_hours]" min="1" max="720" value="'
        . (int)($current['salvage_hours'] ?? ($ironmanDefaults['salvage_hours'] ?? 48)) . '" style="width: 100px;"></label>'
        . '</div></fieldset>';
    $options = '';
    foreach (\BNT\Services\UniverseGenerator::LAYOUTS as $key => $label) {
        $options .= '<option value="' . $key . '"' . ($key === ($st['layout'] ?? 'random_web') ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
    }
    $notes = '';
    foreach (\BNT\Services\UniverseGenerator::LAYOUTS as $key => $label) {
        $notes .= '<li><strong>' . htmlspecialchars($label) . '</strong>: ' . htmlspecialchars($layoutNotes[$key]) . '</li>';
    }
    return '<div style="margin: 10px 0;"><label>Map layout<br><select name="layout" style="width: 260px;">' . $options . '</select></label>'
        . '<ul style="color:#95a5a6; font-size: 13px; margin: 6px 0 0 18px;">' . $notes . '</ul></div>'
        . $modifierFields
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 10px 0;">'
        . '<label>Sectors<br><input type="number" name="sectors" min="' . $minSectors . '" max="' . $maxSectors . '" value="' . (int)($defaults['default_sectors'] ?? 1000) . '" required style="width: 140px;"></label>'
        . '<label>Planets<br><input type="number" name="planets" min="0" max="' . $maxPlanets . '" value="' . (int)($defaults['default_planets'] ?? 200) . '" required style="width: 140px;"></label>'
        . '</div><p style="color:#95a5a6; font-size: 13px;">' . $minSectors . ' to ' . number_format($maxSectors) . ' sectors (config <code>game.sector_max</code>), up to '
        . number_format($maxPlanets) . ' unowned planets. Sector 1 is always a starbase in Federation space.</p>';
};
?>
<?php if ($st['sectors'] === 0): ?>
<div id="universe-setup" style="background: rgba(46, 204, 113, 0.12); border: 1px solid rgba(46, 204, 113, 0.5); padding: 25px; border-radius: 8px; margin-bottom: 30px;">
    <h3>Create the universe</h3>
    <p style="margin: 10px 0;">There is no universe yet, so players cannot start. Create it here; it takes a few seconds.
        (This is the same as running <code>php scripts/create_universe.php</code> on the server.)</p>
    <form action="/admin/universe/create" method="post">
        <input type="hidden" name="csrf_token" value="<?= $csrfU ?>">
        <?= $sizeFields() ?>
        <button type="submit" class="btn">Create universe</button>
    </form>
</div>
<?php else: ?>
<div class="alert alert-info">
    <strong>Universe Status:</strong> <?= htmlspecialchars(\BNT\Services\UniverseGenerator::LAYOUTS[$st['layout'] ?? 'random_web'] ?? '') ?>, <?= number_format($st['sectors']) ?> sectors, <?= number_format($st['links']) ?> warp links,
    <?= number_format($st['planets']) ?> planets (<?= number_format($st['owned_planets']) ?> owned);
    <?= number_format($st['players']) ?> players, <?= number_format($st['npcs']) ?> NPCs, <?= number_format($st['teams']) ?> teams.
    Modifiers: <?= htmlspecialchars(\BNT\Services\UniverseModifiers::describe($st['modifiers'] ?? [])) ?>.
</div>

<div id="universe-setup" style="background: rgba(15, 76, 117, 0.2); padding: 30px; border-radius: 8px; margin-bottom: 30px; border: 1px solid rgba(231, 76, 60, 0.5);">
    <h3 style="color: #e74c3c;">Danger zone: reset the universe</h3>
    <p style="margin: 15px 0;">Builds a new universe in place of this one. Choose what happens to the players:</p>
    <form action="/admin/universe/regenerate" method="post" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $csrfU ?>">
        <label style="display:block; margin: 8px 0;"><input type="radio" name="mode" value="keep_players" required>
            <strong>New map, keep the players</strong>: accounts, ships, credits, IGB balances, teams, bounties and the news stay;
            every ship is moved to sector 1. Planets (owned ones too), sector defences, trade routes and known ports are deleted.</label>
        <label style="display:block; margin: 8px 0;"><input type="radio" name="mode" value="wipe_all" required>
            <strong>Start a new game</strong>: also deletes every player and NPC account with their teams, messages, logs,
            bounties and news. Admin settings, IP bans and announcements stay.</label>
        <?= $sizeFields() ?>
        <div style="display:flex; gap:20px; flex-wrap:wrap; margin: 10px 0;">
            <label>Admin password<br><input type="password" name="admin_password" required autocomplete="current-password" style="width: 200px;"></label>
            <label>Type RESET to confirm<br><input type="text" name="confirm" required pattern="RESET" style="width: 140px;"></label>
        </div>
        <p style="color:#95a5a6; font-size: 13px; margin-bottom: 12px;">This cannot be undone: back up the database first if you may want the old universe back.
            Consider turning on <a href="/admin/maintenance">maintenance mode</a> first so nobody is playing during the switch.</p>
        <button type="submit" class="btn" style="background: rgba(231, 76, 60, 0.5); border-color: #e74c3c;">Reset universe</button>
    </form>
</div>
<?php endif; ?>
