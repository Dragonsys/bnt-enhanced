<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\ExploredSectors;

/** Issue #207: 1 skill point for every 100 distinct sectors a ship has visited. */
final class ExplorationPointsTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(230);
    }

    private function explored(): ExploredSectors
    {
        return $this->svc('exploredSectors');
    }

    private function points(int $shipId): int
    {
        return (int)$this->ship($shipId)['skill_points'];
    }

    private function visit(int $shipId, int $from, int $to): void
    {
        for ($s = $from; $s <= $to; $s++) {
            $this->explored()->recordVisit($shipId, $s);
        }
    }

    public function testNinetyNineSectorsEarnNothingAndTheHundredthEarnsOnePoint(): void
    {
        $me = $this->makePlayer('Scout');
        $before = $this->points($me);
        $this->visit($me, 1, 99);
        $this->assertSame($before, $this->points($me), '99 sectors: no point yet');
        $this->visit($me, 100, 100);
        $this->assertSame($before + 1, $this->points($me), 'the 100th sector earns one point');
        $this->visit($me, 101, 199);
        $this->assertSame($before + 1, $this->points($me), '199 sectors: still one point');
        $this->visit($me, 200, 200);
        $this->assertSame($before + 2, $this->points($me), 'the 200th sector earns the next point');
    }

    public function testReturningToASectorEarnsNothing(): void
    {
        $me = $this->makePlayer('Scout');
        $before = $this->points($me);
        $this->visit($me, 1, 99);
        for ($i = 0; $i < 5; $i++) {
            $this->visit($me, 1, 99);
        }
        $this->assertSame($before, $this->points($me), 'revisits do not count');
        $this->assertSame(99, $this->explored()->count($me));
        $this->visit($me, 100, 100);
        $this->visit($me, 100, 100);
        $this->assertSame($before + 1, $this->points($me), 'the 100th sector pays once, not on every return');
    }

    public function testAScanOnlySectorDoesNotCountAndAScanRowLaterVisitedCountsOnce(): void
    {
        $me = $this->makePlayer('Scout');
        $before = $this->points($me);
        $this->visit($me, 1, 99);
        $this->explored()->recordScan($me, [['sector_id' => 150, 'defended' => false, 'links' => 2]]);
        $this->assertSame($before, $this->points($me), 'a scanned sector is not a visit');
        $this->assertSame(100, $this->explored()->count($me), 'it is in the record');
        $this->visit($me, 150, 150);
        $this->assertSame($before + 1, $this->points($me), 'visiting the scanned sector makes the 100th visit');
        $this->visit($me, 150, 150);
        $this->assertSame($before + 1, $this->points($me), 'and it counts once');
    }

    public function testShipsStartFromTheSectorsAlreadyRecorded(): void
    {
        $me = $this->makePlayer('Veteran');
        $before = $this->points($me);
        $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) SELECT :id, g, 'visit' FROM generate_series(1, 99) g", ['id' => $me]);
        $this->visit($me, 100, 100);
        $this->assertSame($before + 1, $this->points($me), 'rows recorded earlier count toward the next point');
    }

    public function testEachShipIsCountedOnItsOwn(): void
    {
        $a = $this->makePlayer('Scout');
        $b = $this->makePlayer('Other');
        $before = $this->points($b);
        $this->visit($a, 1, 100);
        $this->assertSame($before, $this->points($b), 'another ship earns nothing from it');
    }
}
