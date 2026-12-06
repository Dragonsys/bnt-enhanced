<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipType;
use BNT\Services\NavigationService;

/** Navigation computer (plot a course, fly it) and the long-range scanner (NavigationService). */
class NavigationTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        self::$config['navigation'] = ['max_hops' => 20, 'lrscan_enabled' => true, 'lrscan_turns' => 1, 'lrscan_range' => 2,
            'lrscan_sensors_per_jump' => 10, 'lrscan_max_range' => 4, 'lrscan_max_sectors' => 150];
        $this->rewire();
        $this->makeUniverse(12); // a line: 1 - 2 - ... - 12
    }

    private function rewire(): void
    {
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function nav(): NavigationService
    {
        return $this->svc('navigationService');
    }

    public function testPlotPricesTheShortestRoute(): void
    {
        $id = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 100]);
        $per = ShipType::getTurnCost((string)$this->ship($id)['ship_type']);
        $p = $this->nav()->plot($this->ship($id), 9);
        $this->assertTrue($p['success'], $p['error'] ?? '');
        $this->assertSame([5, 6, 7, 8, 9], array_column($p['path'], 'sector_id'));
        $this->assertSame(4, $p['hops']);
        $this->assertSame(4 * $per, $p['turns_needed']);
        $this->assertTrue($p['enough_turns']);
        $this->assertSame('ore', $p['path'][2]['port_type']);
        $this->assertSame(5, (int)$this->ship($id)['sector'], 'plotting moves nothing');
        $this->assertSame(100, (int)$this->ship($id)['turns']);

        $back = $this->nav()->plot($this->ship($id), 1);
        $this->assertTrue($back['path'][4]['starbase']);
        $this->assertTrue($back['path'][4]['federation']);
        $this->assertSame(0, $this->nav()->plot($this->ship($id), 5)['hops']);
        $this->assertSame('SECTOR_NOT_FOUND', $this->nav()->plot($this->ship($id), 99)['code']);
        $this->assertSame('SECTOR_NOT_FOUND', $this->nav()->plot($this->ship($id), 0)['code']);

        $this->set($id, ['turns' => 1]);
        $this->assertFalse($this->nav()->plot($this->ship($id), 9)['enough_turns']);

        self::$config['navigation']['max_hops'] = 3;
        $this->rewire();
        $this->assertSame(3, $this->nav()->maxHops());
        $this->assertSame('NO_ROUTE', $this->nav()->plot($this->ship($id), 9)['code']);
        $this->assertTrue($this->nav()->plot($this->ship($id), 8)['success']);
    }

    private function set(int $id, array $cols): void
    {
        foreach ($cols as $k => $v) {
            $this->db()->execute("UPDATE ships SET $k = :v WHERE ship_id = :id", ['v' => $v, 'id' => $id]);
        }
    }

    public function testTravelFliesTheCourseAndStopsWhenTurnsRunOut(): void
    {
        $id = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 100]);
        $per = ShipType::getTurnCost((string)$this->ship($id)['ship_type']);
        $r = $this->nav()->travel($this->ship($id), 9);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($r['arrived']);
        $this->assertSame('arrived', $r['stopped_because']);
        $this->assertSame(9, (int)$this->ship($id)['sector']);
        $this->assertSame(100 - 4 * $per, (int)$this->ship($id)['turns']);
        $this->assertSame("Arrived in sector 9 (4 jumps, " . (4 * $per) . " turns)", $r['message']);
        $this->assertSame(4, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM movement_log WHERE ship_id = :id', ['id' => $id])['c']);

        $this->set($id, ['turns' => 2 * $per]);
        $r = $this->nav()->travel($this->ship($id), 3);
        $this->assertTrue($r['success']);
        $this->assertFalse($r['arrived']);
        $this->assertSame('insufficient_turns', $r['stopped_because']);
        $this->assertSame(7, (int)$this->ship($id)['sector']);
        $this->assertContains('Out of turns in sector 7', $r['message']);

        $this->assertSame('INSUFFICIENT_TURNS', $this->nav()->travel($this->ship($id), 3)['code']);
        $r = $this->nav()->travel($this->ship($id), 7);
        $this->assertSame('already_there', $r['stopped_because']);
    }

    public function testLongRangeScanShowsWhatIsWithinRange(): void
    {
        $me = $this->makePlayer('Scout', ['sector' => 6, 'turns' => 10]);
        $other = $this->makePlayer('Trader', ['sector' => 8]);
        $this->makePlayer('Ghost', ['sector' => 8, 'cloak' => 5]);
        $this->makePlayer('Far', ['sector' => 11]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Rock', 7, :o)", ['o' => $other]);
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:o, 4, 'M', 10)", ['o' => $other]);

        $r = $this->nav()->longRangeScan($this->ship($me));
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(2, $r['range']);
        $this->assertSame(1, $r['turns_used']);
        $this->assertSame(9, (int)$this->ship($me)['turns']);
        $this->assertSame([5, 7, 4, 8], array_column($r['sectors'], 'sector_id'), 'nearest first');
        $by = array_column($r['sectors'], null, 'sector_id');
        $this->assertSame(1, $by[7]['planets']);
        $this->assertSame(1, $by[8]['ships'], 'the cloaked ship stays hidden');
        $this->assertTrue($by[4]['defended']);
        $this->assertFalse($by[5]['defended']);
        $this->assertSame(2, $by[8]['jumps']);
        $this->assertSame('ore', $by[7]['port_type']);
        $this->assertSame(4, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM ship_known_ports WHERE ship_id = :id', ['id' => $me])['c'], 'ports seen are remembered');

        $this->set($me, ['sensors' => 10]);
        $r = $this->nav()->longRangeScan($this->ship($me));
        $this->assertSame(3, $r['range']);
        $this->assertSame(2, array_column($r['sectors'], null, 'sector_id')[8]['ships'], 'sensors 10 see through cloak 5');
        $this->set($me, ['sensors' => 90]);
        $this->assertSame(4, $this->nav()->scanRange($this->ship($me)), 'capped');
    }

    public function testLongRangeScanCostsAndSwitch(): void
    {
        $me = $this->makePlayer('Scout', ['sector' => 6, 'turns' => 0]);
        $this->assertSame('INSUFFICIENT_TURNS', $this->nav()->longRangeScan($this->ship($me))['code']);
        self::$config['navigation']['lrscan_enabled'] = false;
        $this->rewire();
        $this->set($me, ['turns' => 5]);
        $this->assertSame('LRSCAN_DISABLED', $this->nav()->longRangeScan($this->ship($me))['code']);
        $this->assertSame(5, (int)$this->ship($me)['turns']);
        self::$config['navigation']['lrscan_enabled'] = true;
        self::$config['navigation']['lrscan_turns'] = 0;
        self::$config['navigation']['lrscan_max_sectors'] = 1;
        $this->rewire();
        $r = $this->nav()->longRangeScan($this->ship($me));
        $this->assertSame(0, $r['turns_used']);
        $this->assertCount(1, $r['sectors']);
        $this->assertSame(5, (int)$this->ship($me)['turns']);
    }
}
