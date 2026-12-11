<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;
use BNT\Services\ShipClassCaps;

/** Per-class upgrade caps and the Phantom (stealth) and Seeker (detection) classes (GitHub issue #84). */
final class ShipClassesTest extends DbTestCase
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

    public function testEachClassHasItsOwnCapsAndAdminsCanChangeThem(): void
    {
        $this->assertSame(6, count(ShipType::TYPES));
        $this->assertSame([35, 50, 50], [ShipType::cap('scout', 'hull'), ShipType::cap('scout', 'engines'), ShipType::cap('scout', 'cloak')]);
        $this->assertSame(45, ShipType::cap('balanced', 'beams'));
        $this->assertSame(50, ShipType::cap('warship', 'beams'));
        $this->assertSame(50, ShipType::cap('phantom', 'cloak'));
        $this->assertSame(50, ShipType::cap('seeker', 'sensors'));
        $this->assertSame(45, ShipType::cap('nonsense', 'hull'), 'unknown types count as Balanced');
        $config = ['ship_types' => ['caps' => ['scout' => ['hull' => 40, 'armor' => 99]]]];
        $this->assertSame([40, 50, 50], [ShipType::cap('scout', 'hull', $config), ShipType::cap('scout', 'armor', $config),
            ShipType::cap('scout', 'engines', $config)], 'overrides, never above the ceiling of 50');
        foreach (ShipType::TYPES as $type) {
            $start = ShipType::getStartingBonuses($type);
            $cargo = $start['ship_ore'] + $start['ship_organics'] + $start['ship_goods'] + $start['ship_energy'];
            $this->assertTrue($cargo <= ShipType::getCargoCapacity($type, 100), "$type starting cargo fits");
        }
    }

    public function testBuyingStopsAtTheClassCap(): void
    {
        $id = $this->makePlayer('Scouty', ['sector' => 1, 'credits' => 9_000_000_000_000, 'hull' => 33, 'ship_type' => 'scout']);
        $r = $this->svc('tradeService')->buyUpgrade($this->ship($id), 'hull', false, 3);
        $this->assertSame(['MAX_LEVEL', 35], [$r['code'] ?? null, $r['details']['max_level'] ?? null], json_encode($r));
        $this->assertContains('maximum 35 for a Scout', $r['error']);
        $info = (new Upgrade($this->db()))->getUpgradeInfo($this->ship($id), self::$config);
        $this->assertSame([35, 2], [$info['hull']['max_level'], $info['hull']['affordable_levels']]);
        $this->assertSame(50, $info['engines']['max_level']);
    }

    public function testShipsAboveTheirCapAreSoldBackAtHalfPrice(): void
    {
        $id = $this->makePlayer('Bulky', ['credits' => 1000, 'hull' => 48, 'beams' => 44, 'ship_type' => 'balanced']);
        $npc = $this->makePlayer('Drone', ['is_npc' => true, 'hull' => 48, 'ship_type' => 'balanced']);
        $plan = ShipClassCaps::plan($this->ship($id), null, self::$config);
        $this->assertSame(['hull' => ['name' => 'Hull', 'from' => 48, 'to' => 45]], $plan['levels']);
        $this->assertSame(Upgrade::downgradeLevelsRefund(48, 3, self::$config), $plan['refund']);
        $this->assertSame('Hull 48 -> 45', ShipClassCaps::describe($plan));

        $this->assertSame(1, $this->svc('shipClassCaps')->trimAll());
        $this->assertSame([45, 44, 1000 + $plan['refund']], [(int)$this->ship($id)['hull'], (int)$this->ship($id)['beams'], (int)$this->ship($id)['credits']]);
        $this->assertSame(48, (int)$this->ship($npc)['hull'], 'NPCs are left alone');
        $this->assertSame(0, $this->svc('shipClassCaps')->trimAll(), 'nothing left to trim');
    }

    public function testARefitSellsBackLevelsAboveTheNewClassCaps(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Brawler', ['sector' => 1, 'credits' => 100000000, 'ship_type' => 'warship', 'beams' => 50, 'hull' => 20,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $trade = $this->svc('tradeService');
        $o = $trade->refitOptions($this->ship($a))['options']['phantom'];
        $this->assertSame(['beams' => ['name' => 'Beam Weapons', 'from' => 50, 'to' => 35]], $o['trim']['levels']);
        $this->assertSame(5, $o['cloak_bonus']);
        $before = (int)$this->ship($a)['credits'];
        $r = $trade->refit($this->ship($a), 'phantom');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('sold back for', $r['message']);
        $after = $this->ship($a);
        $this->assertSame(['phantom', 35], [(string)$after['ship_type'], (int)$after['beams']]);
        $this->assertSame($before - $o['cost'] + $o['trim']['refund'], (int)$after['credits']);
    }

    public function testPhantomsHideAndSeekersSee(): void
    {
        $this->assertSame(8, ShipType::effectiveCloak(['ship_type' => 'phantom', 'cloak' => 3]));
        $this->assertSame(3, ShipType::effectiveCloak(['ship_type' => 'seeker', 'cloak' => 3]));
        $this->assertSame(7, ShipType::effectiveSensors(['ship_type' => 'seeker', 'sensors' => 2]));
        $this->assertSame(2, ShipType::effectiveSensors(['ship_type' => 'scout', 'sensors' => 2]));

        // Long-range scan: a Phantom with cloak 3 is hidden from sensors 6, seen by a Seeker with sensors 3 (3 + 5 = 8).
        $this->makeUniverse(8);
        $this->makePlayer('Ghost', ['sector' => 5, 'ship_type' => 'phantom', 'cloak' => 3]);
        $watcher = $this->makePlayer('Watcher', ['sector' => 4, 'sensors' => 6, 'turns' => 10]);
        $seeker = $this->makePlayer('Finder', ['sector' => 4, 'sensors' => 3, 'turns' => 10, 'ship_type' => 'seeker']);
        $nav = $this->svc('navigationService');
        $ships = fn(int $id) => array_column($nav->longRangeScan($this->ship($id))['sectors'], 'ships', 'sector_id')[5] ?? null;
        $this->assertSame(0, $ships($watcher), 'cloak 3 + 5 = 8 beats sensors 6');
        $this->assertSame(1, $ships($seeker), 'sensors 3 + 5 = 8 sees cloak 8');
    }

    public function testTheAdminEditorUsesTheClassCaps(): void
    {
        $id = $this->makePlayer('Edited', ['ship_type' => 'scout']);
        $r = (new \BNT\Services\ShipEditor($this->db(), self::$config))->apply($id, ['hull' => '40']);
        $this->assertFalse($r['success']);
        $this->assertTrue((new \BNT\Services\ShipEditor($this->db(), self::$config))->apply($id, ['hull' => '40', 'ship_type' => 'merchant'])['success'], 'a Merchant may have hull 40');
    }
}
