<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Models\Upgrade;
use BNT\Services\Ascension;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;

/** Cold War: Ascension: the ceasefire and dearer upgrades, and the first team to the target upgrade level wins. */
final class AscensionTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start an Ascension round and rebuild the services as the next request would. */
    private function round(array $settings = []): int
    {
        $settings += ['round_hours' => 720, 'ceasefire_percent' => 50, 'upgrade_cost_percent' => 200, 'ascension_target' => 100];
        $id = GameRules::startRound(self::$db, 'cold_war_ascension', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        return $id;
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

    /** Give a ship $each levels in every component (10 components, so 10 x $each levels). */
    private function levels(int $ship, int $each): void
    {
        $set = implode(', ', array_map(fn($c) => "$c = $each", array_keys(Upgrade::getComponents())));
        self::$db->execute("UPDATE ships SET $set WHERE ship_id = :s", ['s' => $ship]);
    }

    private function news(): array
    {
        return array_column(self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round' ORDER BY news_id"), 'headline');
    }

    public function testAscensionIsAColdWarVariantWithTheCeasefireAndDearerUpgrades(): void
    {
        $this->assertTrue(GameRules::modes()['cold_war_ascension']['available']);
        $this->assertSame('cold_war_ascension', GameRules::resolve('cold_war', 'cold_war_ascension'));
        $this->assertSame('Cold War: Ascension', GameRules::title('cold_war_ascension'));
        $this->assertSame(array_merge(GameRules::COMMON, ['ceasefire_percent', 'upgrade_cost_percent', 'ascension_target']), GameRules::settingsFor('cold_war_ascension'));
        $s = GameRules::normalise('cold_war_ascension', [], self::$config)['settings'];
        $this->assertSame([720, 50, 200, 750], [$s['round_hours'], $s['ceasefire_percent'], $s['upgrade_cost_percent'], $s['ascension_target']]);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('cold_war_ascension', ['ascension_target' => '0'], self::$config)['code']);

        $normal = Upgrade::calculateUpgradeCost(3, self::$svc['config']);
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Bo', ['sector' => 6]);
        $this->round();
        $this->assertSame($normal * 2, Upgrade::calculateUpgradeCost(3, self::$svc['config']));
        $this->assertFalse(self::$svc['stellarGate']->enabled(), 'no Stellar Gates in Ascension');
        $this->assertSame('PVP_OFF', $this->svc('combatService')->attackShip($this->ship($a), $b)['code']);
        $asc = self::$svc['gameRules']->summary()['ascension'];
        $this->assertTrue($asc['ceasefire']);
        $this->assertSame('15 days', $asc['ceasefire_left']);
        $this->assertNull(self::$svc['gameRules']->summary()['wonder']);
    }

    public function testTeamLevelsCountEveryComponentOfEveryLivingMembersShip(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $c = $this->makePlayer('Cy');
        $x = $this->makePlayer('Xan');
        $n = $this->makePlayer('Npc');
        self::$db->execute('UPDATE ships SET is_npc = TRUE WHERE ship_id = :n', ['n' => $n]);
        $this->team('Red Star', $a, $c);
        $this->round();
        $this->levels($a, 3);
        self::$db->execute('UPDATE ships SET engines = 7, cloak = 2 WHERE ship_id = :c', ['c' => $c]);
        $this->levels($x, 4);
        $this->levels($n, 50);
        $teams = (new Ascension(self::$db))->teams($this->win()->standings());
        $this->assertSame([['Xan', 40], ['Red Star', 39]], array_map(fn($t) => [$t['name'], $t['levels']], $teams), 'NPCs never count');
        $this->assertSame([$a => 30, $c => 9], $teams[1]['ship_levels']);
        $this->assertSame(['Ada', 'Cy'], array_column($teams[1]['members'], 'name'), 'the standings entry is kept for the Hall of Fame');

        // A destroyed captain's ship does not count.
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :x', ['x' => $x]);
        $this->assertSame(['Red Star'], array_column((new Ascension(self::$db))->teams($this->win()->standings()), 'name'));

        // A ship with 250 levels in all still has a score (2 to the power of the total overflowed it past about 52).
        $this->levels($a, 25);
        $this->assertSame((int)round(sqrt(10 * 2 ** 25 * 1000 + 3000)), (new \BNT\Models\Ship(self::$db))->calculateScore($a));
    }

    public function testTheFirstTeamToTheTargetWinsWithMilestonesInTheNews(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $c = $this->makePlayer('Cy');
        $b = $this->makePlayer('Bo');
        $this->team('Red Star', $a, $c);
        $this->round();
        $this->levels($a, 3);
        $this->levels($c, 3);
        $this->levels($b, 1);
        $this->assertSame('Round running, most advanced Red Star (60 of 100 levels)', $this->win()->check());
        $this->assertSame(['Red Star is 50% of the way to Ascension'], $this->news(), 'the highest milestone passed, once');
        $this->win()->check();
        $this->assertCount(1, $this->news(), 'not announced again');

        $asc = self::$svc['gameRules']->summary()['ascension'];
        $this->assertSame(['Red Star', 60, 60, 100], [$asc['teams'][0]['name'], $asc['teams'][0]['levels'], $asc['teams'][0]['percent'], $asc['target']]);
        $this->assertSame(30, $asc['teams'][0]['members'][$a]);
        $this->assertSame(['Bo', 10], [$asc['teams'][1]['name'], $asc['teams'][1]['levels']]);

        $this->levels($c, 5);
        $this->win()->check();
        $this->assertSame('Red Star is 75% of the way to Ascension', $this->news()[1]);
        $this->levels($a, 5);
        $this->assertSame('Round over: Red Star reached 100 upgrade levels', $this->win()->check());
        $winner = json_decode(self::$db->fetchOne('SELECT winner FROM rounds ORDER BY round_id DESC LIMIT 1')['winner'], true);
        $this->assertSame(['Red Star', 'ascension', ['Ada', 'Cy']], [$winner['name'], $winner['reason'], $winner['members']]);
        $this->assertContains('raised their ships to the target upgrade level first (100 levels)', implode('|', array_column(
            self::$db->fetchAll("SELECT newstext FROM news WHERE news_type = 'round'"), 'newstext')));
        $this->assertSame('Cold War: Ascension', $this->win()->hallOfFame()[0]['mode_label']);
    }

    public function testAtTheEndTheMostAdvancedTeamWinsElseTheHighestScore(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $b = $this->makePlayer('Bo', ['credits' => 900000000]);
        $this->round();
        $this->levels($a, 2);
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Ada wins', $this->win()->check());
        $this->assertSame('ascension_time', json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true)['reason']);

        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        $this->levels($a, 0);
        $this->round();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Bo wins', $this->win()->check());
        $this->assertSame('time', json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true)['reason']);
    }
}
