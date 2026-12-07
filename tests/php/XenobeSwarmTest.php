<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;
use BNT\Services\XenobeSwarm;

/** Xenobe Swarm: hives, raider waves, no player-versus-player combat, and the co-op win or loss. */
final class XenobeSwarmTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Xenobe Swarm round with its hives, and rebuild the services as the next request would. */
    private function swarmRound(int $hives = 3, int $fighters = 1000): int
    {
        $settings = ['round_hours' => 336, 'hives' => $hives, 'hive_fighters' => $fighters, 'wave_minutes' => 60];
        $id = GameRules::startRound(self::$db, 'xenobe_swarm', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->swarm()->seed($id, $settings);
        return $id;
    }

    private function swarm(): XenobeSwarm
    {
        return self::$svc['xenobeSwarm'];
    }

    private function win(): WinConditions
    {
        return self::$svc['winConditions'];
    }

    private function round(): array
    {
        return self::$db->fetchOne('SELECT * FROM rounds ORDER BY round_id DESC LIMIT 1');
    }

    private function waveDue(): void
    {
        self::$db->execute("UPDATE rounds SET swarm_wave_at = now() - interval '1 minute'");
    }

    private function news(): array
    {
        return array_column(self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round' ORDER BY news_id"), 'headline');
    }

    public function testSwarmIsAvailableWithItsSettingsAndRules(): void
    {
        $this->assertTrue(GameRules::modes()['xenobe_swarm']['available']);
        $this->assertSame(array_merge(GameRules::COMMON, ['hives', 'hive_fighters', 'wave_minutes']), GameRules::settingsFor('xenobe_swarm'));
        $s = GameRules::normalise('xenobe_swarm', [], self::$config)['settings'];
        $this->assertSame([336, 5, 20000, 60], [$s['round_hours'], $s['hives'], $s['hive_fighters'], $s['wave_minutes']]);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('xenobe_swarm', ['hives' => '0'], self::$config)['code']);

        $this->makeUniverse(12);
        $before = self::$svc['npcService']->targetCount('xenobe', 1000);
        $this->swarmRound();
        $this->assertTrue(self::$svc['sectorRules']->noPvp());
        $this->assertSame($before * 3, self::$svc['npcService']->targetCount('xenobe', 1000), 'three times the Xenobe Raiders');
    }

    public function testHivesAreSeededAwayFromSectorOneAndFedSpace(): void
    {
        $this->makeUniverse(12);
        $id = $this->swarmRound(4, 5000);
        $hives = self::$db->fetchAll('SELECT * FROM planets WHERE is_hive ORDER BY planet_id');
        $this->assertSame(4, count($hives));
        $round = $this->round();
        $this->assertSame([4, $id], [(int)$round['swarm_hives'], (int)$round['round_id']]);
        foreach ($hives as $h) {
            $this->assertTrue((int)$h['sector_id'] > 2, 'not sector 1 or Federation space');
            $this->assertSame([(int)$round['swarm_mind'], 5000, 500], [(int)$h['owner'], (int)$h['fighters'], (int)$h['torps']]);
        }
        $mind = self::$db->fetchOne('SELECT s.*, p.state FROM ships s JOIN npc_profiles p ON p.ship_id = s.ship_id WHERE s.ship_id = :id',
            ['id' => (int)$round['swarm_mind']]);
        $state = json_decode($mind['state'], true);
        $this->assertTrue($state['retired'] && $state['hive_mind']);
        $this->assertTrue((bool)$mind['on_planet'], 'the hive mind is docked out of reach');
        $this->assertSame(4, count($this->swarm()->livingHives($round)));
        $this->assertSame(4, self::$svc['gameRules']->summary()['swarm']['alive']);
    }

    public function testWavesLaunchFromLivingHivesUpToTheCap(): void
    {
        $this->makeUniverse(12);
        $this->swarmRound(2);
        $round = $this->round();
        $this->assertSame(0, $this->swarm()->wave($round, ['wave_minutes' => 60]), 'not due yet');
        for ($i = 0; $i < 4; $i++) {
            $this->waveDue();
            $this->swarm()->wave($round, ['wave_minutes' => 60]);
        }
        $this->assertSame(6, $this->swarm()->swarmRaiders(), 'three per living hive at most');
        $this->assertTrue((bool)self::$db->fetchOne("SELECT swarm_wave_at > now() + interval '50 minutes' AS later FROM rounds")['later'], 'the next wave is an hour away');

        // A destroyed swarm raider is retired, not respawned, and makes room for one more.
        $dead = (int)self::$db->fetchOne("SELECT ship_id FROM npc_profiles WHERE (state ->> 'swarm') = 'true' LIMIT 1")['ship_id'];
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $dead]);
        $this->assertSame(0, $this->swarm()->wave($round, ['wave_minutes' => 60]));
        $this->assertSame('true', self::$db->fetchOne("SELECT state ->> 'retired' AS r FROM npc_profiles WHERE ship_id = :id", ['id' => $dead])['r']);
        $this->waveDue();
        $this->assertSame(1, $this->swarm()->wave($round, ['wave_minutes' => 60]));

        // Through the round check, with news.
        self::$db->execute("UPDATE ships SET ship_destroyed = TRUE WHERE ship_id IN (SELECT ship_id FROM npc_profiles WHERE (state ->> 'swarm') = 'true')");
        $this->waveDue();
        $this->assertContains('2 of 2 hives standing', $this->win()->check());
        $this->assertSame(['The Xenobe hives launch a wave'], $this->news());
    }

    public function testCaptainsCannotFightEachOther(): void
    {
        $this->makeUniverse(12);
        $a = $this->makePlayer('Ada', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Bo', ['sector' => 6]);
        $this->swarmRound();
        $planet = (int)self::$db->fetchOne("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Bo Prime', 6, :b) RETURNING planet_id", ['b' => $b])['planet_id'];
        $combat = $this->svc('combatService');
        $this->assertSame('PVP_OFF', $combat->attackShip($this->ship($a), $b)['code']);
        $this->assertSame('PVP_OFF', $combat->attackPlanet($this->ship($a), $planet)['code']);

        // Their sector defences ignore each other too.
        self::$db->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:a, 7, 'F', 500), (:a2, 7, 'M', 500)",
            ['a' => $a, 'a2' => $a]);
        self::$db->execute('UPDATE ships SET hull = 10 WHERE ship_id = :b', ['b' => $b]);
        $model = $this->svc('combatModel');
        $this->assertFalse($model->checkSectorFighters($this->ship($b), 7)['attacked']);
        $this->assertFalse($model->checkMines($b, 7, 10)['hit']);

        // NPCs are still fair game.
        $npc = $this->makePlayer('Xenobe Drone', ['is_npc' => true, 'sector' => 6]);
        $this->assertTrue($combat->attackShip($this->ship($a), $npc)['code'] !== 'PVP_OFF');
    }

    public function testCapturingEveryHiveWinsForAllCaptains(): void
    {
        $this->makeUniverse(12);
        $a = $this->makePlayer('Ada', ['credits' => 1000000]);
        $b = $this->makePlayer('Bo', ['credits' => 5000000]);
        $this->swarmRound(2);
        $hives = self::$db->fetchAll('SELECT planet_id FROM planets WHERE is_hive ORDER BY planet_id');
        self::$db->execute('UPDATE planets SET owner = :a WHERE planet_id = :p', ['a' => $a, 'p' => $hives[0]['planet_id']]);
        $this->assertContains('1 of 2 hives standing', $this->win()->check());
        $this->assertSame(['Xenobe Hive 1 has fallen'], $this->news());
        $this->assertFalse((bool)self::$db->fetchOne('SELECT is_hive FROM planets WHERE planet_id = :p', ['p' => $hives[0]['planet_id']])['is_hive']);

        self::$db->execute('UPDATE planets SET owner = :b WHERE planet_id = :p', ['b' => $b, 'p' => $hives[1]['planet_id']]);
        $this->assertSame('Round over: every hive has fallen, the captains win', $this->win()->check());
        $winner = json_decode($this->round()['winner'], true);
        $this->assertSame(['The captains', 'hives'], [$winner['name'], $winner['reason']]);
        $this->assertSame(['Ada', 'Bo'], array_values(array_intersect(['Ada', 'Bo'], $winner['members'])));
        $this->assertContains('The captains win the round', implode('|', $this->news()));
    }

    public function testTheXenobeWinOnTimeOrWhenThePlanetsAreGone(): void
    {
        $this->makeUniverse(12);
        $a = $this->makePlayer('Ada');
        $this->swarmRound();
        $p = (int)self::$db->fetchOne("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Ada Prime', 6, :a) RETURNING planet_id", ['a' => $a])['planet_id'];
        $this->win()->check();
        $this->assertTrue((bool)$this->round()['swarm_players_had_planets']);

        // Losing every planet in the first day does not end the round.
        self::$db->execute('DELETE FROM planets WHERE planet_id = :p', ['p' => $p]);
        $this->assertContains('3 of 3 hives standing', $this->win()->check());
        self::$db->execute("UPDATE rounds SET started_at = now() - interval '2 days'");
        $this->assertSame('Round over: the captains lost every planet, the Xenobe win', $this->win()->check());
        $this->assertSame('planets', json_decode($this->round()['winner'], true)['reason']);
        $this->assertSame('The Xenobe Swarm', $this->win()->hallOfFame()[0]['winner']['name']);

        // Time running out with hives standing: the Xenobe win, whatever the scores.
        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        $this->swarmRound();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out with hives standing, the Xenobe win', $this->win()->check());
        $this->assertSame('swarm', json_decode($this->round()['winner'], true)['reason']);
    }
}
