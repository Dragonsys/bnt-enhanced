#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Create NPC accounts (never through registration) and issue their API tokens. The same can be done without a shell on
 * Admin -> NPCs (Spawn NPCs) and Admin -> NPCs -> Global (Issue tokens).
 *
 *   php scripts/npc_spawn.php --faction=free --count=2 [--controller=llm] [--model=provider/model]
 *                             [--name="Kraal Vesh"] [--token-file=PATH]
 *   php scripts/npc_spawn.php --rotate-tokens [--token-file=PATH]
 *
 * --rotate-tokens re-issues the token of every LLM-controlled NPC and of the Courier (the press NPC that the
 * content worker writes news stories and rumour lines as), creating the Courier first if the game has none yet.
 *
 * Tokens are written ONLY to the token file (mode 0600, default storage/npc_tokens.json, npc.tokens_file), a JSON map
 * of ship_id => token that the worker reads. The database stores only SHA-256 hashes, so a lost token must be re-issued.
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\ApiAuth;
use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Services\AlignmentRules;
use BNT\Services\AlignmentService;
use BNT\Services\BountyService;
use BNT\Services\NpcService;
use BNT\Services\NpcTokenFile;
use BNT\Services\PressService;
use BNT\Services\SectorRules;

$opts = getopt('', ['faction:', 'count:', 'controller:', 'model:', 'name:', 'token-file:', 'rotate-tokens', 'help']);
if (isset($opts['help']) || (!isset($opts['faction']) && !isset($opts['rotate-tokens']))) {
    fwrite(STDERR, "Usage: php scripts/npc_spawn.php --faction=<police|guild|xenobe|free> [--count=N] [--controller=scripted|llm]\n"
        . "         [--model=ID] [--name=NAME] [--token-file=PATH]\n"
        . "       php scripts/npc_spawn.php --rotate-tokens [--token-file=PATH]   (LLM NPCs and the Courier)\n");
    exit(isset($opts['help']) ? 0 : 1);
}

$config = require __DIR__ . '/../config/config.php';
$db = new Database($config);
$rules = new AlignmentRules($config);
$alignment = new AlignmentService($db, $rules, new BountyService($db, $rules), $config);
$apiAuth = new ApiAuth($db, new Ship($db));
$npcs = new NpcService($db, $alignment, $apiAuth, new SectorRules($db, $config), $config);

// The same file the worker and Admin -> NPCs -> Global use (npc.tokens_file, default storage/npc_tokens.json).
$tokenFile = new NpcTokenFile((string)($opts['token-file'] ?? $config['npc']['tokens_file']));

if (isset($opts['rotate-tokens'])) {
    $r = $tokenFile->rotate($db, $npcs, new PressService($db, $npcs, $config));
    foreach ($r['issued'] as $shipId => $expires) {
        echo "Rotated token for ship $shipId (expires $expires)\n";
    }
    if ($r['error'] !== null) {
        fwrite(STDERR, $r['error'] . "\n");
        exit(1);
    }
    echo 'Saved to ' . $tokenFile->path() . "\n";
    exit(0);
}

$faction = (string)$opts['faction'];
$count = max(1, (int)($opts['count'] ?? 1));
$controller = $opts['controller'] ?? 'scripted';
if (!in_array($controller, ['scripted', 'llm'], true)) {
    fwrite(STDERR, "--controller must be 'scripted' or 'llm'\n");
    exit(1);
}
for ($i = 0; $i < $count; $i++) {
    $spawnOpts = ['controller' => $controller];
    if (isset($opts['model'])) {
        $spawnOpts['model'] = $opts['model'];
    }
    if (isset($opts['name']) && $count === 1) {
        $spawnOpts['name'] = $opts['name'];
    }
    $npc = $npcs->spawn($faction, $spawnOpts);
    echo "Created {$npc['name']} (ship {$npc['ship_id']}, {$npc['email']})\n";
    if ($controller === 'llm') {
        $t = $npcs->issueToken($npc['ship_id']);
        if (($error = $tokenFile->put($npc['ship_id'], $t['token'])) !== null) {
            fwrite(STDERR, $error . "\n");
            exit(1);
        }
        echo "  token issued, expires {$t['expires_at']}\n";
    }
}
