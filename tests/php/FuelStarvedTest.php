<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\UniverseModifiers;

/** The Fuel-Starved modifier (GitHub issue #83): jumps burn energy, a ship without it drifts at extra turns. */
class FuelStarvedTest extends DbTestCase
{
    private array $saved = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->saved = self::$config;
    }

    public function tearDown(): void
    {
        self::$config = $this->saved;
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Switch the modifier on (or off with null) for the round, as universe creation does, and rebuild the services. */
    private function fuel(?array $settings = ['energy_per_jump' => 10, 'drift_multiplier' => 3]): void
    {
        $mods = $settings === null ? [] : ['fuel_starved' => $settings];
        $this->db()->execute("INSERT INTO npc_settings (key, value) VALUES (:k, :v) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['k' => UniverseModifiers::KEY, 'v' => json_encode($mods, JSON_FORCE_OBJECT)]);
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function pilot(array $over = []): int
    {
        return $this->makePlayer('Pilot', $over + ['sector' => 4, 'ship_type' => 'balanced', 'turns' => 100, 'turn_credit' => 0,
            'hull' => 5, 'ship_energy' => 25, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_colonists' => 0]);
    }

    public function testSettingsAreChecked(): void
    {
        $m = UniverseModifiers::normalise(['fuel_starved' => '1'], self::$config)['modifiers'];
        $this->assertSame(['energy_per_jump' => 10, 'drift_multiplier' => 3], $m['fuel_starved']);
        $m = UniverseModifiers::normalise(['fuel_starved' => '1', 'fuel_starved_energy_per_jump' => 40, 'fuel_starved_drift_multiplier' => 5], self::$config)['modifiers'];
        $this->assertSame(['energy_per_jump' => 40, 'drift_multiplier' => 5], $m['fuel_starved']);
        $this->assertContains('Fuel-Starved (40 energy a jump; drifting costs 5x turns)', UniverseModifiers::describe($m));
        $this->assertSame('INVALID_MODIFIER', UniverseModifiers::normalise(['fuel_starved' => '1', 'fuel_starved_energy_per_jump' => 0], self::$config)['code']);
        $this->assertSame('INVALID_MODIFIER', UniverseModifiers::normalise(['fuel_starved' => '1', 'fuel_starved_drift_multiplier' => 21], self::$config)['code']);
    }

    public function testAWarpJumpBurnsEnergyAndAShipWithoutItDrifts(): void
    {
        $this->makeUniverse(8);
        $this->fuel();
        $id = $this->pilot(['dev_fuelscoop' => 1]);
        $move = $this->svc('movementService');

        $r = $move->move($this->ship($id), 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([10, false, 1, 0], [$r['fuel_burned'], $r['drifting'], $r['turns_used'], $r['fuel_scooped']], 'the scoop gathers nothing');
        $this->assertSame([15, 99], [(int)$this->ship($id)['ship_energy'], (int)$this->ship($id)['turns']]);

        $move->move($this->ship($id), 6);
        $this->assertSame(5, (int)$this->ship($id)['ship_energy']);
        // 5 energy is not enough for a jump: the ship drifts at 3 times the turns and keeps its energy.
        $r = $move->move($this->ship($id), 7);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([0, true, 3], [$r['fuel_burned'], $r['drifting'], $r['turns_used']]);
        $this->assertSame([7, 5, 95], [(int)$this->ship($id)['sector'], (int)$this->ship($id)['ship_energy'], (int)$this->ship($id)['turns']]);

        // Without the turns to drift, the jump is refused.
        $this->db()->execute('UPDATE ships SET turns = 2 WHERE ship_id = :id', ['id' => $id]);
        $r = $move->move($this->ship($id), 8);
        $this->assertSame('INSUFFICIENT_TURNS', $r['code']);
        $this->assertContains('drift', $r['error']);

        // Multi-hop travel burns fuel on every hop.
        $this->db()->execute('UPDATE ships SET turns = 50, ship_energy = 100, sector = 1 WHERE ship_id = :id', ['id' => $id]);
        $trip = $move->goTo($this->ship($id), 4);
        $this->assertSame('arrived', $trip['stopped_because']);
        $this->assertSame([10, 10, 10], array_column($trip['steps'], 'fuel_burned'));
        $this->assertSame(70, (int)$this->ship($id)['ship_energy']);
    }

    public function testWithoutTheModifierNothingChanges(): void
    {
        $this->makeUniverse(8);
        $this->fuel(null);
        $id = $this->pilot(['dev_fuelscoop' => 1, 'ship_energy' => 0]);
        $r = $this->svc('movementService')->move($this->ship($id), 5);
        $this->assertSame([0, false, 1], [$r['fuel_burned'], $r['drifting'], $r['turns_used']]);
        $this->assertSame(100, (int)$r['fuel_scooped'], 'the scoop works as usual');
        $this->assertSame(null, $this->svc('deviceService')->unavailable('fuel_scoop'));
    }

    public function testFuelScoopsAreNotSoldInAFuelStarvedRound(): void
    {
        $this->fuel();
        $this->assertSame('Fuel scoops gather nothing in a Fuel-Starved round', $this->svc('deviceService')->unavailable('fuel_scoop'));
    }

    public function testARealspaceJumpBurnsEnergyForEveryTurn(): void
    {
        self::$config['realspace'] = ['enabled' => true, 'galaxy_radius' => 1000, 'base_speed' => 10, 'engine_factor' => 1.2,
            'cost_multiplier' => 1.0, 'scoop_energy_per_ly' => 1];
        $this->makeUniverse(8);
        $this->fuel();
        $pos = [];
        for ($i = 1; $i <= 8; $i++) {
            $pos[$i] = [($i - 1) * 100.0, 0.0, 0.0];
        }
        $this->svc('realspaceService')->save($pos);
        $id = $this->pilot(['sector' => 2, 'engines' => 0, 'ship_energy' => 300]);
        $q = $this->svc('realspaceService')->quote($this->ship($id), 4);
        $r = $this->svc('movementService')->realspace($this->ship($id), 4);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame($q['turns_needed'] * 10, $r['fuel_burned']);
        $this->assertSame(300 - $q['turns_needed'] * 10, (int)$this->ship($id)['ship_energy']);

        // Not enough for the whole jump: drift at 3 times the turns.
        $this->db()->execute('UPDATE ships SET ship_energy = 5 WHERE ship_id = :id', ['id' => $id]);
        $r = $this->svc('movementService')->realspace($this->ship($id), 2);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([true, $q['turns_needed'] * 3], [$r['drifting'], $r['turns_used']]);
    }

    public function testRoutesAndNpcTradersKeepAFuelReserve(): void
    {
        $this->makeUniverse(8);
        $this->fuel();
        // A route from the energy port in sector 6 to the goods port in sector 5 (which buys energy).
        $this->db()->execute("UPDATE universe SET port_type = 'energy' WHERE sector_id = 6");
        $this->db()->execute("UPDATE universe SET port_type = 'goods' WHERE sector_id = 5");
        $id = $this->pilot(['sector' => 6, 'credits' => 1000000, 'ship_energy' => 0]);
        $routes = $this->svc('tradeRouteService');
        $made = $routes->create($this->ship($id), 6, 5);
        $this->assertTrue($made['success'], $made['error'] ?? '');
        $run = $routes->run($id, (int)$made['route_id'], 1);
        $trades = $run['runs'][0]['trades'] ?? $run['trades'] ?? [];
        $this->assertSame('refuel', $trades[0]['action'] ?? null, json_encode($run));
        $this->assertSame(200, $trades[0]['amount'], '20 jumps of fuel');
        $this->assertTrue($trades[0]['credits'] < 0, 'the fuel was paid for');
        // The cargo was energy too, but the reserve was not sold at the far end.
        $this->assertSame(5, (int)$this->ship($id)['sector']);
        $this->assertSame(190, (int)$this->ship($id)['ship_energy'], '200 bought, 10 burned, the rest of the cargo sold');

        // A scripted NPC trader at an energy port tops up before loading cargo.
        $fuel = $this->svc('fuelStarved');
        $npc = $this->makePlayer('Hauler', ['sector' => 6, 'hull' => 5, 'credits' => 1000000, 'ship_energy' => 30, 'ship_ore' => 0,
            'ship_organics' => 0, 'ship_goods' => 0, 'ship_colonists' => 0]);
        $this->assertSame(170, $fuel->topUp($this->svc('tradeService'), $npc));
        $this->assertSame(200, (int)$this->ship($npc)['ship_energy']);
        $this->assertSame(0, $fuel->topUp($this->svc('tradeService'), $npc), 'already at the reserve');
        $this->db()->execute('UPDATE ships SET sector = 4, ship_energy = 0 WHERE ship_id = :id', ['id' => $npc]);
        $this->assertSame(0, $fuel->topUp($this->svc('tradeService'), $npc), 'this port sells no energy');
    }
}
