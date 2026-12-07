<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\SchedulerTasks;
use BNT\Services\TradeService;
use BNT\Services\UniverseGenerator;

/** Map layouts: the Concentric Rings universe, its Super-Port and its rich core / poor rim. */
final class TopologyTest extends DbTestCase
{
    private function gen(): UniverseGenerator
    {
        return $this->svc('universeGenerator');
    }

    private function count(string $sql, array $p = []): int
    {
        return (int)$this->db()->fetchOne($sql, $p)['c'];
    }

    private function reachableFromOne(): int
    {
        return $this->count('WITH RECURSIVE r(s) AS (SELECT 1 UNION SELECT l.link_dest FROM links l JOIN r ON l.link_start = r.s)
            SELECT COUNT(*) AS c FROM r');
    }

    public function testConcentricRings(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->gen()->create(400, 20, 'concentric_rings');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('(Concentric Rings)', $r['message']);
        $this->assertSame('concentric_rings', $this->gen()->status()['layout']);

        // Rings by sector id: 1 core, 10% inner, 30% mid, the rest on the rim.
        $tiers = array_column($this->db()->fetchAll('SELECT ring_tier, COUNT(*) AS c FROM universe GROUP BY 1 ORDER BY 1'), 'c', 'ring_tier');
        $this->assertSame([0 => 1, 1 => 40, 2 => 120, 3 => 239], array_map('intval', $tiers));
        $this->assertSame(1, $this->count('SELECT ring_tier AS c FROM universe WHERE sector_id = 41'));
        $this->assertSame(2, $this->count('SELECT ring_tier AS c FROM universe WHERE sector_id = 42'));

        // Every sector reachable from sector 1, and back (every link is two-way).
        $this->assertSame(400, $this->reachableFromOne());
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links l WHERE NOT EXISTS
            (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)'));

        // A dense core and a sparse rim.
        $degree = fn(int $t) => (float)$this->db()->fetchOne('SELECT AVG((SELECT COUNT(*) FROM links l WHERE l.link_start = u.sector_id)) AS d
            FROM universe u WHERE ring_tier = :t', ['t' => $t])['d'];
        $this->assertTrue($degree(1) >= 4.0 && $degree(1) <= 7.0, 'inner ring: about 4-6 links, got ' . $degree(1));
        $this->assertTrue($degree(3) < 2.6, 'outer rim: about 2 links, got ' . $degree(3));
        $one = $this->count('SELECT COUNT(*) AS c FROM links WHERE link_start = 1');
        $this->assertTrue($one >= 6 && $one <= 8, "sector 1 links to 6-8 inner sectors, got $one");
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links l JOIN universe u ON u.sector_id = l.link_dest WHERE l.link_start = 1 AND u.ring_tier <> 1'));

        // Ports are commoner in the core than on the rim.
        $share = fn(int $t) => (float)$this->db()->fetchOne("SELECT AVG((port_type <> 'none')::int) AS p FROM universe WHERE ring_tier = :t", ['t' => $t])['p'];
        $this->assertTrue($share(1) > $share(3) + 0.15, sprintf('ports: inner %.2f, rim %.2f', $share(1), $share(3)));

        // Sector 1: the Super-Port, a full starbase in Federation space.
        $one = $this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 1');
        $this->assertSame('super', $one['port_type']);
        $this->assertTrue((bool)$one['is_starbase']);
        $this->assertSame(2, (int)$one['zone_id']);
        foreach (TradeService::COMMODITIES as $c) {
            $this->assertSame((int)self::$config['trading'][$c]['limit'], (int)$one["port_$c"], "$c full");
        }
        $this->assertNotNull($this->db()->fetchOne('SELECT x FROM universe WHERE sector_id = 400 AND x IS NOT NULL') ?: null, 'placed in space');
    }

    public function testLayoutIsCheckedAndResetCanSwitchIt(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertSame('INVALID_LAYOUT', $this->gen()->create(50, 5, 'spiral')['code']);
        $this->assertTrue($this->gen()->create(50, 5)['success']);
        $this->assertSame('random_web', $this->gen()->status()['layout']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM universe WHERE ring_tier IS NOT NULL'));
        $this->assertSame(0, $this->count("SELECT COUNT(*) AS c FROM universe WHERE port_type = 'super'"));

        $this->assertTrue($this->gen()->reset('keep_players', 60, 5, 'concentric_rings')['success']);
        $this->assertSame('concentric_rings', $this->gen()->status()['layout']);
        $this->assertSame(60, $this->reachableFromOne());
        $this->assertSame(1, $this->count("SELECT COUNT(*) AS c FROM universe WHERE port_type = 'super'"));

        $this->assertSame('INVALID_LAYOUT', $this->gen()->reset('keep_players', 60, 5, 'spiral')['code']);
        $this->assertTrue($this->gen()->reset('wipe_all', 40, 5)['success']);
        $this->assertSame('random_web', $this->gen()->status()['layout']);
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM universe WHERE ring_tier IS NOT NULL'));

        // The smallest universe still has every ring.
        $this->assertTrue($this->gen()->reset('wipe_all', 10, 0, 'concentric_rings')['success']);
        $this->assertSame(4, $this->count('SELECT COUNT(DISTINCT ring_tier) AS c FROM universe'));
        $this->assertSame(10, $this->reachableFromOne());
    }

    public function testSuperPortSellsEverythingAndBuysNothing(): void
    {
        $this->makeUniverse(5);
        $this->db()->execute("UPDATE universe SET port_type = 'super', ring_tier = 0, port_ore = 100000, port_organics = 100000,
            port_goods = 100000, port_energy = 200000 WHERE sector_id = 1");
        $id = $this->makePlayer('Shopper', ['sector' => 1, 'credits' => 1000000, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $trade = $this->svc('tradeService');
        $prices = $trade->prices($this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 1'));
        foreach (TradeService::COMMODITIES as $c) {
            $this->assertTrue($prices[$c]['canSell'], "sells $c");
            $this->assertFalse($prices[$c]['canBuy'], "does not buy $c");
            $this->assertSame((int)self::$config['trading'][$c]['price'], $prices[$c]['buy'], "$c at the lowest price (full stock)");
        }
        $r = $trade->trade($id, 'goods', 'buy', 100);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(100, (int)$this->ship($id)['ship_goods']);
        $this->assertFalse($trade->trade($id, 'goods', 'sell', 50)['success'], 'no selling back at the same port');
    }

    public function testPortsRestockByRing(): void
    {
        $this->makeUniverse(8);
        // Sector 1 the Super-Port; ore ports in the inner ring (3), on the rim (7) and in a standard map (no ring, 11-style).
        $this->db()->execute("UPDATE universe SET port_type = 'super', ring_tier = 0, port_ore = 0, port_organics = 0, port_goods = 0, port_energy = 0 WHERE sector_id = 1");
        $this->db()->execute("UPDATE universe SET port_type = 'ore', port_ore = 0, ring_tier = CASE sector_id WHEN 3 THEN 1 WHEN 7 THEN 3 END WHERE sector_id IN (3, 7, 8)");
        (new SchedulerTasks($this->db(), self::$config))->portProduction();
        $ore = fn(int $s) => (int)$this->db()->fetchOne('SELECT port_ore FROM universe WHERE sector_id = :s', ['s' => $s])['port_ore'];
        $limit = (int)self::$config['trading']['ore']['limit'];
        $rate = (float)self::$config['trading']['ore']['regeneration_rate'];
        $this->assertSame($limit, $ore(1), 'Super-Port refills at once');
        $this->assertSame((int)self::$config['trading']['energy']['limit'], (int)$this->db()->fetchOne('SELECT port_energy FROM universe WHERE sector_id = 1')['port_energy']);
        $this->assertSame((int)ceil($limit * $rate), $ore(8), 'standard map: the usual rate');
        $this->assertSame((int)ceil($limit * $rate * 1.5), $ore(3), 'inner ring: faster');
        $this->assertSame((int)ceil($limit * $rate * 0.5), $ore(7), 'outer rim: slower');
    }
}
