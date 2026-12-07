<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\InfamyService;
use BNT\Services\WinConditions;

/** Pirate Havens: Bounty Target: the price on a captain's head follows their Infamy, and the most wanted team wins. */
final class BountyTargetTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Bounty Target round and rebuild the services as the next request would. */
    private function round(array $settings = []): int
    {
        $settings += ['round_hours' => 336, 'production_multiplier' => 3.0, 'port_percent' => 10, 'bounty_target' => 500000, 'bounty_per_infamy' => 1000];
        $id = GameRules::startRound(self::$db, 'pirate_bounty_target', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        return $id;
    }

    private function infamy(): InfamyService
    {
        return self::$svc['infamyService'];
    }

    private function win(): WinConditions
    {
        return self::$svc['winConditions'];
    }

    private function team(string $name, int ...$members): int
    {
        $id = (int)self::$db->fetchOne('INSERT INTO teams (team_name, creator) VALUES (:n, :c) RETURNING id', ['n' => $name, 'c' => $members[0]])['id'];
        self::$db->execute('UPDATE ships SET team = :t WHERE ship_id = ANY(CAST(:ids AS INT[]))', ['t' => $id, 'ids' => '{' . implode(',', $members) . '}']);
        return $id;
    }

    public function testBountyTargetIsAVariantOfPirateHavens(): void
    {
        $this->assertTrue(GameRules::modes()['pirate_bounty_target']['available']);
        $this->assertSame('pirate_bounty_target', GameRules::resolve('pirate_havens', 'pirate_bounty_target'));
        $this->assertSame('Pirate Havens: Bounty Target', GameRules::title('pirate_bounty_target'));
        $this->assertSame(array_merge(GameRules::COMMON, ['port_percent', 'bounty_target', 'bounty_per_infamy']), GameRules::settingsFor('pirate_bounty_target'));
        $s = GameRules::normalise('pirate_bounty_target', [], self::$config)['settings'];
        $this->assertSame([336, 3.0, 10, 5000000, 1000], [$s['round_hours'], $s['production_multiplier'], $s['port_percent'], $s['bounty_target'], $s['bounty_per_infamy']]);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('pirate_bounty_target', ['bounty_per_infamy' => '0'], self::$config)['code']);

        $this->round();
        $this->assertTrue($this->infamy()->enabled());
        $this->assertTrue($this->infamy()->byInfamy());
        $this->round();
        GameRules::startRound(self::$db, 'pirate_havens', ['round_hours' => 336], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse($this->infamy()->byInfamy(), 'Infamy (the other variant) prices captains by score');
    }

    public function testThePriceFollowsInfamyAndDiesWithTheCaptain(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', $this->strong(['sector' => 6]));
        $v = $this->makePlayer('Victim', ['sector' => 6]);
        $this->round();
        self::$db->execute('UPDATE ships SET score = 5000 WHERE ship_id = :v', ['v' => $v]);
        self::$db->execute('UPDATE ships SET infamy = 120 WHERE ship_id = :v', ['v' => $v]);
        $this->infamy()->refreshBounties();
        $this->assertSame(120000, self::$svc['bountyService']->openTotal($v), 'Infamy x 1,000, not the score');
        $this->assertSame(0, self::$svc['bountyService']->openTotal($a), 'no Infamy, no price');

        // The killer collects the price and earns Infamy; the victim's Infamy and price are gone.
        $r = $this->svc('combatService')->attackShip($this->ship($a), $v);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text']);
        $this->assertSame(120000, $r['data']['bounty']);
        $this->assertSame(100 + 500 + 120, $r['data']['infamy']);
        $this->assertSame(0, (int)$this->ship($v)['infamy']);
        $this->infamy()->refreshBounties();
        $this->assertSame(0, self::$svc['bountyService']->openTotal($v));
        $this->assertSame(720000, self::$svc['bountyService']->openTotal($a), 'the killer is now wanted');

        // A captain destroyed any other way (mines, a planet, an NPC) loses their price at the next refresh.
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :a', ['a' => $a]);
        $this->infamy()->refreshBounties();
        $this->assertSame([0, 0], [(int)$this->ship($a)['infamy'], self::$svc['bountyService']->openTotal($a)]);
    }

    public function testATeamsOwnBountiesDoNotCount(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $c = $this->makePlayer('Cy');
        $x = $this->makePlayer('Xan');
        $this->team('Black Flags', $a, $c);
        $this->round();
        self::$db->execute('UPDATE ships SET infamy = 100 WHERE ship_id = :a', ['a' => $a]);
        $this->infamy()->refreshBounties();
        self::$db->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:a, :c, 900000), (:a2, :a3, 800000), (:a4, :x, 30000), (:a5, NULL, 20000)',
            ['a' => $a, 'c' => $c, 'a2' => $a, 'a3' => $a, 'a4' => $a, 'x' => $x, 'a5' => $a]);
        $teams = $this->infamy()->teamBounties($this->win()->standings());
        $this->assertSame(['Black Flags', 150000], [$teams[0]['name'], $teams[0]['bounty']],
            'the Havens 100,000 + Xan 30,000 + the Federation 20,000; not the 900,000 from a teammate or 800,000 from Ada herself');
    }

    public function testTheFirstTeamToTheTargetWinsElseTheMostWanted(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $c = $this->makePlayer('Cy');
        $b = $this->makePlayer('Bo', ['credits' => 900000000]);
        $this->team('Black Flags', $a, $c);
        $this->round();
        self::$db->execute('UPDATE ships SET infamy = 200 WHERE ship_id IN (:a, :c)', ['a' => $a, 'c' => $c]);
        self::$db->execute('UPDATE ships SET infamy = 300 WHERE ship_id = :b', ['b' => $b]);
        $this->assertContains('most wanted Black Flags (400,000 of 500,000 credits)', $this->win()->check());

        $bt = self::$svc['gameRules']->summary()['bounty'];
        $this->assertSame(['Black Flags', 400000, 80, 500000], [$bt['teams'][0]['name'], $bt['teams'][0]['bounty'], $bt['teams'][0]['percent'], $bt['target']]);
        $this->assertSame(200000, $bt['teams'][0]['members'][$a]);
        $this->assertSame(['Bo', 300000], [$bt['most_wanted'][0]['name'], $bt['most_wanted'][0]['bounty']]);

        self::$db->execute('UPDATE ships SET infamy = 300 WHERE ship_id = :c', ['c' => $c]);
        $this->assertSame('Round over: Black Flags reached a bounty of 500,000 credits', $this->win()->check());
        $winner = json_decode(self::$db->fetchOne('SELECT winner FROM rounds ORDER BY round_id DESC LIMIT 1')['winner'], true);
        $this->assertSame(['Black Flags', 'bounty'], [$winner['name'], $winner['reason']]);
        $this->assertContains('had the target price on their heads first (500,000 credits)', implode('|', array_column(
            self::$db->fetchAll("SELECT newstext FROM news WHERE news_type = 'round'"), 'newstext')));
        $this->assertSame('Pirate Havens: Bounty Target', $this->win()->hallOfFame()[0]['mode_label']);

        // Time out: the most wanted team wins, else (nobody wanted) the highest score.
        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        self::$db->execute('UPDATE ships SET infamy = 100 WHERE ship_id IN (:a, :c)', ['a' => $a, 'c' => $c]);
        $this->round();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Bo wins', $this->win()->check());
        $this->assertSame('bounty_time', json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true)['reason']);

        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        self::$db->execute('UPDATE ships SET infamy = 0');
        $this->round();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->win()->check();
        $this->assertSame(['Bo', 'time'], array_values(array_intersect_key(json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true),
            ['name' => 1, 'reason' => 1])));
    }
}
