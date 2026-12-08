<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Admin -> Performance: how the server is doing.
 *
 * - Requests: public/index.php calls record() once a request ends, adding it to an hourly total for its route
 *   (request_metrics: count, errors (HTTP 500+), slow ones (over `metrics.slow_ms`), time and peak memory). Routes are
 *   the router's patterns (/admin/players/:id/edit), so the table stays small. "(none)" is a request that never reached a
 *   route: an unknown URL (404), or one stopped before routing (maintenance mode, a ban).
 * - Scheduled tasks: runs, failures and times from the scheduler's own log (scheduler_log).
 * - PostgreSQL: size, connections, cache hits, transactions and the largest tables (its statistics views).
 * - PHP and the machine: version, memory limit, OPcache, load and disk space, where PHP can tell.
 *
 * prune() (the cleanup task) deletes hourly totals and scheduler log rows older than `metrics.keep_days`.
 */
class PerformanceMetrics
{
    public function __construct(private Database $db, private array $config) {}

    public function enabled(): bool
    {
        return (bool)($this->config['metrics']['enabled'] ?? true);
    }

    /** Add one finished request to its hour's total. Never throws: a metrics failure must not break the page. */
    public function record(string $method, ?string $route, int $status, float $ms, int $memory): void
    {
        if (!$this->enabled()) {
            return;
        }
        $slow = $ms > (float)($this->config['metrics']['slow_ms'] ?? 1000) ? 1 : 0;
        try {
            $this->db->getConnection()->prepare(
                "INSERT INTO request_metrics AS m (bucket, method, route, requests, errors, slow, total_ms, max_ms, max_memory)
                 VALUES (date_trunc('hour', LOCALTIMESTAMP), :method, :route, 1, :err, :slow, :ms, :ms2, :mem)
                 ON CONFLICT (bucket, method, route) DO UPDATE SET requests = m.requests + 1, errors = m.errors + EXCLUDED.errors,
                     slow = m.slow + EXCLUDED.slow, total_ms = m.total_ms + EXCLUDED.total_ms,
                     max_ms = GREATEST(m.max_ms, EXCLUDED.max_ms), max_memory = GREATEST(m.max_memory, EXCLUDED.max_memory)"
            )->execute(['method' => substr(strtoupper($method), 0, 8), 'route' => mb_substr($route ?? '(none)', 0, 200),
                'err' => $status >= 500 ? 1 : 0, 'slow' => $slow, 'ms' => round($ms, 3), 'ms2' => round($ms, 3), 'mem' => $memory]);
        } catch (\Throwable) {
            // no table yet (migration not applied), or the database is down
        }
    }

    /** Delete hourly totals and scheduler log rows older than `metrics.keep_days`. */
    public function prune(): string
    {
        $days = max(1, (int)($this->config['metrics']['keep_days'] ?? 14));
        $a = $this->db->query("DELETE FROM request_metrics WHERE bucket < LOCALTIMESTAMP - make_interval(days => :d)", ['d' => $days])->rowCount();
        $b = $this->db->query("DELETE FROM scheduler_log WHERE run_time < NOW() - make_interval(days => :d)", ['d' => $days])->rowCount();
        return "pruned $a request totals and $b scheduler log rows older than $days days";
    }

    /** Everything Admin -> Performance shows. */
    public function report(): array
    {
        return [
            'server' => $this->server(),
            'database' => $this->safe(fn() => $this->database()),
            'requests' => $this->safe(fn() => $this->requests()),
            'scheduler' => $this->safe(fn() => $this->scheduler()),
            'enabled' => $this->enabled(),
            'keep_days' => (int)($this->config['metrics']['keep_days'] ?? 14),
            'slow_ms' => (int)($this->config['metrics']['slow_ms'] ?? 1000),
        ];
    }

    /** PHP and the machine. Values PHP cannot get here are null. */
    public function server(): array
    {
        $root = dirname(__DIR__, 2);
        $load = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: null) : null;
        $opcache = function_exists('opcache_get_status') ? (@opcache_get_status(false) ?: null) : null;
        $stats = $opcache['opcache_statistics'] ?? null;
        $free = @disk_free_space($root);
        $total = @disk_total_space($root);
        return [
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
            'memory_limit' => (string)ini_get('memory_limit'),
            'max_execution_time' => (int)ini_get('max_execution_time'),
            'memory_now' => memory_get_usage(true),
            'memory_peak' => memory_get_peak_usage(true),
            'load' => $load ? array_map(fn($l) => round((float)$l, 2), array_slice($load, 0, 3)) : null,
            'cpus' => self::cpus(),
            'disk_free' => $free !== false ? (int)$free : null,
            'disk_total' => $total !== false ? (int)$total : null,
            'opcache' => $opcache === null ? null : [
                'enabled' => (bool)($opcache['opcache_enabled'] ?? false),
                'hit_rate' => isset($stats['opcache_hit_rate']) ? round((float)$stats['opcache_hit_rate'], 1) : null,
                'scripts' => (int)($stats['num_cached_scripts'] ?? 0),
                'memory_used' => (int)($opcache['memory_usage']['used_memory'] ?? 0),
                'memory_free' => (int)($opcache['memory_usage']['free_memory'] ?? 0),
            ],
        ];
    }

    private static function cpus(): ?int
    {
        if (@is_readable('/proc/cpuinfo')) {
            return preg_match_all('/^processor\s*:/m', (string)@file_get_contents('/proc/cpuinfo')) ?: null;
        }
        $env = getenv('NUMBER_OF_PROCESSORS');
        return $env !== false ? (int)$env : null;
    }

    /** PostgreSQL's own statistics for this database. */
    public function database(): array
    {
        $db = $this->db->fetchOne(
            "SELECT version() AS version, pg_database_size(current_database()) AS size,
                    current_setting('max_connections')::int AS max_connections,
                    (SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database()) AS connections,
                    (SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database() AND state = 'active') AS active,
                    s.blks_hit, s.blks_read, s.xact_commit, s.xact_rollback, s.deadlocks, s.stats_reset
             FROM pg_stat_database s WHERE s.datname = current_database()"
        ) ?? [];
        $hits = (int)($db['blks_hit'] ?? 0);
        $reads = (int)($db['blks_read'] ?? 0);
        $tables = $this->db->fetchAll(
            "SELECT relname AS name, n_live_tup AS rows, n_dead_tup AS dead, pg_total_relation_size(relid) AS size,
                    GREATEST(last_vacuum, last_autovacuum) AS vacuumed, seq_scan, idx_scan
             FROM pg_stat_user_tables ORDER BY pg_total_relation_size(relid) DESC LIMIT 12"
        );
        return [
            'version' => preg_replace('/^(PostgreSQL [^ ]+).*$/', '$1', (string)($db['version'] ?? '')),
            'size' => (int)($db['size'] ?? 0),
            'connections' => (int)($db['connections'] ?? 0),
            'active' => (int)($db['active'] ?? 0),
            'max_connections' => (int)($db['max_connections'] ?? 0),
            'cache_hit' => $hits + $reads > 0 ? round($hits * 100 / ($hits + $reads), 2) : null,
            'commits' => (int)($db['xact_commit'] ?? 0),
            'rollbacks' => (int)($db['xact_rollback'] ?? 0),
            'deadlocks' => (int)($db['deadlocks'] ?? 0),
            'since' => $db['stats_reset'] ?? null,
            'tables' => array_map(fn($t) => ['name' => $t['name'], 'rows' => (int)$t['rows'], 'dead' => (int)$t['dead'], 'size' => (int)$t['size'],
                'vacuumed' => $t['vacuumed'], 'seq_scan' => (int)$t['seq_scan'], 'idx_scan' => (int)$t['idx_scan']], $tables),
        ];
    }

    /** Request totals for the last hour, day and week; the last 24 hours hour by hour; the slowest and busiest routes. */
    public function requests(): array
    {
        $periods = [];
        foreach (['hour' => 1, 'day' => 24, 'week' => 168] as $name => $hours) {
            // The current hour counts in full, so "last hour" is this hour and the one before.
            $r = $this->db->fetchOne(
                "SELECT COALESCE(SUM(requests), 0) AS requests, COALESCE(SUM(errors), 0) AS errors, COALESCE(SUM(slow), 0) AS slow,
                        COALESCE(SUM(total_ms), 0) AS total_ms, COALESCE(MAX(max_ms), 0) AS max_ms, COALESCE(MAX(max_memory), 0) AS max_memory
                 FROM request_metrics WHERE bucket >= date_trunc('hour', LOCALTIMESTAMP) - make_interval(hours => :h)", ['h' => $hours]);
            $periods[$name] = self::totals($r);
        }
        $hourly = $this->db->fetchAll(
            // Every one of the 24 hours, quiet ones included.
            "SELECT h.bucket, SUM(m.requests) AS requests, SUM(m.errors) AS errors, SUM(m.slow) AS slow, SUM(m.total_ms) AS total_ms,
                    MAX(m.max_ms) AS max_ms, MAX(m.max_memory) AS max_memory
             FROM generate_series(date_trunc('hour', LOCALTIMESTAMP) - interval '23 hours', date_trunc('hour', LOCALTIMESTAMP), interval '1 hour') AS h(bucket)
             LEFT JOIN request_metrics m ON m.bucket = h.bucket
             GROUP BY h.bucket ORDER BY h.bucket"
        );
        $routes = fn(string $order) => array_map(fn($r) => ['method' => $r['method'], 'route' => $r['route']] + self::totals($r), $this->db->fetchAll(
            "SELECT method, route, SUM(requests) AS requests, SUM(errors) AS errors, SUM(slow) AS slow, SUM(total_ms) AS total_ms,
                    MAX(max_ms) AS max_ms, MAX(max_memory) AS max_memory
             FROM request_metrics WHERE bucket >= date_trunc('hour', LOCALTIMESTAMP) - interval '24 hours'
             GROUP BY method, route ORDER BY $order LIMIT 10"
        ));
        return [
            'periods' => $periods,
            'hourly' => array_map(fn($r) => ['hour' => substr((string)$r['bucket'], 11, 5), 'bucket' => (string)$r['bucket']] + self::totals($r), $hourly),
            'slowest' => $routes('SUM(total_ms) / SUM(requests) DESC, method, route'),
            'busiest' => $routes('SUM(requests) DESC, method, route'),
        ];
    }

    private static function totals(?array $r): array
    {
        $n = (int)($r['requests'] ?? 0);
        return [
            'requests' => $n,
            'errors' => (int)($r['errors'] ?? 0),
            'slow' => (int)($r['slow'] ?? 0),
            'avg_ms' => $n > 0 ? round((float)$r['total_ms'] / $n, 1) : null,
            'max_ms' => round((float)($r['max_ms'] ?? 0), 1),
            'max_memory' => (int)($r['max_memory'] ?? 0),
        ];
    }

    /** Each scheduled task over the last 24 hours (with what its latest run did), and when cron last ran the scheduler. */
    public function scheduler(): array
    {
        $tasks = $this->db->fetchAll(
            "SELECT t.task_name, t.interval_minutes, t.last_run,
                    COUNT(l.log_id) AS runs, COUNT(l.log_id) FILTER (WHERE l.status <> 'success') AS failures,
                    AVG(l.duration_ms) AS avg_ms, MAX(l.duration_ms) AS max_ms
             FROM scheduler_tasks t LEFT JOIN scheduler_log l ON l.task_name = t.task_name AND l.run_time >= NOW() - interval '24 hours'
             GROUP BY t.task_name, t.interval_minutes, t.last_run ORDER BY AVG(l.duration_ms) DESC NULLS LAST, t.task_name"
        );
        $failed = $this->db->fetchAll(
            "SELECT task_name, result, run_time FROM scheduler_log WHERE status <> 'success' ORDER BY run_time DESC LIMIT 5"
        );
        // What each task's latest run reported ("Wanted 15, assigned 0, ..."): cron's output goes nowhere, so this is where
        // an admin sees it.
        $last = [];
        foreach ($this->db->fetchAll(
            'SELECT DISTINCT ON (task_name) task_name, status, result FROM scheduler_log ORDER BY task_name, run_time DESC, log_id DESC'
        ) as $row) {
            $last[$row['task_name']] = $row;
        }
        return [
            'cron_age' => \BNT\Core\GameSchedule::cronAge($this->db),
            'tasks' => array_map(fn($t) => ['name' => $t['task_name'], 'interval' => (int)$t['interval_minutes'], 'last_run' => $t['last_run'],
                'runs' => (int)$t['runs'], 'failures' => (int)$t['failures'],
                'avg_ms' => $t['avg_ms'] !== null ? round((float)$t['avg_ms'], 1) : null,
                'max_ms' => $t['max_ms'] !== null ? round((float)$t['max_ms'], 1) : null,
                'last_result' => isset($last[$t['task_name']]) ? (string)$last[$t['task_name']]['result'] : null,
                'last_ok' => ($last[$t['task_name']]['status'] ?? 'success') === 'success'], $tasks),
            'failed' => $failed,
        ];
    }

    /** Run a part of the report; a part that fails shows its error instead of breaking the page. */
    private function safe(callable $part): array
    {
        try {
            return $part();
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /** 1536 -> "1.5 KB". */
    public static function bytes(int|float|null $n): string
    {
        if ($n === null) {
            return '-';
        }
        $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($n >= 1024 && $i < count($units) - 1) {
            $n /= 1024;
            $i++;
        }
        return ($i === 0 ? number_format((int)$n) : number_format($n, 1)) . ' ' . $units[$i];
    }
}
