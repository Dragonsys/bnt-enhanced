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
        . ' are bought and sold at black markets. Starbase inspectors, Federation scanners and police ships find them by chance and'
        . ' stop the ship at customs (submit, bribe or flee); shielded cargo holds hide some, and seized cargo can be handed in at'
        . ' starbases. With alignment on, every deal costs alignment. Unticked, black markets are closed this round.</p>';
    $scarcity = $st['modifiers']['scarcity'] ?? null;
    $scarcityDefaults = $config['modifiers']['scarcity'] ?? [];
    $scarcityValue = fn(string $k, int $def): int => (int)($scarcity[$k] ?? ($scarcityDefaults[$k] ?? $def));
    $scarcityFields = '<label><input type="checkbox" name="modifiers[scarcity]" value="1"' . ($scarcity ? ' checked' : '') . '> <strong>Scarcity</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 8px 22px;">Ports restock more slowly, and each port can trade only so'
        . ' many units this round, bought and sold together. Each port draws its limit at random between the two numbers, times'
        . ' its zone: Federation space half, the Free Trade Zone three quarters, the War Zone one and a half. A port that reaches'
        . ' its limit stops trading until the next round.</p>'
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 0 0 12px 22px;">'
        . '<label>Smallest port limit (units)<br><input type="number" name="modifiers[scarcity_quota_min]" min="1000" max="100000000" value="'
        . $scarcityValue('quota_min', 200000) . '" style="width: 130px;"></label>'
        . '<label>Largest port limit (units)<br><input type="number" name="modifiers[scarcity_quota_max]" min="1000" max="100000000" value="'
        . $scarcityValue('quota_max', 800000) . '" style="width: 130px;"></label>'
        . '<label>Restocking (% of normal)<br><input type="number" name="modifiers[scarcity_restock_percent]" min="0" max="100" value="'
        . $scarcityValue('restock_percent', 50) . '" style="width: 100px;"></label>'
        . '</div>';
    $wreck = $st['modifiers']['wreck_fields'] ?? null;
    $wreckDefaults = $config['modifiers']['wreck_fields'] ?? [];
    $wreckValue = fn(string $k, int $def): int => (int)($wreck[$k] ?? ($wreckDefaults[$k] ?? $def));
    $wreckFields = '<label><input type="checkbox" name="modifiers[wreck_fields]" value="1"' . ($wreck ? ' checked' : '') . '> <strong>Wreck Fields</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 8px 22px;">Every destroyed ship (NPCs too) leaves a wreck where it died,'
        . ' holding a share of its cargo plus that share of what its upgrades and devices cost, as credits. Its captain keeps'
        . ' their credits. The ship that destroyed it has the first claim, then anyone in the sector may scoop it for a turn.'
        . ' With Sudden Death / Ironman also on, Ironman\'s salvage settings apply instead.</p>'
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 0 0 12px 22px;">'
        . '<label>Share in the wreck (%)<br><input type="number" name="modifiers[wreck_fields_percent]" min="1" max="100" value="'
        . $wreckValue('percent', 35) . '" style="width: 90px;"></label>'
        . '<label>First claim (minutes)<br><input type="number" name="modifiers[wreck_fields_claim_minutes]" min="0" max="1440" value="'
        . $wreckValue('claim_minutes', 30) . '" style="width: 90px;"></label>'
        . '<label>Wrecks last (hours)<br><input type="number" name="modifiers[wreck_fields_hours]" min="1" max="720" value="'
        . $wreckValue('hours', 48) . '" style="width: 90px;"></label>'
        . '</div>';
    $fuel = $st['modifiers']['fuel_starved'] ?? null;
    $fuelDefaults = $config['modifiers']['fuel_starved'] ?? [];
    $fuelValue = fn(string $k, int $def): int => (int)($fuel[$k] ?? ($fuelDefaults[$k] ?? $def));
    $fuelFields = '<label><input type="checkbox" name="modifiers[fuel_starved]" value="1"' . ($fuel ? ' checked' : '') . '> <strong>Fuel-Starved</strong></label>'
        . '<p style="color:#95a5a6; font-size: 13px; margin: 4px 0 8px 22px;">Every warp jump burns energy from the hold, and a realspace'
        . ' jump burns that much for every turn it costs, so captains carry fuel and refuel at ports. A ship without enough energy'
        . ' still jumps but drifts, at several times the turns. Fuel scoops gather nothing this round.</p>'
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 0 0 12px 22px;">'
        . '<label>Energy a jump burns<br><input type="number" name="modifiers[fuel_starved_energy_per_jump]" min="1" max="100000" value="'
        . $fuelValue('energy_per_jump', 10) . '" style="width: 110px;"></label>'
        . '<label>Drifting costs (x turns)<br><input type="number" name="modifiers[fuel_starved_drift_multiplier]" min="1" max="20" value="'
        . $fuelValue('drift_multiplier', 3) . '" style="width: 100px;"></label>'
        . '</div>';
    $blindOn = isset($st['modifiers']['blind_navigation']);
    $blindFields = '<label><input type="checkbox" name="modifiers[blind_navigation]" value="1"' . ($blindOn ? ' checked' : '') . '> <strong>Blind Navigation</strong></label>'
        . '<p class="modifier-note">Sectors a player has not explored are hidden on the galaxy map, the long-range scan reaches one jump less and shows no ports'
        . ' in sectors they have not charted, and courses are plotted only along links they know. Starbases sell survey probes to chart the map.'
        . ' NPCs are not affected.</p>';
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
        . $scarcityFields
        . $fuelFields
        . $blindFields
        . $wreckFields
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
    // Game mode: a preset of round settings, each editable before starting. Only the chosen mode's fields are sent on.
    $modeDefaults = $st['mode_defaults'] ?? [];
    $currentRound = $st['round'] ?? null;
    $chosenMode = $currentRound['game_mode'] ?? \BNT\Services\GameRules::DEFAULT_MODE;
    $chosenParent = \BNT\Services\GameRules::parentOf($chosenMode);
    $modeOptions = '';
    $variantRows = '';
    $modePanels = '';
    foreach (\BNT\Services\GameRules::topModes() as $key => $preset) {
        $available = !empty($preset['available']);
        $modeOptions .= '<option value="' . $key . '"' . ($key === $chosenParent && $available ? ' selected' : '') . ($available ? '' : ' disabled') . '>'
            . htmlspecialchars($preset['label'] . ' - ' . ($preset['mode_tagline'] ?? $preset['tagline']) . ($available ? '' : ' (coming later)')) . '</option>';
        // A mode with variants: the variant is picked next (game_variant[mode]).
        $variants = \BNT\Services\GameRules::variants($key);
        if ($variants) {
            $vo = '';
            foreach ($variants as $vkey => $v) {
                $ok = !empty($v['available']);
                $vo .= '<option value="' . $vkey . '"' . ($vkey === $chosenMode && $ok ? ' selected' : '') . ($ok ? '' : ' disabled') . '>'
                    . htmlspecialchars($v['variant'] . ' - ' . $v['tagline'] . ($ok ? '' : ' (coming later)')) . '</option>';
            }
            $variantRows .= '<label class="game-variant-row" data-parent="' . $key . '" style="display:' . ($key === $chosenParent ? 'block' : 'none') . '; margin-top: 8px;">Variant<br>'
                . '<select name="game_variant[' . $key . ']" class="game-variant-select" style="width: 360px;">' . $vo . '</select></label>';
        }
    }
    foreach (\BNT\Services\GameRules::modes() as $key => $preset) {
        $available = !empty($preset['available']);
        if (!$available) {
            continue;
        }
        $inputs = '';
        foreach (\BNT\Services\GameRules::settingsFor($key) as $setting) {
            $spec = \BNT\Services\GameRules::SETTINGS[$setting];
            $value = ($key === ($currentRound['game_mode'] ?? null) ? ($currentRound['settings'][$setting] ?? null) : null)
                ?? ($modeDefaults[$key][$setting] ?? \BNT\Services\GameRules::defaultFor($key, $setting, $config));
            $inputs .= '<label>' . htmlspecialchars($spec['label']) . '<br><input type="number" name="round[' . $key . '][' . $setting . ']"'
                . ' min="' . $spec['min'] . '" max="' . $spec['max'] . '" step="' . ($spec['type'] === 'float' ? '0.1' : '1') . '"'
                . ' value="' . htmlspecialchars((string)$value) . '" style="width: 150px;"></label>';
        }
        $modePanels .= '<div class="game-mode-panel" data-mode="' . $key . '"' . ($key === $chosenMode ? '' : ' style="display:none"') . '>'
            . '<p style="color:#95a5a6; font-size: 13px; margin: 6px 0;">' . htmlspecialchars($preset['description'])
            . ' <strong>Win:</strong> ' . htmlspecialchars($preset['win']) . '</p>'
            . '<div style="display:flex; gap:16px; flex-wrap:wrap;">' . $inputs . '</div></div>';
    }
    $modeFields = '<fieldset style="margin: 12px 0; padding: 10px 14px; border: 1px solid rgba(149,165,166,0.4); border-radius: 6px;">'
        . '<legend>Game mode</legend>'
        . '<select name="game_mode" class="game-mode-select" style="width: 360px;">' . $modeOptions . '</select>'
        . $variantRows
        . $modePanels
        . '<p style="color:#95a5a6; font-size: 13px; margin: 8px 0 0;">The mode and its settings are fixed for the round and replace'
        . ' the matching values on <a href="/admin/settings">Settings</a> until the next reset. Production multiplies planet'
        . ' production and port restocking.</p></fieldset>'
        // Show the chosen mode's variant picker and the settings of the mode, or of its chosen variant.
        . '<script>document.querySelectorAll(".game-mode-select").forEach(function (s) { var f = s.closest("fieldset");'
        . ' function show() { var key = s.value; f.querySelectorAll(".game-variant-row").forEach(function (r) { var on = r.dataset.parent === s.value;'
        . ' r.style.display = on ? "block" : "none"; if (on) { key = r.querySelector("select").value; } });'
        . ' f.querySelectorAll(".game-mode-panel").forEach(function (p) { p.style.display = p.dataset.mode === key ? "" : "none"; }); }'
        . ' s.addEventListener("change", show); f.querySelectorAll(".game-variant-select").forEach(function (v) { v.addEventListener("change", show); }); });</script>';
    $options = '';
    foreach (\BNT\Services\UniverseGenerator::LAYOUTS as $key => $label) {
        $options .= '<option value="' . $key . '"' . ($key === ($st['layout'] ?? 'random_web') ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
    }
    $notes = '';
    foreach (\BNT\Services\UniverseGenerator::LAYOUTS as $key => $label) {
        $notes .= '<li><strong>' . htmlspecialchars($label) . '</strong>: ' . htmlspecialchars($layoutNotes[$key]) . '</li>';
    }
    return $modeFields . '<div style="margin: 10px 0;"><label>Map layout<br><select name="layout" style="width: 260px;">' . $options . '</select></label>'
        . '<ul style="color:#95a5a6; font-size: 13px; margin: 6px 0 0 18px;">' . $notes . '</ul></div>'
        . $modifierFields
        . '<div style="display:flex; gap:20px; flex-wrap:wrap; margin: 10px 0;">'
        . '<label>Sectors<br><input type="number" name="sectors" min="' . $minSectors . '" max="' . $maxSectors . '" value="' . (int)($defaults['default_sectors'] ?? 1000) . '" required style="width: 140px;"></label>'
        . '<label>Planets<br><input type="number" name="planets" min="0" max="' . $maxPlanets . '" value="' . (int)($defaults['default_planets'] ?? 200) . '" required style="width: 140px;"></label>'
        . '</div><p style="color:#95a5a6; font-size: 13px;">' . $minSectors . ' to ' . number_format($maxSectors) . ' sectors (config <code>game.sector_max</code>), up to '
        . number_format($maxPlanets) . ' planets. '
        . ((int)($defaults['npc_planet_pct'] ?? 10) > 0
            ? (int)($defaults['npc_planet_pct'] ?? 10) . '% of them go to the NPC factions (Admin -> Settings -> Planets); the rest start unowned. '
            : 'They start unowned. ')
        . 'Sector 1 is always a starbase in Federation space.</p>';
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
    <?php if (!empty($st['round'])): ?>
    <br><strong>Round <?= (int)$st['round']['round_id'] ?>:</strong> <?= htmlspecialchars(\BNT\Services\GameRules::title($st['round']['game_mode'])) ?>,
    started <?= htmlspecialchars(substr((string)$st['round']['started_at'], 0, 16)) ?>,
    <?php if ($st['round']['state'] === 'ended'): ?>
    ended <?= htmlspecialchars(substr((string)$st['round']['ended_at'], 0, 16)) ?>:
    <?= !empty($st['round']['winner']['name']) ? htmlspecialchars($st['round']['winner']['name']) . ' won with ' . number_format((int)$st['round']['winner']['score']) : 'no winner' ?>.
    The game is locked until you start the next round below. <a href="/hall-of-fame">Hall of Fame</a>
    <?php else: ?>
    <?= $st['round']['ends_at'] ? 'ends ' . htmlspecialchars(substr((string)$st['round']['ends_at'], 0, 16)) . ' (' . htmlspecialchars(\BNT\Services\GameRules::timeLeft(isset($st['round']['seconds_left']) ? (int)$st['round']['seconds_left'] : null)) . ' left)' : 'no end set' ?>.
    <?php if ($st['round']['state'] === 'countdown'): ?>
    <strong>Countdown:</strong> <?= htmlspecialchars((string)$st['round']['countdown_name']) ?> wins at <?= htmlspecialchars(substr((string)$st['round']['countdown_ends_at'], 0, 16)) ?> unless their score drops below the target.
    <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php if (!empty($st['round']) && $st['round']['state'] !== 'ended'): ?>
<form action="/admin/universe/end-round" method="post" autocomplete="off" style="margin-bottom: 25px; padding: 15px; border: 1px solid rgba(231, 76, 60, 0.5); border-radius: 8px;">
    <input type="hidden" name="csrf_token" value="<?= $csrfU ?>">
    <strong>End the round now:</strong> the team with the highest score wins, the Hall of Fame entry is written and the game
    is locked until you start the next round.
    <input aria-label="Admin password" type="password" name="admin_password" placeholder="Admin password" required style="margin-left: 10px; width: 180px;">
    <button type="submit" class="btn btn-danger">End round</button>
</form>
<?php endif; ?>

<div id="universe-setup" style="background: rgba(15, 76, 117, 0.2); padding: 30px; border-radius: 8px; margin-bottom: 30px; border: 1px solid rgba(231, 76, 60, 0.5);">
    <h3 class="danger-zone-heading"><span aria-hidden="true">&#9888;</span> Danger zone: reset the universe</h3>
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
