<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameSchedule;

/** The cron runner (bin/scheduler.php) and the page-load switch around it. */
final class SchedulerCronTest extends DbTestCase
{
    /** @return array{int, string, string} exit status, stdout, stderr */
    private function cli(string ...$args): array
    {
        $env = getenv() + [];
        $env['DB_NAME'] = self::$config['database']['database'];
        $env['DB_HOST'] = self::$config['database']['host'];
        $env['DB_PORT'] = (string)self::$config['database']['port'];
        $env['DB_USER'] = self::$config['database']['username'];
        $env['DB_PASS'] = self::$config['database']['password'];
        $proc = proc_open(array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/scheduler.php'], $args),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string)stream_get_contents($pipes[1]);
        $err = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($proc), $out, $err];
    }

    /** Make one task due $minutes ago; every other task starts now (as the scheduler does for new tasks). */
    private function due(string $task, int $minutes): void
    {
        foreach (array_keys(GameSchedule::build(self::$db, self::$config, self::$svc)->getStatus()) as $name) {
            self::$db->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES (:n, NOW(), 1)", ['n' => $name]);
        }
        self::$db->execute("UPDATE scheduler_tasks SET last_run = NOW() - make_interval(mins => :m) WHERE task_name = :n", ['m' => $minutes, 'n' => $task]);
    }

    public function testBuildRegistersEveryTask(): void
    {
        $tasks = array_keys(GameSchedule::build(self::$db, self::$config, self::$svc)->getStatus());
        $this->assertCount(26, $tasks);
        foreach (['turn_generation', 'turns_full_reminder', 'port_production', 'planet_production', 'igb_interest', 'npc_scripted_tick', 'random_events', 'milestone_news', 'lottery_draw', 'round_check', 'metrics_prune', 'backup', 'update_check'] as $t) {
            $this->assertTrue(in_array($t, $tasks, true), "$t is registered");
        }
    }

    public function testEveryTaskRunsCleanly(): void
    {
        $this->makeUniverse();
        $id = $this->makePlayer('Saver');
        self::$db->execute('UPDATE ibank_accounts SET balance = 100000, loan = 0 WHERE ship_id = :id', ['id' => $id]);
        self::$db->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:id, 6, 'F', 100)", ['id' => $id]);
        $scheduler = GameSchedule::build(self::$db, self::$config, self::$svc);
        foreach (array_keys($scheduler->getStatus()) as $task) {
            $r = $scheduler->forceRun($task);
            $this->assertSame('success', $r['status'], $task . ': ' . ($r['error'] ?? ''));
        }
        $this->assertSame(0.0003, self::$config['ibank']['interest'], 'default deposit rate');
        $this->assertSame(100030, (int)self::$db->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance'], 'bank interest 0.03%');
        // random_events may have sent a meteor swarm into the only defended sector, so check the decay on its own
        self::$db->execute("UPDATE sector_defence SET quantity = 100 WHERE ship_id = :id AND defence_type = 'F'", ['id' => $id]);
        if ((int)self::$db->fetchOne("SELECT COUNT(*) AS n FROM sector_defence WHERE ship_id = :id AND defence_type = 'F'", ['id' => $id])['n'] === 0) {
            self::$db->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:id, 6, 'F', 100)", ['id' => $id]);
        }
        $this->assertSame('success', $scheduler->forceRun('fighter_degradation')['status']);
        $this->assertSame(99, (int)self::$db->fetchOne("SELECT quantity FROM sector_defence WHERE ship_id = :id AND defence_type = 'F'", ['id' => $id])['quantity'], 'fighters decay 1%');
    }

    public function testPageLoadsStepAsideWhileCronRuns(): void
    {
        $config = self::$config;
        $this->assertTrue(GameSchedule::runOnPageLoad(self::$db, $config), 'on by default');

        $config['scheduler']['run_on_page_load'] = false;
        $config['scheduler']['cron_fallback_minutes'] = 10;
        $this->assertTrue(GameSchedule::runOnPageLoad(self::$db, $config), 'cron never ran: page loads keep the game going');

        GameSchedule::markCronRun(self::$db);
        $this->assertFalse(GameSchedule::runOnPageLoad(self::$db, $config), 'cron is running');
        $this->assertLessThan(5, GameSchedule::cronAge(self::$db));

        self::$db->execute("UPDATE npc_settings SET updated_at = now() - interval '20 minutes' WHERE key = :k", ['k' => GameSchedule::CRON_KEY]);
        $this->assertTrue(GameSchedule::runOnPageLoad(self::$db, $config), 'cron silent for 20 minutes: fall back');

        $config['scheduler']['cron_fallback_minutes'] = 0;
        $this->assertFalse(GameSchedule::runOnPageLoad(self::$db, $config), 'fallback off');
    }

    public function testCronRunnerRunsDueTasks(): void
    {
        $this->makeUniverse();
        $id = $this->makePlayer('Sleeper', ['turns' => 100]);
        $this->due('turn_generation', 5);

        [$code, $out, $err] = $this->cli();
        $this->assertSame(0, $code, $err);
        $this->assertContains('turn_generation: Added 4 turns', $out, 'two missed 2-minute cycles');
        $this->assertNotContains('port_production', $out, 'tasks that are not due are left alone');
        $this->assertSame(104, (int)$this->ship($id)['turns']);
        $this->assertNotNull(GameSchedule::cronAge(self::$db), 'the run is stamped');

        [$code, $out] = $this->cli();
        $this->assertSame(0, $code);
        $this->assertSame('', $out, 'nothing due on the next minute');
        $this->assertSame(104, (int)$this->ship($id)['turns']);
    }

    public function testListForceAndQuiet(): void
    {
        $this->makeUniverse();
        $id = $this->makePlayer('Absent', ['credits' => 1000000, 'score' => 0]);
        $this->due('turn_generation', 1);

        [$code, $out] = $this->cli('--list');
        $this->assertSame(0, $code);
        $this->assertContains('Cron runner: never run before', $out);
        $this->assertContains('turn_generation', $out);
        $this->assertContains('milestone_news', $out);

        [$code, $out, $err] = $this->cli('--task=ranking_update');
        $this->assertSame(0, $code, $err);
        $this->assertContains('ranking_update: Recalculated scores for 1 ships', $out);
        $this->assertGreaterThan(999, (int)$this->ship($id)['score'], 'the rankings board is current without a login');

        [$code, , $err] = $this->cli('--task=no_such_task');
        $this->assertSame(2, $code);
        $this->assertContains('Unknown task', $err);

        [$code, $out] = $this->cli('--quiet', '--task=ranking_update');
        $this->assertSame(0, $code);
        $this->assertSame('', $out, 'quiet prints errors only');
    }

    public function testCronRunnerPausesInMaintenance(): void
    {
        $this->makeUniverse();
        $id = $this->makePlayer('Waiting', ['turns' => 100]);
        $this->due('turn_generation', 5);
        self::$db->execute("INSERT INTO npc_settings (key, value) VALUES ('maintenance.enabled', 'true')");

        [$code, $out] = $this->cli();
        $this->assertSame(0, $code);
        $this->assertContains('paused', $out);
        $this->assertSame(100, (int)$this->ship($id)['turns']);
        $this->assertNotNull(GameSchedule::cronAge(self::$db), 'the cron job itself is alive');
    }

    public function testCronRunnerNeedsAnInstalledDatabase(): void
    {
        self::$db->execute('ALTER TABLE ships RENAME TO ships_hidden');
        try {
            [$code, , $err] = $this->cli();
        } finally {
            self::$db->execute('ALTER TABLE ships_hidden RENAME TO ships');
        }
        $this->assertSame(2, $code);
        $this->assertContains('not been set up', $err);
    }
}
