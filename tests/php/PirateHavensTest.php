<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\InfamyService;
use BNT\Services\WinConditions;

/** Pirate Havens: sparse ports, Infamy from combat and bounties, the automatic score bounty, and winning on Infamy. */
final class PirateHavensTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Pirate Havens round and rebuild the services as the next request would. */
    private function havens(array $settings = []): int
    {
        $settings += ['round_hours' => 336, 'production_multiplier' => 3.0, 'port_percent' => 10, 'infamy_target' => 500, 'bounty_per_score' => 100];
        $id = GameRules::startRound(self::$db, 'pirate_havens', $settings, 'random_web', []);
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

    private function infamyOf(int $id): int
    {
        return (int)self::$db->fetchOne('SELECT infamy FROM ships WHERE ship_id = :id', ['id' => $id])['infamy'];
    }

    public function testPirateHavensIsAvailableWithItsSettings(): void
    {
        $this->assertTrue(GameRules::modes()['pirate_havens']['available']);
        $this->assertSame(array_merge(GameRules::COMMON, ['port_percent', 'infamy_target', 'bounty_per_score']), GameRules::settingsFor('pirate_havens'));
        $s = GameRules::normalise('pirate_havens', [], self::$config)['settings'];
        $this->assertSame([336, 3.0, 10, 2500, 100], [$s['round_hours'], $s['production_multiplier'], $s['port_percent'], $s['infamy_target'], $s['bounty_per_score']]);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('pirate_havens', ['port_percent' => '0'], self::$config)['code']);
    }

    public function testFewPortsWhenTheUniverseIsBuilt(): void
    {
        $r = $this->svc('universeGenerator')->reset('keep_players', 300, 10, 'random_web', [], ['mode' => 'pirate_havens']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $ports = (int)self::$db->fetchOne("SELECT COUNT(*) AS c FROM universe WHERE sector_id > 1 AND port_type <> 'none'")['c'];
        $this->assertTrue($ports >= 10 && $ports <= 60, "about 10% of 299 sectors have a port ($ports)");
        $this->assertTrue((bool)self::$db->fetchOne('SELECT is_starbase FROM universe WHERE sector_id = 1')['is_starbase']);
    }

    public function testInfamyComesFromKillsRaidsAndBountiesOnly(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', $this->strong(['sector' => 6]));
        $v = $this->makePlayer('Victim', ['sector' => 6]);
        $npc = $this->makePlayer('Raider', ['is_npc' => true]);

        // Other modes: no Infamy.
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertSame(0, $this->infamy()->kill($this->ship($a), $this->ship($v)));

        $this->havens();
        self::$db->execute('UPDATE ships SET score = 1230 WHERE ship_id = :v', ['v' => $v]);
        $this->infamy()->refreshBounties();
        $this->assertSame(123000, self::$svc['bountyService']->openTotal($v), 'the bounty grows with the score');

        $r = $this->svc('combatService')->attackShip($this->ship($a), $v);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text']);
        $this->assertSame(123000, $r['data']['bounty']);
        $this->assertSame(100 + 123 + 123, $r['data']['infamy'], 'the kill, a tenth of the score, and the bounty');
        $this->assertSame(346, $this->infamyOf($a));
        $this->assertContains('+346 Infamy', $r['text']);

        $this->assertSame(InfamyService::KILL_NPC, $this->infamy()->kill($this->ship($a), $this->ship($npc)));
        $this->assertSame(InfamyService::CAPTURE_PLAYER, $this->infamy()->raid($this->ship($a), $v, true));
        $this->assertSame(InfamyService::CAPTURE_OTHER, $this->infamy()->raid($this->ship($a), $npc, true));
        $this->assertSame(InfamyService::RAID, $this->infamy()->raid($this->ship($a), $v, false));
        $this->assertSame(346 + 25 + 75 + 25 + 10, $this->infamyOf($a));
        $this->assertSame(0, $this->infamyOf($npc), 'NPCs never gain Infamy');

        // The Federation's Wanted bounty does not wipe the score bounty.
        self::$db->execute('UPDATE ships SET score = 500 WHERE ship_id = :a', ['a' => $a]);
        $this->infamy()->refreshBounties();
        $before = self::$svc['bountyService']->openTotal($a);
        $this->assertTrue($before > 0);
        self::$svc['bountyService']->clearFederationBounty($a);
        $this->assertSame($before, self::$svc['bountyService']->openTotal($a));
        $this->assertSame('havens', self::$svc['bountyService']->openOn($a)[0]['source']);
    }

    public function testOutlawsClaimOnlyTheHavensBounty(): void
    {
        $this->makeUniverse(6);
        $pirate = $this->makePlayer('Pirate', $this->strong(['sector' => 6, 'alignment' => -5000]));
        $victim = $this->makePlayer('Victim', ['sector' => 6]);
        $hunter = $this->makePlayer('Hunter', ['sector' => 6]);
        $this->havens();
        self::$db->execute('UPDATE ships SET score = 1000 WHERE ship_id = :v', ['v' => $victim]);
        $this->infamy()->refreshBounties();   // 100,000 on the victim
        self::$db->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:v, NULL, 40000), (:v2, :h, 7000)',
            ['v' => $victim, 'v2' => $victim, 'h' => $hunter]);
        $this->assertFalse(self::$svc['alignmentService']->rules()->isLawAbiding(-5000), 'the attacker is an Outlaw');

        $r = $this->svc('combatService')->attackShip($this->ship($pirate), $victim);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text']);
        $this->assertSame(100000, $r['data']['bounty'], 'only the Havens bounty');
        $this->assertSame(100 + 100 + 100, $r['data']['infamy']);
        $this->assertSame(47000, self::$svc['bountyService']->openTotal($victim), 'Federation and player bounties stay open');

        // A lawful hunter still collects them.
        $this->assertSame(47000, self::$svc['bountyService']->claim($hunter, $victim));
        $this->assertSame(0, self::$svc['bountyService']->openTotal($victim));
    }

    public function testTheFirstTeamToTheTargetWinsAndTheMostWantedBoard(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['credits' => 100]);
        $b = $this->makePlayer('Bo', ['credits' => 900000000]);
        $c = $this->makePlayer('Cy', ['credits' => 100]);
        $tid = (int)self::$db->fetchOne("INSERT INTO teams (team_name, creator) VALUES ('Black Flags', :a) RETURNING id", ['a' => $a])['id'];
        self::$db->execute('UPDATE ships SET team = :t WHERE ship_id IN (:a, :c)', ['t' => $tid, 'a' => $a, 'c' => $c]);
        $this->havens();
        self::$db->execute('UPDATE ships SET infamy = 300 WHERE ship_id = :b', ['b' => $b]);
        self::$db->execute('UPDATE ships SET infamy = 200 WHERE ship_id IN (:a, :c)', ['a' => $a, 'c' => $c]);
        $this->assertContains('most infamous Black Flags (400 of 500)', $this->win()->check());

        $inf = self::$svc['gameRules']->summary()['infamy'];
        $this->assertSame(['Black Flags', 400, 80], [$inf['teams'][0]['name'], $inf['teams'][0]['infamy'], $inf['teams'][0]['percent']]);
        $this->assertSame(['Bo', 300], [$inf['most_wanted'][0]['name'], $inf['most_wanted'][0]['infamy']]);
        $this->assertTrue($inf['most_wanted'][0]['bounty'] > 0, 'the board shows the bounty');

        self::$db->execute('UPDATE ships SET infamy = 300 WHERE ship_id = :c', ['c' => $c]);
        $this->assertSame('Round over: Black Flags reached 500 Infamy', $this->win()->check());
        $winner = json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true);
        $this->assertSame(['Black Flags', 'infamy'], [$winner['name'], $winner['reason']]);
        $this->assertContains('Black Flags wins the round', implode('|', array_column(self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round'"), 'headline')));
    }

    public function testAtTheEndTheMostInfamousTeamWinsElseTheHighestScore(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['credits' => 100]);
        $this->makePlayer('Bo', ['credits' => 900000000]);
        $this->havens();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Bo wins', $this->win()->check(), 'nobody earned Infamy: the highest score');

        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        $this->havens();
        self::$db->execute('UPDATE ships SET infamy = 5 WHERE ship_id = :a', ['a' => $a]);
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Ada wins', $this->win()->check());
        $this->assertSame('infamy_time', json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true)['reason']);
    }
}
