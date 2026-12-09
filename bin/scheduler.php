#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Runs the game's timed tasks (turns, ports, planets, interest, NPCs, events, news...) from cron, so the galaxy keeps
 * moving when nobody is visiting. Run it every minute; each task still only runs when its interval has passed, and
 * two overlapping runs never run the same task twice (the scheduler locks each task's row).
 *
 * Reads config/config.php (and config/local.php) like the web pages do. Unlike page loads, it also runs the LLM worker
 * (the llm_worker task) when LLM control is on, as webcron.php does.
 *
 * Usage: php bin/scheduler.php [--list] [--task=NAME] [--quiet]
 *   (no option)   run every task that is due
 *   --list        show each task, its interval, when it last ran and when it is next due
 *   --task=NAME   run one task now, due or not (counts as one cycle)
 *   --quiet       print errors only (for cron mail)
 * Exit status: 0 ok, 1 a task failed, 2 cannot run (no database, not installed, unknown task).
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Core\Services;

$opts = getopt('', ['list', 'task:', 'quiet', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php bin/scheduler.php [--list] [--task=NAME] [--quiet]\n";
    exit(0);
}
$quiet = isset($opts['quiet']);
$say = static function (string $line) use ($quiet): void {
    if (!$quiet) {
        echo $line, "\n";
    }
};

$config = require __DIR__ . '/../config/config.php';
try {
    $db = new Database($config);
    if ((new \BNT\Services\Migrator($db))->gameTablesMissing()) {
        fwrite(STDERR, "The game database has not been set up yet (open /setup/ in the browser to run the installer).\n");
        exit(2);
    }
    $services = Services::create($config, $db);
    $scheduler = GameSchedule::build($db, $config, $services, true);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Cannot start the scheduler: ' . $e->getMessage() . "\n");
    exit(2);
}

if (isset($opts['list'])) {
    $age = GameSchedule::cronAge($db);
    echo $age === null ? "Cron runner: never run before\n" : 'Cron runner: last ran ' . round($age / 60, 1) . " minutes ago\n";
    echo 'Page loads run the scheduler: ' . (($config['scheduler']['run_on_page_load'] ?? true) ? 'yes' : 'only if cron is silent for ' . (int)($config['scheduler']['cron_fallback_minutes'] ?? 10) . ' minutes') . "\n\n";
    printf("%-20s %-12s %-20s %s\n", 'Task', 'Interval', 'Last run', 'Next due');
    foreach ($scheduler->getStatus() as $name => $s) {
        printf("%-20s %-12s %-20s %s\n", $name, $s['interval'], $s['last_run'], $s['is_due'] ? 'now' : 'in ' . $s['next_run_in']);
    }
    exit(0);
}

if ($services['maintenanceMode']->enabled()) {
    GameSchedule::markCronRun($db);
    $say('Maintenance mode is on: the scheduler is paused.');
    exit(0);
}

if (isset($opts['task'])) {
    $results = [(string)$opts['task'] => $scheduler->forceRun((string)$opts['task'])];
    if (($results[$opts['task']]['error'] ?? '') === 'Task not found') {
        fwrite(STDERR, "Unknown task '{$opts['task']}' (see --list).\n");
        exit(2);
    }
} else {
    $results = $scheduler->run();
}
GameSchedule::markCronRun($db);

$failed = false;
foreach ($results as $name => $r) {
    if ($r['status'] === 'success') {
        $say(sprintf('%s: %s (%s)', $name, is_array($r['result']) ? json_encode($r['result']) : (string)$r['result'], $r['duration']));
    } elseif ($r['status'] === 'error') {
        $failed = true;
        fwrite(STDERR, "$name failed: {$r['error']}\n");
    }
}
exit($failed ? 1 : 0);
