<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Services\MaintenanceMode;

/**
 * /cron, also answered as /webcron.php: runs the game's due tasks over HTTP, for hosts where cron can't easily run PHP itself (Synology: the Task
 * Scheduler calls it with curl, and the tasks run in the web server's own PHP, with its extensions, settings and
 * database access). It does what bin/scheduler.php does.
 *
 * Off until a key of at least 16 characters is set (scheduler.cron_key in config/local.php, or CRON_KEY). Send the key
 * as ?key= (curl -fsS -o /dev/null "https://example.com/webcron.php?key=...") or in an X-Cron-Key header, which keeps it
 * out of access logs. ?list shows the tasks instead of running them.
 * Plain-text answer: 200 when everything ran, 500 when a task failed, 403 for a wrong key, 404 while it is off.
 */
class CronController
{
    public function __construct(
        private Database $db,
        private array $config,
        private MaintenanceMode $maintenance,
        private array $scheduleServices
    ) {}

    public function handle(): never
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');

        $key = (string)($this->config['scheduler']['cron_key'] ?? '');
        if (strlen($key) < 16) {
            $this->finish(404, "Not found.\n");
        }
        $given = (string)($_SERVER['HTTP_X_CRON_KEY'] ?? $_GET['key'] ?? '');
        if ($given === '' || !hash_equals($key, $given)) {
            $this->finish(403, "Wrong or missing cron key.\n");
        }

        $scheduler = GameSchedule::build($this->db, $this->config, $this->scheduleServices, true);
        if (isset($_GET['list'])) {
            $age = GameSchedule::cronAge($this->db);
            $out = ($age === null ? "Cron runner: never run before\n" : 'Cron runner: last ran ' . round($age / 60, 1) . " minutes ago\n")
                . 'Page loads run the scheduler: ' . (($this->config['scheduler']['run_on_page_load'] ?? true) ? 'yes'
                    : 'only if cron is silent for ' . (int)($this->config['scheduler']['cron_fallback_minutes'] ?? 10) . ' minutes') . "\n\n"
                . sprintf("%-20s %-12s %-20s %s\n", 'Task', 'Interval', 'Last run', 'Next due');
            foreach ($scheduler->getStatus() as $name => $s) {
                $out .= sprintf("%-20s %-12s %-20s %s\n", $name, $s['interval'], $s['last_run'], $s['is_due'] ? 'now' : 'in ' . $s['next_run_in']);
            }
            $this->finish(200, $out);
        }

        if ($this->maintenance->enabled()) {
            GameSchedule::markCronRun($this->db);
            $this->finish(200, "Maintenance mode is on: the scheduler is paused.\n");
        }

        // Finish the tasks even if the caller (or a proxy in front) gives up waiting.
        ignore_user_abort(true);
        @set_time_limit(300);
        $results = $scheduler->run();
        GameSchedule::markCronRun($this->db);

        $out = '';
        $failed = false;
        foreach ($results as $name => $r) {
            if ($r['status'] === 'success') {
                $out .= sprintf("%s: %s (%s)\n", $name, is_array($r['result']) ? json_encode($r['result']) : (string)$r['result'], $r['duration']);
            } elseif ($r['status'] === 'error') {
                $failed = true;
                $out .= "$name failed: {$r['error']}\n";
            }
        }
        $this->finish($failed ? 500 : 200, $out === '' ? "Nothing was due.\n" : $out);
    }

    private function finish(int $status, string $body): never
    {
        http_response_code($status);
        echo $body;
        exit;
    }
}
