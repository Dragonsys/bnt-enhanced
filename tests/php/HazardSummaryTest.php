<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\ExploredSectors;
use BNT\Services\HazardSummary;

/** The hazard summary before a warp, and the explored-sector record it reads (GitHub issue #92). */
final class HazardSummaryTest extends DbTestCase
{
    private array $saved = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->saved = self::$config;
        self::$config['navigation'] = ['max_hops' => 20, 'lrscan_enabled' => true, 'lrscan_turns' => 1, 'lrscan_range' => 2,
            'lrscan_sensors_per_jump' => 10, 'lrscan_max_range' => 4, 'lrscan_max_sectors' => 150];
        $this->rewire();
        $this->makeUniverse(12);   // a line 1 - 2 - ... - 12; sectors 1 and 2 are Federation space
    }

    public function tearDown(): void
    {
        self::$config = $this->saved;
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function rewire(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function hz(): HazardSummary
    {
        return $this->svc('hazardSummary');
    }

    private function explored(): ExploredSectors
    {
        return $this->svc('exploredSectors');
    }

    private function defence(int $owner, int $sector, string $type, int $qty, bool $rogue = false): void
    {
        $this->db()->execute('INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity, rogue_since) VALUES (:o, :s, :t, :q, :r)',
            ['o' => $owner, 's' => $sector, 't' => $type, 'q' => $qty, 'r' => $rogue ? date('Y-m-d H:i:s') : null]);
    }

    public function testNothingIsShownForASectorTheCaptainHasNotSeen(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5]);
        $foe = $this->makePlayer('Raider', ['sector' => 9]);
        $this->defence($foe, 7, 'M', 50);
        $this->db()->execute('DELETE FROM links WHERE link_start = 7 AND link_dest = 6');   // a one-way sector too

        $s = $this->hz()->forSector($this->ship($me), 7, 6);
        $this->assertFalse($s['known']);
        $this->assertSame([], $s['notes'], 'nothing the ship has seen: say nothing');
        $this->assertFalse($s['hazard']);
        $this->assertSame([], $s['hostile_defences']);
        $this->assertSame([], HazardSummary::banner([$s], 7));
        $this->assertSame(0, $this->explored()->count($me));
    }

    public function testVisitRecordsMinesAndFightersWithTheirOwner(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5]);
        $foe = $this->makePlayer('Raider', ['sector' => 9]);
        $other = $this->makePlayer('Marauder', ['sector' => 9]);
        $this->defence($foe, 7, 'M', 50);
        $this->defence($foe, 7, 'F', 200);
        $this->defence($other, 7, 'M', 5);
        $this->defence($foe, 8, 'M', 9);
        $this->explored()->recordVisit($me, 7);

        $s = $this->hz()->forSector($this->ship($me), 7, 6);
        $this->assertTrue($s['known']);
        $this->assertTrue($s['hazard']);
        $this->assertSame([['mines', 50, $foe, 'Raider'], ['fighters', 200, $foe, 'Raider'], ['mines', 5, $other, 'Marauder']],
            array_map(fn($h) => [$h['type'], $h['quantity'], $h['owner_id'], $h['owner']], $s['hostile_defences']));
        $this->assertContains('Hostile mines: 50 (Raider), 5 (Marauder).', implode(' ', $s['notes']));
        $this->assertContains('Hostile sector fighters: 200 (Raider).', implode(' ', $s['notes']));
        $this->assertContains('As of just now.', implode(' ', $s['notes']));
        $this->assertSame('visit', $s['how']);

        // The snapshot is what was seen: later changes in the sector do not leak into it, and sector 8 was never seen.
        $this->db()->execute('DELETE FROM sector_defence WHERE sector_id = 7');
        $this->assertSame(3, count($this->hz()->forSector($this->ship($me), 7, 6)['hostile_defences']));
        $this->assertFalse($this->hz()->forSector($this->ship($me), 8, 7)['known']);

        // Seeing it again updates the snapshot, and keeps when it was first seen.
        $first = $this->explored()->forSectors($me, [7])[7]['first_seen_at'];
        $this->explored()->recordVisit($me, 7);
        $row = $this->explored()->forSectors($me, [7])[7];
        $this->assertSame([], $row['defences']);
        $this->assertSame([false, 0, 0, $first], [$row['defended'], $row['mines'], $row['fighters'], $row['first_seen_at']]);
        $this->assertFalse($this->hz()->forSector($this->ship($me), 7, 6)['hazard']);
    }

    public function testRogueDefencesAreHostileToEveryone(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5]);
        $gone = $this->makePlayer('Gone', ['sector' => 9]);
        $this->defence($gone, 7, 'M', 30, true);
        $this->explored()->recordVisit($me, 7);
        $h = $this->hz()->forSector($this->ship($me), 7, 6)['hostile_defences'];
        $this->assertSame([['mines', 30, null, true]], array_map(fn($d) => [$d['type'], $d['quantity'], $d['owner_id'], $d['rogue']], $h));
    }

    public function testOwnAndTeamDefencesAreNotHostile(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5, 'team' => 7]);
        $mate = $this->makePlayer('Mate', ['sector' => 9, 'team' => 7]);
        $foe = $this->makePlayer('Raider', ['sector' => 9, 'team' => 8]);
        $this->defence($me, 7, 'M', 10);
        $this->defence($mate, 7, 'F', 100);
        $this->defence($foe, 7, 'F', 40);
        $this->explored()->recordVisit($me, 7);

        $s = $this->hz()->forSector($this->ship($me), 7, 6);
        $this->assertSame([['fighters', 40, 'Raider']], array_map(fn($h) => [$h['type'], $h['quantity'], $h['owner']], $s['hostile_defences']));
        $this->assertNotContains('mines', implode(' ', $s['notes']));
        $this->assertNotContains('Mate', implode(' ', $s['notes']));

        // A sector with only their own and their team's defences has nothing to warn about.
        $this->db()->execute('DELETE FROM sector_defence WHERE ship_id = :f', ['f' => $foe]);
        $this->explored()->recordVisit($me, 7);
        $s = $this->hz()->forSector($this->ship($me), 7, 6);
        $this->assertSame([[], false, []], [$s['hostile_defences'], $s['hazard'], $s['notes']]);
        // The row still says defences are there; they are just not a threat.
        $this->assertSame(110, $this->explored()->forSectors($me, [7])[7]['mines'] + $this->explored()->forSectors($me, [7])[7]['fighters']);
    }

    public function testMovingInRecordsTheSectorForPlayersButNotForNpcs(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 50]);
        $r = $this->svc('movementService')->move($this->ship($me), 6);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $row = $this->explored()->forSectors($me, [6])[6];
        $this->assertSame(['visit', [5, 7], 2, false], [$row['how'], $row['links'], $row['link_count'], $row['defended']]);

        $npc = $this->makePlayer('Drone', ['sector' => 5, 'turns' => 50, 'is_npc' => true]);
        $this->assertTrue($this->svc('movementService')->move($this->ship($npc), 6)['success']);
        $this->assertSame(0, $this->explored()->count($npc), 'NPCs keep no memory of sectors');
    }

    public function testASectorScanRecordsTheSectorTheShipIsIn(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5]);
        $foe = $this->makePlayer('Raider', ['sector' => 9]);
        $this->defence($foe, 5, 'F', 12);
        $this->explored()->recordVisit($me, 5);   // what GET /scan and the API scan do for the sector the ship is in
        $this->assertSame('Raider', $this->hz()->forSector($this->ship($me), 5, 4)['hostile_defences'][0]['owner']);
    }

    public function testLongRangeScanRecordsWhatItShowsAndNoMore(): void
    {
        $me = $this->makePlayer('Scout', ['sector' => 6, 'turns' => 10]);
        $foe = $this->makePlayer('Raider', ['sector' => 11]);
        $this->defence($foe, 4, 'M', 10);
        $r = $this->svc('navigationService')->longRangeScan($this->ship($me));
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $rows = $this->explored()->forSectors($me, [4, 5, 7, 8, 9]);
        $this->assertSame([4, 5, 7, 8], array_keys($rows), 'only the sectors in range');
        $this->assertSame(['scan', true, null, 2], [$rows[4]['how'], $rows[4]['defended'], $rows[4]['defences'], $rows[4]['link_count']]);
        $this->assertFalse($rows[5]['defended']);

        $s = $this->hz()->forSector($this->ship($me), 4, 5);
        $this->assertTrue($s['defended_unknown']);
        $this->assertTrue($s['hazard']);
        $this->assertSame([], $s['hostile_defences'], 'a distant scan does not show who owns them');
        $this->assertContains('type and owner are unknown', implode(' ', $s['notes']));
        $this->assertSame('scan', $s['how']);
        $this->assertFalse($this->hz()->forSector($this->ship($me), 5, 6)['hazard']);

        // A visit's fuller snapshot survives a later scan that still shows defences, and is cleared by one that shows none.
        $this->explored()->recordVisit($me, 4);
        $this->svc('navigationService')->longRangeScan($this->ship($me));
        $this->assertSame('Raider', $this->hz()->forSector($this->ship($me), 4, 5)['hostile_defences'][0]['owner']);
        $this->assertSame('visit', $this->explored()->forSectors($me, [4])[4]['how']);
        $this->db()->execute('DELETE FROM sector_defence WHERE sector_id = 4');
        $this->svc('navigationService')->longRangeScan($this->ship($me));
        $row = $this->explored()->forSectors($me, [4])[4];
        $this->assertSame([[], false, 0], [$row['defences'], $row['defended'], $row['mines']]);
        $this->assertFalse($this->hz()->forSector($this->ship($me), 4, 5)['hazard']);
    }

    public function testDeadEndsAndOneWayExitsComeOnlyFromLinksTheCaptainSaw(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 11]);
        // 12 is the end of the line: its only link goes back to 11.
        $this->assertFalse($this->hz()->forSector($this->ship($me), 12, 11)['dead_end'], 'never seen: unknown, so nothing is said');
        $this->explored()->recordVisit($me, 12);
        $s = $this->hz()->forSector($this->ship($me), 12, 11);
        $this->assertSame([true, false, true], [$s['dead_end'], $s['one_way'], $s['hazard']]);
        $this->assertContains('Dead end: the only way out is back to sector 11.', implode(' ', $s['notes']));

        // 9 -> 8 is closed: sector 9 can be entered from 8 but does not lead back.
        $this->db()->execute('DELETE FROM links WHERE link_start = 9 AND link_dest = 8');
        $this->explored()->recordVisit($me, 9);
        $s = $this->hz()->forSector($this->ship($me), 9, 8);
        $this->assertSame([false, true, true], [$s['dead_end'], $s['one_way'], $s['hazard']]);
        $this->assertContains('One-way: there is no link back to sector 8.', implode(' ', $s['notes']));
        $this->assertFalse($this->hz()->forSector($this->ship($me), 9, 10)['one_way'], 'entered from 10 it does lead back');

        // A sector with another exit is neither.
        $this->explored()->recordVisit($me, 10);
        $s = $this->hz()->forSector($this->ship($me), 10, 11);
        $this->assertSame([false, false, false, []], [$s['dead_end'], $s['one_way'], $s['hazard'], $s['notes']]);

        // A sector with no links at all, from a long-range scan: only the count is known, and zero is certain.
        $this->db()->execute('DELETE FROM links WHERE link_start = 3');
        $this->db()->execute('UPDATE ships SET sector = 4, turns = 10 WHERE ship_id = :id', ['id' => $me]);
        $this->svc('navigationService')->longRangeScan($this->ship($me));
        $this->assertTrue($this->hz()->forSector($this->ship($me), 3, 4)['dead_end']);
        $this->assertFalse($this->hz()->forSector($this->ship($me), 5, 4)['dead_end'], 'one link counted, but not where it goes: nothing said');
        $this->assertFalse($this->hz()->forSector($this->ship($me), 5, 4)['hazard']);
    }

    public function testFederationAndContestedSectorsAreNoted(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 3]);
        $s = $this->hz()->forSector($this->ship($me), 2, 3);
        $this->assertSame([true, false, false, ['Federation space.']], [$s['federation'], $s['known'], $s['hazard'], $s['notes']]);
        $this->assertSame([], HazardSummary::banner([$s]), 'Federation space alone is no hazard');
        $this->assertSame(1, count(HazardSummary::banner([$s], 2)), 'but the destination keeps its note');
        $this->assertFalse($this->hz()->forSector($this->ship($me), 4, 3)['federation']);

        self::$config['citadel'] = ['sector' => 6];
        $this->rewire();
        $s = $this->hz()->forSector($this->ship($me), 6, 5);
        $this->assertSame([true, true], [$s['contested'], $s['hazard']]);
        $this->assertContains('Contested sector', HazardSummary::line($s));
    }

    public function testThePreferenceHidesTheSummaryEverywhere(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 20]);
        $this->explored()->recordVisit($me, 12);
        $nav = $this->svc('navigationService');
        $this->assertTrue(HazardSummary::enabled($this->ship($me)));
        $this->assertTrue(is_array($nav->plot($this->ship($me), 7)['hazards']));

        $this->assertTrue($this->hz()->setShown($me, false));
        $ship = $this->ship($me);
        $this->assertFalse(HazardSummary::enabled($ship));
        $this->assertNull($this->hz()->forSector($ship, 12, 11));
        $this->assertNull($this->hz()->forSectors($ship, [12 => 11]));
        $plot = $nav->plot($ship, 7);
        $this->assertTrue(array_key_exists('hazards', $plot) && $plot['hazards'] === null);
        $this->assertNull($plot['path'][1]['hazards']);
        $this->assertNull($nav->realspaceQuote($ship, 7)['hazards'] ?? null);

        $this->assertTrue($this->hz()->setShown($me, true));
        $this->assertTrue(HazardSummary::enabled($this->ship($me)));
    }

    public function testPlotAndRealspaceQuoteCarryTheHazardsOfTheRoute(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 40]);
        $foe = $this->makePlayer('Raider', ['sector' => 11]);
        $this->defence($foe, 7, 'M', 25);
        $this->explored()->recordVisit($me, 7);

        $plot = $this->svc('navigationService')->plot($this->ship($me), 9);
        $this->assertTrue($plot['success']);
        $this->assertNull($plot['path'][0]['hazards'], 'the start is not a hazard ahead');
        $this->assertTrue($plot['path'][2]['hazards']['hazard']);
        $this->assertSame(7, $plot['path'][2]['hazards']['sector_id']);
        $this->assertSame([false, false], [$plot['hazards']['known'], $plot['hazards']['hazard']], 'the destination itself was never seen');
        $this->assertSame([7], array_column(HazardSummary::banner(array_filter(array_column($plot['path'], 'hazards')), 9), 'sector_id'));

        $quote = $this->svc('navigationService')->realspaceQuote($this->ship($me), 7);
        $this->assertTrue($quote['success'], $quote['error'] ?? '');
        $this->assertSame('Raider', $quote['hazards']['hostile_defences'][0]['owner']);
        $this->assertSame(0, $this->svc('navigationService')->plot($this->ship($me), 5)['hops']);
        $this->assertNull($this->svc('navigationService')->plot($this->ship($me), 5)['hazards']);
    }

    public function testTheBannerIsEscapedAndHasNoInlineStyle(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5]);
        $foe = $this->makePlayer('<b>Evil</b>', ['sector' => 9]);
        $this->defence($foe, 7, 'M', 3);
        $this->explored()->recordVisit($me, 7);
        $hazardItems = HazardSummary::banner($this->hz()->forSectors($this->ship($me), [6 => 5, 7 => 6]) ?? []);
        ob_start();
        include dirname(__DIR__, 2) . '/src/Views/hazard_summary.php';
        $html = (string)ob_get_clean();
        $this->assertContains('id="hazard-summary"', $html);
        $this->assertContains('Sector 7:', $html);
        $this->assertContains('&lt;b&gt;Evil&lt;/b&gt;', $html);
        $this->assertNotContains('<b>Evil', $html);
        $this->assertNotContains('style=', $html);
        $this->assertNotContains('Sector 6', $html, 'a sector with nothing to warn about is left out');

        $hazardItems = [];
        ob_start();
        include dirname(__DIR__, 2) . '/src/Views/hazard_summary.php';
        $this->assertSame('', trim((string)ob_get_clean()));
    }

    public function testAServerWithoutTheMigrationStillJumpsAndScans(): void
    {
        $me = $this->makePlayer('Pilot', ['sector' => 5, 'turns' => 50]);
        $this->db()->execute('ALTER TABLE ship_explored_sectors RENAME TO ship_explored_sectors_off');
        try {
            $r = $this->svc('movementService')->move($this->ship($me), 6);
            $this->assertTrue($r['success'], $r['error'] ?? '');
            $this->assertTrue($this->svc('navigationService')->longRangeScan($this->ship($me))['success']);
            $this->explored()->recordVisit($me, 6);
            $this->assertSame([], $this->explored()->forSectors($me, [6]));
            $s = $this->hz()->forSector($this->ship($me), 7, 6);
            $this->assertSame([false, false], [$s['known'], $s['hazard']]);
            $this->assertSame(0, $this->explored()->count($me));
        } finally {
            $this->db()->execute('ALTER TABLE ship_explored_sectors_off RENAME TO ship_explored_sectors');
        }
    }
}
