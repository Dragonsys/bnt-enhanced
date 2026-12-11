<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * SOFA (sub-orbital fighter attack): a ship launches fighters at a planet. The planet's beams
 * (fuelled by its energy) shoot some down, the rest destroy planet fighters one for one and the
 * survivors come home. No capture, no base damage, no damage to the ship.
 */
class SofaBombingTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$config['combat'] = ['sofa_enabled' => true, 'sofa_turn_cost' => 1, 'sofa_planet_beams' => 100, 'sofa_base_beams' => 500];
        $this->rewire();
    }

    private function rewire(): void
    {
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function planet(int $owner, array $over = []): int
    {
        $over += ['sector_id' => 6, 'fighters' => 1000, 'energy' => 1000, 'base' => false, 'torps' => 0];
        $row = $this->db()->fetchOne(
            'INSERT INTO planets (planet_name, sector_id, owner, fighters, energy, base, torps)
             VALUES (:n, :s, :o, :f, :e, :b, :t) RETURNING planet_id',
            ['n' => 'Target', 's' => $over['sector_id'], 'o' => $owner, 'f' => $over['fighters'], 'e' => $over['energy'],
             'b' => $over['base'] ? 'true' : 'false', 't' => $over['torps']]
        );
        return (int)$row['planet_id'];
    }

    private function planetRow(int $id): array
    {
        return $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $id]);
    }

    private function bomb(int $ship, int $planet, int $fighters = 0, bool $confirm = false): array
    {
        return $this->svc('combatService')->bombPlanet($this->ship($ship), $planet, $fighters, $confirm);
    }

    public function testBeamsShootDownFightersAndTheRestDestroyPlanetFightersOneForOne(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 600, 'turns' => 50]);
        $p = $this->planet($owner, ['fighters' => 1000, 'energy' => 1000]);
        $armor = (int)$this->ship($bomber)['armor_pts'];

        $r = $this->bomb($bomber, $p, 400);
        $this->assertTrue($r['success'], $r['text']);
        $d = $r['data'];
        $this->assertSame(400, $d['fighters_sent']);
        $this->assertSame(100, $d['shot_down'], 'planet beams down 100 fighters');
        $this->assertSame(300, $d['planet_fighters_destroyed']);
        $this->assertSame(0, $d['fighters_returned']);
        $this->assertSame(700, $d['planet_fighters_left']);
        $this->assertSame(100, $d['planet_energy_used']);
        $this->assertSame(1, $d['turns_used']);

        $planet = $this->planetRow($p);
        $this->assertSame(700, (int)$planet['fighters']);
        $this->assertSame(900, (int)$planet['energy']);
        $this->assertSame($owner, (int)$planet['owner'], 'never captured');
        $ship = $this->ship($bomber);
        $this->assertSame(200, (int)$ship['ship_fighters'], '600 - 400 lost');
        $this->assertSame(49, (int)$ship['turns']);
        $this->assertSame($armor, (int)$ship['armor_pts'], 'the ship itself takes no damage');

        $log = $this->db()->fetchOne('SELECT * FROM attack_logs ORDER BY log_id DESC LIMIT 1');
        $this->assertSame('planet', $log['attack_type']);
        $this->assertSame(300, (int)$log['damage_dealt']);
    }

    public function testSurvivorsReturnAndAllFightersLaunchWhenNoCountIsGiven(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 500]);
        $p = $this->planet($owner, ['fighters' => 150, 'energy' => 30]);

        $r = $this->bomb($bomber, $p);
        $this->assertTrue($r['success'], $r['text']);
        $d = $r['data'];
        $this->assertSame(500, $d['fighters_sent']);
        $this->assertSame(30, $d['shot_down'], 'beams are limited by the planet\'s energy');
        $this->assertSame(150, $d['planet_fighters_destroyed']);
        $this->assertSame(320, $d['fighters_returned']);
        $this->assertSame('success', $d['outcome']);
        $this->assertSame(0, (int)$this->planetRow($p)['fighters']);
        $this->assertSame(0, (int)$this->planetRow($p)['energy']);
        $this->assertSame(320, (int)$this->ship($bomber)['ship_fighters']);
    }

    public function testABaseBeamsMoreButIsNeverDamaged(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 400]);
        $p = $this->planet($owner, ['fighters' => 1000, 'energy' => 5000, 'base' => true, 'torps' => 100]);

        $r = $this->bomb($bomber, $p, 400);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame(400, $r['data']['shot_down'], 'a base beams up to 500');
        $this->assertSame(0, $r['data']['planet_fighters_destroyed']);
        $this->assertSame('failure', $r['data']['outcome']);
        $planet = $this->planetRow($p);
        $this->assertTrue((bool)$planet['base']);
        $this->assertSame(100, (int)$planet['torps']);
        $this->assertSame(1000, (int)$planet['fighters']);
        $this->assertSame(4600, (int)$planet['energy']);
        $this->assertSame(0, (int)$this->ship($bomber)['ship_fighters']);
    }

    public function testRefusals(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 100]);
        $p = $this->planet($owner);

        $this->assertSame('INVALID_AMOUNT', $this->bomb($bomber, $p, -5)['code']);
        $this->assertSame('PLANET_NOT_FOUND', $this->bomb($bomber, 999)['code']);
        $far = $this->planet($owner, ['sector_id' => 8]);
        $this->assertSame('PLANET_NOT_IN_SECTOR', $this->bomb($bomber, $far)['code']);
        $mine = $this->planet($bomber);
        $this->assertSame('INVALID_TARGET', $this->bomb($bomber, $mine)['code']);

        $this->db()->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $bomber]);
        $this->assertSame('INSUFFICIENT_TURNS', $this->bomb($bomber, $p)['code']);
        $this->db()->execute('UPDATE ships SET turns = 50, ship_fighters = 0 WHERE ship_id = :id', ['id' => $bomber]);
        $this->assertSame('NO_FIGHTERS', $this->bomb($bomber, $p)['code']);
        $this->db()->execute('UPDATE ships SET ship_fighters = 100 WHERE ship_id = :id', ['id' => $bomber]);

        $this->db()->execute("INSERT INTO teams (id, team_name, creator) VALUES (1, 'T', :c)", ['c' => $owner]);
        $this->db()->execute('UPDATE ships SET team = 1 WHERE ship_id IN (:a, :b)', ['a' => $owner, 'b' => $bomber]);
        $this->assertSame('TEAM_MEMBER', $this->bomb($bomber, $p)['code']);
        $this->db()->execute('UPDATE ships SET team = 0');

        // A starbase outside sector 1 (sector 1 never holds a planet).
        $this->db()->execute('UPDATE universe SET is_starbase = TRUE WHERE sector_id = 9');
        $this->rewire();
        $sb = $this->planet($owner, ['sector_id' => 9]);
        $this->db()->execute('UPDATE ships SET sector = 9 WHERE ship_id = :id', ['id' => $bomber]);
        $this->assertSame('STARBASE_NO_COMBAT', $this->bomb($bomber, $sb)['code']);

        $this->assertSame(100, (int)$this->ship($bomber)['ship_fighters'], 'no refusal costs fighters');
        $this->assertSame(1000, (int)$this->planetRow($p)['fighters']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM attack_logs')['c']);
    }

    public function testProtectedPlanetsAndShipsFollowTheSameRulesAsAttacks(): void
    {
        $rookie = $this->svc('shipModel')->register('rookie@x.test', 'password123', 'Rookie', self::$config['game']);
        $this->db()->execute('UPDATE ships SET sector = 6, ship_fighters = 100 WHERE ship_id = :id', ['id' => $rookie]);
        $vet = $this->makePlayer('Vet', ['sector' => 6, 'ship_fighters' => 100]);
        $covered = $this->planet($rookie);
        $this->assertSame('PROTECTED_TARGET', $this->bomb($vet, $covered)['code']);

        $p = $this->planet($vet);
        $this->assertSame('PROTECTION_CONFIRM', $this->bomb($rookie, $p)['code']);
        $this->assertSame('protected', $this->ship($rookie)['protection_state']);
        $r = $this->bomb($rookie, $p, 0, true);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('none', $this->ship($rookie)['protection_state'], 'bombing is an aggressive act');
    }

    public function testTurnCostAndSwitchComeFromConfig(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 100, 'turns' => 10]);
        $p = $this->planet($owner);

        self::$config['combat']['sofa_turn_cost'] = 3;
        $this->rewire();
        $this->assertSame(3, $this->svc('combatService')->sofaTurnCost());
        $r = $this->bomb($bomber, $p, 10);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame(7, (int)$this->ship($bomber)['turns']);

        self::$config['combat']['sofa_enabled'] = false;
        $this->rewire();
        $this->assertFalse($this->svc('combatService')->sofaEnabled());
        $this->assertSame('SOFA_DISABLED', $this->bomb($bomber, $p, 10)['code']);
        $this->assertSame(7, (int)$this->ship($bomber)['turns']);
    }

    public function testAnNpcOwnerHearsAboutTheRun(): void
    {
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 7]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 200]);
        $p = $this->planet((int)$npc['ship_id']);
        $this->assertTrue($this->bomb($bomber, $p)['success']);
        $ev = $this->db()->fetchOne("SELECT payload FROM npc_events WHERE ship_id = :id AND kind = 'planet_attacked'", ['id' => (int)$npc['ship_id']]);
        $this->assertNotNull($ev);
        $this->assertTrue(json_decode($ev['payload'], true)['sofa']);
    }
}
