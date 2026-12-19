<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameSchedule;
use BNT\Core\Services;
use BNT\Services\GameSettings;

/** Ships with a hull above starbase.max_hull_level are towed out of sector 1, and told so. */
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
}
