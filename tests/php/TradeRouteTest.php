<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipType;
use BNT\Services\TradeRouteService;
use BNT\Services\TradeService;

/**
 * Trade routes: creation rules, a run is one trip that trades only the route's two goods, runs alternate direction,
 * and a run stops (without wasting turns or credits) when it cannot be completed.
 *
 * Universe: linear 1..12, ore port at 3, organics 4, goods 5, energy 6, ore 7 ... The test route is 3 (ore) <-> 5 (goods).
 */
class TradeRouteTest extends DbTestCase
{
    private function routes(): TradeRouteService
    {
        return $this->svc('tradeRouteService');
    }

    private function stock(int $sector, array $stock): void
    {
        foreach ($stock as $commodity => $n) {
            $this->db()->execute("UPDATE universe SET port_$commodity = :n WHERE sector_id = :s", ['n' => $n, 's' => $sector]);
        }
    }

    private function route(int $shipId, int $routeId): array
    {
        return $this->db()->fetchOne('SELECT * FROM traderoutes WHERE traderoute_id = :r', ['r' => $routeId]) ?? [];
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $limit = fn(string $c) => (int)self::$config['trading'][$c]['limit'];
        // Ore is plentiful (cheap) at the ore port and scarce (dear) at the goods port; goods the other way round.
        $this->stock(3, ['ore' => $limit('ore'), 'goods' => 0]);
        $this->stock(5, ['ore' => 0, 'goods' => $limit('goods')]);
    }

    private function trader(array $over = []): int
    {
        static $n = 0;
        $n++;
        return $this->makePlayer("Trader $n", $over + ['sector' => 3, 'credits' => 1000000, 'turns' => 100,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0]);   // ship types start with some cargo
    }

    public function testCreateRefusesBadRoutes(): void
    {
        $ship = $this->ship($this->trader());
        $expect = [
            [3, 3, 'SAME_SECTOR'],
            [3, 999, 'SECTOR_NOT_FOUND'],
            [3, 2, 'NO_TRADING_PORT'],          // no port
            [1, 3, 'NO_TRADING_PORT'],          // starbase 'special' port
            [3, 7, 'SAME_PRODUCT'],             // ore and ore
        ];
        foreach ($expect as [$a, $b, $code]) {
            $r = $this->routes()->create($ship, $a, $b);
            $this->assertFalse($r['success'], "$a -> $b refused");
            $this->assertSame($code, $r['code'], "$a -> $b");
        }
        $this->assertSame('INVALID_NAME', $this->routes()->create($ship, 3, 5, str_repeat('x', 41))['code']);

        $ok = $this->routes()->create($ship, 3, 5, '  Ore  run ');
        $this->assertTrue($ok['success'], 'ore port to goods port');
        $this->assertSame('Ore run', $this->route((int)$ship['ship_id'], $ok['route_id'])['name'], 'name is trimmed');
        $this->assertSame('DUPLICATE_ROUTE', $this->routes()->create($ship, 5, 3)['code'], 'the same pair the other way round');

        self::$config['trade_routes']['max_hops'] = 2;
        $short = new TradeRouteService($this->db(), $this->svc('shipModel'), $this->svc('tradeService'), $this->svc('movementService'),
            $this->svc('sectorGraph'), self::$config);
        $this->assertSame('NO_ROUTE', $short->create($ship, 3, 8)['code'], 'farther apart than max_hops');
        self::$config['trade_routes']['max_routes'] = 1;
        $capped = new TradeRouteService($this->db(), $this->svc('shipModel'), $this->svc('tradeService'), $this->svc('movementService'),
            $this->svc('sectorGraph'), self::$config);
        $this->assertSame('ROUTE_LIMIT', $capped->create($ship, 4, 6)['code']);
        unset(self::$config['trade_routes']['max_hops'], self::$config['trade_routes']['max_routes']);
    }

    public function testRunsAlternateDirectionAndProfit(): void
    {
        $id = $this->trader();
        $ship = $this->ship($id);
        $routeId = $this->routes()->create($ship, 3, 5)['route_id'];
        $holds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
        $jump = ShipType::getTurnCost((string)$ship['ship_type']);

        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertTrue($r['success']);
        $this->assertSame(1, $r['completed']);
        $this->assertNull($r['stopped_because']);
        $after = $this->ship($id);
        $this->assertSame(5, (int)$after['sector'], 'flew to the goods port');
        $this->assertSame(0, (int)$after['ship_ore'], 'sold the ore there');
        $this->assertSame(100 - 2 * $jump, (int)$after['turns'], 'two jumps');
        $this->assertSame(2 * $jump, $r['turns_used']);
        $this->assertGreaterThan(0, $r['profit'], 'cheap ore sold dear');
        $this->assertSame((int)$after['credits'] - (int)$ship['credits'], $r['profit'], 'profit is the change in credits');
        $this->assertSame(['buy', 'sell'], array_column($r['runs'][0]['trades'], 'action'));
        $this->assertSame($holds, (int)$r['runs'][0]['trades'][0]['amount'], 'filled the holds');

        // Second run starts at the goods port and carries goods back.
        $r2 = $this->routes()->run($id, $routeId, 1);
        $this->assertTrue($r2['success']);
        $back = $this->ship($id);
        $this->assertSame(3, (int)$back['sector'], 'flew back to the ore port');
        $this->assertSame(0, (int)$back['ship_goods'], 'sold the goods there');
        $this->assertSame('goods', $r2['runs'][0]['trades'][0]['commodity']);

        $row = $this->route($id, $routeId);
        $this->assertSame(2, (int)$row['times_run']);
        $this->assertSame($r['profit'] + $r2['profit'], (int)$row['total_profit']);
        $this->assertNotNull($row['last_run_at']);

        // Several runs in one request.
        $r3 = $this->routes()->run($id, $routeId, 3);
        $this->assertSame(3, $r3['completed']);
        $this->assertSame(5, (int)$this->ship($id)['sector'], 'odd number of runs ends at the far end');
        $this->assertSame(5, (int)$this->route($id, $routeId)['times_run']);
    }

    public function testOnlyTheRoutesTwoGoodsAreTraded(): void
    {
        $id = $this->trader(['ship_organics' => 10, 'ship_energy' => 7, 'ship_colonists' => 5]);
        $routeId = $this->routes()->create($this->ship($id), 3, 5)['route_id'];
        $this->assertTrue($this->routes()->run($id, $routeId, 2)['success']);
        $ship = $this->ship($id);
        $this->assertSame(10, (int)$ship['ship_organics'], 'organics untouched although both ports buy them');
        $this->assertSame(7, (int)$ship['ship_energy'], 'energy untouched');
        $this->assertSame(5, (int)$ship['ship_colonists'], 'colonists untouched');
    }

    public function testNotEnoughTurnsStopsBeforeBuying(): void
    {
        $id = $this->trader(['turns' => 1]);
        $before = $this->ship($id);
        $routeId = $this->routes()->create($before, 3, 5)['route_id'];
        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertFalse($r['success'], 'nothing happened, so it is reported as a failure');
        $this->assertSame('INSUFFICIENT_TURNS', $r['code']);
        $after = $this->ship($id);
        $this->assertSame((int)$before['credits'], (int)$after['credits'], 'no cargo bought for a trip that cannot be made');
        $this->assertSame(0, (int)$after['ship_ore']);
        $this->assertSame(3, (int)$after['sector']);
        $this->assertSame(0, (int)$this->route($id, $routeId)['times_run']);
    }

    public function testUnprofitableLoadIsNotBought(): void
    {
        // Ore just as plentiful (cheap) at the goods port: buying ore to sell there earns nothing.
        $this->stock(5, ['ore' => (int)self::$config['trading']['ore']['limit']]);
        $id = $this->trader();
        $before = $this->ship($id);
        $routeId = $this->routes()->create($before, 3, 5)['route_id'];
        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertFalse($r['success']);
        $this->assertSame('NOTHING_TO_CARRY', $r['code']);
        $this->assertContains('would not make a profit', $r['error']);
        $this->assertSame((int)$before['credits'], (int)$this->ship($id)['credits']);
        $this->assertSame((int)$before['turns'], (int)$this->ship($id)['turns'], 'no turns spent');
    }

    public function testSectorFightersStopTheRun(): void
    {
        $owner = $this->makePlayer('Owner', $this->strong(['sector' => 9]));
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:o, 4, 'F', 500)", ['o' => $owner]);
        $id = $this->trader();
        $routeId = $this->routes()->create($this->ship($id), 3, 5)['route_id'];
        $r = $this->routes()->run($id, $routeId, 3);
        $this->assertTrue($r['success'], 'the run started (cargo was bought)');
        $this->assertSame(0, $r['completed']);
        $this->assertTrue(in_array($r['stopped_because'], ['defences', 'destroyed'], true), 'stopped by the fighters: ' . $r['stopped_because']);
        $this->assertCount(1, $r['runs'], 'no further runs after a stop');
        $this->assertSame(4, (int)$this->ship($id)['sector'], 'stopped in the defended sector');
        $this->assertSame(0, (int)$this->route($id, $routeId)['times_run'], 'an unfinished run is not counted');
    }

    public function testRoutesBelongToTheirShip(): void
    {
        $a = $this->trader();
        $b = $this->trader();
        $routeId = $this->routes()->create($this->ship($a), 3, 5)['route_id'];
        $this->assertSame('NOT_FOUND', $this->routes()->run($b, $routeId, 1)['code'], 'cannot run another captain\'s route');
        $this->assertSame('NOT_FOUND', $this->routes()->delete($b, $routeId)['code'], 'or delete it');
        $this->assertCount(0, $this->routes()->listFor($this->ship($b)));
        $this->assertCount(1, $this->routes()->listFor($this->ship($a)));

        $this->assertSame('INVALID_RUNS', $this->routes()->run($a, $routeId, 0)['code']);
        $this->assertSame('INVALID_RUNS', $this->routes()->run($a, $routeId, $this->routes()->maxRunsPerRequest() + 1)['code']);
        $this->db()->execute('UPDATE ships SET sector = 8 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('NOT_AT_ENDPOINT', $this->routes()->run($a, $routeId, 1)['code']);

        $this->assertTrue($this->routes()->delete($a, $routeId)['success']);
        $this->assertCount(0, $this->routes()->listFor($this->ship($a)));
    }

    // ------------------------------------------------------------ planet ends

    private function planet(int $owner, int $sector, array $stock = []): int
    {
        $row = $this->db()->fetchOne(
            'INSERT INTO planets (planet_name, sector_id, owner, ore, organics, goods, energy, colonists)
             VALUES (:n, :s, :o, :ore, :org, :goods, :en, 0) RETURNING planet_id',
            ['n' => "Colony $sector", 's' => $sector, 'o' => $owner, 'ore' => $stock['ore'] ?? 0, 'org' => $stock['organics'] ?? 0,
             'goods' => $stock['goods'] ?? 0, 'en' => $stock['energy'] ?? 0]
        );
        return (int)$row['planet_id'];
    }

    private function planetRow(int $planetId): array
    {
        return $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :p', ['p' => $planetId]);
    }

    public function testCreateRefusesBadPlanetRoutes(): void
    {
        $id = $this->trader();
        $ship = $this->ship($id);
        $mine = $this->planet($id, 8);
        $other = $this->planet($this->trader(), 9);
        $sameSector = $this->planet($id, 5);

        $this->assertSame('NOT_OWNER', $this->routes()->create($ship, 0, 5, '', $other)['code']);
        $this->assertSame('NO_TRADING_PORT', $this->routes()->create($ship, 0, 0, '', $mine, $sameSector)['code'], 'two planets');
        $this->assertSame('SAME_SECTOR', $this->routes()->create($ship, 0, 5, '', $sameSector)['code'], 'planet beside the port');
        $this->assertSame('NO_TRADING_PORT', $this->routes()->create($ship, 0, 2, '', $mine)['code'], 'no port at the other end');

        $r = $this->routes()->create($ship, 0, 5, 'Colony run', $mine);
        $this->assertTrue($r['success'], 'planet -> port route');
        $this->assertSame('DUPLICATE_ROUTE', $this->routes()->create($ship, 5, 0, '', null, $mine)['code'], 'same ends reversed');
        $this->assertTrue($this->routes()->create($ship, 3, 5)['success'], 'the port-to-port route is a different route');

        $listed = array_column($this->routes()->listFor($ship), null, 'traderoute_id')[$r['route_id']];
        $this->assertSame($mine, (int)$listed['source_planet_id']);
        $this->assertSame('Colony 8', $listed['source_planet_name']);
        $this->assertSame('planet', $listed['source_type']);
    }

    public function testPlanetToPortSellsThePlanetsGoods(): void
    {
        $id = $this->trader(['sector' => 8]);
        $planetId = $this->planet($id, 8, ['ore' => 50, 'organics' => 20, 'goods' => 30, 'energy' => 10]);
        $routeId = $this->routes()->create($this->ship($id), 0, 5, '', $planetId)['route_id'];   // 5 is a goods port
        $before = $this->ship($id);

        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertTrue($r['success']);
        $this->assertSame(1, $r['completed']);
        $after = $this->ship($id);
        $this->assertSame(5, (int)$after['sector']);
        $planet = $this->planetRow($planetId);
        $this->assertSame(0, (int)$planet['ore'] + (int)$planet['organics'] + (int)$planet['energy'], 'loaded what the port buys');
        $this->assertSame(30, (int)$planet['goods'], 'a goods port does not buy goods, so they stay');
        $this->assertSame(0, (int)$after['ship_ore'] + (int)$after['ship_organics'] + (int)$after['ship_energy'], 'and sold it all');
        $this->assertGreaterThan(0, $r['profit']);
        $this->assertSame((int)$after['credits'] - (int)$before['credits'], $r['profit']);
        $actions = array_count_values(array_column($r['runs'][0]['trades'], 'action'));
        $this->assertSame(['load' => 3, 'sell' => 3], $actions);

        // Without supplying, the way back is empty; then the planet has nothing left the port buys.
        $back = $this->routes()->run($id, $routeId, 1);
        $this->assertSame(1, $back['completed'], 'flies back empty');
        $this->assertSame([], $back['runs'][0]['trades']);
        $this->assertSame(8, (int)$this->ship($id)['sector']);
        $this->assertSame('NOTHING_TO_CARRY', $this->routes()->run($id, $routeId, 1)['code']);
    }

    public function testPlanetLoadIsLimitedByHoldsBestPriceFirst(): void
    {
        $id = $this->trader(['sector' => 8]);
        $ship = $this->ship($id);
        $holds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
        $planetId = $this->planet($id, 8, ['ore' => $holds * 2, 'energy' => $holds * 2]);
        $routeId = $this->routes()->create($ship, 0, 5, '', $planetId)['route_id'];
        $r = $this->routes()->run($id, $routeId, 1);
        $loads = array_values(array_filter($r['runs'][0]['trades'], fn($t) => $t['action'] === 'load'));
        $this->assertCount(1, $loads, 'holds full after the first commodity');
        $this->assertSame('ore', $loads[0]['commodity'], 'ore sells for more than energy');
        $this->assertSame($holds, (int)$loads[0]['amount']);
        $this->assertSame($holds, (int)$this->planetRow($planetId)['ore']);
    }

    public function testSupplyRouteStocksThePlanet(): void
    {
        $id = $this->trader();   // at the ore port in sector 3
        $planetId = $this->planet($id, 6, ['goods' => 40]);
        $routeId = $this->routes()->create($this->ship($id), 3, 0, '', null, $planetId, true)['route_id'];

        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertSame(1, $r['completed']);
        $bought = (int)$r['runs'][0]['trades'][0]['amount'];
        $this->assertSame('buy', $r['runs'][0]['trades'][0]['action']);
        $this->assertGreaterThan(0, $bought);
        $this->assertLessThan(0, $r['profit'], 'stocking the planet costs credits');
        $this->assertSame($bought, (int)$this->planetRow($planetId)['ore'], 'unloaded the ore at the planet');
        $this->assertSame(0, (int)$this->ship($id)['ship_ore']);

        // Back: the planet's goods go to the ore port; its ore (the port's own product) stays.
        $r2 = $this->routes()->run($id, $routeId, 1);
        $this->assertSame(1, $r2['completed']);
        $this->assertSame(0, (int)$this->planetRow($planetId)['goods']);
        $this->assertSame($bought, (int)$this->planetRow($planetId)['ore']);
        $this->assertSame(3, (int)$this->ship($id)['sector']);
        $this->assertGreaterThan(0, $r2['profit']);
    }

    public function testLosingThePlanetStopsTheRoute(): void
    {
        $id = $this->trader(['sector' => 8]);
        $planetId = $this->planet($id, 8, ['ore' => 50]);
        $routeId = $this->routes()->create($this->ship($id), 0, 5, '', $planetId)['route_id'];
        $this->db()->execute('UPDATE planets SET owner = :o WHERE planet_id = :p', ['o' => $this->trader(), 'p' => $planetId]);
        $r = $this->routes()->run($id, $routeId, 1);
        $this->assertFalse($r['success']);
        $this->assertSame('PLANET_LOST', $r['code']);
        $this->assertSame(50, (int)$this->planetRow($planetId)['ore'], 'nothing taken');

        $this->db()->execute('DELETE FROM planets WHERE planet_id = :p', ['p' => $planetId]);
        $this->assertNull($this->routes()->find($id, $routeId), 'a destroyed planet takes its routes with it');
    }
    // ------------------------------------------------------------ team planets

    /** Owner and member in one team; returns [owner, member, team id]. */
    private function team(array $memberOver = []): array
    {
        $owner = $this->trader();
        $member = $this->trader($memberOver);
        $teams = new \BNT\Models\Team($this->db());
        $teamId = (int)$teams->create($owner, 'Route Guild ' . $owner);
        $teams->addMember($member, $teamId);
        return [$owner, $member, $teamId];
    }

    public function testTeamPlanetsMustBeSharedByTheirOwner(): void
    {
        [$owner, $member, $teamId] = $this->team(['sector' => 8]);
        $planetId = $this->planet($owner, 8, ['ore' => 50, 'organics' => 20]);
        $planets = new \BNT\Models\Planet($this->db());

        $this->assertSame('NOT_OWNER', $this->routes()->create($this->ship($member), 0, 5, '', $planetId)['code'], 'not shared yet');
        $this->assertSame([], $this->routes()->ownPlanets($this->ship($member)));
        $this->assertSame('NOT_OWNER', $planets->setShared($planetId, $member, true)['code'], 'only the owner shares it');
        $loner = $this->trader();
        $lonerPlanet = $this->planet($loner, 9);
        $this->assertSame('NOT_IN_TEAM', $planets->setShared($lonerPlanet, $loner, true)['code']);

        $r = $planets->setShared($planetId, $owner, true);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame($teamId, (int)$this->planetRow($planetId)['corp']);
        $listed = $this->routes()->ownPlanets($this->ship($member));
        $this->assertSame([$planetId], array_map('intval', array_column($listed, 'planet_id')));
        $this->assertTrue($listed[0]['shared']);
        $this->assertSame($this->ship($owner)['character_name'], $listed[0]['owner_name']);
        $this->assertFalse($this->routes()->ownPlanets($this->ship($owner))[0]['shared'], 'the owner sees it as their own');

        $create = $this->routes()->create($this->ship($member), 0, 5, 'Team run', $planetId);
        $this->assertTrue($create['success'], $create['error'] ?? '');
        $run = $this->routes()->run($member, $create['route_id'], 1);
        $this->assertSame(1, $run['completed']);
        $this->assertGreaterThan(0, $run['profit'], 'the member sells the planet\'s goods');
        $this->assertSame(0, (int)$this->planetRow($planetId)['ore']);

        $this->assertTrue($planets->setShared($planetId, $owner, false)['success']);
        $this->assertSame(0, (int)$this->planetRow($planetId)['corp']);
        $this->db()->execute('UPDATE ships SET sector = 8 WHERE ship_id = :id', ['id' => $member]);
        $this->db()->execute('UPDATE planets SET ore = 40 WHERE planet_id = :p', ['p' => $planetId]);
        $this->assertSame('PLANET_LOST', $this->routes()->run($member, $create['route_id'], 1)['code'], 'unsharing stops the route');
        $this->assertSame(40, (int)$this->planetRow($planetId)['ore'], 'nothing taken');
    }

    public function testSharingEndsWithTheTeamOrThePlanet(): void
    {
        [$owner, $member] = $this->team(['sector' => 8]);
        $planetId = $this->planet($owner, 8, ['ore' => 50]);
        $planets = new \BNT\Models\Planet($this->db());
        $planets->setShared($planetId, $owner, true);
        $routeId = $this->routes()->create($this->ship($member), 0, 5, '', $planetId)['route_id'];
        $teams = new \BNT\Models\Team($this->db());

        $teams->removeMember($member);
        $this->assertSame('PLANET_LOST', $this->routes()->run($member, $routeId, 1)['code'], 'a member who left loses access');
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = :id', ['t' => (int)$this->ship($owner)['team'], 'id' => $member]);
        $this->db()->execute('UPDATE ships SET team = 0 WHERE ship_id = :id', ['id' => $owner]);
        $this->assertSame('PLANET_LOST', $this->routes()->run($member, $routeId, 1)['code'], 'an owner who left takes the planet along');
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = :id', ['t' => (int)$this->ship($member)['team'], 'id' => $owner]);
        $this->assertSame(1, $this->routes()->run($member, $routeId, 1)['completed'], 'both back in the team');

        $planets->capture($planetId, $this->trader());
        $this->assertSame(0, (int)$this->planetRow($planetId)['corp'], 'capture ends sharing');

        self::$config['trade_routes']['team_planets'] = false;
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $other = $this->planet($owner, 9);
        $planets->setShared($other, $owner, true);
        $this->assertSame([], $this->routes()->ownPlanets($this->ship($member)), 'switched off');
        $this->assertSame('NOT_OWNER', $this->routes()->create($this->ship($member), 0, 5, '', $other)['code']);
        self::$config['trade_routes']['team_planets'] = true;
    }
}
