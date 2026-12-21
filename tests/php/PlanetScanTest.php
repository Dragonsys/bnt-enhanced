<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\PlanetScanService;

/** Issue #159: another player's planet shows only its name, owner and base until a scan; a scan rolls every value on its own. */
class PlanetScanTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        try {
            self::$port = HttpServers::start($root . '/public', $root . '/public/router.php', [
                'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
                'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_scan_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$port) {
            HttpServers::stop(self::$port);
        }
        @unlink(sys_get_temp_dir() . '/bnt_scan_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->scans()->setRoller(null);
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        $this->scans()->setRoller(null);
    }

    private function scans(): PlanetScanService
    {
        return $this->svc('planetScanService');
    }

    /** The service reads the config it was built with, so another turn cost means building another one. */
    private function scansWithTurns(int $turns): PlanetScanService
    {
        $config = self::$config;
        $config['planet_scan']['turns'] = $turns;
        return new PlanetScanService($this->db(), $this->svc('shipModel'), $this->svc('planetModel'), $config);
    }

    /** A planet with known numbers: 1000 colonists, 5000 credits, 300 fighters, 40 torps, 111/222/333/444 ore/organics/goods/energy, a base. */
    private function planet(?int $owner, array $over = []): int
    {
        $over += ['sector' => 5, 'colonists' => 1000, 'credits' => 5000, 'fighters' => 300, 'torps' => 40, 'ore' => 111, 'organics' => 222,
            'goods' => 333, 'energy' => 444, 'base' => true, 'prod_ore' => 30, 'prod_organics' => 10, 'prod_goods' => 20, 'prod_energy' => 20,
            'prod_fighters' => 10, 'prod_torp' => 10];
        $this->db()->execute(
            'INSERT INTO planets (planet_name, sector_id, owner, colonists, credits, fighters, torps, ore, organics, goods, energy, base,
                prod_ore, prod_organics, prod_goods, prod_energy, prod_fighters, prod_torp)
             VALUES (:n, :sec, :o, :col, :cr, :f, :t, :ore, :org, :g, :en, :b, :po, :pog, :pg, :pe, :pf, :pt)',
            ['n' => 'Target', 'sec' => $over['sector'], 'o' => $owner, 'col' => $over['colonists'], 'cr' => $over['credits'], 'f' => $over['fighters'],
                't' => $over['torps'], 'ore' => $over['ore'], 'org' => $over['organics'], 'g' => $over['goods'], 'en' => $over['energy'], 'b' => $over['base'],
                'po' => $over['prod_ore'], 'pog' => $over['prod_organics'], 'pg' => $over['prod_goods'], 'pe' => $over['prod_energy'],
                'pf' => $over['prod_fighters'], 'pt' => $over['prod_torp']]
        );
        return (int)$this->db()->fetchOne('SELECT max(planet_id) AS id FROM planets')['id'];
    }

    private function web(string $method, string $path, array $form = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        return ['status' => $status, 'body' => substr($raw, $size), 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : null];
    }

    private function csrf(string $path): string
    {
        $r = $this->web('GET', $path);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function login(int $shipId): void
    {
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($shipId)['email'], 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login redirects to the main screen');
    }

    private function assertPage(array $r, string $label, array $contains = [], array $absent = []): void
    {
        $this->assertSame(200, $r['status'], "$label status");
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Stack trace', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "$label must not emit PHP errors");
        }
        foreach ($contains as $c) {
            $this->assertContains($c, $r['body'], $label);
        }
        foreach ($absent as $c) {
            $this->assertNotContains($c, $r['body'], $label);
        }
    }

    /** @return array{status: int, json: ?array} */
    private function api(string $method, string $path, string $token, ?array $body = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    /** Save a scan result directly, as if the scan had been made $minutesAgo minutes ago. */
    private function saveScan(int $shipId, int $planetId, array $found, int $chance = 60, int $minutesAgo = 12): void
    {
        $this->db()->execute(
            "INSERT INTO planet_scans (ship_id, planet_id, found, chance, scanned_at) VALUES (:s, :p, CAST(:f AS JSONB), :c, now() - (CAST(:m AS INTEGER) * interval '1 minute'))
             ON CONFLICT (ship_id, planet_id) DO UPDATE SET found = EXCLUDED.found, chance = EXCLUDED.chance, scanned_at = EXCLUDED.scanned_at",
            ['s' => $shipId, 'p' => $planetId, 'f' => json_encode($found), 'c' => $chance, 'm' => $minutesAgo]
        );
    }

    private function scanRows(): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planet_scans')['c'];
    }

    // ------------------------------------------------------------ the odds

    public function testTheChanceFollowsTheClassicFormulaAndIsClamped(): void
    {
        $s = $this->scans();
        $this->assertSame(65, $s->chance(['sensors' => 5], ['cloak' => 4]), '(10 + 5 - 4/2) x 5');
        $this->assertSame(50, $s->chance(['sensors' => 0], ['cloak' => 0]));
        $this->assertSame(43, $s->chance(['sensors' => 0], ['cloak' => 3]), '(10 - 1.5) x 5 = 42.5 rounds to 43');
        $this->assertSame(95, $s->chance(['sensors' => 30], ['cloak' => 0]), 'never above 95');
        $this->assertSame(5, $s->chance(['sensors' => 0], ['cloak' => 40]), 'never below 5');
        $this->assertSame(50, $s->chance(['sensors' => 0], []), 'an owner with no cloak at all still works');
        // Ship-type bonuses count: a Seeker's sensors and a Phantom's cloak are 5 higher.
        $this->assertSame(75, $s->chance(['sensors' => 0, 'ship_type' => 'seeker'], ['cloak' => 0, 'ship_type' => 'balanced']));
        $this->assertSame(38, $s->chance(['sensors' => 0, 'ship_type' => 'balanced'], ['cloak' => 0, 'ship_type' => 'phantom']), '(10 - 2.5) x 5 = 37.5 rounds to 38');
    }

    public function testTheSettingDefaultsToOneTurnAndStaysInRange(): void
    {
        $specs = \BNT\Services\GameSettings::specs();
        $this->assertTrue(isset($specs['planet_scan.turns']), 'planet_scan.turns is on Admin -> Settings');
        $this->assertSame(116, count($specs));
        $this->assertSame(1, \BNT\Services\GameSettings::get(self::$config, 'planet_scan.turns'));
        $this->assertSame(1, $this->scans()->turns());
        $this->assertSame(0, $this->scansWithTurns(-4)->turns());
        $this->assertSame(10, $this->scansWithTurns(99)->turns());
        $this->assertTrue(in_array('add_planet_scans', \BNT\Services\Migrator::ORDER, true));
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/database/migrations/add_planet_scans.sql'));
    }

    // ------------------------------------------------------------ the scan

    public function testEveryValueIsRolledOnItsOwn(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 50, 'sensors' => 5]);
        $owner = $this->makePlayer('Owner', ['sector' => 9, 'cloak' => 4]);
        $pid = $this->planet($owner);

        $rolled = [];
        $this->scans()->setRoller(function (int $chance, string $value) use (&$rolled): bool {
            $rolled[$value] = $chance;
            return in_array($value, ['ore', 'credits', 'production'], true);
        });
        $r = $this->scans()->scan($this->ship($me), $pid);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['colonists', 'credits', 'fighters', 'torps', 'ore', 'organics', 'goods', 'energy', 'production'], array_keys($rolled), 'each value is rolled once');
        $this->assertSame([65], array_values(array_unique($rolled)), 'at (10 + 5 - 4/2) x 5');

        $saved = $this->scans()->saved($me, $pid);
        $this->assertSame(65, $saved['chance']);
        $this->assertSame(5000, $saved['found']['credits']);
        $this->assertSame(111, $saved['found']['ore']);
        $this->assertEquals(['prod_ore' => 30, 'prod_organics' => 10, 'prod_goods' => 20, 'prod_energy' => 20, 'prod_fighters' => 10, 'prod_torp' => 10], $saved['found']['production']);
        foreach (['colonists', 'fighters', 'torps', 'organics', 'goods', 'energy'] as $missed) {
            $this->assertNull($saved['found'][$missed], "$missed was missed and stays unknown");
        }
        $this->assertSame(3, $r['data']['values_found']);
        $this->assertSame(9, $r['data']['values_total']);

        // The saved view fills in only what was found.
        $view = $this->scans()->view($this->ship($me), $this->svc('planetModel')->find($pid));
        $this->assertFalse($view['open']);
        $this->assertSame([5000, 111, null, null], [$view['values']['credits'], $view['values']['ore'], $view['values']['fighters'], $view['values']['colonists']]);
    }

    public function testARescanReplacesTheSavedResult(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 50]);
        $pid = $this->planet($this->makePlayer('Owner', ['sector' => 9]));
        $this->scans()->setRoller(fn() => false);
        $this->assertTrue($this->scans()->scan($this->ship($me), $pid)['success']);
        $this->assertSame(1, $this->scanRows());
        $this->assertNull($this->scans()->saved($me, $pid)['found']['colonists']);

        $this->db()->execute('UPDATE planets SET colonists = 777 WHERE planet_id = :p', ['p' => $pid]);
        $this->scans()->setRoller(fn() => true);
        $this->assertTrue($this->scans()->scan($this->ship($me), $pid)['success']);
        $this->assertSame(1, $this->scanRows(), 'one row per scanner and planet');
        $this->assertSame(777, $this->scans()->saved($me, $pid)['found']['colonists']);
        $this->assertSame(48, (int)$this->ship($me)['turns'], 'both scans were paid for');
    }

    public function testASavedScanKeepsItsTimeAndGoesStale(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 50]);
        $pid = $this->planet($this->makePlayer('Owner', ['sector' => 9]));
        $this->saveScan($me, $pid, ['colonists' => 1000, 'fighters' => null], 60, 12);
        $this->db()->execute('UPDATE planets SET colonists = 5, fighters = 9999 WHERE planet_id = :p', ['p' => $pid]);
        $planet = $this->svc('planetModel')->find($pid);
        $saved = $this->scans()->saved($me, $pid);
        $this->assertSame('12m ago', $saved['ago']);
        $this->assertSame(1000, $saved['found']['colonists'], 'the old number stays: it is what the scan found');
        $this->assertNull($this->scans()->shown($this->ship($me), $planet, 'fighters'));
        $this->assertSame(1000, $this->scans()->shown($this->ship($me), $planet, 'colonists'));
        // Another ship has its own result: it knows nothing.
        $other = $this->makePlayer('Other', ['sector' => 5]);
        $this->assertNull($this->scans()->saved($other, $pid));
    }

    public function testTheScanCostsTurnsAndIsRefusedWithoutThem(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 3]);
        $pid = $this->planet($this->makePlayer('Owner', ['sector' => 9]));
        $this->scans()->setRoller(fn() => true);
        $r = $this->scans()->scan($this->ship($me), $pid);
        $this->assertTrue($r['success']);
        $this->assertSame(1, $r['data']['turns_used']);
        $this->assertSame([2, 1], [(int)$this->ship($me)['turns'], (int)$this->ship($me)['turns_used']]);

        // A dearer scan with too few turns: refused, nothing charged, nothing saved.
        $dear = $this->scansWithTurns(5);
        $dear->setRoller(fn() => true);
        $this->db()->execute('DELETE FROM planet_scans');
        $r = $dear->scan($this->ship($me), $pid);
        $this->assertSame(['INSUFFICIENT_TURNS', false], [$r['code'] ?? null, $r['success']]);
        $this->assertContains('Not enough turns', $r['error']);
        $this->assertSame(2, (int)$this->ship($me)['turns']);
        $this->assertSame(0, $this->scanRows());

        $broke = $this->makePlayer('Broke', ['sector' => 5, 'turns' => 0]);
        $this->assertSame('INSUFFICIENT_TURNS', $this->scans()->scan($this->ship($broke), $pid)['code']);

        // A free scan (setting 0) needs no turns.
        $free = $this->scansWithTurns(0);
        $free->setRoller(fn() => true);
        $this->assertTrue($free->scan($this->ship($broke), $pid)['success']);
        $this->assertSame([0, 0], [(int)$this->ship($broke)['turns'], (int)$this->ship($broke)['turns_used']]);
    }

    public function testOnlyAnotherPlayersPlanetInYourSectorCanBeScanned(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20, 'team' => 7]);
        $mate = $this->makePlayer('Mate', ['sector' => 9, 'team' => 7]);
        $stranger = $this->makePlayer('Stranger', ['sector' => 9, 'team' => 8]);
        $own = $this->planet($me);
        $team = $this->planet($mate);
        $none = $this->planet(null);
        $far = $this->planet($stranger, ['sector' => 6]);
        $foe = $this->planet($stranger);

        $svc = $this->scans();
        $svc->setRoller(fn() => true);
        foreach ([$own, $team, $none] as $open) {
            $r = $svc->scan($this->ship($me), $open);
            $this->assertSame('SCAN_NOT_NEEDED', $r['code'] ?? null, "planet $open needs no scan");
        }
        $this->assertSame('WRONG_SECTOR', $svc->scan($this->ship($me), $far)['code']);
        $this->assertSame('NOT_FOUND', $svc->scan($this->ship($me), 99999)['code']);
        $this->assertSame(20, (int)$this->ship($me)['turns'], 'a refused scan costs nothing');
        $this->assertSame(0, $this->scanRows());
        $this->assertTrue($svc->scan($this->ship($me), $foe)['success']);
        $this->assertSame(19, (int)$this->ship($me)['turns']);
    }

    public function testOwnTeamAndUnownedPlanetsAreShownInFull(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'team' => 7]);
        $mate = $this->makePlayer('Mate', ['sector' => 9, 'team' => 7]);
        $stranger = $this->makePlayer('Stranger', ['sector' => 9, 'team' => 8]);
        $loner = $this->makePlayer('Loner', ['sector' => 5, 'team' => 0]);
        $pm = $this->svc('planetModel');
        $own = $pm->find($this->planet($me));
        $team = $pm->find($this->planet($mate));
        $none = $pm->find($this->planet(null));
        $foe = $pm->find($this->planet($stranger));
        $svc = $this->scans();
        $ship = $this->ship($me);
        foreach ([$own, $team, $none] as $p) {
            $v = $svc->view($ship, $p);
            $this->assertTrue($v['open']);
            $this->assertSame([1000, 300, 40, 5000, 111], [$v['values']['colonists'], $v['values']['fighters'], $v['values']['torps'], $v['values']['credits'], $v['values']['ore']]);
        }
        $this->assertFalse($svc->view($ship, $foe)['open']);
        $this->assertFalse($svc->isOpen($this->ship($loner), $team), 'a ship with no team is no one\'s teammate');
        $this->assertFalse($svc->isOpen($this->ship($loner), $foe));
        $this->assertSame(1000, $svc->shown($ship, $team, 'colonists'));
    }

    public function testAMissingTableDoesNotCrashAndRefusesTheScan(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20]);
        $pid = $this->planet($this->makePlayer('Owner', ['sector' => 9]));
        $planet = $this->svc('planetModel')->find($pid);
        $this->login($me);
        $this->db()->execute('DROP TABLE planet_scans');
        Database::forgetColumns();
        try {
            $svc = $this->scans();
            $this->assertFalse($svc->available());
            $this->assertNull($svc->saved($me, $pid));
            $this->assertSame([], $svc->savedFor($me, [$pid]));
            $this->assertNull($svc->shown($this->ship($me), $planet, 'fighters'));
            $masked = $svc->maskRows($this->ship($me), [$planet])[0];
            $this->assertSame([null, null, null], [$masked['colonists'], $masked['fighters'], $masked['scan']]);
            $r = $svc->scan($this->ship($me), $pid);
            $this->assertSame(['UNAVAILABLE', false], [$r['code'], $r['success']]);
            $this->assertContains('add_planet_scans', $r['error']);
            $this->assertSame(20, (int)$this->ship($me)['turns'], 'nothing charged');

            $this->assertPage($this->web('GET', "/planet/$pid"), 'planet page without the table', ['???', 'database update'], ['Scan planet']);
            $this->assertPage($this->web('GET', '/combat'), 'combat page without the table', ['???']);
            $r = $this->api('POST', "/api/v1/game/planet/$pid/scan", $this->token($me));
            $this->assertSame([503, 'UNAVAILABLE'], [$r['status'], $r['json']['error']['code'] ?? null]);
            $this->assertSame(200, $this->api('GET', "/api/v1/game/planet/$pid", $this->token($me))['status']);
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_planet_scans.sql'));
            Database::forgetColumns();
        }
        $this->assertTrue($this->scans()->available(), 'the update brings the table back');
    }

    // ------------------------------------------------------------ the pages

    public function testThePlanetPageHidesEverythingBeforeAScan(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20]);
        $owner = $this->makePlayer('Planet Baron', ['sector' => 9]);
        $pid = $this->planet($owner);
        $this->login($me);
        $page = $this->web('GET', "/planet/$pid");
        $this->assertPage($page, 'unscanned planet', ['Target', 'Planet Baron', 'Yes', 'Scan planet (1 turn)', 'Not scanned yet', '???'],
            ['1,000', '5,000', '>300<', '>111<', '>222<', '>333<', '>444<', '30.0%', '>40<']);
        $this->assertSame(0, $this->scanRows(), 'looking is free and saves nothing');
        $this->assertSame(20, (int)$this->ship($me)['turns']);

        // A saved scan shows what it found, with its age; what it missed stays ???.
        $this->saveScan($me, $pid, ['colonists' => 1000, 'credits' => 5000, 'fighters' => null, 'torps' => null, 'ore' => 111, 'organics' => null,
            'goods' => null, 'energy' => null, 'production' => ['prod_ore' => 30, 'prod_organics' => 10, 'prod_goods' => 20, 'prod_energy' => 20, 'prod_fighters' => 10, 'prod_torp' => 10]], 60, 12);
        $page = $this->web('GET', "/planet/$pid");
        $this->assertPage($page, 'scanned planet', ['Last scan: 12m ago', '60%', '1,000', '5,000', '>111<', '30.0%', '???'], ['>300<', '>222<', 'Not scanned yet']);
    }

    public function testScanningFromThePlanetPageCostsATurnAndSavesAResult(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20, 'sensors' => 20]);
        $pid = $this->planet($this->makePlayer('Planet Baron', ['sector' => 9]));
        $this->login($me);
        $r = $this->web('POST', "/planet/$pid/scan", ['csrf_token' => $this->csrf("/planet/$pid")]);
        $this->assertSame("/planet/$pid", $r['location']);
        $this->assertSame(19, (int)$this->ship($me)['turns']);
        $this->assertSame(1, $this->scanRows());
        $this->assertSame(95, $this->scans()->saved($me, $pid)['chance'], 'sensors 20 against cloak 0 is capped at 95');
        $this->assertPage($this->web('GET', "/planet/$pid"), 'planet after the scan', ['Last scan: just now', '95%']);

        // A wrong token does nothing.
        $this->web('POST', "/planet/$pid/scan", ['csrf_token' => 'wrong']);
        $this->assertSame(19, (int)$this->ship($me)['turns']);
        // Too few turns: a message, nothing saved.
        $this->db()->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $me]);
        $this->db()->execute('DELETE FROM planet_scans');
        $this->web('POST', "/planet/$pid/scan", ['csrf_token' => $this->csrf("/planet/$pid")]);
        $this->assertSame(0, $this->scanRows());
        $this->assertPage($this->web('GET', "/planet/$pid"), 'planet after a refusal', ['Not enough turns']);
    }

    public function testYourOwnAndYourTeamsPlanetsShowEverythingAndOfferNoScan(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20, 'team' => 7]);
        $mate = $this->makePlayer('Mate', ['sector' => 9, 'team' => 7]);
        $own = $this->planet($me);
        $team = $this->planet($mate);
        $none = $this->planet(null);
        $this->login($me);
        foreach ([$own, $team, $none] as $pid) {
            $this->assertPage($this->web('GET', "/planet/$pid"), "planet $pid", ['1,000', '5,000', '>300<', '>111<', '>40<'], ['???', 'Scan planet', 'Not scanned yet']);
        }
        $this->assertPage($this->web('GET', "/planet/$team"), 'team planet production', ['30.0%']);
    }

    public function testTheAttackPageTakesFightersFromTheSavedScan(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20]);
        $pid = $this->planet($this->makePlayer('Planet Baron', ['sector' => 9]), ['fighters' => 4321]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/combat'), 'attack page, unscanned', ['Target', 'Planet Baron', '???', 'Attack (5 turns)', 'Yes'], ['4,321']);

        $this->saveScan($me, $pid, ['fighters' => null]);
        $this->assertPage($this->web('GET', '/combat'), 'attack page, fighters missed', ['???'], ['4,321']);

        $this->saveScan($me, $pid, ['fighters' => 4000]);
        $this->assertPage($this->web('GET', '/combat'), 'attack page, scanned', ['4,000'], ['???', '4,321']);
    }

    public function testTheSectorScanKeepsItsDefenceBandButHidesColonists(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20]);
        $this->planet($this->makePlayer('Planet Baron', ['sector' => 9]), ['colonists' => 123456, 'fighters' => 6000]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/scan'), 'sector scan', ['Target', 'Planet Baron', 'Heavy', '???'], ['123,456']);
    }

    // ------------------------------------------------------------ the API

    public function testTheApiShowsNullsBeforeAScanAndTheScanEndpointWorks(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 20, 'sensors' => 20]);
        $owner = $this->makePlayer('Planet Baron', ['sector' => 9]);
        $pid = $this->planet($owner);
        $tok = $this->token($me);

        $r = $this->api('GET', "/api/v1/game/planet/$pid", $tok);
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertNull($d['scan']);
        $this->assertSame('Target', $d['planet']['planet_name']);
        $this->assertTrue((bool)$d['planet']['base'], 'the base stays visible');
        $this->assertSame($owner, (int)$d['planet']['owner']);
        foreach (['colonists', 'credits', 'fighters', 'torps', 'ore', 'organics', 'goods', 'energy', 'prod_ore', 'prod_organics', 'prod_goods', 'prod_energy', 'prod_fighters', 'prod_torp'] as $k) {
            $this->assertNull($d['planet'][$k], "$k is unknown before a scan");
        }
        $this->assertFalse(isset($d['planet']['scan']), 'the scan object is at the top of the data');

        // The sector listings hide them too.
        foreach (['/api/v1/game/scan', '/api/v1/game/main'] as $path) {
            $p = $this->api('GET', $path, $tok)['json']['data']['planets'][0];
            $this->assertSame([null, null, null], [$p['fighters'], $p['colonists'], $p['credits']], $path);
            $this->assertSame('Target', $p['planet_name']);
        }

        // A saved scan: found values come back, missed ones stay null, with when and the chance.
        $this->saveScan($me, $pid, ['colonists' => 1000, 'fighters' => null, 'ore' => 111, 'production' => ['prod_ore' => 30, 'prod_organics' => 10, 'prod_goods' => 20, 'prod_energy' => 20, 'prod_fighters' => 10, 'prod_torp' => 10]], 70, 5);
        $d = $this->api('GET', "/api/v1/game/planet/$pid", $tok)['json']['data'];
        $this->assertSame([1000, null, 111], [$d['planet']['colonists'], $d['planet']['fighters'], $d['planet']['ore']]);
        $this->assertEquals(30, $d['planet']['prod_ore']);
        $this->assertSame(70, $d['scan']['chance']);
        $this->assertTrue(isset($d['scan']['scanned_at']));
        $this->db()->execute('DELETE FROM planet_scans');

        // Scanning.
        $r = $this->api('POST', "/api/v1/game/planet/$pid/scan", $tok);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $data = $r['json']['data'];
        $this->assertSame([1, 9, 95], [$data['turns_used'], $data['values_total'], $data['scan']['chance']]);
        $this->assertSame(19, (int)$data['ship']['turns']);
        $this->assertSame(1, $this->scanRows());
        $found = $this->scans()->saved($me, $pid)['found'];
        foreach (['colonists' => 1000, 'credits' => 5000, 'fighters' => 300, 'ore' => 111] as $k => $real) {
            $this->assertSame($found[$k], $data['planet'][$k], "$k in the answer is what was saved");
            $this->assertTrue($found[$k] === null || $found[$k] === $real, "$k is the real value or missed");
        }
        $d = $this->api('GET', "/api/v1/game/planet/$pid", $tok)['json']['data'];
        $this->assertSame($found['colonists'], $d['planet']['colonists']);
        $this->assertNotNull($d['scan']);
    }

    public function testTheScanEndpointRefusesWhatCannotBeScanned(): void
    {
        $me = $this->makePlayer('Scanner', ['sector' => 5, 'turns' => 0, 'team' => 7]);
        $mate = $this->makePlayer('Mate', ['sector' => 9, 'team' => 7]);
        $stranger = $this->makePlayer('Stranger', ['sector' => 9]);
        $foe = $this->planet($stranger);
        $far = $this->planet($stranger, ['sector' => 6]);
        $tok = $this->token($me);
        $code = function (int $id) use ($tok): array {
            $r = $this->api('POST', "/api/v1/game/planet/$id/scan", $tok);
            return [$r['status'], $r['json']['error']['code'] ?? null];
        };

        $this->assertSame([400, 'INSUFFICIENT_TURNS'], $code($foe));
        $this->db()->execute('UPDATE ships SET turns = 10 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame([404, 'NOT_FOUND'], $code(99999));
        $this->assertSame([400, 'WRONG_SECTOR'], $code($far));
        $this->assertSame([400, 'SCAN_NOT_NEEDED'], $code($this->planet($me)), 'your own planet');
        $this->assertSame([400, 'SCAN_NOT_NEEDED'], $code($this->planet($mate)), 'a teammate\'s planet');
        $this->assertSame([400, 'SCAN_NOT_NEEDED'], $code($this->planet(null)), 'an unowned planet');
        $this->assertSame(10, (int)$this->ship($me)['turns'], 'none of the refusals cost a turn');
        $this->assertSame(401, $this->api('POST', "/api/v1/game/planet/$foe/scan", 'not-a-token')['status']);
    }

    public function testTheNpcAgentHasAScanPlanetTool(): void
    {
        $tools = new \BNT\NpcAgent\Tools(new \BNT\NpcAgent\ApiClient('http://127.0.0.1:1/api/v1', 1), null);
        $found = array_values(array_filter($tools->definitions(), fn($d) => $d['function']['name'] === 'scan_planet'));
        $this->assertCount(1, $found);
        $this->assertSame(['planet_id'], $found[0]['function']['parameters']['required']);
        $this->assertFalse($found[0]['function']['parameters']['additionalProperties']);
    }
}
