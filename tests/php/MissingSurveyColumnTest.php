<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;

/**
 * A server where the database update add_blind_navigation (the column ships.dev_surveyprobe) has not been applied yet
 * (GitHub issue #246): starting over after a destroyed ship (web, API and Ironman) still works, and the survey probe is
 * refused with a note instead of a database error. The column is dropped in setUp and put back after every test.
 */
final class MissingSurveyColumnTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_missing_col_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        HttpServers::stop(self::$port);
        @unlink(sys_get_temp_dir() . '/bnt_missing_col_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->db()->execute('ALTER TABLE ships DROP COLUMN IF EXISTS dev_surveyprobe');
        Database::forgetColumns();
    }

    public function tearDown(): void
    {
        $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS dev_surveyprobe INTEGER NOT NULL DEFAULT 0');
        Database::forgetColumns();
        @unlink(self::$jar);
    }

    private function pilot(array $over = []): int
    {
        static $n = 0;
        $n++;
        return $this->makePlayer("Pilot $n", $over + ['sector' => 1, 'credits' => 50000000, 'turns' => 100]);
    }

    /** @return array{status: int, body: string, location: ?string} */
    private function web(string $method, string $path, array $form = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) ? $m[1] : null];
    }

    /** @return array{status: int, json: ?array} */
    private function api(string $method, string $path, ?string $token, array $body = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function csrf(string $path = '/'): string
    {
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->web('GET', $path)['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path");
        return $m[1];
    }

    private function destroyedWithPod(int $id): void
    {
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE, dev_escapepod = TRUE, hull = 5, dev_beacon = 3 WHERE ship_id = :id', ['id' => $id]);
    }

    public function testHasColumnFollowsTheSchema(): void
    {
        $db = $this->db();
        $this->assertFalse($db->hasColumn('ships', 'dev_surveyprobe'));
        $this->assertTrue($db->hasColumn('ships', 'dev_beacon'));
        $this->assertFalse($db->hasColumn('no_such_table', 'dev_beacon'));
        $db->execute('ALTER TABLE ships ADD COLUMN dev_surveyprobe INTEGER NOT NULL DEFAULT 0');
        $this->assertTrue($db->hasColumn('ships', 'dev_surveyprobe'), 'a missing column is asked again, so the update takes effect at once');
        $this->assertTrue($db->hasColumn('ships', 'dev_surveyprobe'), 'a hit is remembered');
    }

    public function testStartingOverWithAnEscapePodWorksOnTheWeb(): void
    {
        $id = $this->pilot(['sector' => 7]);
        $this->destroyedWithPod($id);
        $email = $this->ship($id)['email'];
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'signed in');
        $ship = $this->ship($id);
        $this->assertFalse((bool)$ship['ship_destroyed'], 'a new ship');
        $this->assertFalse((bool)$ship['dev_escapepod'], 'the pod is used up');
        $this->assertSame(1, (int)$ship['sector']);
        $this->assertSame(0, (int)$ship['hull']);
        $this->assertSame(0, (int)$ship['dev_beacon'], 'the other devices went down with the ship');
    }

    public function testStartingOverWithAnEscapePodWorksOnTheApi(): void
    {
        $id = $this->pilot(['sector' => 7]);
        $this->destroyedWithPod($id);
        $r = $this->api('POST', '/api/v1/auth/login', null, ['email' => $this->ship($id)['email'], 'password' => 'password123']);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $ship = $this->ship($id);
        $this->assertFalse((bool)$ship['ship_destroyed']);
        $this->assertFalse((bool)$ship['dev_escapepod']);
        $this->assertSame(1, (int)$ship['sector']);
        $this->assertSame(0, (int)$ship['dev_beacon']);
    }

    public function testTheIronmanResetWorks(): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24]])]);
        $id = $this->pilot(['sector' => 9]);
        $this->db()->execute("UPDATE ships SET ship_destroyed = TRUE, eliminated_at = now() - interval '2 hours',
            respawn_at = now() - interval '1 minute', hull = 6, dev_beacon = 2, credits = 5 WHERE ship_id = :id", ['id' => $id]);
        $iron = $this->svc('ironmanService');
        $this->assertTrue($iron->state($id)['ready']);
        $r = $iron->restart($id);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $fresh = $this->ship($id);
        $this->assertFalse((bool)$fresh['ship_destroyed']);
        $this->assertSame(1, (int)$fresh['sector']);
        $this->assertSame(0, (int)$fresh['hull']);
        $this->assertSame(0, (int)$fresh['dev_beacon']);
    }

    public function testTheSurveyProbeIsRefusedWithANote(): void
    {
        $dev = $this->svc('deviceService');
        $id = $this->pilot();
        $ship = $this->ship($id);
        $this->assertContains('add_blind_navigation', (string)$dev->updateNeeded('survey_probe'));
        $this->assertNull($dev->updateNeeded('beacon'));

        $r = $dev->purchase($ship, 'survey_probe');
        $this->assertFalse($r['success']);
        $this->assertSame('UPDATE_NEEDED', $r['code']);
        $this->assertContains('add_blind_navigation', $r['error']);
        $this->assertContains('Admin -> Database', $r['error']);
        $this->assertSame((int)$ship['credits'], (int)$this->ship($id)['credits'], 'nothing was charged');

        $r = $dev->launchSurvey($ship, 5);
        $this->assertFalse($r['success']);
        $this->assertSame('UPDATE_NEEDED', $r['code']);

        $row = $dev->catalogue($ship)['survey_probe'];
        $this->assertFalse($row['can_buy']);
        $this->assertContains('add_blind_navigation', (string)$row['unavailable']);
        $this->assertTrue($dev->catalogue($ship)['beacon']['can_buy'], 'the other devices are not affected');
        $this->assertTrue($dev->purchase($ship, 'beacon')['success']);

        $hints = (new \BNT\Services\ShipEditor($this->db(), self::$config))->hints($ship)['devices'];
        $this->assertTrue(isset($hints['dev_beacon']), 'the admin ship editor still lists the other devices');
        $this->assertFalse(isset($hints['dev_surveyprobe']), 'but not the survey probe');
    }

    public function testThePagesAndTheApiRefuseTheSurveyProbe(): void
    {
        $id = $this->pilot();
        $email = $this->ship($id)['email'];
        $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);

        foreach (['/devices', '/port', '/status'] as $path) {
            $r = $this->web('GET', $path);
            $this->assertSame(200, $r['status'], $path);
            foreach (['Fatal error', 'Warning:', 'Notice:', 'Uncaught', 'SQLSTATE'] as $bad) {
                $this->assertNotContains($bad, $r['body'], "$path shows no PHP or database error");
            }
        }
        $this->assertContains('Survey probes need the database update add_blind_navigation', $this->web('GET', '/devices')['body']);
        $this->assertContains('Survey probes need the database update add_blind_navigation', $this->web('GET', '/port')['body']);

        $r = $this->web('POST', '/port/purchase-device', ['csrf_token' => $this->csrf('/port'), 'device' => 'survey_probe']);
        $this->assertSame('/port', $r['location'], 'back to the port with the refusal');
        $this->assertSame(50000000, (int)$this->ship($id)['credits'], 'nothing was charged');

        $token = $this->svc('apiAuth')->generateToken($id, 'test')['token'];
        $r = $this->api('GET', '/api/v1/game/devices', $token);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $probe = array_values(array_filter($r['json']['data']['devices'], fn($d) => $d['device'] === 'survey_probe'))[0];
        $this->assertFalse($probe['can_buy']);
        $this->assertContains('add_blind_navigation', $probe['unavailable']);

        $r = $this->api('POST', '/api/v1/game/devices/buy', $token, ['device' => 'survey_probe']);
        $this->assertSame(409, $r['status']);
        $this->assertSame('UPDATE_NEEDED', $r['json']['error']['code']);
        $r = $this->api('POST', '/api/v1/game/devices/survey', $token, ['sector' => 1]);
        $this->assertSame(409, $r['status']);
        $this->assertSame('UPDATE_NEEDED', $r['json']['error']['code']);
        $this->assertSame(50000000, (int)$this->ship($id)['credits']);
    }
}
