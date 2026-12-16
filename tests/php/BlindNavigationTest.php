<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\BlindNavigation;
use BNT\Services\DeviceService;
use BNT\Services\GameRules;
use BNT\Services\RuleNotices;
use BNT\Services\UniverseModifiers;

/**
 * The Blind Navigation modifier and survey probes (GitHub issue #79), built on the explored-sector record of #92.
 *
 * Universe: a line 1 - 2 - ... - 12; sector 1 is the starbase (Federation), 2 is Federation, ports from sector 3 cycle
 * ore, organics, goods, energy (so sector 6 sells energy). Players stand in sector 5 unless a test says otherwise.
 */
class BlindNavigationTest extends DbTestCase
{
    private static $proc = null;
    private static int $port = 0;
    private array $saved = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        self::$port = random_int(21000, 29000);
        $env = array_merge($_ENV, getenv(), [
            'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
            'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
            'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_blind_graph_' . self::$dbName . '.json',
        ]);
        self::$proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', $root . '/public', $root . '/public/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env
        );
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$port, $e, $s, 0.1)) {
                return;
            }
            usleep(100000);
        }
        self::$skip = 'could not start the PHP built-in server';
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proc) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
            self::$proc = null;
        }
        @unlink(sys_get_temp_dir() . '/bnt_blind_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->saved = self::$config;
        self::$config['navigation'] = ['max_hops' => 20, 'lrscan_enabled' => true, 'lrscan_turns' => 1, 'lrscan_range' => 2,
            'lrscan_sensors_per_jump' => 10, 'lrscan_max_range' => 4, 'lrscan_max_sectors' => 150];
        $this->makeUniverse(12);
        $this->blind(false);
    }

    public function tearDown(): void
    {
        self::$config = $this->saved;
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Switch the modifier on or off for the round, as universe creation does, and rebuild the services. */
    private function blind(bool $on): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value) VALUES (:k, :v) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value',
            ['k' => UniverseModifiers::KEY, 'v' => json_encode($on ? ['blind_navigation' => []] : [], JSON_FORCE_OBJECT)]);
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function pilot(array $over = []): int
    {
        static $n = 0;
        $n++;
        return $this->makePlayer("Pilot $n", $over + ['sector' => 5, 'turns' => 100, 'turn_credit' => 0, 'credits' => 50000000,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
    }

    private function explored(): \BNT\Services\ExploredSectors
    {
        return $this->svc('exploredSectors');
    }

    private function nav(): \BNT\Services\NavigationService
    {
        return $this->svc('navigationService');
    }

    private function defence(int $owner, int $sector, string $type, int $qty): void
    {
        $this->db()->execute('INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:o, :s, :t, :q)',
            ['o' => $owner, 's' => $sector, 't' => $type, 'q' => $qty]);
    }

    private function map(int $shipId): array
    {
        return $this->svc('blindNavigation')->galaxyMap($this->svc('universeModel')->getGalaxyMap(), $this->ship($shipId));
    }

    /** @return array<int, array> sectors of a galaxy map keyed by id */
    private function sectorsOf(array $galaxy): array
    {
        return array_column($galaxy['sectors'], null, 'id');
    }

    // ------------------------------------------------------------ the modifier

    public function testTheModifierIsASwitchWithNoSettings(): void
    {
        $on = UniverseModifiers::normalise(['blind_navigation' => '1'], self::$config);
        $this->assertSame(['blind_navigation' => []], $on['modifiers']);
        $this->assertSame([], UniverseModifiers::normalise([], self::$config)['modifiers'], 'off by default');
        $this->assertContains('Blind Navigation', UniverseModifiers::describe($on['modifiers']));
        $this->assertContains('Blind Navigation', UniverseModifiers::LABELS['blind_navigation']);

        $this->assertFalse($this->svc('blindNavigation')->active());
        $this->blind(true);
        $this->assertTrue($this->svc('blindNavigation')->active());
        $this->assertSame(1, $this->svc('blindNavigation')->scanRangePenalty());
    }

    public function testTheRuleAppearsInTheRoundNotices(): void
    {
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', ['blind_navigation' => []]);
        self::$svc = Services::create(self::$config, self::$db);
        $n = $this->svc('ruleNotices');
        $rules = array_column($n->all(), null, 'key');
        $this->assertSame(['blind_navigation'], array_keys($rules));
        $this->assertContains('not explored are hidden on the galaxy map', $rules['blind_navigation']['text']);
        $this->assertContains('1 jump less', $rules['blind_navigation']['text']);
        $this->assertSame('galaxy', RuleNotices::pageFor('/galaxy'));
        $this->assertSame('navigation', RuleNotices::pageFor('/navigation?to=4'));
        $this->assertSame('scan/long-range', RuleNotices::pageFor('/scan/long-range'));
        foreach (['galaxy', 'navigation', 'scan/long-range', 'main'] as $page) {
            $this->assertSame(['blind_navigation'], array_column($n->forPage($page, ['sector' => 5]), 'key'), "noticed on $page");
        }
        $this->assertSame([], $n->forPage('combat', ['sector' => 5]));

        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertSame([], $this->svc('ruleNotices')->all(), 'a round without the modifier has no such notice');
    }

    // ------------------------------------------------------------ mode off: nothing changes

    public function testNothingChangesWhenTheModeIsOff(): void
    {
        $id = $this->pilot();
        $ship = $this->ship($id);
        $this->assertFalse($this->svc('blindNavigation')->appliesTo($ship));
        $this->assertSame(2, $this->nav()->scanRange($ship));

        $plot = $this->nav()->plot($ship, 9);
        $this->assertTrue($plot['success']);
        $this->assertSame([5, 6, 7, 8, 9], array_column($plot['path'], 'sector_id'));
        $this->assertSame('energy', $plot['path'][1]['port_type']);
        $this->assertTrue(!isset($plot['blind']) && !isset($plot['path'][1]['unexplored']));

        $scan = $this->nav()->longRangeScan($ship);
        $this->assertTrue($scan['success']);
        $this->assertTrue(!isset($scan['blind']) && !isset($scan['sectors'][0]['charted']));
        $by = array_column($scan['sectors'], null, 'sector_id');
        $this->assertSame([4, 6, 3, 7], array_keys($by), 'range 2 around sector 5, nearest first');
        $this->assertSame(['ore', 'organics', 'energy', 'ore'], [$by[3]['port_type'], $by[4]['port_type'], $by[6]['port_type'], $by[7]['port_type']]);
    }

    // ------------------------------------------------------------ the galaxy map

    public function testTheGalaxyMapHidesUnexploredSectors(): void
    {
        $this->blind(true);
        $id = $this->pilot();
        $this->explored()->recordVisit($id, 4);
        $this->explored()->recordScan($id, [['sector_id' => 8, 'defended' => false, 'links' => 2]]);

        $g = $this->map($id);
        $this->assertTrue($g['blind']);
        $s = $this->sectorsOf($g);
        $this->assertSame('charted', $s[5]['state'], 'the current sector shows normally');
        $this->assertSame('goods', $s[5]['port']);
        $this->assertSame('charted', $s[4]['state'], 'a visited sector shows normally');
        $this->assertSame('organics', $s[4]['port']);
        $this->assertSame(2, $g['charted']);

        $this->assertSame('scanned', $s[8]['state'], 'seen by long-range scan only');
        $this->assertSame(2, $s[8]['link_count']);
        $this->assertSame('none', $s[8]['port'], 'no port shown for a scanned sector');
        $this->assertFalse($s[8]['starbase']);
        $this->assertSame('Sector 8', $s[8]['name']);

        $this->assertSame('unknown', $s[11]['state']);
        $this->assertSame('none', $s[11]['port']);
        $this->assertTrue(!isset($s[11]['link_count']));
        $this->assertSame('unknown', $s[1]['state'], 'not even a starbase shows');
        $this->assertFalse($s[1]['starbase']);
        $this->assertSame('Sector 1', $s[1]['name']);

        // Links are drawn only out of charted sectors: sector 5 live, sector 4 as it was seen.
        $this->assertSame([[4, 3], [4, 5], [5, 4], [5, 6]], $g['links']);
    }

    public function testASurveyedSectorShowsInFullOnTheMap(): void
    {
        $this->blind(true);
        $id = $this->pilot();
        $this->explored()->recordSurvey($id, [7, 8]);
        $s = $this->sectorsOf($this->map($id));
        $this->assertSame('charted', $s[7]['state']);
        $this->assertSame('ore', $s[7]['port']);
        $this->assertSame('charted', $s[8]['state']);
        $this->assertSame('unknown', $s[9]['state']);

        // Another ship, or the same universe with the mode off, is a different story.
        $other = $this->pilot();
        $this->assertSame('unknown', $this->sectorsOf($this->map($other))[7]['state']);
    }

    // ------------------------------------------------------------ the long-range scan

    public function testTheLongRangeScanReachesOneJumpLessAndHidesPorts(): void
    {
        $this->blind(true);
        $id = $this->pilot();
        $ship = $this->ship($id);
        $this->assertSame(1, $this->nav()->scanRange($ship), 'base range 2, one less');

        $scan = $this->nav()->longRangeScan($ship);
        $this->assertTrue($scan['success']);
        $this->assertTrue($scan['blind']);
        $this->assertSame(1, $scan['range']);
        $this->assertSame([4, 6], array_column($scan['sectors'], 'sector_id'), 'range 1 around sector 5');
        foreach ($scan['sectors'] as $s) {
            $this->assertFalse($s['charted']);
            $this->assertSame('none', $s['port_type'], 'no port details for a sector you have not visited');
            $this->assertFalse($s['starbase']);
            $this->assertSame(2, $s['links'], 'what a scan shows is still shown');
        }
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM ship_known_ports WHERE ship_id = :s', ['s' => $id])['c'],
            'the hidden ports are not added to the known ports either');

        // It still records via recordScan: seen from a distance, with the link count only.
        $rows = $this->explored()->forSectors($id, [4, 6]);
        $this->assertSame('scan', $rows[4]['how']);
        $this->assertSame(2, $rows[4]['link_count']);
        $this->assertSame(null, $rows[4]['links']);

        // A visited sector's port shows, with the prices it remembers.
        $this->explored()->recordVisit($id, 6);
        $by = array_column($this->nav()->longRangeScan($this->ship($id))['sectors'], null, 'sector_id');
        $this->assertTrue($by[6]['charted']);
        $this->assertSame('energy', $by[6]['port_type']);
        $this->assertFalse($by[4]['charted']);
        $this->assertSame('visit', $this->explored()->forSectors($id, [6])[6]['how'], 'a scan never downgrades a visit');
    }

    public function testTheScanRangeNeverDropsBelowOneAndKeepsSensorBonuses(): void
    {
        $this->blind(true);
        self::$config['navigation']['lrscan_range'] = 1;
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertSame(1, $this->nav()->scanRange($this->ship($this->pilot())), 'minimum 1');

        self::$config['navigation']['lrscan_range'] = 2;
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertSame(3, $this->nav()->scanRange($this->ship($this->pilot(['sensors' => 20]))), 'base 2 + 2 from sensors = 4, one less');
        $this->assertSame(2, $this->nav()->scanRange($this->ship($this->pilot(['sensors' => 10]))));
    }

    public function testNpcsAreNotAffected(): void
    {
        $this->blind(true);
        $bot = $this->pilot(['is_npc' => true]);
        $ship = $this->ship($bot);
        $this->assertFalse($this->svc('blindNavigation')->appliesTo($ship));
        $this->assertSame(2, $this->nav()->scanRange($ship));
        $scan = $this->nav()->longRangeScan($ship);
        $this->assertTrue(!isset($scan['blind']));
        $by = array_column($scan['sectors'], null, 'sector_id');
        $this->assertSame([4, 6, 3, 7], array_keys($by));
        $this->assertSame('energy', $by[6]['port_type']);
        $this->assertTrue(!isset($by[6]['charted']));

        $plot = $this->nav()->plot($ship, 9);
        $this->assertTrue($plot['success'], 'an NPC plots over the whole map');
        $this->assertSame(4, $plot['hops']);
    }

    // ------------------------------------------------------------ the course plotter

    public function testThePlotterUsesOnlyKnownLinks(): void
    {
        $this->blind(true);
        $id = $this->pilot();

        // Nothing explored: the exits of the current sector are known, nothing beyond them.
        $p = $this->nav()->plot($this->ship($id), 9);
        $this->assertFalse($p['success']);
        $this->assertSame('NO_KNOWN_ROUTE', $p['code']);
        $this->assertContains('survey probe', $p['error']);
        $this->assertContains('Explore', $p['error']);

        $next = $this->nav()->plot($this->ship($id), 6);
        $this->assertTrue($next['success']);
        $this->assertTrue($next['blind']);
        $this->assertSame([5, 6], array_column($next['path'], 'sector_id'));
        $this->assertTrue($next['path'][1]['unexplored'], 'an unvisited sector on the course shows no details');
        $this->assertSame('none', $next['path'][1]['port_type']);
        $this->assertSame('Sector 6', $next['path'][1]['name']);
        $this->assertSame('SECTOR_NOT_FOUND', $this->nav()->plot($this->ship($id), 99)['code']);

        // Sector 6 visited: its exits are known, so 7 can be reached, but not 8.
        $this->explored()->recordVisit($id, 6);
        $via = $this->nav()->plot($this->ship($id), 7);
        $this->assertSame([5, 6, 7], array_column($via['path'], 'sector_id'));
        $this->assertTrue(!isset($via['path'][1]['unexplored']), 'the visited sector shows');
        $this->assertSame('energy', $via['path'][1]['port_type']);
        $this->assertTrue($via['path'][2]['unexplored']);
        $this->assertSame('NO_KNOWN_ROUTE', $this->nav()->plot($this->ship($id), 8)['code']);

        // A scan alone does not make the exits known.
        $this->explored()->recordScan($id, [['sector_id' => 7, 'defended' => false, 'links' => 2]]);
        $this->assertSame('NO_KNOWN_ROUTE', $this->nav()->plot($this->ship($id), 8)['code']);
        $this->assertSame(0, $this->nav()->plot($this->ship($id), 5)['hops'], 'already there');
    }

    public function testTheAutopilotFliesTheKnownCourseAndDirectWarpsStayAllowed(): void
    {
        $this->blind(true);
        $id = $this->pilot();
        $this->explored()->recordVisit($id, 6);

        $r = $this->nav()->travel($this->ship($id), 7);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($r['arrived']);
        $this->assertSame([5, 6, 7], $r['path']);
        $this->assertSame(7, (int)$this->ship($id)['sector']);

        $this->assertSame('NO_KNOWN_ROUTE', $this->nav()->travel($this->ship($id), 11)['code'], 'no known way: it does not fly');
        $this->assertSame(7, (int)$this->ship($id)['sector']);

        // A direct link out of the current sector can always be flown, by the autopilot or one jump at a time.
        $r = $this->nav()->travel($this->ship($id), 8);
        $this->assertTrue($r['success'] && $r['arrived']);
        $step = $this->svc('movementService')->move($this->ship($id), 9);
        $this->assertTrue($step['success']);
        $this->assertSame(9, (int)$this->ship($id)['sector']);
        $this->assertSame('visit', $this->explored()->forSectors($id, [9])[9]['how'], 'arrival records the visit, so its exits are known');
        $this->assertSame([9, 10], array_column($this->nav()->plot($this->ship($id), 10)['path'], 'sector_id'));
    }

    // ------------------------------------------------------------ survey probes

    public function testStarbasesSellSurveyProbesWithinThePriceAndTheCap(): void
    {
        $dev = $this->svc('deviceService');
        $this->assertSame(25000, DeviceService::DEVICES['survey_probe']['default_price']);
        $this->assertSame(25000, (int)self::$config['starbase']['survey_probe_price']);
        $this->assertSame(10, $dev->maxOf('survey_probe'));
        $this->assertSame(3, $dev->surveyRange());

        $away = $this->ship($this->pilot(['sector' => 5]));
        $this->assertSame('NOT_STARBASE', $dev->purchase($away, 'survey_probe')['code'], 'starbases only');

        $poor = $this->ship($this->pilot(['sector' => 1, 'credits' => 100]));
        $this->assertSame('INSUFFICIENT_CREDITS', $dev->purchase($poor, 'survey_probe')['code']);

        $id = $this->pilot(['sector' => 1, 'credits' => 1000000]);
        $price = $dev->priceFor('survey_probe', $this->ship($id));
        $r = $dev->purchase($this->ship($id), 'survey_probe');
        $this->assertTrue($r['success']);
        $this->assertSame($price, $r['price']);
        $this->assertSame(1000000 - $price, (int)$this->ship($id)['credits']);
        $this->assertSame(1, (int)$this->ship($id)['dev_surveyprobe']);
        $this->assertTrue($dev->catalogue($this->ship($id))['survey_probe']['can_buy']);

        $this->db()->execute('UPDATE ships SET dev_surveyprobe = 10 WHERE ship_id = :id', ['id' => $id]);
        $full = $dev->purchase($this->ship($id), 'survey_probe');
        $this->assertSame('DEVICE_LIMIT', $full['code'], 'the cap is 10 by default');
        $this->assertFalse($dev->catalogue($this->ship($id))['survey_probe']['can_buy']);

        self::$config['devices']['max_survey_probes'] = 12;
        self::$config['starbase']['survey_probe_price'] = 1000;
        self::$svc = Services::create(self::$config, self::$db);
        $dev = $this->svc('deviceService');
        $this->assertSame(12, $dev->maxOf('survey_probe'));
        $this->assertSame(1000, $dev->priceFor('survey_probe', $this->ship($id)));
        $this->assertTrue($dev->purchase($this->ship($id), 'survey_probe')['success'], 'the cap and price are config keys');
    }

    public function testALaunchedProbeChartsEverySectorWithinRangeAsAScan(): void
    {
        $this->blind(true);
        $id = $this->pilot(['dev_surveyprobe' => 2]);
        $other = $this->pilot(['sector' => 9]);
        $this->defence($other, 7, 'M', 50);
        $this->defence($other, 7, 'F', 200);

        $r = $this->svc('deviceService')->launchSurvey($this->ship($id), 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(3, $r['range']);
        $this->assertSame([2, 3, 4, 5, 6, 7, 8], $r['sectors'], 'every sector within 3 jumps of 5');
        $this->assertSame(7, $r['revealed']);
        $this->assertSame(7, $r['newly_charted']);
        $this->assertSame(1, (int)$this->ship($id)['dev_surveyprobe'], 'one probe spent');

        $rows = $this->explored()->forSectors($id, range(1, 12));
        $this->assertSame([2, 3, 4, 5, 6, 7, 8], array_keys($rows));
        foreach ($rows as $row) {
            $this->assertSame('scan', $row['how'], 'not visited, so no visit credit');
            $this->assertTrue($row['links'] !== null && $row['link_count'] === count($row['links']), 'the full snapshot: where the links go');
        }
        $this->assertSame([4, 6], $rows[5]['links']);
        $this->assertTrue($rows[7]['defended']);
        $this->assertSame(50, $rows[7]['mines']);
        $this->assertSame(200, $rows[7]['fighters']);
        $this->assertSame($other, $rows[7]['defences'][0]['owner'], 'and whose they are');
        $this->assertFalse($rows[6]['defended']);
        $this->assertSame([], $rows[6]['defences']);
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM ship_explored_sectors WHERE ship_id = :s AND how = 'visit'", ['s' => $id])['c'],
            'no sector counts as visited');

        // The map and the plotter now know the surveyed sectors, and the known ports include the ones it found.
        $s = $this->sectorsOf($this->map($id));
        $this->assertSame('charted', $s[8]['state']);
        $this->assertSame('organics', $s[8]['port'], 'a surveyed sector shows its port');
        $this->assertSame('unknown', $s[9]['state']);
        $path = $this->nav()->plot($this->ship($id), 9);
        $this->assertTrue($path['success'], 'sector 8 is charted, so its exit to 9 is known');
        $this->assertSame([5, 6, 7, 8, 9], array_column($path['path'], 'sector_id'));
        $this->assertTrue($path['path'][4]['unexplored']);
        $this->assertSame('NO_KNOWN_ROUTE', $this->nav()->plot($this->ship($id), 10)['code']);
        $ports = array_column($this->db()->fetchAll('SELECT sector_id FROM ship_known_ports WHERE ship_id = :s ORDER BY sector_id', ['s' => $id]), 'sector_id');
        $this->assertSame([3, 4, 5, 6, 7, 8], array_map('intval', $ports), 'ports the probe found become known ports');
    }

    public function testAProbeNeverDowngradesAVisitAndRefreshesWhatItSaw(): void
    {
        $this->blind(true);
        $id = $this->pilot(['dev_surveyprobe' => 1]);
        $this->explored()->recordVisit($id, 6);
        $first = $this->explored()->forSectors($id, [6])[6];
        $other = $this->pilot(['sector' => 11]);
        $this->defence($other, 6, 'M', 9);

        $r = $this->svc('deviceService')->launchSurvey($this->ship($id), 5);
        $this->assertTrue($r['success']);
        $this->assertSame(6, $r['newly_charted'], 'the visited sector was already charted');
        $row = $this->explored()->forSectors($id, [6])[6];
        $this->assertSame('visit', $row['how'], 'still a visit');
        $this->assertSame($first['first_seen_at'], $row['first_seen_at']);
        $this->assertSame(9, $row['mines'], 'the snapshot is the fresh one');

        $this->assertSame(0, $this->explored()->recordSurvey($id, []), 'nothing to chart');
        $this->assertSame(0, $this->explored()->recordSurvey($id, [999]), 'sectors that do not exist are skipped');
    }

    public function testALaunchNeedsAProbeAndInBlindRoundsAKnownSector(): void
    {
        $dev = $this->svc('deviceService');
        $none = $this->pilot();
        $this->assertSame('NO_DEVICE', $dev->launchSurvey($this->ship($none), 5)['code']);

        $this->blind(true);
        $dev = $this->svc('deviceService');
        $id = $this->pilot(['dev_surveyprobe' => 3]);
        $this->assertSame('NOT_FOUND', $dev->launchSurvey($this->ship($id), 99)['code']);
        $r = $dev->launchSurvey($this->ship($id), 11);
        $this->assertSame('UNKNOWN_SECTOR', $r['code'], 'a sector you do not know cannot be targeted');
        $this->assertContains('not on your charts', $r['error']);
        $this->assertSame(3, (int)$this->ship($id)['dev_surveyprobe'], 'a refused launch spends nothing');

        $this->explored()->recordScan($id, [['sector_id' => 9, 'defended' => false, 'links' => 2]]);
        $this->assertTrue($dev->launchSurvey($this->ship($id), 9)['success'], 'a sector seen by a scan can be targeted');
        $this->assertSame(2, (int)$this->ship($id)['dev_surveyprobe']);

        // With the mode off any sector can be picked (the whole map is public), and the range is a config key.
        $this->blind(false);
        self::$config['devices']['survey_probe_range'] = 1;
        self::$svc = Services::create(self::$config, self::$db);
        $dev = $this->svc('deviceService');
        $r = $dev->launchSurvey($this->ship($id), 11);
        $this->assertTrue($r['success']);
        $this->assertSame([10, 11, 12], $r['sectors']);
        $this->assertSame(1, $r['range']);
    }

    // ------------------------------------------------------------ the API follows the same rules

    /** @return array{status: int, json: ?array} */
    private function http(string $method, string $path, string $token, ?array $body = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ['status' => $status, 'json' => json_decode($raw, true)];
    }

    public function testTheApiShowsAPlayerWhatThePagesShow(): void
    {
        $this->blind(true);
        $id = $this->pilot(['dev_surveyprobe' => 1]);
        $token = $this->svc('apiAuth')->generateToken($id, 'test')['token'];

        $r = $this->http('GET', '/api/v1/game/navigation/plot/9', $token);
        $this->assertSame(400, $r['status']);
        $this->assertSame('NO_KNOWN_ROUTE', $r['json']['error']['code']);

        $r = $this->http('POST', '/api/v1/game/scan/long-range', $token);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $scan = $r['json']['data']['scan'];
        $this->assertSame(1, $scan['range']);
        $this->assertTrue($scan['blind']);
        $this->assertSame([4, 6], array_column($scan['sectors'], 'sector_id'));
        $this->assertSame('none', $scan['sectors'][1]['port_type']);

        $r = $this->http('GET', '/api/v1/game/devices', $token);
        $this->assertSame(3, $r['json']['data']['survey_probe_range']);
        $this->assertContains('survey_probe', json_encode(array_column($r['json']['data']['devices'], 'device')));

        $r = $this->http('POST', '/api/v1/game/devices/survey', $token, ['sector' => 11]);
        $this->assertSame(400, $r['status']);
        $this->assertSame('UNKNOWN_SECTOR', $r['json']['error']['code']);

        $r = $this->http('POST', '/api/v1/game/devices/survey', $token, ['sector' => 5]);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertSame([2, 3, 4, 5, 6, 7, 8], $r['json']['data']['sectors']);
        $this->assertSame(0, (int)$r['json']['data']['ship']['dev_surveyprobe']);

        $r = $this->http('GET', '/api/v1/game/navigation/plot/8', $token);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertSame(3, $r['json']['data']['course']['hops']);
        $this->assertTrue($r['json']['data']['course']['blind']);

        $r = $this->http('POST', '/api/v1/game/devices/survey', $token, ['sector' => 5]);
        $this->assertSame('NO_DEVICE', $r['json']['error']['code']);
    }
}
