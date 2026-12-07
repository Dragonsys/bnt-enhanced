<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;
use BNT\Services\XenobeSwarm;

/** Game-mode variants, and Xenobe Swarm's Last Stand: waves from the rim, the core, and the co-op win or loss. */
final class LastStandTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a Last Stand round with its core marked, and rebuild the services as the next request would. */
    private function standRound(array $over = []): int
    {
        $settings = $over + ['round_hours' => 168, 'wave_minutes' => 60, 'wave_size' => 3, 'core_raiders' => 10];
        $id = GameRules::startRound(self::$db, 'xenobe_last_stand', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->swarm()->seedLastStand($id, $settings);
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

    /** The swarm raiders of a wave, oldest first. */
    private function raiders(int $wave): array
    {
        return self::$db->fetchAll(
            "SELECT s.*, p.state FROM ships s JOIN npc_profiles p ON p.ship_id = s.ship_id
             WHERE CAST(p.state ->> 'wave' AS INT) = :w ORDER BY s.ship_id", ['w' => $wave]
        );
    }

    public function testVariantsArePickedAfterTheirMode(): void
    {
        $this->assertFalse(isset(GameRules::topModes()['xenobe_last_stand']), 'a variant is not a mode of its own in the list');
        $this->assertSame(['xenobe_swarm', 'xenobe_last_stand'], array_keys(GameRules::variants('xenobe_swarm')));
        $this->assertSame(['cold_war', 'cold_war_ascension'], array_keys(GameRules::variants('cold_war')));
        $this->assertSame(['pirate_havens', 'pirate_bounty_target'], array_keys(GameRules::variants('pirate_havens')));
        $this->assertSame([], GameRules::variants('blitz'));
        $this->assertSame('xenobe_last_stand', GameRules::resolve('xenobe_swarm', 'xenobe_last_stand'));
        $this->assertSame('xenobe_swarm', GameRules::resolve('xenobe_swarm', 'cold_war_ascension'), "another mode's variant is ignored");
        $this->assertSame('xenobe_swarm', GameRules::resolve('xenobe_swarm', null));
        $this->assertSame('xenobe_swarm', GameRules::parentOf('xenobe_last_stand'));
        $this->assertSame(['Xenobe Swarm: Last Stand', 'Xenobe Swarm: Extermination', 'Blitz'],
            [GameRules::title('xenobe_last_stand'), GameRules::title('xenobe_swarm'), GameRules::title('blitz')]);
        $refused = GameRules::normalise('cold_war_ascension', [], self::$config);
        $this->assertSame(['GAME_MODE_NOT_AVAILABLE', 'Cold War: Ascension is not available yet'], [$refused['code'], $refused['error']]);

        $this->assertSame(array_merge(GameRules::COMMON, ['wave_minutes', 'wave_size', 'core_raiders']), GameRules::settingsFor('xenobe_last_stand'));
        $s = GameRules::normalise('xenobe_last_stand', [], self::$config)['settings'];
        $this->assertSame([168, 60, 3, 10], [$s['round_hours'], $s['wave_minutes'], $s['wave_size'], $s['core_raiders']]);

        // Building the universe: Living Galaxy is always on, the core is marked, and there are no hives.
        self::$db->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->svc('universeGenerator')->create(30, 5, 'random_web', [], ['mode' => 'xenobe_last_stand']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue(isset($r['modifiers']['living_galaxy']));
        $this->assertContains('(Xenobe Swarm: Last Stand, Random Web (standard map)', $r['message']);
        $this->assertSame(5, count(json_decode((string)$this->round()['swarm_core'], true)));
        $this->assertSame(0, (int)self::$db->fetchOne('SELECT COUNT(*) AS c FROM planets WHERE is_hive')['c']);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertTrue(self::$svc['sectorRules']->noPvp());
        $this->assertSame('Xenobe Swarm: Last Stand', self::$svc['gameRules']->summary()['label']);
    }

    public function testWavesComeInFromTheRimEachBiggerAndStronger(): void
    {
        $this->makeUniverse(12);
        $this->standRound();
        // Sectors 1 and 2 are FedSpace; the rest are a chain, so the core is 3-7 and the rim 10-12.
        $this->assertSame([3, 4, 5, 6, 7], $this->swarm()->coreSectors($this->round()));
        $this->assertSame([10, 11, 12], $this->swarm()->rimSectors());
        $this->assertSame(['launched' => 0, 'wave' => 0, 'killed' => 0], $this->swarm()->lastStandWave($this->round(), ['wave_size' => 3]));

        $this->waveDue();
        $this->assertSame(['launched' => 3, 'wave' => 1, 'killed' => 0], $this->swarm()->lastStandWave($this->round(), ['wave_size' => 3]));
        $first = $this->raiders(1);
        foreach ($first as $i => $r) {
            $state = json_decode($r['state'], true);
            $this->assertTrue(in_array((int)$r['sector'], [10, 11, 12], true));
            $this->assertTrue(in_array($state['march'], [3, 4, 5, 6, 7], true));
            $this->assertSame([true, true, $i % 2 === 1], [$state['swarm'], $state['last_stand'], $state['charge']]);
        }
        $this->assertContains('Round running, wave 1, 3 swarm raiders, 0 of 10 in the core', $this->win()->check());

        // A raider destroyed is counted; wave 2 has one more raider, a level up and a fifth more fighters.
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $first[0]['ship_id']]);
        $this->waveDue();
        $this->assertSame(['launched' => 4, 'wave' => 2, 'killed' => 1], $this->swarm()->lastStandWave($this->round(), ['wave_size' => 3]));
        $second = $this->raiders(2)[0];
        $this->assertSame([(int)$first[1]['hull'] + 1, (int)$first[1]['beams'] + 1], [(int)$second['hull'], (int)$second['beams']]);
        $this->assertSame(intdiv((int)$first[1]['ship_fighters'] * 120, 100), (int)$second['ship_fighters']);
        $this->assertSame([2, 1], [(int)$this->round()['swarm_waves'], (int)$this->round()['swarm_killed']]);

        $ls = self::$svc['gameRules']->summary()['last_stand'];
        $this->assertSame([2, 6, 1, [3, 4, 5, 6, 7], 0, 10, 5], [$ls['wave'], $ls['raiders'], $ls['killed'], $ls['core'], $ls['in_core'], $ls['limit'], $ls['next_size']]);
    }

    public function testRaidersOverrunningTheCoreWinForTheXenobe(): void
    {
        $this->makeUniverse(12);
        $this->makePlayer('Ada');
        $this->standRound(['core_raiders' => 3]);
        $this->waveDue();
        $this->win()->check();
        $this->assertContains('Xenobe wave 1 comes in from the rim', implode('|', array_column(
            self::$db->fetchAll("SELECT headline FROM news WHERE news_type = 'round'"), 'headline')));
        $ids = array_column($this->raiders(1), 'ship_id');
        self::$db->execute('UPDATE ships SET sector = 3 WHERE ship_id = ANY(CAST(:ids AS INT[]))', ['ids' => '{' . implode(',', array_slice($ids, 0, 2)) . '}']);
        $this->assertContains('2 of 3 in the core', $this->win()->check());
        self::$db->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $ids[2]]);
        $this->assertSame('Round over: 3 raiders overran the core, the Xenobe win', $this->win()->check());
        $winner = json_decode($this->round()['winner'], true);
        $this->assertSame(['The Xenobe Swarm', 'overrun'], [$winner['name'], $winner['reason']]);
        $this->assertSame('Xenobe Swarm: Last Stand', $this->win()->hallOfFame()[0]['mode_label'] ?? null);
    }

    public function testHoldingOutWinsForTheCaptainsUnlessTheirPlanetsAreGone(): void
    {
        $this->makeUniverse(12);
        $ada = $this->makePlayer('Ada');
        $this->standRound();
        self::$db->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Ada Prime', 8, :a)", ['a' => $ada]);
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute', swarm_waves = 7");
        $this->assertSame('Round over: the captains held out, the captains win', $this->win()->check());
        $winner = json_decode($this->round()['winner'], true);
        $this->assertSame(['The captains', 'held_out', ['Ada']], [$winner['name'], $winner['reason'], $winner['members']]);
        $this->assertContains('held out against every Xenobe wave (7)', implode('|', array_column(
            self::$db->fetchAll("SELECT newstext FROM news WHERE news_type = 'round'"), 'newstext')));

        // No planet when time runs out: the Xenobe win.
        self::$db->execute('TRUNCATE rounds, hall_of_fame CASCADE');
        self::$db->execute('DELETE FROM planets');
        $this->standRound();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out and the captains hold no planet, the Xenobe win', $this->win()->check());
        $this->assertSame('planets', json_decode($this->round()['winner'], true)['reason']);
    }
}
