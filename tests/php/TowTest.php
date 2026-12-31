<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Core\Services;
use BNT\Services\Docking;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;

/** Ships with a hull above starbase.max_hull_level are towed out of sector 1, and told so; a ship docked at the starbase is waited for. */
class TowTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    public function testATowedPlayerGetsAnInboxNotice(): void
    {
        $max = (int)(self::$config['starbase']['max_hull_level'] ?? 5);
        $big = $this->makePlayer('Too Big', ['sector' => 1, 'hull' => $max + 1]);
        $small = $this->makePlayer('Fits', ['sector' => 1, 'hull' => $max]);

        GameSchedule::build($this->db(), self::$config, self::$svc)->forceRun('tow_large_ships');

        $to = (int)$this->ship($big)['sector'];
        $this->assertTrue($to !== 1, 'the big ship left sector 1');
        $this->assertSame(1, (int)$this->ship($small)['sector'], 'a ship at the limit stays');

        $msg = $this->db()->fetchOne('SELECT subject, message FROM messages WHERE to_id = :id', ['id' => $big]);
        $this->assertNotNull($msg, 'the towed player has a message');
        $this->assertSame("Your ship was towed to sector $to", $msg['subject']);
        $this->assertContains("hull of level $max or less, and yours is level " . ($max + 1), $msg['message']);
        $this->assertNull($this->db()->fetchOne('SELECT 1 AS x FROM messages WHERE to_id = :id', ['id' => $small]));
    }

    /** Turn the score rule on through the same path the admin's setting takes, and run the tow task. */
    private function towWithScoreLimit(?int $limit): void
    {
        if ($limit !== null) {
            GameSettings::set($this->db(), 'starbase.max_score', $limit);
        }
        $svc = Services::create(self::$config, self::$db);
        GameSchedule::build($this->db(), self::$config, $svc)->forceRun('tow_large_ships');
    }

    private function inbox(int $id): ?array
    {
        return $this->db()->fetchOne('SELECT subject, message FROM messages WHERE to_id = :id', ['id' => $id]) ?: null;
    }

    public function testTheScoreRuleIsOffByDefault(): void
    {
        $this->assertSame(0, self::$config['starbase']['max_score']);
        $this->assertSame(0, GameSettings::get(self::$config, 'starbase.max_score'));
        $rich = $this->makePlayer('Rich', ['sector' => 1, 'hull' => 1, 'score' => 2000000000]);

        $this->towWithScoreLimit(null);

        $this->assertSame(1, (int)$this->ship($rich)['sector'], 'with no limit a rich ship with a small hull stays');
        $this->assertNull($this->inbox($rich));
    }

    public function testTheHullRuleAloneIsUnchangedWhenTheScoreRuleIsOff(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $big = $this->makePlayer('Big', ['sector' => 1, 'hull' => $max + 1, 'score' => 5]);
        $rich = $this->makePlayer('Rich', ['sector' => 1, 'hull' => 1, 'score' => 999999]);

        $this->towWithScoreLimit(null);

        $this->assertTrue((int)$this->ship($big)['sector'] !== 1);
        $this->assertSame(1, (int)$this->ship($rich)['sector']);
        $msg = $this->inbox($big);
        $this->assertContains("hull of level $max or less, and yours is level " . ($max + 1), $msg['message']);
        $this->assertNotContains('score', $msg['message']);
    }

    public function testTheScoreRuleAloneTowsAStrongShipWithASmallHull(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $rich = $this->makePlayer('Rich', ['sector' => 1, 'hull' => 1, 'score' => 50001]);
        $atLimit = $this->makePlayer('AtLimit', ['sector' => 1, 'hull' => $max, 'score' => 50000]);
        $poor = $this->makePlayer('Poor', ['sector' => 1, 'hull' => 1, 'score' => 10]);
        $elsewhere = $this->makePlayer('Elsewhere', ['sector' => 7, 'hull' => 1, 'score' => 90000]);

        $this->towWithScoreLimit(50000);

        $to = (int)$this->ship($rich)['sector'];
        $this->assertTrue($to !== 1, 'the rich ship left sector 1');
        $this->assertSame(1, (int)$this->ship($atLimit)['sector'], 'a score at the limit stays');
        $this->assertSame(1, (int)$this->ship($poor)['sector']);
        $this->assertSame(7, (int)$this->ship($elsewhere)['sector'], 'only sector 1 is cleared');

        $msg = $this->inbox($rich);
        $this->assertSame("Your ship was towed to sector $to", $msg['subject']);
        $this->assertContains('score of 50,000 or less', $msg['message']);
        $this->assertContains('and yours is 50,001', $msg['message']);
        $this->assertContains('Rankings', $msg['message']);
        $this->assertNull($this->inbox($atLimit));
        $this->assertNull($this->inbox($poor));
        $log = $this->db()->fetchOne("SELECT log_data FROM logs WHERE ship_id = :id AND log_type = 99", ['id' => $rich]);
        $this->assertContains('Score 50001 exceeds maximum allowed score 50000', (string)$log['log_data']);
    }

    public function testBothRulesTogether(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $bigHull = $this->makePlayer('BigHull', ['sector' => 1, 'hull' => $max + 2, 'score' => 10]);
        $richOnly = $this->makePlayer('RichOnly', ['sector' => 1, 'hull' => 1, 'score' => 700]);
        $both = $this->makePlayer('Both', ['sector' => 1, 'hull' => $max + 1, 'score' => 800]);
        $neither = $this->makePlayer('Neither', ['sector' => 1, 'hull' => $max, 'score' => 600]);

        $this->towWithScoreLimit(600);

        $this->assertTrue((int)$this->ship($bigHull)['sector'] !== 1);
        $this->assertTrue((int)$this->ship($richOnly)['sector'] !== 1);
        $this->assertTrue((int)$this->ship($both)['sector'] !== 1);
        $this->assertSame(1, (int)$this->ship($neither)['sector']);

        $this->assertContains('hull of level', $this->inbox($bigHull)['message']);
        $this->assertNotContains('score', $this->inbox($bigHull)['message']);
        $this->assertContains('score of 600 or less', $this->inbox($richOnly)['message']);
        $this->assertNotContains('hull of level', $this->inbox($richOnly)['message']);
        $m = $this->inbox($both)['message'];
        $this->assertContains("hull of level $max or less, and yours is level " . ($max + 1), $m);
        $this->assertContains('score above 600 are towed out too, and yours is 800', $m);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages WHERE to_id = :id', ['id' => $both])['c'], 'one notice per tow');
    }

    public function testNpcShipsAreTowedByScoreLikeByHull(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $npcHull = $this->makePlayer('Hull Bot', ['sector' => 1, 'is_npc' => true, 'hull' => $max + 1]);
        $npcRich = $this->makePlayer('Rich Bot', ['sector' => 1, 'is_npc' => true, 'hull' => 1, 'score' => 5000]);
        $npcSmall = $this->makePlayer('Small Bot', ['sector' => 1, 'is_npc' => true, 'hull' => 1, 'score' => 50]);

        $this->towWithScoreLimit(1000);

        $this->assertTrue((int)$this->ship($npcHull)['sector'] !== 1);
        $this->assertTrue((int)$this->ship($npcRich)['sector'] !== 1);
        $this->assertSame(1, (int)$this->ship($npcSmall)['sector']);
    }

    public function testCitadelControlOverridesBothRules(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $big = $this->makePlayer('Big', ['sector' => 1, 'hull' => $max + 3, 'score' => 10]);
        $rich = $this->makePlayer('Rich', ['sector' => 1, 'hull' => 1, 'score' => 99999]);
        $config = self::$config;
        $config['starbase']['max_score'] = 1000;
        $config['citadel'] = ['sector' => 1];

        $tasks = new \BNT\Core\SchedulerTasks(self::$db, $config);
        $this->assertSame('Citadel Control: large ships may stay in sector 1', $tasks->towLargeShips());

        $this->assertSame(1, (int)$this->ship($big)['sector']);
        $this->assertSame(1, (int)$this->ship($rich)['sector']);
        $this->assertSame('', \BNT\Core\SchedulerTasks::towRuleText($config), 'no rule is shown in Citadel Control');
    }

    public function testPlayersAreToldTheRulesInSectorOne(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $hullOnly = \BNT\Core\SchedulerTasks::towRuleText(self::$config);
        $this->assertContains("hull of level $max or less", $hullOnly);
        $this->assertNotContains('score', $hullOnly);

        $config = self::$config;
        $config['starbase']['max_score'] = 123456;
        $both = \BNT\Core\SchedulerTasks::towRuleText($config);
        $this->assertContains("hull of level $max or less and a score of 123,456 or less", $both);
        $this->assertContains('planets and credits', $both);
    }

    public function testTheScoreLimitIsAnAdminSettingNextToTheHullOne(): void
    {
        $specs = GameSettings::specs();
        $this->assertSame('int', $specs['starbase.max_score']['type']);
        $this->assertSame('Starbase prices', $specs['starbase.max_score']['group']);
        $this->assertSame(0, $specs['starbase.max_score']['min']);
        $this->assertSame(false, GameSettings::validate('starbase.max_score', '-1')['ok'], 'a negative limit is refused');
        $this->assertSame(true, GameSettings::validate('starbase.max_score', '0')['ok'], '0 switches the rule off');
        $this->assertSame(1, array_search('starbase.max_score', array_keys($specs)) - array_search('starbase.max_hull_level', array_keys($specs)));
    }

    // ------------------------------------------------------------------ docked ships (issue #297)

    /** Mark a ship as docked at the starbase of $sector since $minutesAgo minutes. */
    private function dockedFor(int $id, int $minutesAgo = 0, int $sector = 1): void
    {
        $this->db()->execute(
            "UPDATE ships SET docked_sector = :s, docked_at = now() - (CAST(:m AS INTEGER) * interval '1 minute') WHERE ship_id = :id",
            ['s' => $sector, 'm' => $minutesAgo, 'id' => $id]
        );
    }

    private function runTow(): void
    {
        $svc = Services::create(self::$config, self::$db);
        GameSchedule::build($this->db(), self::$config, $svc)->forceRun('tow_large_ships');
    }

    private function docking(int $id): array
    {
        $row = $this->ship($id);
        return [$row['docked_sector'] === null ? null : (int)$row['docked_sector'], $row['docked_at']];
    }

    public function testADockedShipIsNotTowedUntilItLeaves(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $big = $this->makePlayer('Shopping', ['sector' => 1, 'hull' => $max + 2]);
        $other = $this->makePlayer('Idle', ['sector' => 1, 'hull' => $max + 2]);
        $this->dockedFor($big, 3);

        $this->runTow();

        $this->assertSame(1, (int)$this->ship($big)['sector'], 'a docked ship stays while it shops');
        $this->assertNull($this->inbox($big), 'and is told nothing');
        $this->assertTrue((int)$this->ship($other)['sector'] !== 1, 'a ship that is not docked is towed as before');

        // It leaves the port without leaving the sector (Exit Port): the next tow takes it.
        Docking::undock($this->db(), $big);
        $this->runTow();

        $to = (int)$this->ship($big)['sector'];
        $this->assertTrue($to !== 1, 'towed on the first run after it left');
        $this->assertSame("Your ship was towed to sector $to", $this->inbox($big)['subject']);
    }

    public function testTheTowStopsWaitingWhenTheDockedTimeHasRunOut(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $this->assertSame(15, self::$config['starbase']['tow_wait_minutes'], 'the default wait is 15 minutes');
        $fresh = $this->makePlayer('Fresh', ['sector' => 1, 'hull' => $max + 1]);
        $stale = $this->makePlayer('Stale', ['sector' => 1, 'hull' => $max + 1]);
        $this->dockedFor($fresh, 14);
        $this->dockedFor($stale, 16);

        $this->runTow();

        $this->assertSame(1, (int)$this->ship($fresh)['sector'], 'docked for 14 of 15 minutes: still waiting');
        $this->assertTrue((int)$this->ship($stale)['sector'] !== 1, 'docked for 16 minutes: the tow stops waiting');
        $this->assertSame([null, null], $this->docking($stale), 'the tow takes the mark off');
    }

    public function testTheWaitIsAnAdminSetting(): void
    {
        $specs = GameSettings::specs();
        $this->assertSame('int', $specs['starbase.tow_wait_minutes']['type']);
        $this->assertSame('Starbase prices', $specs['starbase.tow_wait_minutes']['group']);
        $this->assertSame(1, array_search('starbase.tow_wait_minutes', array_keys($specs)) - array_search('starbase.max_score', array_keys($specs)));
        $this->assertSame(false, GameSettings::validate('starbase.tow_wait_minutes', '0')['ok'], 'at least one minute');
        $this->assertSame(true, GameSettings::validate('starbase.tow_wait_minutes', '1')['ok']);
        $this->assertSame(false, GameSettings::validate('starbase.tow_wait_minutes', '1441')['ok'], 'at most a day');

        $max = (int)self::$config['starbase']['max_hull_level'];
        $a = $this->makePlayer('Five', ['sector' => 1, 'hull' => $max + 1]);
        $b = $this->makePlayer('Eight', ['sector' => 1, 'hull' => $max + 1]);
        $this->dockedFor($a, 4);
        $this->dockedFor($b, 8);
        GameSettings::set($this->db(), 'starbase.tow_wait_minutes', 6);

        $this->runTow();

        $this->assertSame(1, (int)$this->ship($a)['sector'], 'docked 4 of 6 minutes: waits');
        $this->assertTrue((int)$this->ship($b)['sector'] !== 1, 'docked 8 of 6 minutes: towed');
    }

    public function testAShipDockedAtAnotherSectorGetsNoWaitInSectorOne(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $big = $this->makePlayer('Stale mark', ['sector' => 1, 'hull' => $max + 1]);
        $this->dockedFor($big, 1, 7);   // docked at sector 7 earlier and arrived in sector 1 some other way

        $this->runTow();

        $this->assertTrue((int)$this->ship($big)['sector'] !== 1);
    }

    public function testDockingKeepsTheFirstDockTimeAndUndockingClearsIt(): void
    {
        $id = $this->makePlayer('Docker', ['sector' => 1]);
        $this->assertSame([null, null], $this->docking($id), 'a new ship is not docked');

        Docking::dock($this->db(), $id, 1);
        [$sector, $first] = $this->docking($id);
        $this->assertSame(1, $sector);
        $this->assertNotNull($first);

        // Opening the port page again later does not start the wait over.
        $this->dockedFor($id, 10);
        [, $earlier] = $this->docking($id);
        Docking::dock($this->db(), $id, 1);
        $this->assertSame($earlier, $this->docking($id)[1], 'docking again at the same starbase keeps the first time');

        Docking::undock($this->db(), $id);
        $this->assertSame([null, null], $this->docking($id));
        Docking::undock($this->db(), $id);   // harmless when not docked
        $this->assertSame([null, null], $this->docking($id));
    }

    public function testTheApiStyleDockOnlyCountsAtAStarbase(): void
    {
        $at = $this->makePlayer('At base', ['sector' => 1]);
        $away = $this->makePlayer('Away', ['sector' => 4]);

        Docking::dockAtStarbase($this->db(), $at, 1);
        Docking::dockAtStarbase($this->db(), $away, 4);

        $this->assertSame(1, $this->docking($at)[0]);
        $this->assertSame([null, null], $this->docking($away), 'sector 4 has no starbase');
    }

    public function testMovingOnClearsTheDockedMark(): void
    {
        $id = $this->makePlayer('Mover', ['sector' => 1, 'turns' => 50]);
        $this->dockedFor($id, 1);

        $r = $this->svc('movementService')->move($this->ship($id), 2);

        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(2, (int)$this->ship($id)['sector']);
        $this->assertSame([null, null], $this->docking($id), 'a move leaves the starbase');
    }

    public function testTheTowItselfClearsTheMarkOfAShipThatWasWaitedFor(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $id = $this->makePlayer('Late', ['sector' => 1, 'hull' => $max + 1]);
        $this->dockedFor($id, 30);

        $this->runTow();

        $this->assertTrue((int)$this->ship($id)['sector'] !== 1);
        $this->assertSame([null, null], $this->docking($id));
    }

    public function testTheRuleTextMentionsTheWait(): void
    {
        $text = \BNT\Core\SchedulerTasks::towRuleText(self::$config);
        $this->assertContains('waits while you are docked at the starbase, for up to 15 minutes', $text);
        $config = self::$config;
        $config['starbase']['tow_wait_minutes'] = 1;
        $this->assertContains('for up to 1 minute.', \BNT\Core\SchedulerTasks::towRuleText($config));
        $max = (int)self::$config['starbase']['max_hull_level'];
        $big = $this->makePlayer('Told', ['sector' => 1, 'hull' => $max + 1]);
        $this->runTow();
        $this->assertContains('though not while you are docked at the starbase', $this->inbox($big)['message']);
    }

    public function testBeforeTheDatabaseUpdateTheTowWaitsForNobody(): void
    {
        $max = (int)self::$config['starbase']['max_hull_level'];
        $id = $this->makePlayer('Old database', ['sector' => 1, 'hull' => $max + 1]);
        $this->dockedFor($id, 0);
        $this->db()->execute('ALTER TABLE ships DROP COLUMN docked_at');
        $this->db()->execute('ALTER TABLE ships DROP COLUMN docked_sector');
        Database::forgetColumns();
        try {
            $this->assertFalse(Docking::available($this->db()));
            Docking::dock($this->db(), $id, 1);      // does nothing, and does not fail
            Docking::undock($this->db(), $id);
            $this->runTow();
            $this->assertTrue((int)$this->ship($id)['sector'] !== 1, 'towed as before the update');
        } finally {
            $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_sector INTEGER NULL');
            $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_at TIMESTAMPTZ NULL');
            Database::forgetColumns();
        }
        $this->assertTrue(Docking::available($this->db()));
    }

    public function testTheMigrationIsRegisteredLastAndRunsTwice(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertSame('add_ship_docked', Migrator::ORDER[count(Migrator::ORDER) - 2], 'registered right before the newest update');
        $this->assertTrue(in_array('add_damage_ranking', Migrator::ORDER, true));
        $sql = (string)file_get_contents($root . '/database/migrations/add_ship_docked.sql');
        $this->assertContains('ADD COLUMN IF NOT EXISTS docked_sector', $sql);
        $this->assertContains('ADD COLUMN IF NOT EXISTS docked_at', $sql);
        $this->assertTrue(isset((new Migrator($this->db()))->files()['add_ship_docked']), 'the migrator finds the file');
        $this->db()->getConnection()->exec($sql);
        $this->db()->getConnection()->exec($sql);
        $this->assertTrue(Docking::available($this->db()));
    }
}
