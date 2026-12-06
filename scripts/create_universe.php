#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Create the universe, or rebuild it:
 *   php scripts/create_universe.php [sectors=1000] [planets=200]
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
foreach ($argv as $a) {
    if (str_starts_with($a, '--reset=')) {
        $reset = substr($a, 8);
    }
}
$numSectors = (int)($args[0] ?? ($config['universe']['default_sectors'] ?? 1000));
$numPlanets = (int)($args[1] ?? ($config['universe']['default_planets'] ?? 200));

$result = $reset !== null ? $generator->reset($reset, $numSectors, $numPlanets) : $generator->create($numSectors, $numPlanets);
if (!$result['success']) {
    fwrite(STDERR, "\n{$result['error']}\n");
    if (($result['code'] ?? '') === 'UNIVERSE_EXISTS') {
        fwrite(STDERR, "Add --reset=keep_players or --reset=wipe_all to rebuild it, or use Admin -> Universe in the browser.\n");
    }
    exit(1);
}

echo "\nUniverse creation complete!\n";
echo "Created:\n";
echo "  - {$result['sectors']} sectors ({$result['starbases']} starbases, {$result['black_markets']} black markets)\n";
echo "  - {$result['planets']} planets\n";
echo "  - {$result['links']} warp links\n";
