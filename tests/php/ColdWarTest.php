<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Models\Upgrade;
use BNT\Services\GameRules;
use BNT\Services\StellarGate;
use BNT\Services\WinConditions;

/** Cold War: the ceasefire, dearer upgrades, building a Stellar Gate tier by tier, and winning with it. */
final class ColdWarTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Cold War round and rebuild the services as the next request would. */
    private function coldWar(array $settings = []): int
    {
        $settings += ['round_hours' => 720, 'ceasefire_percent' => 50, 'upgrade_cost_percent' => 200, 'gate_cost_percent' => 100, 'gate_tier_hours' => 12];
        $id = GameRules::startRound(self::$db, 'cold_war', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        return $id;
    }

    private function gate(): StellarGate
    {
        return self::$svc['stellarGate'];
    }

    private function win(): WinConditions
    {
        return self::$svc['winConditions'];
    }

    /** A planet owned by $owner with plenty of stock, and its owner landed on it. */
    private function richPlanet(int $owner, int $sector = 6): int
    {
        $id = (int)self::$db->fetchOne(
            "INSERT INTO planets (planet_name, sector_id, owner, ore, organics, goods, energy, credits)
             VALUES ('Gatehouse', :s, :o, 10000000, 10000000, 10000000, 10000000, 1000000000) RETURNING planet_id",
            ['s' => $sector, 'o' => $owner]
        )['planet_id'];
        self::$db->execute('UPDATE ships SET sector = :s, on_planet = TRUE, planet_id = :p WHERE ship_id = :o', ['s' => $sector, 'p' => $id, 'o' => $owner]);
        return $id;
    }

    private function news(): array
    {
        return array_column(self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round' ORDER BY news_id"), 'headline');
    }

    public function testColdWarIsAvailableAndRaisesUpgradePrices(): void
    {
        $this->assertTrue(GameRules::modes()['cold_war']['available']);
        $this->assertSame(array_merge(GameRules::COMMON, ['ceasefire_percent', 'upgrade_cost_percent', 'gate_cost_percent', 'gate_tier_hours']),
            GameRules::settingsFor('cold_war'));
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('cold_war', ['ceasefire_percent' => '101'], self::$config)['code']);

        $normal = Upgrade::calculateUpgradeCost(3, self::$svc['config']);
        $this->makeUniverse(6);
        $this->coldWar();
        $this->assertSame($normal * 2, Upgrade::calculateUpgradeCost(3, self::$svc['config']));
        $this->assertSame(['ore' => 30000, 'organics' => 30000, 'goods' => 30000, 'energy' => 30000, 'credits' => 3000000], $this->gate()->cost(3));
    }

    public function testNoFightingBetweenCaptainsDuringTheCeasefire(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Bo', ['sector' => 6]);
        $this->coldWar();
        $this->assertTrue(self::$svc['sectorRules']->noPvp());
        $r = $this->svc('combatService')->attackShip($this->ship($a), $b);
        $this->assertSame('PVP_OFF', $r['code']);
        $this->assertContains('ceasefire holds for another 15 days', $r['text']);
        $this->assertTrue(self::$svc['gameRules']->summary()['wonder']['ceasefire']);

        // Past half the round, the ceasefire is over.
        self::$db->execute("UPDATE rounds SET started_at = now() - interval '361 hours', ends_at = now() + interval '359 hours'");
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse(self::$svc['sectorRules']->noPvp());
        $this->assertTrue($this->svc('combatService')->attackShip($this->ship($a), $b)['code'] !== 'PVP_OFF');
        $this->assertFalse(self::$svc['gameRules']->summary()['wonder']['ceasefire']);

        // No ceasefire at all.
        self::$db->execute('TRUNCATE rounds CASCADE');
        $this->coldWar(['ceasefire_percent' => 0]);
        $this->assertFalse(self::$svc['sectorRules']->noPvp());
    }

    public function testBuildingAGateTierByTier(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada');
        $b = $this->makePlayer('Bo');

        // Not in other modes.
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $p = $this->richPlanet($a);
        $this->assertSame('GATE_NOT_THIS_ROUND', $this->gate()->start($this->ship($a), $p)['code']);

        $this->coldWar();
        $this->assertSame('NOT_OWNER', $this->gate()->start($this->ship($b), $p)['code']);
        self::$db->execute('UPDATE ships SET on_planet = FALSE WHERE ship_id = :a', ['a' => $a]);
        $this->assertSame('NOT_ON_PLANET', $this->gate()->start($this->ship($a), $p)['code']);
        self::$db->execute('UPDATE ships SET on_planet = TRUE WHERE ship_id = :a', ['a' => $a]);
        self::$db->execute('UPDATE planets SET goods = 5 WHERE planet_id = :p', ['p' => $p]);
        $short = $this->gate()->start($this->ship($a), $p);
        $this->assertSame('GATE_COST', $short['code']);
        $this->assertContains('goods', $short['text']);
        self::$db->execute('UPDATE planets SET goods = 10000000 WHERE planet_id = :p', ['p' => $p]);

        $r = $this->gate()->start($this->ship($a), $p);
        $this->assertTrue($r['success'], $r['text']);
        $planet = self::$db->fetchOne('SELECT * FROM planets WHERE planet_id = :p', ['p' => $p]);
        $this->assertSame([9990000, 999000000], [(int)$planet['ore'], (int)$planet['credits']]);
        $this->assertSame(['Stellar Gate tier 1 under way in sector 6'], $this->news());
        $this->assertSame('GATE_BUSY', $this->gate()->start($this->ship($a), $p)['code']);
        $status = $this->gate()->status($planet);
        $this->assertSame([0, 1, 1], [$status['tier'], $status['building'], $status['next']]);

        // Not done yet; then the round check finishes it.
        $this->assertSame([], $this->gate()->advance());
        self::$db->execute("UPDATE planets SET wonder_ready_at = now() - interval '1 second'");
        $this->assertContains('Round running', $this->win()->check());
        $this->assertSame(1, (int)self::$db->fetchOne('SELECT wonder_tier FROM planets WHERE planet_id = :p', ['p' => $p])['wonder_tier']);
        $this->assertSame('Stellar Gate tier 1 complete in sector 6', $this->news()[1]);
        $w = self::$svc['gameRules']->summary()['wonder'];
        $this->assertSame(['Gatehouse', 1, 'Ada'], [$w['gates'][0]['planet'], $w['gates'][0]['tier'], $w['gates'][0]['owner']]);
    }

    public function testTheFirstTierTenGateWinsForItsTeam(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['credits' => 100]);
        $b = $this->makePlayer('Bo', ['credits' => 900000000]);
        $tid = (int)self::$db->fetchOne("INSERT INTO teams (team_name, creator) VALUES ('Gatekeepers', :a) RETURNING id", ['a' => $a])['id'];
        self::$db->execute('UPDATE ships SET team = :t WHERE ship_id = :a', ['t' => $tid, 'a' => $a]);
        $this->coldWar(['gate_tier_hours' => 0]);
        $p = $this->richPlanet($a);
        self::$db->execute('UPDATE planets SET wonder_tier = 9 WHERE planet_id = :p', ['p' => $p]);
        $this->assertTrue($this->gate()->start($this->ship($a), $p)['success'], 'an instant tier with gate_tier_hours 0');
        $this->assertSame(10, (int)self::$db->fetchOne('SELECT wonder_tier FROM planets WHERE planet_id = :p', ['p' => $p])['wonder_tier']);
        $this->assertSame('GATE_FINISHED', $this->gate()->start($this->ship($a), $p)['code']);

        $this->assertSame('Round over: Gatekeepers finished a Stellar Gate on Gatehouse', $this->win()->check());
        $winner = json_decode(self::$db->fetchOne('SELECT winner FROM rounds')['winner'], true);
        $this->assertSame(['Gatekeepers', 'gate'], [$winner['name'], $winner['reason']]);
        $this->assertContains('Gatekeepers wins the round', implode('|', $this->news()));
    }

    public function testWithoutAGateTheHighestScoreWinsAtTheEnd(): void
    {
        $this->makeUniverse(6);
        $this->makePlayer('Ada', ['credits' => 100]);
        $this->makePlayer('Bo', ['credits' => 900000000]);
        $this->coldWar();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, Bo wins', $this->win()->check());
    }
}
