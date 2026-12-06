<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\DeviceService;

/**
 * Special devices: buying at a starbase, space beacons, warp editors, the fuel scoop and the long-range ship detector.
 *
 * Universe: linear 1..12; sector 1 is the starbase (Federation), sector 2 is Federation, 3..12 are open space.
 */
class SpecialDevicesTest extends DbTestCase
{
    private function devices(): DeviceService
    {
        return $this->svc('deviceService');
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function pilot(array $over = []): int
    {
        static $n = 0;
        $n++;
        return $this->makePlayer("Pilot $n", $over + ['credits' => 50000000, 'turns' => 100,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
    }

    private function linked(int $a, int $b): bool
    {
        return (bool)$this->db()->fetchOne('SELECT 1 FROM links WHERE link_start = :a AND link_dest = :b', ['a' => $a, 'b' => $b]);
    }

    public function testPurchaseOnlyAtAStarbaseAndWithinLimits(): void
    {
        $away = $this->ship($this->pilot(['sector' => 5]));
        $this->assertSame('NOT_STARBASE', $this->devices()->purchase($away, 'escape_pod')['code']);

        $id = $this->pilot(['sector' => 1]);
        $ship = $this->ship($id);
        $this->assertSame('INVALID_DEVICE', $this->devices()->purchase($ship, 'cloaking_field')['code']);

        $price = $this->devices()->priceFor('escape_pod', $ship);
        $r = $this->devices()->purchase($ship, 'escape_pod');
        $this->assertTrue($r['success'], 'escape pod bought');
        $after = $this->ship($id);
        $this->assertTrue((bool)$after['dev_escapepod']);
        $this->assertSame((int)$ship['credits'] - $price, (int)$after['credits'], 'charged the listed price');
        $this->assertSame('ALREADY_OWNED', $this->devices()->purchase($after, 'escape_pod')['code']);

        foreach (['fuel_scoop' => 'dev_fuelscoop', 'lssd' => 'dev_lssd'] as $device => $col) {
            $this->assertTrue($this->devices()->purchase($this->ship($id), $device)['success'], "$device bought");
            $this->assertTrue((bool)$this->ship($id)[$col]);
        }

        $this->assertTrue($this->devices()->purchase($this->ship($id), 'beacon')['success']);
        $this->assertTrue($this->devices()->purchase($this->ship($id), 'warp_editor')['success']);
        $this->assertSame(1, (int)$this->ship($id)['dev_beacon']);
        $this->assertSame(1, (int)$this->ship($id)['dev_warpedit']);

        $max = $this->devices()->maxOf('beacon');
        $this->db()->execute('UPDATE ships SET dev_beacon = :n WHERE ship_id = :id', ['n' => $max, 'id' => $id]);
        $this->assertSame('DEVICE_LIMIT', $this->devices()->purchase($this->ship($id), 'beacon')['code']);

        $poor = $this->ship($this->pilot(['sector' => 1, 'credits' => 10]));
        $this->assertSame('INSUFFICIENT_CREDITS', $this->devices()->purchase($poor, 'warp_editor')['code']);
        $this->assertSame(0, (int)$this->ship((int)$poor['ship_id'])['dev_warpedit']);

        $catalogue = $this->devices()->catalogue($this->ship($id));
        $this->assertCount(count(DeviceService::DEVICES), $catalogue);
        $this->assertFalse($catalogue['lssd']['can_buy'], 'owned flag device cannot be bought again');
        $this->assertFalse($catalogue['beacon']['can_buy'], 'full beacon stock');
        $this->assertTrue($catalogue['warp_editor']['can_buy']);
    }

    public function testBeaconSetsTheSectorMessageAndUsesOneBeacon(): void
    {
        $id = $this->pilot(['sector' => 5, 'dev_beacon' => 1]);
        $ship = $this->ship($id);
        $this->assertSame('INVALID_TEXT', $this->devices()->setBeacon($ship, '   ')['code']);
        $this->assertSame('INVALID_TEXT', $this->devices()->setBeacon($ship, str_repeat('x', $this->devices()->beaconMaxLength() + 1))['code']);

        $r = $this->devices()->setBeacon($ship, "  Danger: mines ahead\n");
        $this->assertTrue($r['success']);
        $this->assertSame('Danger: mines ahead', $this->db()->fetchOne('SELECT beacon FROM universe WHERE sector_id = 5')['beacon']);
        $this->assertSame(0, (int)$this->ship($id)['dev_beacon']);
        $this->assertSame('NO_DEVICE', $this->devices()->setBeacon($this->ship($id), 'again')['code']);

        foreach ([1, 2] as $protected) {   // starbase and Federation space
            $fed = $this->ship($this->pilot(['sector' => $protected, 'dev_beacon' => 1]));
            $this->assertSame('RESTRICTED_SECTOR', $this->devices()->setBeacon($fed, 'hello')['code'], "sector $protected");
        }
    }

    public function testWarpEditorCreatesAndDestroysLinks(): void
    {
        $id = $this->pilot(['sector' => 5, 'dev_warpedit' => 5]);
        $dev = $this->devices();

        $r = $dev->warpEdit($this->ship($id), 9, 'create', true);
        $this->assertTrue($r['success'], 'link created');
        $this->assertTrue($this->linked(5, 9) && $this->linked(9, 5), 'both ways');
        $this->assertSame([5, 9], $this->svc('sectorGraph')->path(5, 9, 10), 'path finding sees the new link');
        $this->assertSame(4, (int)$this->ship($id)['dev_warpedit']);

        $this->assertSame('ALREADY_LINKED', $dev->warpEdit($this->ship($id), 6, 'create', true)['code']);
        $this->assertSame('RESTRICTED_SECTOR', $dev->warpEdit($this->ship($id), 2, 'create', false)['code'], 'Federation target');
        $this->assertSame('RESTRICTED_SECTOR', $dev->warpEdit($this->ship($id), 1, 'create', false)['code'], 'starbase target');
        $this->assertSame('NOT_FOUND', $dev->warpEdit($this->ship($id), 999, 'create', false)['code']);
        $this->assertSame('INVALID_SECTOR', $dev->warpEdit($this->ship($id), 5, 'create', false)['code']);
        $this->assertSame('NOT_LINKED', $dev->warpEdit($this->ship($id), 11, 'destroy', false)['code']);
        $this->assertSame(4, (int)$this->ship($id)['dev_warpedit'], 'failed edits use no device');

        $r = $dev->warpEdit($this->ship($id), 9, 'destroy', false);
        $this->assertTrue($r['success'], 'one-way destroy');
        $this->assertFalse($this->linked(5, 9));
        $this->assertTrue($this->linked(9, 5), 'link back kept');
        $this->assertSame(3, (int)$this->ship($id)['dev_warpedit']);

        // A dead end keeps its only way out.
        $end = $this->ship($this->pilot(['sector' => 12, 'dev_warpedit' => 1]));
        $this->assertSame('LAST_LINK', $dev->warpEdit($end, 11, 'destroy', true)['code']);

        // Link limit.
        $saved = $this->svcConfigMaxLinks(2);
        try {
            $this->assertSame('TOO_MANY_LINKS', $dev->warpEdit($this->ship($id), 10, 'create', false)['code']);
        } finally {
            $this->svcConfigMaxLinks($saved);
        }

        $none = $this->ship($this->pilot(['sector' => 7]));
        $this->assertSame('NO_DEVICE', $dev->warpEdit($none, 10, 'create', false)['code']);
    }

    /** Swap game.max_links in the service's config; returns the old value. */
    private function svcConfigMaxLinks(int $n): int
    {
        $prop = new \ReflectionProperty(DeviceService::class, 'config');
        $config = $prop->getValue($this->devices());
        $old = (int)($config['game']['max_links'] ?? 10);
        $config['game']['max_links'] = $n;
        $prop->setValue($this->devices(), $config);
        return $old;
    }

    public function testFuelScoopGathersEnergyOnEachJump(): void
    {
        $gain = (int)self::$config['devices']['fuel_scoop_energy'];
        $id = $this->pilot(['sector' => 5, 'dev_fuelscoop' => true]);
        $r = $this->svc('movementService')->move($this->ship($id), 6);
        $this->assertTrue($r['success']);
        $this->assertSame($gain, $r['fuel_scooped']);
        $this->assertSame($gain, (int)$this->ship($id)['ship_energy']);

        $plain = $this->pilot(['sector' => 5]);
        $r = $this->svc('movementService')->move($this->ship($plain), 6);
        $this->assertSame(0, $r['fuel_scooped']);
        $this->assertSame(0, (int)$this->ship($plain)['ship_energy']);

        // Limited by free holds.
        $full = $this->pilot(['sector' => 5, 'dev_fuelscoop' => true, 'hull' => 0]);
        $holds = \BNT\Services\TradeService::holds(0, (string)$this->ship($full)['ship_type']);
        $this->db()->execute('UPDATE ships SET ship_ore = :n WHERE ship_id = :id', ['n' => $holds - 7, 'id' => $full]);
        $r = $this->svc('movementService')->move($this->ship($full), 6);
        $this->assertSame(min(7, $gain), $r['fuel_scooped']);

        // Autopilot trips can opt out (trade routes do, so the scoop does not fill their holds).
        $route = $this->pilot(['sector' => 5, 'dev_fuelscoop' => true]);
        $trip = $this->svc('movementService')->goTo($this->ship($route), 8, 10, false);
        $this->assertSame(8, (int)$trip['ship']['sector']);
        $this->assertSame(0, (int)$this->ship($route)['ship_energy']);
    }

    public function testLongRangeShipDetectorShowsTheLastOtherShip(): void
    {
        $watcher = $this->pilot(['sector' => 5, 'dev_lssd' => true]);
        $first = $this->pilot(['sector' => 6, 'character_name' => 'First Visitor']);
        $second = $this->pilot(['sector' => 6, 'character_name' => 'Second Visitor']);
        $move = $this->svc('movementService');
        $move->move($this->ship($first), 7);
        $this->db()->execute("UPDATE movement_log SET time = NOW() - INTERVAL '1 hour'");
        $move->move($this->ship($second), 7);
        $move->move($this->ship($watcher), 4);   // the watcher's own moves are ignored

        $seen = $this->devices()->lastShipsSeen($this->ship($watcher), [4, 7, 9]);
        $this->assertSame('Second Visitor', $seen[7]['character_name'] ?? null);
        $this->assertFalse(isset($seen[4]), 'own movement not reported');
        $this->assertFalse(isset($seen[9]), 'nobody went to 9');

        $blind = $this->pilot(['sector' => 5]);
        $this->assertSame([], $this->devices()->lastShipsSeen($this->ship($blind), [7]));
    }
}
