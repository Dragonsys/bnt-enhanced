<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * The docked mark through the real pages and the API (GitHub issue #297): opening the starbase's port page docks the ship,
 * Exit Port, moving and logging out undock it, and an API call that uses the starbase docks it too. The tow itself is in
 * TowTest.
 */
final class TowDockingTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_tow_docking_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_tow_docking_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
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

    private function csrf(string $path): string
    {
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->web('GET', $path)['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path");
        return $m[1];
    }

    private function loginAs(int $id): void
    {
        file_put_contents(self::$jar, '');   // a fresh browser: the front page only shows the login form to a visitor
        $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($id)['email'], 'password' => 'password123']);
    }

    private function pilot(int $sector = 1): int
    {
        static $n = 0;
        $n++;
        return $this->makePlayer("Docker $n", ['sector' => $sector, 'credits' => 5000000, 'turns' => 100]);
    }

    private function docked(int $id): ?int
    {
        $v = $this->ship($id)['docked_sector'];
        return $v === null ? null : (int)$v;
    }

    public function testThePortPageDocksAndExitPortUndocks(): void
    {
        $id = $this->pilot();
        $this->loginAs($id);
        $this->assertNull($this->docked($id), 'not docked before the port page is opened');

        $page = $this->web('GET', '/port');
        $this->assertSame(200, $page['status']);
        $this->assertSame(1, $this->docked($id), 'the port page docks the ship at the starbase');
        $this->assertNotNull($this->ship($id)['docked_at']);
        $this->assertContains('waits while you are docked at the starbase, for up to 15 minutes', $page['body'], 'the page says the tow waits');

        $first = $this->ship($id)['docked_at'];
        $this->web('GET', '/port');
        $this->assertSame($first, $this->ship($id)['docked_at'], 'reloading the page does not restart the wait');

        $r = $this->web('POST', '/port/exit', ['csrf_token' => $this->csrf('/port')]);
        $this->assertSame('/main', $r['location']);
        $this->assertNull($this->docked($id), 'Exit Port undocks');
    }

    public function testMovingOnAndLoggingOutUndock(): void
    {
        $id = $this->pilot();
        $this->loginAs($id);
        $this->web('GET', '/port');
        $this->assertSame(1, $this->docked($id));

        $r = $this->web('POST', '/move/2', ['csrf_token' => $this->csrf('/port')]);
        $this->assertSame(2, (int)$this->ship($id)['sector'], 'the move happened: ' . json_encode($r['location']));
        $this->assertNull($this->docked($id), 'moving on undocks');

        $other = $this->pilot();
        $this->loginAs($other);
        $this->web('GET', '/port');
        $this->assertSame(1, $this->docked($other));
        $this->assertSame('/', $this->web('GET', '/logout')['location']);
        $this->assertNull($this->docked($other), 'logging out undocks');
    }

    public function testApiCallsThatUseTheStarbaseDockTheShip(): void
    {
        $at = $this->pilot(1);
        $away = $this->pilot(4);
        $tokenAt = $this->svc('apiAuth')->generateToken($at, 'test')['token'];
        $tokenAway = $this->svc('apiAuth')->generateToken($away, 'test')['token'];

        $this->api('POST', '/api/v1/game/upgrade/hull', $tokenAt);
        $this->assertSame(1, $this->docked($at), 'an upgrade at the starbase docks the ship');
        $first = $this->ship($at)['docked_at'];
        $this->api('POST', '/api/v1/game/upgrade/hull', $tokenAt);
        $this->assertSame($first, $this->ship($at)['docked_at'], 'the wait counts from the first call');

        $this->api('POST', '/api/v1/game/upgrade/hull', $tokenAway);
        $this->assertNull($this->docked($away), 'a call away from any starbase docks nothing');

        $r = $this->api('POST', '/api/v1/game/move/2', $tokenAt);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertNull($this->docked($at), 'moving over the API undocks');

        $this->api('POST', '/api/v1/game/devices/buy', $tokenAt, ['device' => 'nothing']);
        $this->assertNull($this->docked($at), 'in sector 2 a call docks nothing');

        $this->db()->execute('UPDATE ships SET sector = 1 WHERE ship_id = :id', ['id' => $at]);
        $this->api('POST', '/api/v1/game/devices/buy', $tokenAt, ['device' => 'nothing']);
        $this->assertSame(1, $this->docked($at), 'buying a device at the starbase docks the ship');
        $this->api('POST', '/api/v1/auth/logout', $tokenAt);
        $this->assertNull($this->docked($at), 'logging out of the API undocks');
    }
}
