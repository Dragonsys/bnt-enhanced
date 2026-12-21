<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\SchedulerTasks;
use BNT\Services\TradeService;
use BNT\Services\UniverseGenerator;

/** Map layouts: the Concentric Rings universe (its Super-Port and rich core / poor rim) , The Gauntlet corridor and the Dead-End Tycoon clusters. */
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
        // Port chances of 100% in the inner ring and 0% on the rim, so the share of ports per ring is exact (with the
        // defaults, 70% vs 35% over 40 inner sectors, a random map now and then missed the margin).
        $saved = self::$config;
        self::$config['topology']['rings']['port_pct'] = [1 => 100, 2 => 57, 3 => 0];
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        try {
            $this->concentricRings();
        } finally {
            self::$config = $saved;
            self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        }
        $pct = self::$config['topology']['rings']['port_pct'];
        $this->assertTrue($pct[1] > $pct[3], 'by default ports are commoner in the core than on the rim');
    }

    private function concentricRings(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->gen()->create(400, 20, 'concentric_rings');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains(', Concentric Rings)', $r['message']);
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

        // Each ring gets its own port chance: every inner sector has a port, no rim sector does.
        $share = fn(int $t) => (float)$this->db()->fetchOne("SELECT AVG((port_type <> 'none')::int) AS p FROM universe WHERE ring_tier = :t", ['t' => $t])['p'];
        // (A few rim sectors may still get a port later, from features placed after the ring chances, such as starbases.)
        $this->assertTrue($share(1) >= 0.99 && $share(3) <= 0.1, sprintf('ports: inner %.2f, rim %.2f', $share(1), $share(3)));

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

    public function testTheGauntlet(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->gen()->create(400, 20, 'the_gauntlet');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains(', The Gauntlet)', $r['message']);
        $this->assertSame('the_gauntlet', $this->gen()->status()['layout']);

        // One corridor: every link joins sectors at most 3 ids apart, so there is no loop back from the far end.
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links WHERE ABS(link_start - link_dest) > 3'));
        $this->assertSame(400, $this->reachableFromOne());
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links l WHERE NOT EXISTS
            (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)'));

        // Sparse: under 2.2 links a sector; 10-15% of sectors have a bypass or are a spur.
        $avg = $this->count('SELECT COUNT(*) AS c FROM links') / 400;
        $this->assertTrue($avg < 2.2, "about 2 links a sector, got $avg");
        $extra = $this->count('SELECT COUNT(*) AS c FROM links WHERE link_dest - link_start IN (2, 3)');
        $this->assertTrue($extra >= 15 && $extra <= 60, "bypasses and spurs: $extra");
        $this->assertTrue($this->count('SELECT COUNT(*) AS c FROM universe u WHERE (SELECT COUNT(*) FROM links l WHERE l.link_start = u.sector_id) = 1') >= 2,
            'dead ends: the far end and the spurs');

        // Sector 1 is a starbase in Federation space; no ring tiers or Super-Port on this map.
        $one = $this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 1');
        $this->assertTrue((bool)$one['is_starbase']);
        $this->assertSame(2, (int)$one['zone_id']);
        $this->assertSame(0, $this->count("SELECT COUNT(*) AS c FROM universe WHERE ring_tier IS NOT NULL OR port_type = 'super'"));

        // The smallest universe is a plain chain.
        $this->assertTrue($this->gen()->reset('wipe_all', 10, 0, 'the_gauntlet')['success']);
        $this->assertSame(10, $this->reachableFromOne());
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links WHERE ABS(link_start - link_dest) > 3'));
    }

    private function reachingOne(): int
    {
        return $this->count('WITH RECURSIVE r(s) AS (SELECT 1 UNION SELECT l.link_start FROM links l JOIN r ON l.link_dest = r.s)
            SELECT COUNT(*) AS c FROM r');
    }

    public function testDeadEndTycoon(): void
    {
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $r = $this->gen()->create(400, 20, 'dead_end_tycoon');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains(', Dead-End Tycoon)', $r['message']);
        $this->assertSame('dead_end_tycoon', $this->gen()->status()['layout']);

        // No trap: every sector is reachable from sector 1, and every sector can get back to it.
        $this->assertSame(400, $this->reachableFromOne());
        $this->assertSame(400, $this->reachingOne());

        // Clusters of 10-15 consecutive ids (the last can take up to 9 left-over sectors, so 24 at most) are joined by
        // one-way exits (at least one out of each of the 26-40 clusters, at most two) and only one or two two-way wormholes.
        $oneWay = $this->count('SELECT COUNT(*) AS c FROM links l WHERE NOT EXISTS
            (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)');
        $this->assertTrue($oneWay >= 26 && $oneWay <= 80, "one-way exits: $oneWay");
        $longTwoWay = $this->count('SELECT COUNT(*) AS c FROM links l WHERE l.link_start < l.link_dest AND l.link_dest - l.link_start > 23
            AND EXISTS (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)');
        $this->assertTrue($longTwoWay <= 2, "two-way links between clusters are wormholes only: $longTwoWay");

        // Sector 1's cluster (ids 1 to 10-15) is Federation space, and nothing else is.
        $fed = array_map(fn($row) => (int)$row['sector_id'], $this->db()->fetchAll('SELECT sector_id FROM universe WHERE zone_id = 2 ORDER BY sector_id'));
        $this->assertTrue(count($fed) >= 10 && count($fed) <= 15, 'FedSpace size ' . count($fed));
        $this->assertSame(range(1, count($fed)), $fed);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT is_starbase FROM universe WHERE sector_id = 1')['is_starbase']);
        $this->assertSame(0, $this->count("SELECT COUNT(*) AS c FROM universe WHERE ring_tier IS NOT NULL OR port_type = 'super'"));

        // The faction zones exist even though clusters are small.
        $this->assertTrue($this->count('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 3') >= 20);

        // The smallest universe is a single cluster: no exits needed.
        $this->assertTrue($this->gen()->reset('wipe_all', 10, 0, 'dead_end_tycoon')['success']);
        $this->assertSame(10, $this->reachableFromOne());
        $this->assertSame(10, $this->reachingOne());
        $this->assertTrue($this->gen()->reset('wipe_all', 37, 0, 'dead_end_tycoon')['success']);
        $this->assertSame(37, $this->reachingOne());
    }

    public function testDeadEndClustersAreJoinedOnlyOneWay(): void
    {
        // Two one-way exits in opposite directions between the same two sectors would be a two-way link between
        // clusters, which only the wormholes may be (#252). Clusters of two sectors and no wormholes make such a pair
        // likely on every map, so a few maps would show it without the fix.
        $saved = self::$config;
        self::$config['topology']['dead_end'] = ['cluster_size' => [2, 2], 'inner_links' => [1, 1], 'exits' => [2, 2], 'wormholes' => [0, 0]];
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        try {
            $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
            $this->assertTrue($this->gen()->create(40, 0, 'dead_end_tycoon')['success']);
            for ($map = 1; $map <= 15; $map++) {
                $this->assertTrue($this->gen()->reset('wipe_all', 40, 0, 'dead_end_tycoon')['success']);
                $twoWay = $this->count('SELECT COUNT(*) AS c FROM links l WHERE (l.link_start - 1) / 2 <> (l.link_dest - 1) / 2
                    AND EXISTS (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)');
                $this->assertSame(0, $twoWay, "map $map: two-way links between clusters");
                $this->assertSame(40, $this->reachableFromOne(), "map $map: every sector reachable");
                $this->assertSame(40, $this->reachingOne(), "map $map: every sector gets back to sector 1");
            }
        } finally {
            self::$config = $saved;
            self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        }
    }

    public function testNoWarpEditorsOnTheGauntlet(): void
    {
        $this->makeUniverse(8);
        $devices = $this->svc('deviceService');
        $id = $this->makePlayer('Editor', ['sector' => 1, 'credits' => 10000000, 'dev_warpedit' => 2]);
        $this->assertNull($devices->unavailable('warp_editor'), 'standard map: sold as usual');
        $this->assertTrue($devices->catalogue($this->ship($id))['warp_editor']['can_buy']);

        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.layout', 'the_gauntlet', now())");
        $cat = $devices->catalogue($this->ship($id));
        $this->assertFalse($cat['warp_editor']['can_buy']);
        $this->assertContains('The Gauntlet', (string)$cat['warp_editor']['unavailable']);
        $this->assertTrue($cat['beacon']['can_buy'], 'other devices still sold');
        $this->assertSame('DEVICE_UNAVAILABLE', $devices->purchase($this->ship($id), 'warp_editor')['code']);
        $this->assertSame(2, (int)$this->ship($id)['dev_warpedit']);
        $this->db()->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('DEVICE_UNAVAILABLE', $devices->warpEdit($this->ship($id), 8, 'create', true)['code'], 'editors already carried cannot be used');
        $this->assertSame(2, (int)$this->ship($id)['dev_warpedit']);

        $cfg = self::$config;
        $cfg['topology']['gauntlet']['warp_editors'] = true;
        $this->assertNull((new \BNT\Services\DeviceService($this->db(), $this->svc('sectorRules'), $this->svc('sectorGraph'),
            $this->svc('tradeService'), $this->svc('textFilter'), $cfg))->unavailable('warp_editor'), 'the setting turns them back on');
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
