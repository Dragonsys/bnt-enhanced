<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipType;
use BNT\Services\RealspaceService;
use BNT\Services\TradeService;

/** Realspace navigation: sector positions, jump prices, the jump itself, and realspace trade routes. */
class RealspaceTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        self::$config['realspace'] = ['enabled' => true, 'galaxy_radius' => 1000, 'base_speed' => 10, 'engine_factor' => 1.2,
            'cost_multiplier' => 1.0, 'scoop_energy_per_ly' => 1];
        $this->rewire();
    }

    private function rewire(): void
    {
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function rs(): RealspaceService
    {
        return $this->svc('realspaceService');
    }

    /** The 12-sector line from makeUniverse, laid out on a straight line 100 light-years apart. */
    private function line(): void
    {
        $this->makeUniverse(12);
        $pos = [];
        for ($i = 1; $i <= 12; $i++) {
            $pos[$i] = [($i - 1) * 100.0, 0.0, 0.0];
        }
        $this->rs()->save($pos);
        $this->rs()->forget();
    }

    private function turns(string $type, int $base): int
    {
        return ShipType::getTurnCost($type, $base);
    }

    public function testNewUniversesAreLaidOutAlongTheirLinks(): void
    {
        $r = $this->svc('universeGenerator')->create(300, 10);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $rows = $this->db()->fetchAll('SELECT sector_id, x, y, z FROM universe ORDER BY sector_id');
        $this->assertCount(300, $rows);
        $pos = [];
        foreach ($rows as $row) {
            $this->assertNotNull($row['x'], "sector {$row['sector_id']} has a position");
            $pos[(int)$row['sector_id']] = [(float)$row['x'], (float)$row['y'], (float)$row['z']];
        }
        $this->assertSame([0.0, 0.0, 0.0], $pos[1], 'sector 1 is at the centre');
        foreach ($pos as $id => $p) {
            $this->assertLessThan(1000.01, sqrt($p[0] ** 2 + $p[1] ** 2), "sector $id is inside the galaxy");
            $this->assertLessThan(40.01, abs($p[2]), "sector $id is in the disc");
        }
        // Linked sectors sit nearer each other than sectors picked at random.
        $links = $this->db()->fetchAll('SELECT link_start, link_dest FROM links');
        $linked = array_sum(array_map(fn($l) => RealspaceService::between($pos[(int)$l['link_start']], $pos[(int)$l['link_dest']]), $links)) / count($links);
        $random = 0.0;
        mt_srand(7);
        for ($i = 0; $i < 2000; $i++) {
            $random += RealspaceService::between($pos[mt_rand(1, 300)], $pos[mt_rand(1, 300)]);
        }
        mt_srand();
        $this->assertLessThan($random / 2000, $linked, 'links are shorter than the average distance');

        // A reset builds a new layout too.
        $this->assertTrue($this->svc('universeGenerator')->reset('keep_players', 40, 5)['success']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE x IS NULL')['c']);
    }

    public function testOlderGalaxiesGetPositionsWhenFirstNeeded(): void
    {
        $this->makeUniverse(12);
        $this->assertSame(12, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE x IS NULL')['c']);
        $id = $this->makePlayer('Old Hand', ['sector' => 3, 'turns' => 500]);
        $q = $this->rs()->quote($this->ship($id), 10);
        $this->assertTrue($q['success'], $q['error'] ?? '');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE x IS NULL')['c'], 'the whole galaxy placed');
        $this->assertSame(0, $this->rs()->ensureCoordinates(), 'only once');

        // A sector added later goes beside the sector it links to; the rest stay put.
        $before = $this->db()->fetchAll('SELECT sector_id, x, y FROM universe ORDER BY sector_id');
        $this->db()->execute("INSERT INTO universe (sector_id, sector_name) VALUES (13, 'Sector 13')");
        $this->db()->execute('INSERT INTO links (link_start, link_dest) VALUES (12, 13), (13, 12)');
        $this->rs()->forget();
        $this->assertSame(1, $this->rs()->ensureCoordinates());
        $this->assertLessThan(31.0, $this->rs()->distance(12, 13), 'placed next to sector 12');
        $this->assertSame($before, $this->db()->fetchAll('SELECT sector_id, x, y FROM universe WHERE sector_id <= 12 ORDER BY sector_id'));
    }

    public function testAJumpCostsTurnsByDistanceAndEngines(): void
    {
        $this->line();
        $id = $this->makePlayer('Jumper', ['sector' => 5, 'turns' => 100, 'engines' => 0]);
        $type = (string)$this->ship($id)['ship_type'];
        $q = $this->rs()->quote($this->ship($id), 12);
        $this->assertTrue($q['success'], $q['error'] ?? '');
        $this->assertSame(700.0, $q['distance']);
        $this->assertSame($this->turns($type, 70), $q['turns_needed'], '700 ly at 10 ly a turn');
        $this->assertSame(5, (int)$this->ship($id)['sector'], 'a quote moves nothing');

        $this->db()->execute('UPDATE ships SET engines = 10 WHERE ship_id = :id', ['id' => $id]);
        $fast = $this->rs()->quote($this->ship($id), 12);
        $this->assertSame($this->turns($type, (int)ceil(700 / (10 * 1.2 ** 10))), $fast['turns_needed'], 'engines make it cheaper');
        $this->db()->execute('UPDATE ships SET engines = 20 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame($this->turns($type, 1), $this->rs()->quote($this->ship($id), 6)['turns_needed'], 'never less than 1');
        $this->db()->execute('UPDATE ships SET engines = 10 WHERE ship_id = :id', ['id' => $id]);

        $r = $this->svc('movementService')->realspace($this->ship($id), 12);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(12, (int)$this->ship($id)['sector']);
        $this->assertSame(100 - $fast['turns_needed'], (int)$this->ship($id)['turns']);
        $this->assertSame($fast['turns_needed'], $r['turns_used']);
        $this->assertSame(700.0, $r['distance']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM movement_log WHERE ship_id = :id AND sector_id = 12', ['id' => $id])['c']);

        // A sector with no warp link from here at all is still reachable.
        $this->assertFalse($this->svc('universeModel')->isLinked(12, 2));
        $this->assertTrue($this->svc('movementService')->realspace($this->ship($id), 2)['success']);
    }

    public function testJumpsThatAreRefused(): void
    {
        $this->line();
        $id = $this->makePlayer('Grounded', ['sector' => 5, 'turns' => 20, 'engines' => 0]);
        $move = $this->svc('movementService');
        $this->assertSame('ALREADY_THERE', $move->realspace($this->ship($id), 5)['code']);
        $this->assertSame('SECTOR_NOT_FOUND', $move->realspace($this->ship($id), 99)['code']);
        $r = $move->realspace($this->ship($id), 12);
        $this->assertSame('INSUFFICIENT_TURNS', $r['code'], 'all or nothing: 70 turns needed');
        $this->assertSame(5, (int)$this->ship($id)['sector']);
        $this->assertSame(20, (int)$this->ship($id)['turns']);

        self::$config['realspace']['cost_multiplier'] = 2.0;
        $this->rewire();
        $type = (string)$this->ship($id)['ship_type'];
        $this->assertSame($this->turns($type, 20), $this->rs()->quote($this->ship($id), 6)['turns_needed'], 'cost_multiplier doubles the price');

        self::$config['realspace']['enabled'] = false;
        $this->rewire();
        $this->assertSame('REALSPACE_DISABLED', $this->svc('movementService')->realspace($this->ship($id), 6)['code']);
        $this->assertFalse($this->svc('navigationService')->realspaceEnabled());
    }

    public function testArrivingByRealspaceFollowsTheSameRules(): void
    {
        $this->line();
        $owner = $this->makePlayer('Mine Layer', ['sector' => 9]);
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:o, 9, 'M', 40), (:o2, 9, 'F', 50)",
            ['o' => $owner, 'o2' => $owner]);

        $rookie = $this->makePlayer('Rookie', ['sector' => 5, 'turns' => 100, 'engines' => 10, 'protection_state' => 'protected']);
        $r = $this->svc('movementService')->realspace($this->ship($rookie), 9);
        $this->assertSame('DEFENCES_BLOCK_PROTECTED', $r['code']);
        $this->assertSame(100, (int)$this->ship($rookie)['turns'], 'turned back before paying');

        $pilot = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 100, 'engines' => 10]);
        $r = $this->svc('movementService')->realspace($this->ship($pilot), 9);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($r['hazard'], 'the minefield and fighters at the destination still bite');
        $this->assertTrue($r['mine'] !== null || $r['fighter'] !== null);
    }

    public function testTheFuelScoopGathersMoreOnLongerJumps(): void
    {
        $this->line();
        $id = $this->makePlayer('Scooper', ['sector' => 1, 'turns' => 500, 'engines' => 10, 'dev_fuelscoop' => 1, 'ship_energy' => 0, 'hull' => 5]);
        $free = TradeService::holds(5, (string)$this->ship($id)['ship_type']) - TradeService::usedHolds($this->ship($id));
        $this->assertSame(300, $this->rs()->quote($this->ship($id), 4)['scoop_energy']);
        $this->assertGreaterThan(299, $free, 'room for it all');
        $r = $this->svc('movementService')->realspace($this->ship($id), 4);
        $this->assertSame(min(300, $free), $r['fuel_scooped'], '300 light-years: 300 energy');
        $this->assertSame(min(300, $free), (int)$this->ship($id)['ship_energy']);
    }

    public function testRealspaceTradeRoutes(): void
    {
        $this->line();
        $routes = $this->svc('tradeRouteService');
        // Ore plentiful at the ore port (3) and scarce at the goods port (5), goods the other way round (as in TradeRouteTest).
        $limit = fn(string $c) => (int)self::$config['trading'][$c]['limit'];
        $this->db()->execute('UPDATE universe SET port_ore = :o, port_goods = 0 WHERE sector_id = 3', ['o' => $limit('ore')]);
        $this->db()->execute('UPDATE universe SET port_ore = 0, port_goods = :g WHERE sector_id = 5', ['g' => $limit('goods')]);
        $id = $this->makePlayer('Hauler', ['sector' => 3, 'turns' => 300, 'engines' => 5, 'credits' => 1000000,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0]);
        $this->assertSame('INVALID_MOVE_TYPE', $routes->create($this->ship($id), 3, 6, '', null, null, false, 'teleport')['code']);
        $c = $routes->create($this->ship($id), 3, 5, 'Straight run', null, null, false, 'realspace');
        $this->assertTrue($c['success'], $c['error'] ?? '');
        $this->assertContains('by realspace', $c['message']);
        $listed = $routes->listFor($this->ship($id))[0];
        $this->assertSame('realspace', $listed['move_type']);
        $this->assertSame(200.0, $listed['distance']);
        $perTrip = $this->rs()->turnsFor($this->ship($id), 200.0);
        $this->assertSame($perTrip, $listed['turns_out']);
        $this->assertNull($listed['hops_out']);

        $run = $routes->run($id, (int)$c['route_id'], 2);
        $this->assertTrue($run['success'], $run['error'] ?? '');
        $this->assertSame(2, $run['completed'], $run['message'] ?? '');
        $this->assertSame(3, (int)$this->ship($id)['sector'], 'there and back');
        $this->assertSame(2 * $perTrip, $run['turns_used']);

        self::$config['realspace']['enabled'] = false;
        $this->rewire();
        $this->assertSame('REALSPACE_DISABLED', $this->svc('tradeRouteService')->create($this->ship($id), 4, 7, '', null, null, false, 'realspace')['code']);
        $stopped = $this->svc('tradeRouteService')->run($id, (int)$c['route_id'], 1);
        $this->assertFalse($stopped['success']);
        $this->assertSame('REALSPACE_DISABLED', $stopped['code']);
    }
}
