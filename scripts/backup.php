#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Back up and restore the game database from a terminal (the same files as Admin -> Backups; see BackupService).
 *
 * Usage:
 *   php scripts/backup.php                     make a backup now (--note="text" to label it)
 *   php scripts/backup.php --list              list the backups in backup.dir (BACKUP_DIR)
 *   php scripts/backup.php --verify=NAME       read a backup through and check it is whole
 *   php scripts/backup.php --restore=NAME --yes
 *                                              replace the whole game with a backup (a backup of the game as it is now
 *                                              is made first, unless --no-safety-backup)
 * NAME is a file name from --list, or a path to a backup file elsewhere (it is copied into the folder first).
 * Reads config/config.php, so set the same DB_* environment variables the web server has.
 * Exit status: 0 ok, 1 failed, 2 bad usage.
 */

require_once __DIR__ . '/../src/autoload.php';

use BNT\Core\Database;
use BNT\Services\BackupService;
use BNT\Services\PerformanceMetrics;

$opts = getopt('', ['list', 'note:', 'verify:', 'restore:', 'yes', 'no-safety-backup', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php scripts/backup.php [--note=TEXT] | --list | --verify=NAME | --restore=NAME --yes [--no-safety-backup]\n";
    exit(0);
}
$config = require __DIR__ . '/../config/config.php';
$backups = new BackupService(new Database($config), $config);

/** A name in the folder, or a file elsewhere copied in. */
$resolve = static function (string $name) use ($backups): string {
    if ($backups->path($name) !== null) {
        return $name;
    }
    if (is_file($name)) {
        $r = $backups->import($name);
        if (!$r['success']) {
            fwrite(STDERR, $r['error'] . "\n");
            exit(1);
        }
        echo $r['message'], "\n";
        return $r['name'];
    }
    fwrite(STDERR, "No backup called $name in " . $backups->dir() . " (see --list)\n");
    exit(1);
};

try {
    if (isset($opts['list'])) {
        $list = $backups->list();
        echo $list ? '' : 'No backups in ' . $backups->dir() . "\n";
        foreach ($list as $b) {
            printf("%-45s %-16s %10s  %s%s\n", $b['name'], $b['kind'], PerformanceMetrics::bytes($b['size']),
                $b['created_at'] ? date('Y-m-d H:i', strtotime($b['created_at'])) : '-', $b['note'] !== '' ? "  {$b['note']}" : ($b['error'] ? "  {$b['error']}" : ''));
        }
        exit(0);
    }
    if (isset($opts['verify'])) {
        $name = $resolve((string)$opts['verify']);
        $r = $backups->verify((string)$backups->path($name));
        if (!$r['success']) {
            fwrite(STDERR, $r['error'] . "\n");
            exit(1);
        }
        $why = $backups->incompatible($r['header']);
        echo "$name is whole: " . number_format($r['rows']) . ' rows, made ' . $r['header']['created_at'] . "\n";
        echo $why === null ? "It can be restored into this database.\n" : "It cannot be restored here: $why\n";
        exit($why === null ? 0 : 1);
    }
    if (isset($opts['restore'])) {
        if (!isset($opts['yes'])) {
            fwrite(STDERR, "Restoring replaces the whole game. Add --yes to go ahead.\n");
            exit(2);
        }
        @set_time_limit(0);
        $r = $backups->restore($resolve((string)$opts['restore']), !isset($opts['no-safety-backup']));
    } else {
        $r = $backups->create('manual', (string)($opts['note'] ?? ''));
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
if (!$r['success']) {
    fwrite(STDERR, $r['error'] . "\n");
    exit(1);
}
echo $r['message'], "\n";
exit(0);
