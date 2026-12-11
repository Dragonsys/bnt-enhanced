<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;

/** Citadel Control: sector 1 opened up for the round, who holds it, the time each team holds it, and winning. */
final class CitadelControlTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Citadel round and rebuild the services as the next request would. */
    private function citadelRound(int $controlHours = 24): int
    {
        $id = GameRules::startRound(self::$db, 'citadel_control', ['round_hours' => 336, 'control_hours' => $controlHours], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        return $id;
    }

    private function win(): WinConditions
    {
        return self::$svc['winConditions'];
    }

    /** Make the last check $seconds ago, so the next one credits that much time. */
    private function checkedAgo(int $seconds): void
    {
        self::$db->execute('UPDATE rounds SET citadel_checked_at = now() - make_interval(secs => :s)', ['s' => $seconds]);
    }

    private function heldSeconds(string $key): int
    {
        return (int)(self::$db->fetchOne('SELECT seconds FROM citadel_control WHERE team_key = :k', ['k' => $key])['seconds'] ?? 0);
    }

    public function testCitadelIsAvailableAndHasItsOwnSetting(): void
    {
        $this->assertTrue(GameRules::modes()['citadel_control']['available']);
        $this->assertSame(array_merge(GameRules::COMMON, ['control_hours']), GameRules::settingsFor('citadel_control'));
        $s = GameRules::normalise('citadel_control', [], self::$config)['settings'];
        $this->assertSame(336, $s['round_hours']);
        $this->assertSame(24, $s['control_hours']);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('citadel_control', ['control_hours' => '0'], self::$config)['code']);
    }

    public function testSectorOneIsOpenToCombatOnlyInACitadelRound(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 1]));
        $v = $this->makePlayer('Victim', ['sector' => 1]);

        // Standard round: the usual safe starbase.
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse(self::$svc['sectorRules']->flags(1)['contested']);
        $this->assertSame('STARBASE_NO_COMBAT', $this->svc('combatService')->attackShip($this->ship($a), $v)['code']);

        $this->citadelRound();
        $this->assertSame(1, self::$svc['config']['citadel']['sector']);
        $this->assertSame(['starbase' => true, 'federation' => false, 'contested' => true], self::$svc['sectorRules']->flags(1));
        $this->assertTrue(self::$svc['sectorRules']->flags(2)['federation'], 'sector 2 is still Federation space');
        $this->assertFalse(self::$svc['sectorRules']->isSafeStarbase(1));

        $r = $this->svc('combatService')->attackShip($this->ship($a), $v);
        $this->assertTrue(!in_array($r['code'] ?? null, ['STARBASE_NO_COMBAT', 'FEDSPACE_PROTECTED'], true), 'combat is allowed: ' . ($r['code'] ?? 'ok'));
        $this->assertTrue($this->svc('combatService')->deployDefence($this->ship($a), 'F', 10)['success'], 'fighters can be laid');
        $this->db()->execute('UPDATE ships SET dev_genesis = 1 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame(['Planets cannot be created in Sector 1', 'RESTRICTED_SECTOR'],
            self::$svc['deviceService']->genesisBlocked($this->ship($a)), 'no genesis in sector 1, even while it is contested');
        $this->assertTrue(self::$svc['universeModel']->isStarbase(1), 'the starbase still trades');

        // Large ships are not towed out.
        $this->db()->execute('UPDATE ships SET hull = 8 WHERE ship_id = :id', ['id' => $a]);
        $tasks = new \BNT\Core\SchedulerTasks(self::$db, self::$svc['config']);
        $this->assertSame('Citadel Control: large ships may stay in sector 1', $tasks->towLargeShips());
        $this->assertSame(1, (int)$this->ship($a)['sector']);

        // Once the round is over, sector 1 is protected again.
        $this->win()->endNow();
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse(self::$svc['sectorRules']->flags(1)['contested']);
    }

    public function testTheMostSectorFightersHoldTheSector(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['sector' => 1]);
        $b = $this->makePlayer('Bo', ['sector' => 1]);
        $npc = $this->makePlayer('Xenobe Hive', ['is_npc' => true, 'sector' => 1]);
        $this->citadelRound();
        $this->assertNull($this->win()->citadelHolder(1));

        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:a, 1, 'F', 50), (:b, 1, 'F', 80), (:a2, 1, 'M', 999)",
            ['a' => $a, 'b' => $b, 'a2' => $a]);
        $this->assertSame('Bo', $this->win()->citadelHolder(1)['name'], 'most fighters (mines do not count)');

        $this->db()->execute("UPDATE sector_defence SET quantity = 90 WHERE ship_id = :a AND defence_type = 'F'", ['a' => $a]);
        $this->assertSame('Ada', $this->win()->citadelHolder(1)['name'], 'the lead changes with the fighters');
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:n, 1, 'F', 500)", ['n' => $npc]);
        $h = $this->win()->citadelHolder(1);
        $this->assertSame(['key' => null, 'name' => 'Xenobe Hive', 'npc' => true], $h, 'an NPC holds it for nobody');

        $this->db()->execute('DELETE FROM sector_defence WHERE ship_id = :n', ['n' => $npc]);
        $tid = (int)$this->db()->fetchOne("INSERT INTO teams (team_name, creator) VALUES ('Iron Comet', :a) RETURNING id", ['a' => $a])['id'];
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = :a', ['t' => $tid, 'a' => $a]);
        $this->assertSame(['key' => "team:$tid", 'name' => 'Iron Comet', 'npc' => false], $this->win()->citadelHolder(1));
    }

    public function testHoldingTimeAddsUpIsAnnouncedAndWins(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['sector' => 1, 'credits' => 1000]);
        $b = $this->makePlayer('Bo', ['sector' => 3, 'credits' => 90000000]);
        $this->citadelRound(1);   // one hour to win
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:a, 1, 'F', 10)", ['a' => $a]);

        $this->assertContains('sector 1 held by Ada (0%)', $this->win()->check(), 'the first check only starts the clock');
        $this->checkedAgo(120);
        $this->win()->check();
        $this->assertTrue(abs($this->heldSeconds("ship:$a") - 120) <= 2, 'two minutes credited');
        $this->checkedAgo(3600);
        $this->win()->check();
        $this->assertTrue(abs($this->heldSeconds("ship:$a") - 420) <= 3, 'a long gap counts at most five minutes');
        $news = fn() => array_column(self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round' ORDER BY news_id"), 'headline');
        $this->assertSame([], $news(), 'no milestone yet (11%)');

        // Passing 25% and 50% in one check announces only 50%.
        self::$db->execute('UPDATE citadel_control SET seconds = 1700');
        $this->checkedAgo(120);
        $this->win()->check();
        $this->assertSame(['Ada has held sector 1 for 50% of the time'], $news());

        // The Round page and the main page's control bar read the summary.
        self::$svc = Services::create(self::$config, self::$db);
        $cit = self::$svc['gameRules']->summary()['citadel'];
        $this->assertSame('Ada', $cit['holder']);
        $this->assertSame(3600, $cit['target_seconds']);
        $this->assertSame(['Ada', 50], [$cit['teams'][0]['name'], $cit['teams'][0]['percent']]);

        // Reaching the target wins, even against a higher score.
        self::$db->execute('UPDATE citadel_control SET seconds = 3500');
        $this->checkedAgo(120);
        $this->assertSame('Round over: Ada held sector 1 for 1 hour in total', $this->win()->check());
        $round = self::$db->fetchOne('SELECT state, winner FROM rounds');
        $this->assertSame('ended', $round['state']);
        $this->assertSame('citadel', json_decode($round['winner'], true)['reason']);
        $hof = $this->win()->hallOfFame()[0];
        $this->assertSame('Ada', $hof['winner']['name']);
        $this->assertSame('Bo', $hof['standings'][0]['name'], 'the standings stay in score order');
        $this->assertSame(0, $hof['standings'][0]['control_seconds']);
        $this->assertTrue($hof['standings'][1]['control_seconds'] >= 3600);
        $this->assertContains('Ada wins the round', implode('|', $news()));
    }

    public function testAnNpcHolderBlocksAndNobodyGainsTime(): void
    {
        $this->makeUniverse(6);
        $npc = $this->makePlayer('Hive Queen', ['is_npc' => true, 'sector' => 1]);
        $this->citadelRound();
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:n, 1, 'F', 500)", ['n' => $npc]);
        $this->win()->check();
        $this->checkedAgo(120);
        $this->assertContains('held by Hive Queen (NPC)', $this->win()->check());
        $this->assertSame(0, (int)self::$db->fetchOne('SELECT COUNT(*) AS c FROM citadel_control')['c']);
    }
}
