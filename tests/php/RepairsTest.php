<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Models\Upgrade;
use BNT\Services\ComponentDamage;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\RepairService;

/**
 * Repairs (issue #140): armour points bought at a starbase, damaged components repaired there or slowly at the captain's
 * own planet, and the damage itself (ship_component_damage): stored per ship, read as a working level by combat, the escape
 * check and realspace speed, shown on the status page and in the API, viewed and cleared by the admin, and cleared by a
 * rebuild. The page, the API and the scheduler task all work, and nothing breaks before the database update.
 */
final class RepairsTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';
    private static string $adminJar = '';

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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_repairs_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_repairs_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        self::$adminJar = tempnam(sys_get_temp_dir(), 'bntadm');
        $this->db()->execute('DELETE FROM npc_settings WHERE key LIKE \'repairs.%\' OR key = \'ui.deep_space\'');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        @unlink(self::$adminJar);
        // A test that dropped the table puts it back.
        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_component_damage.sql'));
        Database::forgetColumns();
    }

    // ------------------------------------------------------------------ helpers

    private function damage(): ComponentDamage
    {
        return $this->svc('componentDamage');
    }

    private function repairs(array $over = []): RepairService
    {
        $config = self::$config;
        $config['repairs'] = $over + ($config['repairs'] ?? []);
        return new RepairService($this->db(), $this->svc('tradeService'), $this->damage(), $config);
    }

    private function credits(int $id): int
    {
        return (int)$this->ship($id)['credits'];
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value', ['k' => $key, 'v' => $value]);
    }

    /** A planet owned by $owner in $sector. */
    private function planetFor(int $owner, int $sector): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner) VALUES (:n, :s, :o)', ['n' => 'Home ' . $owner . '-' . $sector, 's' => $sector, 'o' => $owner]);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function age(int $shipId, string $component, int $hours): void
    {
        $this->db()->execute('UPDATE ship_component_damage SET updated_at = now() - make_interval(hours => :h) WHERE ship_id = :id AND component = :c',
            ['h' => $hours, 'id' => $shipId, 'c' => $component]);
    }

    /** @return array{status: int, body: string, location: ?string} */
    private function web(string $method, string $path, array $form = [], bool $admin = false): array
    {
        $jar = $admin ? self::$adminJar : self::$jar;
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $jar,
            CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) ? $m[1] : null];
    }

    private function csrf(string $path, bool $admin = false): string
    {
        $r = $this->web('GET', $path, [], $admin);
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

    private function api(string $method, string $path, string $token, array $body = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    // ------------------------------------------------------------------ the update, the settings

    public function testTheUpdateAndTheSettingsAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_component_damage', Migrator::ORDER, true));
        $this->assertTrue(is_file($root . '/database/migrations/add_component_damage.sql'));
        $this->assertTrue($this->damage()->available());
        $specs = GameSettings::specs();
        $defaults = ['repairs.armor_price' => 5, 'repairs.component_pct' => 60, 'repairs.planet_enabled' => true,
            'repairs.planet_armor_pct' => 0.005, 'repairs.planet_component_hours' => 6];
        foreach ($defaults as $key => $default) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Repairs', $specs[$key]['group']);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default");
        }
        $this->assertSame(159, count($specs));
        $this->assertSame(19, count(GameSettings::GROUPS));
        // The table is deleted with its ship.
        $id = $this->makePlayer('Doomed', ['beams' => 4]);
        $this->damage()->add($id, 'beams', 2);
        $this->db()->execute('DELETE FROM ships WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM ship_component_damage')['c']);
    }

    // ------------------------------------------------------------------ the damage store

    public function testDamageIsStoredClampedAndRepaired(): void
    {
        $id = $this->makePlayer('Scarred', ['beams' => 5, 'shields' => 2, 'cloak' => 0]);
        $this->assertSame([], $this->damage()->forShip($id));
        $this->assertSame(2, $this->damage()->add($id, 'beams', 2));
        $this->assertSame(['beams' => 2], $this->damage()->forShip($id));
        $this->assertSame(3, $this->damage()->add($id, 'beams', 9), 'a component cannot lose more levels than it has');
        $this->assertSame(['beams' => 5], $this->damage()->forShip($id));
        $this->assertSame(0, $this->damage()->add($id, 'beams', 1), 'nothing is left to lose');
        $this->assertSame(0, $this->damage()->add($id, 'cloak', 2), 'a level-0 component takes no damage');
        $this->assertSame(0, $this->damage()->add($id, 'warp_core', 1), 'an unknown component takes none');
        $this->assertSame(0, $this->damage()->add($id, 'shields', 0));
        $this->damage()->add($id, 'shields', 1);

        $this->assertSame(2, $this->damage()->repair($id, 'beams', 2));
        $this->assertSame(['beams' => 3, 'shields' => 1], $this->damage()->forShip($id));
        $this->assertSame(3, $this->damage()->repair($id, 'beams'), 'no number repairs all of it');
        $this->assertSame(['shields' => 1], $this->damage()->forShip($id), 'a repaired component has no row');
        $this->assertSame(0, $this->damage()->repair($id, 'beams'));
        $this->assertSame(1, $this->damage()->clear($id));
        $this->assertSame([], $this->damage()->forShip($id));

        $this->assertSame(0, ComponentDamage::level(3, 5), 'never below 0');
        $this->assertSame(2, ComponentDamage::level(5, 3));
    }

    public function testEffectiveLevelsAndTheSummary(): void
    {
        $id = $this->makePlayer('Worn', ['engines' => 6, 'armor' => 4]);
        $this->damage()->add($id, 'engines', 2);
        $ship = $this->ship($id);
        $this->assertSame(4, $this->damage()->effective($ship, 'engines'));
        $this->assertSame(4, $this->damage()->effective($ship, 'armor'), 'an undamaged component works at its level');
        $this->assertSame(0, $this->damage()->effective($ship, 'beams'));
        $worn = $this->damage()->applyTo($ship);
        $this->assertSame(4, $worn['engines']);
        $this->assertSame($ship['credits'], $worn['credits']);
        $fresh = $this->ship($this->makePlayer('Fresh'));
        $this->assertSame($fresh, $this->damage()->applyTo($fresh), 'a ship without damage comes back unchanged');
        $summary = $this->damage()->summary($ship);
        $this->assertSame(['level' => 6, 'damage' => 2, 'effective' => 4], $summary['engines']);
        $this->assertSame(['level' => 4, 'damage' => 0, 'effective' => 4], $summary['armor']);
        $this->assertCount(10, $summary);
        $row = ['engines' => 3];   // a row without a ship id is left as it is
        $this->assertSame($row, $this->damage()->applyTo($row));
    }

    public function testNothingBreaksBeforeTheUpdate(): void
    {
        $id = $this->makePlayer('Early', ['sector' => 1, 'beams' => 4, 'credits' => 100000, 'armor' => 3, 'armor_pts' => 10, 'ship_fighters' => 0, 'torps' => 0]);
        $this->db()->execute('DROP TABLE ship_component_damage');
        Database::forgetColumns();
        $this->assertFalse($this->damage()->available());
        $this->assertSame([], $this->damage()->forShip($id));
        $this->assertSame(0, $this->damage()->add($id, 'beams', 2));
        $this->assertSame(0, $this->damage()->clear($id));
        $this->assertSame(4, $this->damage()->effective($this->ship($id), 'beams'));
        $this->assertSame(0, $this->damage()->repairAtOwnPlanets(1));
        $options = $this->repairs()->options($this->ship($id));
        $this->assertFalse($options['update_applied']);
        $this->assertSame([], $options['components']);
        $r = $this->repairs()->repairComponent($this->ship($id), 'beams', 1);
        $this->assertSame('UPDATE_NEEDED', $r['code']);
        $this->assertTrue($this->repairs()->buyArmour($this->ship($id), 1)['success'], 'armour does not need the update');
        // And a fight reads plain levels.
        $b = $this->makePlayer('Target', ['sector' => 6, 'ship_fighters' => 0]);
        $this->db()->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $id]);
        $combat = $this->svc('combatModel');
        $this->assertSame($combat->calculateBeamDamage(4) - $combat->calculateShieldStrength(0),
            $combat->shipVsShip($this->ship($id), $this->ship($b))['defender_damage']);
        $r = $this->svc('combatService')->attackShip($this->ship($id), $b);
        $this->assertTrue($r['success'], $r['text']);
    }

    // ------------------------------------------------------------------ where the working level counts

    public function testDamagedBeamsShieldsAndArmourWorkAtTheirWorkingLevels(): void
    {
        $combat = $this->svc('combatModel');
        $quiet = ['ship_fighters' => 0, 'torps' => 0, 'sector' => 6];
        $a = $this->makePlayer('Gunner', $quiet + ['beams' => 5]);
        $b = $this->makePlayer('Target', $quiet + ['shields' => 0]);
        $whole = $combat->shipVsShip($this->ship($a), $this->ship($b));
        $this->assertSame($combat->calculateBeamDamage(5) - $combat->calculateShieldStrength(0), $whole['defender_damage']);
        $this->damage()->add($a, 'beams', 2);
        $hurt = $combat->shipVsShip($this->ship($a), $this->ship($b));
        $this->assertSame($combat->calculateBeamDamage(3) - $combat->calculateShieldStrength(0), $hurt['defender_damage'], 'beams at level 3');

        // Damaged shields protect less.
        $c = $this->makePlayer('Shielded', $quiet + ['shields' => 4]);
        $before = $combat->shipVsShip($this->ship($a), $this->ship($c))['defender_damage'];
        $this->damage()->add($c, 'shields', 3);
        $after = $combat->shipVsShip($this->ship($a), $this->ship($c))['defender_damage'];
        $this->assertSame($combat->calculateBeamDamage(3) - $combat->calculateShieldStrength(1), $after);
        $this->assertTrue($after > $before);

        // Damaged armour holds fewer points than the points left say.
        $d = $this->makePlayer('Plated', $quiet + ['armor' => 10, 'armor_pts' => 500]);
        $this->assertFalse($combat->destroysShip($this->ship($d), 300));
        $this->damage()->add($d, 'armor', 8);
        $this->assertTrue($combat->destroysShip($this->ship($d), 300), 'armour at level 2 holds only 225');
        $this->assertTrue($combat->destroysShip(['armor' => 10, 'armor_pts' => 500], 6000), 'a row without an id is read as it is');
    }

    public function testDamagedEnginesAndSensorsChangeTheEscapeCheck(): void
    {
        $combat = $this->svc('combatModel');
        $attacker = $this->makePlayer('Chaser', ['engines' => 3, 'sensors' => 2, 'sector' => 6]);
        $runner = $this->makePlayer('Runner', ['engines' => 6, 'cloak' => 4, 'sector' => 6]);
        $this->assertTrue($combat->canEscape($this->ship($attacker), $this->ship($runner)));
        $this->damage()->add($runner, 'engines', 4);
        $this->assertTrue($combat->canEscape($this->ship($attacker), $this->ship($runner)), 'still cloaked well enough');
        $this->damage()->add($runner, 'cloak', 3);
        $this->assertFalse($combat->canEscape($this->ship($attacker), $this->ship($runner)), 'engines 2 and cloak 1: caught');
        $this->damage()->clear($runner);
        $this->assertTrue($combat->canEscape($this->ship($attacker), $this->ship($runner)));
        // The same through a real attack.
        $this->damage()->add($runner, 'engines', 4);
        $this->damage()->add($runner, 'cloak', 3);
        $r = $this->svc('combatService')->attackShip($this->ship($attacker), $runner);
        $this->assertTrue($r['success']);
        $this->assertTrue(($r['data']['outcome'] ?? '') !== 'escaped', 'a damaged ship cannot get away');
    }

    public function testDamagedEnginesFlyAtTheirWorkingLevelInRealspace(): void
    {
        $realspace = $this->svc('realspaceService');
        $id = $this->makePlayer('Flyer', ['engines' => 10]);
        $whole = $realspace->speed($this->ship($id));
        $this->damage()->add($id, 'engines', 4);
        $this->assertSame($realspace->speed(['engines' => 6]), $realspace->speed($this->ship($id)));
        $this->assertTrue($realspace->speed($this->ship($id)) < $whole);
    }

    public function testDowngradingAComponentTrimsItsDamage(): void
    {
        $id = $this->makePlayer('Selling', ['sector' => 1, 'beams' => 5]);
        $this->damage()->add($id, 'beams', 4);
        $r = (new Upgrade($this->db()))->downgradeComponent($id, 'beams', self::$config, 3);
        $this->assertTrue($r['success'], (string)($r['error'] ?? ''));
        $this->assertSame(['beams' => 2], $this->damage()->forShip($id), 'damage cannot exceed the 2 levels left');
        (new Upgrade($this->db()))->downgradeComponent($id, 'beams', self::$config, 2);
        $this->assertSame([], $this->damage()->forShip($id));
    }

    public function testARebuildClearsTheDamage(): void
    {
        $id = $this->makePlayer('Phoenix', ['beams' => 6, 'ship_destroyed' => true, 'dev_escapepod' => true]);
        $this->damage()->add($id, 'beams', 3);
        $r = $this->svc('shipModel')->restartAfterDestruction($this->ship($id), self::$config);
        $this->assertSame('pod', $r['outcome']);
        $this->assertSame([], $this->damage()->forShip($id), 'the escape-pod rebuild clears it');

        $small = $this->makePlayer('Patched', ['hull' => 2, 'beams' => 2, 'ship_destroyed' => true, 'dev_escapepod' => false]);
        $this->damage()->add($small, 'beams', 1);
        $r = $this->svc('shipModel')->restartAfterDestruction($this->ship($small), self::$config);
        $this->assertSame('rebuild', $r['outcome']);
        $this->assertSame([], $this->damage()->forShip($small), 'so does the free rebuild');
    }

    // ------------------------------------------------------------------ armour at a starbase

    public function testBuyingArmourPointsAtAStarbase(): void
    {
        $id = $this->makePlayer('Plater', ['sector' => 1, 'armor' => 3, 'armor_pts' => 100, 'credits' => 10000]);
        $max = (int)round(1.5 ** 3 * 100);
        $this->assertSame($max - 100, RepairService::armourRoom($this->ship($id)));
        $r = $this->repairs()->buyArmour($this->ship($id), 50);
        $this->assertTrue($r['success'], (string)($r['error'] ?? ''));
        $this->assertSame(250, $r['cost'], '5 credits a point');
        $this->assertSame(150, (int)$this->ship($id)['armor_pts']);
        $this->assertSame(9750, $this->credits($id));

        $over = $this->repairs()->buyArmour($this->ship($id), $max);
        $this->assertSame('ARMOUR_ROOM', $over['code']);
        $this->assertSame(150, (int)$this->ship($id)['armor_pts'], 'respects the armour maximum');
        $this->assertSame('INVALID_AMOUNT', $this->repairs()->buyArmour($this->ship($id), 0)['code']);

        $this->assertTrue($this->repairs()->buyArmour($this->ship($id), $max - 150)['success']);
        $this->assertSame($max, (int)$this->ship($id)['armor_pts']);
        $this->assertSame('ARMOUR_FULL', $this->repairs()->buyArmour($this->ship($id), 1)['code']);
    }

    public function testArmourPriceIsASettingAndFollowsTheStarbaseTerms(): void
    {
        $id = $this->makePlayer('Buyer', ['sector' => 1, 'armor' => 5, 'armor_pts' => 0, 'credits' => 1000]);
        $r = $this->repairs(['armor_price' => 7])->buyArmour($this->ship($id), 10);
        $this->assertSame(70, $r['cost']);
        $free = $this->repairs(['armor_price' => 0])->buyArmour($this->ship($id), 10);
        $this->assertSame(0, $free['cost']);
        $this->assertSame(930, $this->credits($id));
        // An outlaw pays the starbase surcharge, as for fighters and torpedoes.
        $this->db()->execute('UPDATE ships SET alignment = -500 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame(81, $this->repairs(['armor_price' => 7])->armourCost($this->ship($id), 10), '15% more, rounded up');
        // Pirates are refused.
        $this->db()->execute('UPDATE ships SET alignment = -5000 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('SERVICE_REFUSED', $this->repairs()->buyArmour($this->ship($id), 1)['code']);
    }

    public function testArmourNeedsAStarbaseAndCredits(): void
    {
        $far = $this->makePlayer('Far', ['sector' => 5, 'armor' => 3, 'armor_pts' => 10, 'credits' => 10000]);
        $this->assertSame('NOT_STARBASE', $this->repairs()->buyArmour($this->ship($far), 5)['code']);
        $this->assertSame(10, (int)$this->ship($far)['armor_pts']);
        $poor = $this->makePlayer('Poor', ['sector' => 1, 'armor' => 3, 'armor_pts' => 10, 'credits' => 12]);
        $r = $this->repairs()->buyArmour($this->ship($poor), 3);
        $this->assertSame('INSUFFICIENT_CREDITS', $r['code']);
        $this->assertSame(12, $this->credits($poor));
        $this->assertSame(10, (int)$this->ship($poor)['armor_pts']);
        $this->assertTrue($this->repairs()->buyArmour($this->ship($poor), 2)['success']);
    }

    // ------------------------------------------------------------------ components at a starbase

    public function testRepairingComponentsCostsAShareOfTheUpgradePrice(): void
    {
        $id = $this->makePlayer('Mender', ['sector' => 1, 'beams' => 5, 'credits' => 100000]);
        $this->damage()->add($id, 'beams', 3);
        $ship = $this->ship($id);
        // The damaged levels are the top three; repairing them buys levels 3, 4 and 5 again (priced from the working level 2 up).
        $all = (int)ceil(Upgrade::upgradeLevelsCost(2, 3, self::$config, 0.0, 1.0) * 0.6);
        $one = (int)ceil(Upgrade::upgradeLevelsCost(2, 1, self::$config, 0.0, 1.0) * 0.6);
        $options = $this->repairs()->options($ship);
        $this->assertSame($one, $options['components']['beams']['cost_one']);
        $this->assertSame($all, $options['components']['beams']['cost_all']);
        $this->assertSame(2, $options['components']['beams']['effective']);

        $r = $this->repairs()->repairComponent($ship, 'beams', 1);
        $this->assertTrue($r['success'], (string)($r['error'] ?? ''));
        $this->assertSame($one, $r['cost']);
        $this->assertSame(['beams' => 2], $this->damage()->forShip($id));
        $this->assertSame(100000 - $one, $this->credits($id));

        $rest = $this->repairs()->repairComponent($this->ship($id), 'beams');
        $this->assertSame(2, $rest['levels'], 'no number repairs all that is left');
        $this->assertSame([], $this->damage()->forShip($id));
        $this->assertSame(5, (int)$this->ship($id)['beams'], 'the upgrade level itself never changed');
    }

    public function testTheRepairShareIsASetting(): void
    {
        $id = $this->makePlayer('Haggler', ['sector' => 1, 'engines' => 4, 'credits' => 100000]);
        $this->damage()->add($id, 'engines', 2);
        $full = (int)Upgrade::upgradeLevelsCost(2, 2, self::$config, 0.0, 1.0);
        $this->assertSame($full, $this->repairs(['component_pct' => 100])->componentCost($this->ship($id), 'engines', 2, 2));
        $this->assertSame((int)ceil($full / 2), $this->repairs(['component_pct' => 50])->componentCost($this->ship($id), 'engines', 2, 2));
        $this->assertSame(0, $this->repairs(['component_pct' => 0])->componentCost($this->ship($id), 'engines', 2, 2));
    }

    public function testRepairRefusals(): void
    {
        $id = $this->makePlayer('Stuck', ['sector' => 5, 'beams' => 5, 'credits' => 1000000]);
        $this->damage()->add($id, 'beams', 2);
        $this->assertSame('NOT_STARBASE', $this->repairs()->repairComponent($this->ship($id), 'beams', 1)['code']);
        $this->db()->execute('UPDATE ships SET sector = 1 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('INVALID_COMPONENT', $this->repairs()->repairComponent($this->ship($id), 'warp_core', 1)['code']);
        $this->assertSame('NOT_DAMAGED', $this->repairs()->repairComponent($this->ship($id), 'shields', 1)['code']);
        $this->assertSame('TOO_MANY_LEVELS', $this->repairs()->repairComponent($this->ship($id), 'beams', 3)['code']);
        $this->db()->execute('UPDATE ships SET credits = 5 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('INSUFFICIENT_CREDITS', $this->repairs()->repairComponent($this->ship($id), 'beams', 2)['code']);
        $this->assertSame(['beams' => 2], $this->damage()->forShip($id), 'a refused repair changes nothing');
        $this->assertSame(5, $this->credits($id));
        $this->db()->execute('UPDATE ships SET alignment = -5000, credits = 1000000 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('SERVICE_REFUSED', $this->repairs()->repairComponent($this->ship($id), 'beams', 1)['code']);
    }

    // ------------------------------------------------------------------ the own-planet repair

    public function testShipsRepairSlowlyAtTheirOwnPlanets(): void
    {
        $home = $this->makePlayer('Homebody', ['sector' => 5, 'armor' => 3, 'armor_pts' => 100, 'beams' => 4]);
        $this->planetFor($home, 5);
        $max = (int)round(1.5 ** 3 * 100);   // 338
        $this->assertSame('Repaired armour on 1 ships and 0 damaged component levels at own planets', $this->repairs()->planetTick(1));
        $this->assertSame(100 + (int)ceil($max * 0.005), (int)$this->ship($home)['armor_pts'], '0.5% of the maximum, a tick');
        $this->repairs()->planetTick(3);
        $this->assertSame(102 + (int)ceil($max * 0.005 * 3), (int)$this->ship($home)['armor_pts'], 'missed ticks count');
        $this->db()->execute('UPDATE ships SET armor_pts = :a WHERE ship_id = :id', ['a' => $max - 1, 'id' => $home]);
        $this->repairs()->planetTick(1);
        $this->assertSame($max, (int)$this->ship($home)['armor_pts'], 'never past the maximum');
        $this->assertSame('Repaired armour on 0 ships and 0 damaged component levels at own planets', $this->repairs()->planetTick(1));

        // At least one point, even for a tiny ship.
        $tiny = $this->makePlayer('Tiny', ['sector' => 6, 'armor' => 0, 'armor_pts' => 10]);
        $this->planetFor($tiny, 6);
        $this->repairs()->planetTick(1);
        $this->assertSame(11, (int)$this->ship($tiny)['armor_pts']);
    }

    public function testOnlyTheOwnersShipAtItsOwnPlanetRepairs(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7, 'armor' => 3, 'armor_pts' => 100]);
        $away = $this->makePlayer('Away', ['sector' => 8, 'armor' => 3, 'armor_pts' => 100]);
        $guest = $this->makePlayer('Guest', ['sector' => 7, 'armor' => 3, 'armor_pts' => 100]);
        $npc = $this->makePlayer('Robot', ['sector' => 7, 'armor' => 3, 'armor_pts' => 100, 'is_npc' => true]);
        $wreck = $this->makePlayer('Wreck', ['sector' => 7, 'armor' => 3, 'armor_pts' => 100, 'ship_destroyed' => true]);
        $this->planetFor($owner, 7);
        $this->planetFor($away, 9);   // a planet of its own, but not in the sector it is in
        $this->repairs()->planetTick(1);
        $this->assertSame(102, (int)$this->ship($owner)['armor_pts'], 'the owner, in the planet\'s sector');
        $this->assertSame(100, (int)$this->ship($away)['armor_pts'], 'owns a planet, but in another sector');
        $this->assertSame(100, (int)$this->ship($guest)['armor_pts'], 'someone else\'s planet');
        $this->assertSame(100, (int)$this->ship($npc)['armor_pts'], 'NPCs restock themselves');
        $this->assertSame(100, (int)$this->ship($wreck)['armor_pts'], 'a destroyed ship');
    }

    public function testDamagedComponentsRepairOneLevelPerWaitAtAnOwnPlanet(): void
    {
        $id = $this->makePlayer('Patient', ['sector' => 5, 'beams' => 5, 'shields' => 4, 'armor' => 0, 'armor_pts' => 0]);
        $this->planetFor($id, 5);
        $this->damage()->add($id, 'beams', 3);
        $this->damage()->add($id, 'shields', 2);
        $this->repairs()->planetTick(1);
        $this->assertSame(['beams' => 3, 'shields' => 2], $this->damage()->forShip($id), 'a fresh hit waits its hours');
        $this->age($id, 'beams', 7);
        $this->assertContains('1 damaged component levels', $this->repairs()->planetTick(1));
        $this->assertSame(['beams' => 2, 'shields' => 2], $this->damage()->forShip($id), 'one level, and its clock restarts');
        $this->repairs()->planetTick(1);
        $this->assertSame(['beams' => 2, 'shields' => 2], $this->damage()->forShip($id));
        $this->age($id, 'beams', 7);
        $this->age($id, 'shields', 7);
        $this->repairs()->planetTick(1);
        $this->assertSame(['beams' => 1, 'shields' => 1], $this->damage()->forShip($id));
        // The hours are a setting; 0 turns component repairs off.
        $this->age($id, 'beams', 7);
        $this->repairs(['planet_component_hours' => 0])->planetTick(1);
        $this->assertSame(['beams' => 1, 'shields' => 1], $this->damage()->forShip($id));
        $this->repairs(['planet_component_hours' => 24])->planetTick(1);
        $this->assertSame(['beams' => 1, 'shields' => 1], $this->damage()->forShip($id), 'a 24-hour wait: 7 hours is not enough');
        $this->age($id, 'beams', 30);
        $this->repairs(['planet_component_hours' => 24])->planetTick(1);
        $this->assertSame(['shields' => 1], $this->damage()->forShip($id), 'a repaired component has no row');
    }

    public function testOwnPlanetRepairsCanBeTurnedOffAndRunFromTheScheduler(): void
    {
        $id = $this->makePlayer('Scheduled', ['sector' => 5, 'armor' => 3, 'armor_pts' => 100, 'beams' => 3]);
        $this->planetFor($id, 5);
        $this->damage()->add($id, 'beams', 1);
        $this->age($id, 'beams', 9);
        $this->assertSame('Own-planet repairs are turned off', $this->repairs(['planet_enabled' => false])->planetTick(1));
        $this->assertSame(100, (int)$this->ship($id)['armor_pts']);
        // The admin's switch and rates are read from Admin -> Settings by the task.
        $this->setSetting('repairs.planet_armor_pct', '0.1');
        $svc = \BNT\Core\Services::create(self::$config, $this->db());
        $r = GameSchedule::build($this->db(), self::$config, $svc)->forceRun('planet_repair');
        $this->assertSame('success', $r['status'], json_encode($r));
        $this->assertSame(100 + 34, (int)$this->ship($id)['armor_pts'], '10% of 338, rounded up');
        $this->assertSame([], $this->damage()->forShip($id));
        $this->setSetting('repairs.planet_enabled', 'false');
        $svc = \BNT\Core\Services::create(self::$config, $this->db());
        $r = GameSchedule::build($this->db(), self::$config, $svc)->forceRun('planet_repair');
        $this->assertContains('turned off', (string)$r['result']);
    }

    // ------------------------------------------------------------------ the web and the API

    public function testTheUpgradesPageSellsRepairsInBothPageStyles(): void
    {
        $id = $this->makePlayer('Webber', ['sector' => 1, 'armor' => 3, 'armor_pts' => 100, 'beams' => 5, 'credits' => 50000]);
        $this->damage()->add($id, 'beams', 2);
        $this->login($id);
        foreach (['classic' => 'false', 'deep space' => 'true'] as $style => $deep) {
            $this->setSetting('ui.deep_space', $deep);
            $page = $this->web('GET', '/upgrades');
            $this->assertPage($page, "upgrades, $style", ['id="repairs"', 'Armour points', 'Beam Weapons', 'damaged by 2', 'works at level 3', 'Buy armour']);
        }
        $csrf = $this->csrf('/upgrades');
        $r = $this->web('POST', '/upgrades/repair-armour', ['points' => '20']);
        $this->assertSame('/upgrades#repairs', $r['location']);
        $this->assertSame(100, (int)$this->ship($id)['armor_pts'], 'a post without the CSRF token buys nothing');
        $this->web('POST', '/upgrades/repair-armour', ['csrf_token' => $csrf, 'points' => '20']);
        $this->assertSame(120, (int)$this->ship($id)['armor_pts']);
        $this->assertSame(49900, $this->credits($id));
        $this->web('POST', '/upgrades/repair', ['csrf_token' => $csrf, 'component' => 'beams', 'levels' => '1']);
        $this->assertSame(['beams' => 1], $this->damage()->forShip($id));
        $this->assertContains('repaired by 1 level', $this->web('GET', '/upgrades')['body']);
        $this->web('POST', '/upgrades/repair', ['csrf_token' => $csrf, 'component' => 'beams', 'levels' => '']);
        $this->assertSame([], $this->damage()->forShip($id), 'a blank number repairs all of it');
        $this->assertPage($this->web('GET', '/upgrades'), 'upgrades, nothing damaged', ['No component is damaged']);
    }

    public function testFillUpBuysAllTheRoomOrWhatTheCreditsCover(): void
    {
        $max = \BNT\Models\ShipCapacity::armorPoints(3);
        $id = $this->makePlayer('Filler', ['sector' => 1, 'armor' => 3, 'armor_pts' => 100, 'credits' => 1000000]);
        $this->login($id);
        $this->assertPage($this->web('GET', '/upgrades'), 'upgrades', ['Fill up']);
        $csrf = $this->csrf('/upgrades');
        $this->web('POST', '/upgrades/repair-armour', ['csrf_token' => $csrf, 'points' => '1', 'fill' => '1']);
        $this->assertSame($max, (int)$this->ship($id)['armor_pts'], 'Fill up ignores the number box and fills the room');
        $this->assertSame(1000000 - ($max - 100) * 5, $this->credits($id));

        $this->db()->execute('UPDATE ships SET armor_pts = 100, credits = 52 WHERE ship_id = :id', ['id' => $id]);
        $this->web('POST', '/upgrades/repair-armour', ['csrf_token' => $csrf, 'fill' => '1']);
        $this->assertSame(110, (int)$this->ship($id)['armor_pts'], 'short of credits, Fill up buys as many as they cover');
        $this->assertSame(2, $this->credits($id));
    }

    public function testTheStatusPageShowsTheDamage(): void
    {
        $id = $this->makePlayer('Statused', ['sector' => 5, 'engines' => 6]);
        $this->damage()->add($id, 'engines', 2);
        $this->login($id);
        $this->assertPage($this->web('GET', '/status'), 'status', ['damaged by 2, works at 4']);
        $this->damage()->clear($id);
        $this->assertPage($this->web('GET', '/status'), 'status, whole', [], ['damaged by']);
    }

    public function testTheApiShowsDamageAndSellsRepairs(): void
    {
        $id = $this->makePlayer('Apier', ['sector' => 1, 'armor' => 3, 'armor_pts' => 100, 'beams' => 5, 'credits' => 50000]);
        $this->damage()->add($id, 'beams', 2);
        $token = $this->token($id);
        $status = $this->api('GET', '/api/v1/game/status', $token)['json']['data'];
        $this->assertSame(['level' => 5, 'damage' => 2, 'effective' => 3], $status['ship']['component_damage']['beams']);
        $this->assertSame(0, $status['ship']['component_damage']['shields']['damage']);
        $main = $this->api('GET', '/api/v1/game/main', $token)['json']['data'];
        $this->assertSame(2, $main['ship']['component_damage']['beams']['damage']);

        $opts = $this->api('GET', '/api/v1/game/repair', $token)['json']['data']['repair'];
        $this->assertTrue($opts['at_starbase']);
        $this->assertSame(5, $opts['armour']['price_each']);
        $this->assertSame(238, $opts['armour']['room']);
        $this->assertSame(2, $opts['components']['beams']['damage']);

        $buy = $this->api('POST', '/api/v1/game/repair/armour', $token, ['points' => 30]);
        $this->assertSame(200, $buy['status'], json_encode($buy['json']));
        $this->assertSame(130, (int)$buy['json']['data']['ship']['armor_pts']);
        $this->assertSame(150, $buy['json']['data']['repair']['cost']);
        $bad = $this->api('POST', '/api/v1/game/repair/armour', $token, ['points' => 100000]);
        $this->assertSame('ARMOUR_ROOM', $bad['json']['error']['code']);

        $fix = $this->api('POST', '/api/v1/game/repair/component', $token, ['component' => 'beams', 'levels' => 1]);
        $this->assertSame(200, $fix['status'], json_encode($fix['json']));
        $this->assertSame(1, $fix['json']['data']['component_damage']['beams']['damage']);
        $none = $this->api('POST', '/api/v1/game/repair/component', $token, ['component' => 'shields']);
        $this->assertSame('NOT_DAMAGED', $none['json']['error']['code']);

        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $id]);
        $away = $this->api('POST', '/api/v1/game/repair/armour', $token, ['points' => 1]);
        $this->assertSame(403, $away['status']);
        $this->assertSame('NOT_STARBASE', $away['json']['error']['code']);
    }

    public function testTheAdminSeesAndClearsDamage(): void
    {
        $id = $this->makePlayer('Patient', ['sector' => 5, 'beams' => 5, 'shields' => 3]);
        $this->damage()->add($id, 'beams', 2);
        $this->damage()->add($id, 'shields', 1);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', true), 'password' => 'secret'], true);
        $page = $this->web('GET', "/admin/players/$id/edit", [], true);
        $this->assertPage($page, 'player editor', ['Component damage', 'Clear all damage', 'Beam Weapons', 'Shields']);
        $csrf = $this->csrf("/admin/players/$id/edit", true);
        $r = $this->web('POST', "/admin/players/$id/damage", ['component' => 'beams'], true);
        $this->assertSame(['beams' => 2, 'shields' => 1], $this->damage()->forShip($id), 'no CSRF token, no change');
        $this->web('POST', "/admin/players/$id/damage", ['csrf_token' => $csrf, 'component' => 'beams'], true);
        $this->assertSame(['shields' => 1], $this->damage()->forShip($id), 'one component cleared');
        $this->web('POST', "/admin/players/$id/damage", ['csrf_token' => $csrf], true);
        $this->assertSame([], $this->damage()->forShip($id), 'no component clears all');
        $this->assertPage($this->web('GET', "/admin/players/$id/edit", [], true), 'player editor, whole', ['No component is damaged'], ['Clear all damage']);
        $this->web('POST', "/admin/players/$id/damage", ['csrf_token' => $csrf, 'component' => 'warp_core'], true);
        $this->assertSame([], $this->damage()->forShip($id));
        $this->assertTrue($r['status'] !== 500);
        // Before the update the editor says so.
        $this->db()->execute('DROP TABLE ship_component_damage');
        Database::forgetColumns();
        $this->assertPage($this->web('GET', "/admin/players/$id/edit", [], true), 'player editor before the update', ['add_component_damage']);
    }
}
