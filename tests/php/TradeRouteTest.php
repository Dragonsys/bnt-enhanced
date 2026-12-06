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
}
