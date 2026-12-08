<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameSchedule;
use BNT\Services\PerformanceMetrics;

/** Admin -> Performance: requests add up per hour and route, and the report reads the scheduler and PostgreSQL. */
final class PerformanceMetricsTest extends DbTestCase
{
    private function metrics(array $over = []): PerformanceMetrics
    {
        return new PerformanceMetrics(self::$db, ['metrics' => $over + ['enabled' => true, 'keep_days' => 14, 'slow_ms' => 500]] + self::$config);
    }

    public function setUp(): void
    {
        parent::setUp();
        self::$db->execute('TRUNCATE request_metrics, scheduler_log');
    }

    public function testRequestsAddUpPerHourAndRoute(): void
    {
        $m = $this->metrics();
        $m->record('get', '/admin/players/:id/edit', 200, 100.0, 4 << 20);
        $m->record('GET', '/admin/players/:id/edit', 200, 900.0, 6 << 20);
        $m->record('POST', '/login', 500, 20.0, 2 << 20);
        $m->record('GET', null, 404, 5.0, 1 << 20);
        $this->metrics(['enabled' => false])->record('GET', '/main', 200, 1.0, 1);

        $row = self::$db->fetchOne("SELECT * FROM request_metrics WHERE route = '/admin/players/:id/edit'");
        $this->assertSame(['GET', 2, 0, 1, 1000.0, 900.0, 6 << 20], [$row['method'], $row['requests'], $row['errors'], $row['slow'],
            (float)$row['total_ms'], (float)$row['max_ms'], (int)$row['max_memory']]);
        $this->assertSame(3, (int)self::$db->fetchOne('SELECT COUNT(*) AS c FROM request_metrics')['c'], 'one row per hour, method and route; nothing while off');

        $req = $m->report()['requests'];
        $this->assertSame([4, 1, 1, 256.3, 900.0], [$req['periods']['day']['requests'], $req['periods']['day']['errors'], $req['periods']['day']['slow'],
            $req['periods']['day']['avg_ms'], $req['periods']['day']['max_ms']]);
        $this->assertCount(24, $req['hourly'], 'every hour of the last day, quiet ones too');
        $this->assertSame(4, end($req['hourly'])['requests']);
        $this->assertSame(['/admin/players/:id/edit', 500.0], [$req['slowest'][0]['route'], $req['slowest'][0]['avg_ms']]);
        $this->assertSame(['GET', '/admin/players/:id/edit', 2], [$req['busiest'][0]['method'], $req['busiest'][0]['route'], $req['busiest'][0]['requests']]);
        $this->assertTrue(in_array('(none)', array_column($req['busiest'], 'route'), true), 'a request no route matched');

        // Old hours (and scheduler log rows) go after keep_days.
        self::$db->execute("UPDATE request_metrics SET bucket = bucket - interval '15 days' WHERE route = '/login'");
        self::$db->execute("INSERT INTO scheduler_log (task_name, status, result, duration_ms, run_time) VALUES ('cleanup', 'success', 'ok', 5, NOW() - interval '20 days')");
        $this->assertSame('pruned 1 request totals and 1 scheduler log rows older than 14 days', $m->prune());
        $this->assertSame(2, (int)self::$db->fetchOne('SELECT COUNT(*) AS c FROM request_metrics')['c']);
    }

    public function testTheReportReadsTheSchedulerAndTheDatabase(): void
    {
        self::$db->execute("INSERT INTO scheduler_tasks (task_name, interval_minutes) VALUES ('turn_generation', 2), ('cleanup', 60)");
        self::$db->execute("INSERT INTO scheduler_log (task_name, status, result, duration_ms) VALUES
            ('turn_generation', 'success', 'ok', 10), ('turn_generation', 'success', 'ok', 30), ('turn_generation', 'error', 'boom', 50)");
        GameSchedule::markCronRun(self::$db);
        $r = $this->metrics()->report();

        $tasks = array_column($r['scheduler']['tasks'], null, 'name');
        $this->assertSame([3, 1, 30.0, 50.0, 2], [$tasks['turn_generation']['runs'], $tasks['turn_generation']['failures'],
            $tasks['turn_generation']['avg_ms'], $tasks['turn_generation']['max_ms'], $tasks['turn_generation']['interval']]);
        $this->assertSame([0, null], [$tasks['cleanup']['runs'], $tasks['cleanup']['avg_ms']]);
        $this->assertSame('boom', $r['scheduler']['failed'][0]['result']);
        $this->assertSame(['boom', false], [$tasks['turn_generation']['last_result'], $tasks['turn_generation']['last_ok']], 'the latest run\'s result');
        $this->assertSame([null, true], [$tasks['cleanup']['last_result'], $tasks['cleanup']['last_ok']], 'a task that has not run');
        $this->assertLessThan(60, (int)$r['scheduler']['cron_age']);

        $db = $r['database'];
        $this->assertFalse(isset($db['error']), $db['error'] ?? '');
        $this->assertContains('PostgreSQL', $db['version']);
        $this->assertGreaterThan(0, $db['size']);
        $this->assertGreaterThan(0, $db['connections']);
        $this->assertCount(12, $db['tables']);

        $this->assertSame(PHP_VERSION, $r['server']['php']);
        $this->assertSame(['1.5 KB', '3.0 MB', '512 bytes', '-'], [PerformanceMetrics::bytes(1536), PerformanceMetrics::bytes(3 << 20),
            PerformanceMetrics::bytes(512), PerformanceMetrics::bytes(null)]);
    }
}
