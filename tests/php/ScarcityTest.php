<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\QuickTradeService;
use BNT\Services\TradeService;
use BNT\Services\UniverseModifiers;

/** The Scarcity modifier (GitHub issue #76): per-port trade limits drawn by zone, slower restocking. */
class ScarcityTest extends DbTestCase
{
    private function rebuild(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    public function testSettingsAreChecked(): void
    {
        $m = UniverseModifiers::normalise(['scarcity' => '1'], self::$config)['modifiers'];
        $this->assertSame(['quota_min' => 200000, 'quota_max' => 800000, 'restock_percent' => 50], $m['scarcity']);
        $bad = UniverseModifiers::normalise(['scarcity' => '1', 'scarcity_quota_min' => 900000, 'scarcity_quota_max' => 1000], self::$config);
        $this->assertSame('INVALID_MODIFIER', $bad['code']);
        $this->assertSame('INVALID_MODIFIER', UniverseModifiers::normalise(['scarcity' => '1', 'scarcity_restock_percent' => 150], self::$config)['code']);
        $this->assertContains('Scarcity (port trade limits 200,000-800,000 units by zone; restock 50%)', UniverseModifiers::describe($m));
    }

    public function testEachPortDrawsALimitWeightedByItsZone(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->svc('universeGenerator')->create(300, 10, 'random_web',
            ['scarcity' => '1', 'scarcity_quota_min' => 1000, 'scarcity_quota_max' => 2000]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $rows = $this->db()->fetchAll("SELECT zone_id, port_type, trade_quota, trade_used FROM universe");
        $weights = [1 => 1.0, 2 => 0.5, 3 => 0.75, 4 => 1.5];
        $ports = 0;
        $distinct = [];
        foreach ($rows as $row) {
            $trading = in_array($row['port_type'], ['ore', 'organics', 'goods', 'energy', 'super'], true);
            if (!$trading) {
                $this->assertSame(null, $row['trade_quota'], 'no limit without a trading port');
                continue;
            }
            $ports++;
            $w = $weights[(int)$row['zone_id']] ?? 1.0;
            $q = (int)$row['trade_quota'];
            $this->assertTrue($q >= (int)round(1000 * $w) && $q <= (int)round(2000 * $w),
                "zone {$row['zone_id']} limit $q outside " . (1000 * $w) . '-' . (2000 * $w));
            $this->assertSame(0, (int)$row['trade_used']);
            $distinct[$q] = true;
        }
        $this->assertTrue($ports > 10 && count($distinct) > 5, 'each port draws its own limit');

        // The next universe without Scarcity has no limits.
        $r = $this->svc('universeGenerator')->reset('keep_players', 60, 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE trade_quota IS NOT NULL')['c']);
    }

    public function testRestockingSlowsDown(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertTrue($this->svc('universeGenerator')->create(30, 5, 'random_web', ['scarcity' => '1', 'scarcity_restock_percent' => 25])['success']);
        $this->rebuild();
        $base = (float)self::$config['trading']['ore']['regeneration_rate'];
        $this->assertTrue(abs(self::$svc['config']['trading']['ore']['regeneration_rate'] - $base * 0.25) < 1e-12);
        $this->assertTrue($this->svc('universeGenerator')->reset('keep_players', 30, 5)['success']);
        $this->rebuild();
        $this->assertTrue(abs(self::$svc['config']['trading']['ore']['regeneration_rate'] - $base) < 1e-12, 'normal again without Scarcity');
    }

    public function testBuyingAndSellingBothUseTheLimit(): void
    {
        $this->makeUniverse(8);
        $this->db()->execute('UPDATE universe SET trade_quota = 300, trade_used = 0 WHERE sector_id = 3');
        $a = $this->makePlayer('Trader', ['sector' => 3, 'hull' => 5, 'credits' => 1000000, 'ship_organics' => 200, 'ship_ore' => 0]);
        $t = $this->svc('tradeService');
        $this->assertTrue($t->trade($a, 'organics', 'sell', 200)['success']);
        $this->assertTrue($t->trade($a, 'ore', 'buy', 60)['success']);
        $this->assertSame(260, (int)$this->db()->fetchOne('SELECT trade_used FROM universe WHERE sector_id = 3')['trade_used']);
        $r = $t->trade($a, 'ore', 'buy', 41);
        $this->assertSame('PORT_QUOTA', $r['code']);
        $this->assertSame('This port can trade only 40 more units this round', $r['error']);
        $this->assertTrue($t->trade($a, 'ore', 'buy', 40)['success']);
        $this->assertSame('This port has reached its trade limit for this round', $t->trade($a, 'ore', 'sell', 1)['error']);
        // Other ports are not affected.
        $this->db()->execute('UPDATE ships SET sector = 4 WHERE ship_id = :id', ['id' => $a]);
        $this->assertTrue($t->trade($a, 'ore', 'sell', 100)['success']);
    }

    public function testRefillRoutesAndNpcsStayWithinTheLimit(): void
    {
        $this->makeUniverse(8);
        $this->db()->execute('UPDATE universe SET trade_quota = 150, trade_used = 0 WHERE sector_id = 3');
        $a = $this->makePlayer('Trader', ['sector' => 3, 'hull' => 5, 'credits' => 1000000, 'ship_organics' => 100, 'ship_goods' => 0, 'ship_ore' => 0]);
        $ship = $this->ship($a);
        $plan = $this->svc('quickTradeService')->plan($ship, QuickTradeService::defaultKeep($ship));
        $this->assertSame([100, 50, 'quota', 150], [$plan['sell'][0]['amount'], $plan['buy']['amount'], $plan['buy_limited_by'], $plan['quota_left']]);
        $this->assertTrue($this->svc('quickTradeService')->execute($a, QuickTradeService::defaultKeep($ship))['success']);
        $this->assertSame(0, TradeService::quotaLeft($this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 3')));

        // The NPC trade finder skips a port that cannot trade any more.
        $this->db()->execute('INSERT INTO ship_known_ports (ship_id, sector_id) VALUES (:a, 3), (:a2, 4), (:a3, 5) ON CONFLICT DO NOTHING', ['a' => $a, 'a2' => $a, 'a3' => $a]);
        $found = $this->svc('agentService')->findTrades($this->ship($a), 5);
        foreach ($found['trades'] as $tr) {
            $this->assertTrue($tr['buy_sector'] !== 3 && $tr['sell_sector'] !== 3, 'sector 3 is used up');
        }

        // A trade route buys only what the port can still trade.
        $this->db()->execute('UPDATE universe SET trade_quota = 25, trade_used = 0 WHERE sector_id = 4');
        $this->db()->execute('UPDATE universe SET trade_quota = NULL, port_organics = 0 WHERE sector_id = 3');
        $this->db()->execute('UPDATE ships SET sector = 4, ship_ore = 0, ship_organics = 0, turns = 100 WHERE ship_id = :id', ['id' => $a]);
        $routes = $this->svc('tradeRouteService');
        $made = $routes->create($this->ship($a), 4, 3);
        $this->assertTrue($made['success'], $made['error'] ?? '');
        $run = $routes->run($a, (int)$made['route_id'], 1);
        $buys = array_values(array_filter($run['runs'][0]['trades'] ?? $run['trades'] ?? [], fn($t) => $t['action'] === 'buy'));
        $this->assertSame(25, $buys[0]['amount'] ?? null, json_encode($run));
    }
}
