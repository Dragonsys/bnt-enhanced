#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Create the universe, or rebuild it:
 *   php scripts/create_universe.php [sectors=1000] [planets=200] [--layout=random_web|concentric_rings|the_gauntlet|dead_end_tycoon]
 *       [--ironman[=cooldown_reset|permadeath_spectator]] [--cooldown-hours=24] [--rogue-hours=24]
 *       [--salvage-percent=35] [--salvage-claim-minutes=30] [--salvage-hours=48]
 *       [--no-living-galaxy] [--npc-population=100] [--npc-llm]   (Living Galaxy is on unless npc.enabled is false)
 *       [--smuggling | --no-smuggling]   (Smuggling follows contraband.enabled unless given)
 *       [--scarcity] [--quota-min=200000] [--quota-max=800000] [--restock-percent=50]   (Scarcity: port trade limits)
 *       [--fuel-starved] [--energy-per-jump=10] [--drift-multiplier=3]   (Fuel-Starved: jumps burn energy)
 *       [--blind-navigation]   (Blind Navigation: unexplored sectors are hidden; survey probes chart them)
 *       [--wreck-fields] [--wreck-percent=35] [--wreck-claim-minutes=30] [--wreck-hours=48]   (Wreck Fields: salvage)
 *       [--mode=standard|blitz|...] [--variant=KEY] [--round-hours=N] [--set=SETTING=VALUE ...]   (game mode; settings as in config/game_modes.php)
 *   php scripts/create_universe.php 1000 200 --reset=keep_players   (new map; accounts kept, ships moved to sector 1)
 *   php scripts/create_universe.php 1000 200 --reset=wipe_all       (new game: every account deleted)
 * The admin Universe page does the same from the browser.
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\Database;
use BNT\Core\Services;

echo "BlackNova Traders - Universe Generator\n";
echo "======================================\n\n";

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config);
$generator = Services::create($config, $db)['universeGenerator'];
$generator->setLogger(fn(string $line) => print("  $line\n"));

$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$reset = null;
$layout = 'random_web';
$modifiers = ['living_galaxy' => !empty($config['npc']['enabled']) ? 1 : 0, 'smuggling' => !empty($config['contraband']['enabled']) ? 1 : 0];
$round = ['mode' => \BNT\Services\GameRules::DEFAULT_MODE, 'settings' => []];
foreach ($argv as $a) {
    if (str_starts_with($a, '--reset=')) {
        $reset = substr($a, 8);
    } elseif (str_starts_with($a, '--layout=')) {
        $layout = substr($a, 9);
    } elseif ($a === '--ironman' || str_starts_with($a, '--ironman=')) {
        $modifiers['ironman'] = 1;
        if ($a !== '--ironman') {
            $modifiers['ironman_death_penalty'] = substr($a, 10);
        }
    } elseif (str_starts_with($a, '--cooldown-hours=')) {
        $modifiers['ironman_cooldown_hours'] = substr($a, 17);
    } elseif (str_starts_with($a, '--rogue-hours=')) {
        $modifiers['ironman_rogue_defence_hours'] = substr($a, 14);
    } elseif ($a === '--no-living-galaxy') {
        $modifiers['living_galaxy'] = 0;
    } elseif ($a === '--living-galaxy') {
        $modifiers['living_galaxy'] = 1;
    } elseif (str_starts_with($a, '--npc-population=')) {
        $modifiers['living_galaxy_population_percent'] = substr($a, 17);
    } elseif ($a === '--smuggling') {
        $modifiers['smuggling'] = 1;
    } elseif ($a === '--no-smuggling') {
        $modifiers['smuggling'] = 0;
    } elseif ($a === '--scarcity') {
        $modifiers['scarcity'] = 1;
    } elseif (preg_match('/^--(quota-min|quota-max|restock-percent)=(.*)$/', $a, $m)) {
        $modifiers['scarcity_' . str_replace('-', '_', $m[1])] = $m[2];
    } elseif ($a === '--wreck-fields') {
        $modifiers['wreck_fields'] = 1;
    } elseif (preg_match('/^--wreck-(percent|claim-minutes|hours)=(.*)$/', $a, $m)) {
        $modifiers['wreck_fields_' . str_replace('-', '_', $m[1])] = $m[2];
    } elseif ($a === '--blind-navigation') {
        $modifiers['blind_navigation'] = 1;
    } elseif ($a === '--fuel-starved') {
        $modifiers['fuel_starved'] = 1;
    } elseif (preg_match('/^--(energy-per-jump|drift-multiplier)=(.*)$/', $a, $m)) {
        $modifiers['fuel_starved_' . str_replace('-', '_', $m[1])] = $m[2];
    } elseif (str_starts_with($a, '--mode=')) {
        $round['mode'] = substr($a, 7);
    } elseif (str_starts_with($a, '--variant=')) {
        $variant = substr($a, 10);
    } elseif (str_starts_with($a, '--round-hours=')) {
        $round['settings']['round_hours'] = substr($a, 14);
    } elseif (preg_match('/^--set=([a-z_]+)=(.*)$/', $a, $m)) {
        $round['settings'][$m[1]] = $m[2];
    } elseif ($a === '--npc-llm') {
        $modifiers['living_galaxy_llm'] = 1;
    } elseif (preg_match('/^--salvage-(percent|claim-minutes|hours)=(.*)$/', $a, $m)) {
        $modifiers['ironman_salvage_' . str_replace('-', '_', $m[1])] = $m[2];
    }
}
// A variant of the mode (e.g. --mode=xenobe_swarm --variant=xenobe_last_stand); --mode= also takes a variant's key.
if (isset($variant)) {
    $round['mode'] = \BNT\Services\GameRules::resolve($round['mode'], $variant);
}
$numSectors = (int)($args[0] ?? ($config['universe']['default_sectors'] ?? 1000));
$numPlanets = (int)($args[1] ?? ($config['universe']['default_planets'] ?? 200));

$result = $reset !== null ? $generator->reset($reset, $numSectors, $numPlanets, $layout, $modifiers, $round)
    : $generator->create($numSectors, $numPlanets, $layout, $modifiers, $round);
if (!$result['success']) {
    fwrite(STDERR, "\n{$result['error']}\n");
    if (($result['code'] ?? '') === 'UNIVERSE_EXISTS') {
        fwrite(STDERR, "Add --reset=keep_players or --reset=wipe_all to rebuild it, or use Admin -> Universe in the browser.\n");
    }
    if (in_array($result['code'] ?? '', ['INVALID_GAME_MODE', 'GAME_MODE_NOT_AVAILABLE'], true)) {
        fwrite(STDERR, 'Modes: ' . implode(', ', array_keys(array_filter(\BNT\Services\GameRules::modes(), fn($m) => !empty($m['available'])))) . "
");
    }
    if (($result['code'] ?? '') === 'INVALID_LAYOUT') {
        fwrite(STDERR, 'Layouts: ' . implode(', ', array_keys(\BNT\Services\UniverseGenerator::LAYOUTS)) . "
");
    }
    exit(1);
}

echo "\nUniverse creation complete!\n";
echo "Created:\n";
echo "  - {$result['sectors']} sectors ({$result['starbases']} starbases, {$result['black_markets']} black markets)\n";
echo "  - {$result['planets']} planets" . (!empty($result['npc_planets_text']) ? " ({$result['npc_planets_text']})" : '') . "\n";
echo "  - {$result['links']} warp links\n";
echo "  - round {$result['round_id']}: {$result['game_mode_label']}\n";
