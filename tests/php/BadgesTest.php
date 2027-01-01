<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\Services;
use BNT\Models\Team;
use BNT\Services\BadgeService;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;

/**
 * Issue #267: achievement badges. The milestone scan saves a badge tier for every level a captain reaches (trader, commander,
 * colonist, warrior, veteran), five one-time badges are saved where the thing happens (explorer, bounty hunter, raid
 * survivor, lottery winner, team founder), the profile shows a badge case, the API lists the earned ones, NPCs never earn any,
 * a retired ship keeps its own while the next captain starts empty, and a server without the database update plays on.
 */
final class BadgesTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        try {
            self::$port = self::startServer(dirname(__DIR__, 2));
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    private static function startServer(string $root, string $name = 'main'): int
    {
        return HttpServers::start($root . '/public', $root . '/public/router.php', [
            'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
            'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
            'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_badges_graph_' . $name . '_' . self::$dbName . '.json',
            'display_errors' => '1', 'UPDATE_CHECK' => 'false',
        ], $root);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$port) {
            HttpServers::stop(self::$port);
        }
        foreach (glob(sys_get_temp_dir() . '/bnt_badges_graph_*_' . self::$dbName . '.json') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $this->db()->execute('TRUNCATE ship_explored_sectors, lottery_tickets, lottery_draws RESTART IDENTITY CASCADE');
        $this->db()->execute("DELETE FROM npc_settings WHERE key LIKE 'badges%' OR key = 'universe.modifiers' OR key = 'milestones_baseline'");
        $this->createTable();
        Database::forgetColumns();
        self::$config['milestones'] = ['enabled' => true, 'include_npcs' => false, 'levels' => []];
        self::$config['badges'] = ['enabled' => true];
        $this->rewire();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        $this->createTable();
        Database::forgetColumns();
    }

    // ------------------------------------------------------------ helpers

    private function rewire(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function badges(): BadgeService
    {
        return $this->svc('badgeService');
    }

    private function createTable(): void
    {
        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_player_badges.sql'));
    }

    private function dropTable(): void
    {
        $this->db()->execute('DROP TABLE IF EXISTS player_badges');
        Database::forgetColumns();
    }

    /** badge => tier of everything a ship has earned (the highest tier of each). */
    private function earnedTiers(int $id): array
    {
        $tiers = array_map(fn($b) => $b['tier'], $this->badges()->earned($id));
        ksort($tiers);
        return $tiers;
    }

    private function rows(int $id): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM player_badges WHERE ship_id = :id', ['id' => $id])['c'];
    }

    private function set(int $id, array $cols): void
    {
        foreach ($cols as $k => $v) {
            $this->db()->execute("UPDATE ships SET $k = :v WHERE ship_id = :id", ['v' => $v, 'id' => $id]);
        }
    }

    private function planets(int $owner, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, fighters, torps, colonists, base) VALUES (:n, 7, :o, 0, 0, 10, FALSE)',
                ['n' => "World $owner-$i", 'o' => $owner]);
        }
    }

    private function kills(int $attacker, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->db()->execute("INSERT INTO attack_logs (attacker_id, attacker_name, defender_id, defender_name, attack_type, result, sector)
                VALUES (:a, 'Killer', NULL, 'Victim', 'ship', 'destroyed', 3)", ['a' => $attacker]);
        }
    }

    private function scan(): array
    {
        return $this->svc('milestoneService')->scan();
    }

    // ------------------------------------------------------------ tiers from the milestones

    public function testEachTieredBadgeFollowsItsMilestoneKind(): void
    {
        $this->assertSame(['trader' => 'trade_volume', 'commander' => 'score', 'colonist' => 'planets', 'warrior' => 'kills', 'veteran' => 'turns_used'], BadgeService::TIERED);
        $id = $this->makePlayer('All Rounder', ['trade_volume' => 12_000_000, 'score' => 30_000, 'turns_used' => 1_500]);
        $this->planets($id, 5);
        $this->kills($id, 1);
        $r = $this->scan();
        $this->assertTrue($r['baseline'], 'the badges come with the first, silent scan too');
        // 12 million traded passes 1 and 10 million; a score of 30,000 passes 2,500, 10,000 and 25,000; 5 planets pass 1 and 5;
        // one kill passes the first level; 1,500 turns pass the first level.
        $this->assertSame(['colonist' => 2, 'commander' => 3, 'trader' => 2, 'veteran' => 1, 'warrior' => 1], $this->earnedTiers($id));
        $this->assertSame(0, $this->badges()->backfill(), 'nothing was waiting to be backfilled');
    }

    public function testEveryLevelReachedSavesItsTierAndLaterOnesAreAdded(): void
    {
        $id = $this->makePlayer('Climber', ['trade_volume' => 12_000_000]);
        $this->scan();
        $this->assertSame(2, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM player_badges WHERE ship_id = :id AND badge = 'trader'", ['id' => $id])['c'], 'tiers 1 and 2');
        $this->set($id, ['trade_volume' => 150_000_000]);
        $this->scan();
        $this->assertSame(['trader' => 3], $this->earnedTiers($id));
        $this->assertSame(3, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM player_badges WHERE ship_id = :id", ['id' => $id])['c']);
        $before = $this->badges()->earned($id)['trader']['earned_at'];
        $this->scan();
        $this->assertSame($before, $this->badges()->earned($id)['trader']['earned_at'], 'a repeat scan changes nothing');
        $this->set($id, ['trade_volume' => 2_000_000_000]);
        $this->scan();
        $this->assertSame(4, $this->earnedTiers($id)['trader'], 'the top tier is Platinum');
        $this->assertSame('Platinum', BadgeService::tierName(4));
    }

    public function testTheTierFollowsTheLevelsTheAdminSets(): void
    {
        self::$config['milestones']['levels'] = ['turns_used' => [100, 200], 'kills' => []];
        $this->rewire();
        $id = $this->makePlayer('Custom', ['turns_used' => 150]);
        $this->kills($id, 3);
        $this->scan();
        $this->assertSame(['veteran' => 1], $this->earnedTiers($id), 'warrior is switched off with the kill levels');
        $this->set($id, ['turns_used' => 250]);
        $this->scan();
        $this->assertSame(['veteran' => 2], $this->earnedTiers($id));
        $case = $this->badges()->caseOf($id);
        $this->assertFalse(in_array('warrior', array_column($case, 'key'), true), 'a switched-off kind is not in the case');
        $veteran = $case[array_search('veteran', array_column($case, 'key'), true)];
        $this->assertSame(2, $veteran['max_tier'], 'two levels, two tiers');
        $this->assertNull($veteran['goal'], 'nothing left to earn');
    }

    public function testNoBadgeAfterAMilestoneThatDoesNotCount(): void
    {
        $id = $this->makePlayer('Small', ['score' => 100]);
        $this->scan();
        $this->assertSame([], $this->badges()->earned($id));
        $this->assertSame(0, $this->rows($id));
        $this->assertFalse($this->badges()->awardMilestone($id, 'team_score', 10_000, [10_000]), 'team milestones have no badge');
    }

    public function testBadgesPayNothing(): void
    {
        $id = $this->makePlayer('Showpiece', ['score' => 30_000, 'trade_volume' => 5_000_000]);
        $before = $this->ship($id);
        $this->scan();
        $this->badges()->award($id, 'explorer');
        $after = $this->ship($id);
        foreach (['credits', 'turns', 'skill_points', 'ship_fighters', 'alignment', 'infamy'] as $col) {
            $this->assertSame($before[$col], $after[$col], "$col is not touched by a badge");
        }
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM igb_transfers")['c']);
    }

    // ------------------------------------------------------------ backfill

    public function testBackfillTurnsRecordedMilestonesIntoBadgesOnce(): void
    {
        $id = $this->makePlayer('Old Hand', ['score' => 30_000]);
        $this->scan();
        $this->db()->execute('DELETE FROM player_badges');
        $this->db()->execute("DELETE FROM npc_settings WHERE key = :k", ['k' => BadgeService::BACKFILL_KEY]);
        $this->db()->execute("UPDATE milestones SET achieved_at = '2026-11-02 10:00:00' WHERE subject_id = :id AND kind = 'score' AND level = 10000", ['id' => $id]);
        $this->assertSame([], $this->badges()->earned($id));

        $saved = $this->badges()->backfill();
        $this->assertSame(3, $saved, 'score 2,500, 10,000 and 25,000');
        $this->assertSame(['commander' => 3], $this->earnedTiers($id));
        $this->assertSame(0, $this->badges()->backfill(), 'it runs once');
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM npc_settings WHERE key = :k', ['k' => BadgeService::BACKFILL_KEY])['c']);
        $row = $this->db()->fetchOne("SELECT earned_at FROM player_badges WHERE ship_id = :id AND tier = 2", ['id' => $id]);
        $this->assertContains('2026-11-02', (string)$row['earned_at'], 'the backfilled badge keeps the date the milestone was reached');
    }

    public function testBackfillAlsoFindsTheOneTimeBadgesTheRecordsStillShow(): void
    {
        $a = $this->makePlayer('Everything', ['sector' => 5]);
        $b = $this->makePlayer('Nothing');
        $this->db()->execute('DELETE FROM player_badges');
        // 100 visited sectors (and 5 that were only scanned), a collected bounty, a lottery win, a team, a Xenobe attack survived.
        for ($s = 101; $s < 201; $s++) {
            $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how, first_seen_at) VALUES (:id, :s, 'visit', now() - make_interval(mins => :m))",
                ['id' => $a, 's' => $s, 'm' => 300 - $s]);
        }
        for ($s = 201; $s < 206; $s++) {
            $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:id, :s, 'scan')", ['id' => $a, 's' => $s]);
        }
        for ($s = 101; $s < 200; $s++) {   // 99 visits only: not enough
            $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:id, :s, 'visit')", ['id' => $b, 's' => $s]);
        }
        $this->db()->execute("INSERT INTO bounties (target_id, placed_by, amount, claimed_by, claimed_at) VALUES (:t, NULL, 5000, :k, '2026-10-01 12:00:00')", ['t' => $b, 'k' => $a]);
        $this->db()->execute("INSERT INTO lottery_draws (kind, period, status, draws_at, drawn_at, winner_ship_id, winner_name, prize) VALUES ('weekly', '2026-W40', 'drawn', now(), now(), :id, 'Everything', 900)", ['id' => $a]);
        $this->db()->execute("INSERT INTO teams (team_name, description, creator) VALUES ('Founders', '', :id)", ['id' => $a]);
        $raider = $this->svc('npcService')->spawn('xenobe', ['sector' => 5]);
        $police = $this->svc('npcService')->spawn('police', ['sector' => 5]);
        $this->db()->execute("INSERT INTO attack_logs (attacker_id, attacker_name, defender_id, defender_name, attack_type, result, sector) VALUES (:r, 'Raider', :d, 'Everything', 'ship', 'success', 5)", ['r' => $raider['ship_id'], 'd' => $a]);
        $this->db()->execute("INSERT INTO attack_logs (attacker_id, attacker_name, defender_id, defender_name, attack_type, result, sector) VALUES (:r, 'Cop', :d, 'Nothing', 'ship', 'success', 5)", ['r' => $police['ship_id'], 'd' => $b]);

        $this->badges()->backfill();
        $this->assertSame(['explorer', 'bounty_hunter', 'raid_survivor', 'lottery_winner', 'team_founder'],
            array_values(array_intersect(BadgeService::ONE_TIME, array_keys($this->badges()->earned($a)))));
        $this->assertSame([], $this->badges()->earned($b), '99 sectors, a police attack and being the bounty target earn nothing');
        $this->assertContains('2026-10-01', $this->badges()->earned($a)['bounty_hunter']['earned_at']);
    }

    /** A server where the milestones were recorded earlier and the update was applied later, with no scheduler run in between. */
    private function lateUpdate(): array
    {
        $id = $this->makePlayer('Late Update', ['score' => 150_000, 'trade_volume' => 2_000_000]);
        $this->planets($id, 1);
        $this->kills($id, 1);
        $this->dropTable();
        $this->rewire();
        $this->scan();   // the milestone rows are there, and no badge could be saved
        $this->createTable();
        $this->rewire();
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM npc_settings WHERE key = :k", ['k' => BadgeService::BACKFILL_KEY])['c']);
        return [$id, $this->makePlayer('Looker')];
    }

    public function testTheProfileShowsTheBackfilledBadgesRightAfterTheUpdate(): void
    {
        [$id, $looker] = $this->lateUpdate();
        $this->login($looker);
        $page = $this->web('GET', '/player/' . $id);   // no scheduler run, no award: only the page
        $this->assertPage($page, 'profile', ['Badges', 'Commander', 'Platinum (4 of 4)', 'Warrior', 'Colonist', 'Trader', 'Bronze (1 of 4)']);
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM npc_settings WHERE key = :k", ['k' => BadgeService::BACKFILL_KEY])['c'], 'the marker is set');
        $this->assertSame(['colonist' => 1, 'commander' => 4, 'trader' => 1, 'warrior' => 1], $this->earnedTiers($id));
        $before = $this->rows($id);
        $this->web('GET', '/player/' . $id);
        $this->assertSame($before, $this->rows($id), 'a second view saves nothing more');
    }

    public function testTheApiAndAnAwardAlsoBackfillOnFirstUse(): void
    {
        [$id, $looker] = $this->lateUpdate();
        $p = $this->api('/api/v1/game/player/' . $id, $this->token($looker))['json']['data']['player'];
        $this->assertSame(['trader', 'commander', 'colonist', 'warrior'], array_column($p['badges'], 'key'));
        $this->assertSame(4, $p['badges'][1]['tier']);

        // An award is the first use: it backfills too, and the new badge is not saved twice.
        $this->db()->execute('DELETE FROM player_badges');
        $this->db()->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => BadgeService::BACKFILL_KEY]);
        $this->rewire();
        $this->assertSame(0, $this->rows($id), 'nothing saved yet');
        $this->badges()->award($looker, 'team_founder');
        $this->assertSame(['colonist' => 1, 'commander' => 4, 'trader' => 1, 'warrior' => 1], $this->earnedTiers($id));
        $this->assertSame(['team_founder' => 1], $this->earnedTiers($looker));
    }

    public function testOnlyOneRequestDoesTheBackfillAndItIsCheapAfterwards(): void
    {
        [$id] = $this->lateUpdate();
        // Another request has claimed the marker a moment ago and is still working: this one leaves it alone.
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, 'busy', now())", ['k' => BadgeService::BACKFILL_KEY]);
        $this->assertSame([], $this->badges()->earned($id));
        $this->assertSame(0, $this->badges()->backfill());
        $this->db()->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => BadgeService::BACKFILL_KEY]);
        $this->rewire();   // the next request
        $this->assertSame(['colonist' => 1, 'commander' => 4, 'trader' => 1, 'warrior' => 1], $this->earnedTiers($id), 'it claims the marker and does the work');
        // The service remembers within the request, so reading again asks nothing about the marker.
        $this->db()->execute('DELETE FROM player_badges');
        $this->db()->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => BadgeService::BACKFILL_KEY]);
        $this->assertSame([], $this->badges()->earned($id), 'no second backfill in the same request');
    }

    public function testTheSchedulerTaskRunsTheBackfillBeforeTheScan(): void
    {
        $id = $this->makePlayer('Scheduled', ['score' => 3_000]);
        $this->scan();
        $this->db()->execute('DELETE FROM player_badges');
        $this->db()->execute("DELETE FROM npc_settings WHERE key = :k", ['k' => BadgeService::BACKFILL_KEY]);
        $r = \BNT\Core\GameSchedule::build($this->db(), self::$config, self::$svc)->forceRun('milestone_news');
        $this->assertSame(['commander' => 1], $this->earnedTiers($id));
        $this->assertContains('badges backfilled 1', json_encode($r));
    }

    // ------------------------------------------------------------ one-time badges, from real play

    public function testExplorerComesWithTheHundredthVisitedSector(): void
    {
        $id = $this->makePlayer('Wanderer');
        for ($s = 101; $s < 199; $s++) {   // 98 sectors remembered
            $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:id, :s, 'visit')", ['id' => $id, 's' => $s]);
        }
        $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:id, 199, 'scan')", ['id' => $id]);   // seen from afar: not visited
        $explored = $this->svc('exploredSectors');
        $explored->recordVisit($id, 5);   // the 99th
        $this->assertSame([], $this->badges()->earned($id), 'the 99th sector is not enough');
        $explored->recordVisit($id, 5);   // the same sector again counts once
        $this->assertSame([], $this->badges()->earned($id));
        $explored->recordVisit($id, 199);   // scanned before, now visited: the 100th
        $this->assertSame(['explorer' => 1], $this->earnedTiers($id));
    }

    public function testExplorerIsEarnedFromARealJump(): void
    {
        $id = $this->makePlayer('Jumper', ['sector' => 5, 'turns' => 100]);
        for ($s = 101; $s < 200; $s++) {   // 99 sectors remembered
            $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:id, :s, 'visit')", ['id' => $id, 's' => $s]);
        }
        $r = $this->svc('movementService')->move($this->ship($id), 6);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $this->assertSame(['explorer' => 1], $this->earnedTiers($id));
    }

    public function testABountyCollectedEarnsBountyHunter(): void
    {
        $hunter = $this->makePlayer('Hunter', $this->strong(['sector' => 6]));
        $prey = $this->makePlayer('Prey', ['sector' => 6, 'ship_fighters' => 5]);
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, NULL, 20000)', ['t' => $prey]);
        $r = $this->svc('combatService')->attackShip($this->ship($hunter), $prey);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('destroyed', $r['data']['outcome']);
        $this->assertGreaterThan(0, (int)$r['data']['bounty'], 'a bounty was paid');
        $this->assertSame(['bounty_hunter' => 1], $this->earnedTiers($hunter));
        $this->assertSame([], $this->badges()->earned($prey));
    }

    public function testKillingAShipWithNoBountyEarnsNothing(): void
    {
        $hunter = $this->makePlayer('Plain Killer', $this->strong(['sector' => 6]));
        $prey = $this->makePlayer('Plain Prey', ['sector' => 6, 'ship_fighters' => 5]);
        $r = $this->svc('combatService')->attackShip($this->ship($hunter), $prey);
        $this->assertSame('destroyed', $r['data']['outcome']);
        $this->assertSame(0, (int)$r['data']['bounty']);
        $this->assertSame([], $this->badges()->earned($hunter));
    }

    public function testSurvivingAXenobeAttackEarnsRaidSurvivor(): void
    {
        $raider = $this->svc('npcService')->spawn('xenobe', ['sector' => 6]);
        $this->set((int)$raider['ship_id'], ['beams' => 3, 'ship_fighters' => 20, 'torps' => 0]);
        $tank = $this->makePlayer('Tank', ['sector' => 6, 'armor' => 30, 'armor_pts' => 900000000, 'shields' => 20, 'ship_fighters' => 500]);
        $r = $this->svc('combatService')->attackShip($this->ship((int)$raider['ship_id']), $tank);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertTrue($r['data']['outcome'] !== 'destroyed', 'the tank lived: ' . $r['text']);
        $this->assertSame(['raid_survivor' => 1], $this->earnedTiers($tank));
        $this->assertSame([], $this->badges()->earned((int)$raider['ship_id']), 'an NPC earns nothing');
    }

    public function testBeingDestroyedByARaiderOrAttackedByAnotherCaptainEarnsNothing(): void
    {
        $raider = $this->svc('npcService')->spawn('xenobe', ['sector' => 6]);
        $this->set((int)$raider['ship_id'], $this->strong() + ['credits' => 0]);
        $victim = $this->makePlayer('Victim', ['sector' => 6, 'ship_fighters' => 1, 'armor_pts' => 10, 'armor' => 1]);
        $r = $this->svc('combatService')->attackShip($this->ship((int)$raider['ship_id']), $victim);
        $this->assertSame('destroyed', $r['data']['outcome']);
        $this->assertSame([], $this->badges()->earned($victim), 'a destroyed ship did not survive');

        $police = $this->svc('npcService')->spawn('police', ['sector' => 6]);
        $this->set((int)$police['ship_id'], $this->strong());
        $tank = $this->makePlayer('Police Tank', ['sector' => 6, 'armor' => 30, 'armor_pts' => 900000000, 'shields' => 20, 'ship_fighters' => 500]);
        $this->set($tank, ['alignment' => -2000]);
        $this->svc('combatService')->attackShip($this->ship((int)$police['ship_id']), $tank);
        $this->assertSame([], $this->badges()->earned($tank), 'the police are not raiders');

        $other = $this->makePlayer('Other Captain', $this->strong(['sector' => 6]));
        $tank2 = $this->makePlayer('Player Tank', ['sector' => 6, 'armor' => 30, 'armor_pts' => 900000000, 'shields' => 20, 'ship_fighters' => 500]);
        $this->svc('combatService')->attackShip($this->ship($other), $tank2);
        $this->assertSame([], $this->badges()->earned($tank2), 'a captain\'s attack is not a raid');
    }

    public function testWinningTheLotteryEarnsLotteryWinner(): void
    {
        $now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));
        $config = self::$config;
        $lottery = new \BNT\Services\LotteryService($this->db(), $config, $this->svc('universeModifiers'), function () use (&$now) {
            return $now;
        }, fn(int $min, int $max): int => $max >= 100 ? 100 : $min);
        $lottery->setBadges($this->badges());
        $win = $this->makePlayer('Lucky', ['credits' => 1_000_000, 'score' => 100000]);
        $lose = $this->makePlayer('Unlucky', ['credits' => 1_000_000, 'score' => 100000]);
        $this->assertTrue($lottery->buy($win, 'weekly', 5)['success']);
        $this->assertTrue($lottery->buy($lose, 'weekly', 1)['success']);
        $this->assertSame([], $this->badges()->earned($win), 'a ticket is not a win');
        $now = new \DateTimeImmutable('2026-12-28 00:10:00', new \DateTimeZone('UTC'));
        $r = $lottery->tick();
        $this->assertSame('won', $r[0]['status']);
        $winner = (int)$r[0]['winner_ship_id'];
        $this->assertSame(['lottery_winner' => 1], $this->earnedTiers($winner));
        $this->assertSame([], $this->badges()->earned($winner === $win ? $lose : $win));
    }

    public function testFoundingATeamEarnsTeamFounderAndJoiningDoesNot(): void
    {
        $teams = new Team($this->db());
        $teams->setBadges($this->badges());
        $founder = $this->makePlayer('Founder');
        $member = $this->makePlayer('Member');
        $id = $teams->create($founder, 'Badge Squad');
        $this->assertTrue($id !== null);
        $this->assertSame(['team_founder' => 1], $this->earnedTiers($founder));
        $teams->addMember($member, (int)$id);
        $this->assertSame([], $this->badges()->earned($member));
        $this->assertNull($teams->create($member, 'Badge Squad'), 'a refused team earns nothing');
        $this->assertSame([], $this->badges()->earned($member));
    }

    // ------------------------------------------------------------ who can earn

    public function testNpcsNeverEarnBadges(): void
    {
        self::$config['milestones']['include_npcs'] = true;
        $this->rewire();
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 5]);
        $nid = (int)$npc['ship_id'];
        $this->set($nid, ['score' => 30_000, 'turns_used' => 5_000]);
        $this->scan();
        $this->assertGreaterThan(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM milestones WHERE subject_id = :id", ['id' => $nid])['c'], 'the NPC has milestones');
        $this->assertSame(0, $this->rows($nid), 'but no badges');
        foreach (BadgeService::keys() as $key) {
            $this->assertFalse($this->badges()->award($nid, $key), "$key");
        }
        $this->assertFalse($this->badges()->award(999999, 'explorer'), 'a ship that does not exist');
        $this->assertFalse($this->badges()->award(1, 'not_a_badge'));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM player_badges')['c']);
        $teams = new Team($this->db());
        $teams->setBadges($this->badges());
        $this->assertTrue($teams->create($nid, 'NPC Crew') !== null);
        $this->assertSame([], $this->badges()->earned($nid), 'an NPC does not earn Team Founder');
    }

    public function testARetiredShipKeepsItsBadgesAndTheNewCaptainStartsEmpty(): void
    {
        $id = $this->makePlayer('Lost Captain', [
            'hull' => 15, 'engines' => 12, 'power' => 12, 'computer' => 10, 'sensors' => 8, 'beams' => 8, 'torp_launchers' => 5, 'shields' => 9,
            'armor' => 9, 'cloak' => 4, 'score' => 30_000, 'trade_volume' => 2_000_000,
        ]);
        $this->scan();
        $this->badges()->award($id, 'explorer');
        $before = $this->earnedTiers($id);
        $this->assertSame(['commander' => 3, 'explorer' => 1, 'trader' => 1], $before);

        $this->set($id, ['ship_destroyed' => true, 'dev_escapepod' => false]);
        $r = $this->svc('startOverService')->startOver($id, 'Second Wind', 'scout');
        $this->assertTrue($r['success'], (string)($r['error'] ?? ''));
        $new = (int)$r['ship_id'];
        $this->assertTrue($new !== $id, 'a brand-new ship');
        $this->assertSame($before, $this->earnedTiers($id), 'the retired ship keeps what it earned');
        $this->assertSame([], $this->badges()->earned($new), 'the new captain starts with none');
        $this->scan();
        $this->assertSame($before, $this->earnedTiers($id), 'a destroyed ship is not measured again, and loses nothing');
        $this->assertSame([], $this->badges()->earned($new), 'the new ship has not reached any level');
    }

    public function testASurvivingShipKeepsItsBadgesThroughAUniverseResetOfTheRoundTables(): void
    {
        $id = $this->makePlayer('Round Keeper', ['score' => 30_000]);
        $this->scan();
        $this->db()->execute('TRUNCATE milestones, player_counters, ship_explored_sectors');   // what a reset (keep players) clears
        $this->assertSame(['commander' => 3], $this->earnedTiers($id));
        $this->scan();
        $this->assertSame(3, $this->rows($id), 'the scan after a reset saves nothing twice');
    }

    // ------------------------------------------------------------ the badge case

    public function testTheCaseListsEveryBadgeWithTheNextGoal(): void
    {
        $id = $this->makePlayer('Showcase', ['trade_volume' => 12_000_000]);
        $this->scan();
        $case = $this->badges()->caseOf($id);
        $this->assertSame(BadgeService::keys(), array_column($case, 'key'));
        $trader = $case[0];
        $this->assertTrue($trader['earned'] && $trader['tiered']);
        $this->assertSame(2, $trader['tier']);
        $this->assertSame('Silver', $trader['tier_name']);
        $this->assertSame(4, $trader['max_tier']);
        $this->assertSame('Gold at 100 million credits traded', $trader['goal']);
        $this->assertContains('T', substr($trader['earned_at'], 0, 11), 'ISO 8601');
        $commander = $case[1];
        $this->assertFalse($commander['earned']);
        $this->assertSame(0, $commander['tier']);
        $this->assertSame('', $commander['tier_name']);
        $this->assertSame('Bronze at Score 2,500', $commander['goal']);
        $explorer = $case[array_search('explorer', array_column($case, 'key'), true)];
        $this->assertFalse($explorer['tiered']);
        $this->assertSame(1, $explorer['max_tier']);
        $this->assertSame('Visit 100 different sectors.', $explorer['goal']);
        $this->assertSame('Raid Survivor', $case[array_search('raid_survivor', array_column($case, 'key'), true)]['name']);
    }

    public function testThePictureLinkIsNullUntilTheFileExists(): void
    {
        $dir = sys_get_temp_dir() . '/bnt_badge_art_' . bin2hex(random_bytes(4));
        mkdir($dir . '/assets/art/badges', 0777, true);
        try {
            $this->assertNull(BadgeService::imageUrl('trader', $dir), 'no file, no picture');
            file_put_contents($dir . '/assets/art/badges/trader.webp', 'RIFF');
            $url = BadgeService::imageUrl('trader', $dir);
            $this->assertTrue($url !== null && str_starts_with($url, '/assets/art/badges/trader.webp?v='), (string)$url);
            $this->assertNull(BadgeService::imageUrl('veteran', $dir), 'another badge still has none');
            $this->assertNull(BadgeService::imageUrl('../../etc/passwd', $dir), 'only a badge key makes a path');
            $id = $this->makePlayer('Picture');
            $this->badges()->award($id, 'explorer');
            $images = array_column($this->badges()->caseOf($id, $dir), 'image', 'key');
            $this->assertSame($url, $images['trader']);
            $this->assertNull($images['explorer']);
        } finally {
            @unlink($dir . '/assets/art/badges/trader.webp');
            @rmdir($dir . '/assets/art/badges');
            @rmdir($dir . '/assets/art');
            @rmdir($dir . '/assets');
            @rmdir($dir);
        }
    }

    // ------------------------------------------------------------ the pages and the API

    private function web(string $method, string $path, array $form = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) ? $m[1] : null];
    }

    private function login(int $shipId): void
    {
        file_put_contents(self::$jar, '');
        $page = $this->web('GET', '/');
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        $this->assertTrue(isset($m[1]), 'csrf token on the front page');
        $r = $this->web('POST', '/login', ['csrf_token' => $m[1], 'email' => $this->ship($shipId)['email'], 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login redirects to the main screen');
    }

    private function assertPage(array $r, string $label, array $contains = [], array $absent = []): void
    {
        $this->assertSame(200, $r['status'], "$label status");
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Stack trace', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "$label must not emit PHP errors");
        }
        foreach ($contains as $c) {
            $this->assertContains($c, $r['body'], $label);
        }
        foreach ($absent as $c) {
            $this->assertNotContains($c, $r['body'], $label);
        }
    }

    private function api(string $path, string $token): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token]]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    /** @return array{0: int, 1: int} an Admiral with a few badges and a Rookie with none */
    private function twoCaptains(): array
    {
        $admiral = $this->makePlayer('Admiral', ['trade_volume' => 12_000_000, 'score' => 3_000]);
        $rookie = $this->makePlayer('Rookie');
        $this->scan();
        $this->badges()->award($admiral, 'team_founder');
        return [$admiral, $rookie];
    }

    public function testAnotherCaptainsProfileShowsTheEarnedBadgesOnly(): void
    {
        [$admiral, $rookie] = $this->twoCaptains();
        $this->login($rookie);
        $page = $this->web('GET', '/player/' . $admiral);
        $this->assertPage($page, 'profile', ['Badges', 'Trader', 'Silver (2 of 4)', 'Commander', 'Bronze (1 of 4)', 'Team Founder', 'badge-ring-2', 'badge-ring-1', 'badge-ring-once'],
            ['Not earned yet', 'Bounty Hunter', 'Raid Survivor', 'Lottery Winner', 'Explorer']);
        $this->assertSame(3, substr_count($page['body'], 'class="badge-item'), 'three badges');
        $this->assertContains(date('M j, Y'), $page['body'], 'the date it was earned');
    }

    public function testYourOwnProfileShowsEveryBadgeDimmedWhenNotEarned(): void
    {
        [$admiral, $rookie] = $this->twoCaptains();
        $this->login($admiral);
        $page = $this->web('GET', '/player/' . $admiral);
        $this->assertPage($page, 'own profile', ['Badges', 'Not earned yet', 'is-locked', 'is-earned', 'Bounty Hunter', 'Raid Survivor', 'Lottery Winner', 'Explorer',
            'Next: Gold at 100 million credits traded', 'Silver at Score 10,000']);
        $this->assertSame(10, substr_count($page['body'], 'class="badge-item'), 'all ten');
        $this->assertSame(7, substr_count($page['body'], 'is-locked'), 'seven not earned');
        $this->login($rookie);
        $own = $this->web('GET', '/player/' . $rookie);
        $this->assertPage($own, 'a new captain sees the empty case', ['Badges', 'Not earned yet']);
        $this->assertSame(10, substr_count($own['body'], 'class="badge-item'));
        $this->assertSame(0, substr_count($own['body'], 'is-earned'));
        // Nobody else sees an empty case.
        $this->login($admiral);
        $this->assertPage($this->web('GET', '/player/' . $rookie), 'a rookie from outside', ['Turns Used'], ['Badges', 'badge-case']);
    }

    public function testWithoutPicturesTheCaseDrawsACircleWithTheInitial(): void
    {
        [$admiral] = $this->twoCaptains();
        $this->login($admiral);
        $body = $this->web('GET', '/player/' . $admiral)['body'];
        $root = dirname(__DIR__, 2) . '/public';
        foreach (['trader' => 'T', 'commander' => 'C', 'bounty_hunter' => 'B', 'veteran' => 'V'] as $key => $initial) {
            $shipped = is_file($root . '/assets/art/badges/' . $key . '.webp');
            // The picture ships separately from the code: the page uses it when the file is there and the circle when it is not.
            $this->assertSame($shipped, str_contains($body, '/assets/art/badges/' . $key . '.webp?v='), "$key picture");
        }
        $circles = substr_count($body, 'badge-art badge-fallback');
        $pictures = substr_count($body, '<img class="badge-art"');
        $this->assertSame(10, $circles + $pictures, 'every badge has a picture or a circle');
        if (!is_file($root . '/assets/art/badges/trader.webp')) {
            $this->assertContains('badge-fallback" aria-hidden="true">T<', $body, 'the circle carries the initial');
        }
    }

    public function testTheStylesheetsHaveTheBadgeCaseForBothThemes(): void
    {
        $root = dirname(__DIR__, 2) . '/public/assets/css/';
        $space = (string)file_get_contents($root . 'space.css');
        $deep = (string)file_get_contents($root . 'deep-space.css');
        foreach (['.badge-case', '.badge-item', '.badge-fallback', '.badge-ring-1', '.badge-ring-2', '.badge-ring-3', '.badge-ring-4', '.badge-ring-once', '.is-locked'] as $selector) {
            $this->assertContains($selector, $space, "space.css $selector");
        }
        foreach (['.ds .badge-panel', '.ds .badge-item', '.ds .badge-name'] as $selector) {
            $this->assertContains($selector, $deep, "deep-space.css $selector");
        }
    }

    public function testTheApiListsTheEarnedBadges(): void
    {
        [$admiral, $rookie] = $this->twoCaptains();
        $token = $this->token($rookie);
        $this->assertSame(401, $this->api('/api/v1/game/player/' . $admiral, 'bad-token')['status']);
        $p = $this->api('/api/v1/game/player/' . $admiral, $token)['json']['data']['player'];
        $this->assertSame(['trader', 'commander', 'team_founder'], array_column($p['badges'], 'key'));
        $trader = $p['badges'][0];
        $this->assertSame('Trader', $trader['name']);
        $this->assertSame(2, $trader['tier']);
        $this->assertSame('Silver', $trader['tier_name']);
        $this->assertSame(4, $trader['max_tier']);
        $this->assertContains('T', substr($trader['earned_at'], 0, 11));
        $this->assertArrayHasKeyOrNull($trader, 'image');
        $founder = $p['badges'][2];
        $this->assertSame(1, $founder['tier']);
        $this->assertNull($founder['tier_name'], 'a one-time badge has no tier name');
        $this->assertSame(1, $founder['max_tier']);
        $this->assertSame([], $this->api('/api/v1/game/player/' . $rookie, $token)['json']['data']['player']['badges'], 'no badges is an empty list');
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 5]);
        $this->assertSame([], $this->api('/api/v1/game/player/' . $npc['ship_id'], $token)['json']['data']['player']['badges'], 'an NPC has none');
    }

    private function assertArrayHasKeyOrNull(array $a, string $key): void
    {
        $this->assertTrue(array_key_exists($key, $a), "$key is in the answer");
    }

    public function testTheSwitchHidesTheCaseAndTheApiFieldButBadgesKeepComing(): void
    {
        [$admiral, $rookie] = $this->twoCaptains();
        GameSettings::set($this->db(), 'badges.enabled', false);
        $this->rewire();
        $this->assertFalse($this->badges()->enabled());
        $this->assertFalse($this->badges()->visible());
        $this->login($rookie);
        $this->assertPage($this->web('GET', '/player/' . $admiral), 'profile', ['Turns Used'], ['Badges', 'badge-case']);
        $this->assertPage($this->web('GET', '/player/' . $rookie), 'own profile', ['Turns Used'], ['Badges', 'badge-case']);
        $this->assertNull($this->api('/api/v1/game/player/' . $admiral, $this->token($rookie))['json']['data']['player']['badges']);
        $this->set($admiral, ['score' => 30_000]);
        $this->scan();
        $this->assertSame(3, $this->earnedTiers($admiral)['commander'], 'badges are still earned while they are hidden');
        GameSettings::set($this->db(), 'badges.enabled', true);
        $this->rewire();
        $this->assertTrue($this->badges()->visible());
        $this->assertPage($this->web('GET', '/player/' . $admiral), 'profile again', ['Badges', 'Commander']);
    }

    // ------------------------------------------------------------ before the database update

    public function testWithoutTheTableNothingBreaksAndNothingIsShown(): void
    {
        $root = dirname(__DIR__, 2);
        $a = $this->makePlayer('Early Bird', ['score' => 30_000]);
        $b = $this->makePlayer('Watcher');
        $this->dropTable();
        $this->assertFalse($this->badges()->available());
        $this->assertFalse($this->badges()->visible());
        $this->assertFalse($this->badges()->award($a, 'explorer'));
        $this->assertSame([], $this->badges()->earned($a));
        $this->assertSame([], array_filter($this->badges()->caseOf($a), fn($c) => $c['earned']), 'nothing is earned in the case');
        $this->assertSame(0, $this->badges()->backfill());
        // The milestone scan, the lottery draw and a team still work.
        $r = $this->scan();
        $this->assertGreaterThan(0, $r['reached']);
        $teams = new Team($this->db());
        $teams->setBadges($this->badges());
        $this->assertTrue($teams->create($a, 'No Table Crew') !== null);
        $this->svc('exploredSectors')->recordVisit($a, 5);

        $port = self::startServer($root, 'notable');
        $saved = self::$port;
        self::$port = $port;
        try {
            $this->login($b);
            $this->assertPage($this->web('GET', '/player/' . $a), 'profile', ['Turns Used'], ['Badges', 'badge-case']);
            $this->assertPage($this->web('GET', '/player/' . $b), 'own profile', ['Turns Used'], ['Badges', 'badge-case']);
            $this->assertNull($this->api('/api/v1/game/player/' . $a, $this->token($b))['json']['data']['player']['badges']);
        } finally {
            self::$port = $saved;
            HttpServers::stop($port);
        }
        $this->createTable();
        $this->assertTrue($this->badges()->available(), 'applying the update takes effect at once');
        $this->assertSame(['commander' => 3, 'team_founder' => 1], $this->earnedTiers($a), 'the first use after the update finds what was reached meanwhile');
    }

    // ------------------------------------------------------------ settings and the update

    public function testTheSettingAndTheMigrationAreRegistered(): void
    {
        $root = dirname(__DIR__, 2);
        $specs = GameSettings::specs();
        $this->assertTrue(isset($specs['badges.enabled']), 'badges.enabled is on Admin -> Settings');
        $this->assertSame('Features', $specs['badges.enabled']['group']);
        $this->assertTrue(GameSettings::get(self::$config, 'badges.enabled'), 'on by default');
        $this->assertSame(176, count($specs));
        $this->assertSame('add_player_badges', Migrator::ORDER[count(Migrator::ORDER) - 1], 'registered as the newest update');
        $this->assertSame('add_ship_replaced_by', Migrator::ORDER[count(Migrator::ORDER) - 2]);
        $this->assertTrue(isset((new Migrator($this->db()))->files()['add_player_badges']), 'the migrator finds the file');
        $sql = (string)file_get_contents($root . '/database/migrations/add_player_badges.sql');
        $this->assertContains('CREATE TABLE IF NOT EXISTS player_badges', $sql);
        $schema = (string)file_get_contents($root . '/database/schema.sql');
        $this->assertContains('CREATE TABLE IF NOT EXISTS player_badges', $schema, 'a fresh install has the table');
        $this->createTable();   // running it twice is harmless
        $this->createTable();
        $this->assertTrue($this->badges()->available());
    }

    public function testTheBadgeTextIsPlainAndCompleteForEveryKey(): void
    {
        $this->assertSame(['trader', 'commander', 'colonist', 'warrior', 'veteran', 'explorer', 'bounty_hunter', 'raid_survivor', 'lottery_winner', 'team_founder'], BadgeService::keys());
        foreach (BadgeService::keys() as $key) {
            $this->assertTrue(BadgeService::isBadge($key));
            $this->assertTrue(BadgeService::name($key) !== $key, "$key has a name");
            $this->assertTrue(strlen(BadgeService::description($key)) > 10, "$key has a description");
        }
        $this->assertSame(['Bronze', 'Silver', 'Gold', 'Platinum'], array_map([BadgeService::class, 'tierName'], [1, 2, 3, 4]));
        $this->assertSame('Platinum', BadgeService::tierName(6));
        $this->assertSame('', BadgeService::tierName(0));
    }
}
