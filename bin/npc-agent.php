#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * LLM NPC worker, for servers with a shell: a long-running PHP 8.4 CLI process (systemd), or cron every minute with
 * --once. Without a shell, webcron runs the same worker as the llm_worker task (src/NpcAgent/LlmWorkerTask.php).
 *
 * Settings come from the game, like the web pages: the OpenRouter key, model and budgets from Admin -> NPCs -> Global,
 * the database from config/local.php. Environment variables still work when set (OPENROUTER_API_KEY, NPC_TOKENS_FILE,
 * NPC_API_BASE_URL, OPENROUTER_URL, NPC_LOCK_FILE, NPC_POLL_SECONDS, DB_*), but none is needed.
 *
 * Usage: php bin/npc-agent.php [--once] [--max-loops=N] [--poll=SECONDS]
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\Database;
use BNT\Core\Services;
use BNT\NpcAgent\AgentFactory;
use BNT\NpcAgent\LlmWorkerTask;
use BNT\NpcAgent\Store;

$opts = getopt('', ['once', 'max-loops::', 'poll::', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php bin/npc-agent.php [--once] [--max-loops=N] [--poll=SECONDS]\n";
    exit(0);
}

$config = require __DIR__ . '/../config/config.php';
$npc = $config['npc'];
$db = new Database($config);
$store = new Store($db->getConnection(), $npc);
$services = Services::create($config, $db);
// Issues the API tokens the first time and renews them before they run out, like the webcron llm_worker task (which
// steps aside while this worker holds the lock).
$tokens = new LlmWorkerTask($db, $config, $services['npcService'], $services['pressService']);

$apiKey = AgentFactory::apiKey($store, $npc);
if ($apiKey === '') {
    fwrite(STDERR, "No OpenRouter API key: add one on Admin -> NPCs -> Global. Refusing to start.\n");
    exit(2);
}
$tokensFile = (string)$npc['tokens_file'];
if (is_file($tokensFile) && (fileperms($tokensFile) & 0077) !== 0) {
    fwrite(STDERR, "Warning: $tokensFile is readable by other users; chmod 600 it.\n");
}

// One worker at a time: overlapping cron runs exit, and while a long-running worker holds the lock, the webcron
// llm_worker task leaves the work to it.
$lock = fopen((string)$npc['lock_file'], 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another worker run holds the lock; exiting.\n");
    exit(0);
}

$worker = AgentFactory::build(
    $config,
    $store,
    $apiKey,
    AgentFactory::apiBaseUrl($store, $config),
    static function (string $line): void {
        fwrite(STDOUT, $line . "\n"); // stdout for journald
    }
);

$worker->setHousekeeping(static function () use ($tokens): void {
    $issued = $tokens->renewTokens();
    if ($issued > 0) {
        fwrite(STDOUT, date('c') . " issued $issued NPC API token" . ($issued === 1 ? '' : 's') . "\n");
    }
}, 3600);

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT] as $sig) {
        pcntl_signal($sig, static fn() => $worker->stop());
    }
}

fwrite(STDOUT, date('c') . " npc-agent started\n");
$maxLoops = isset($opts['once']) ? 1 : (isset($opts['max-loops']) ? (int)$opts['max-loops'] : null);
$worker->run($maxLoops, (int)($opts['poll'] ?? getenv('NPC_POLL_SECONDS') ?: 5));
fwrite(STDOUT, date('c') . " npc-agent stopped\n");
