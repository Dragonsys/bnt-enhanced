<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\RateLimiter;
use BNT\Services\GameSettings;
use BNT\Services\LoginThrottle;

/**
 * Throttled sign-ins (issue #336): wrong passwords are counted per address and per account on the website and the API (one
 * shared count) and per address on the admin login; a correct password costs nothing; once a limit is used up the sign-in is
 * refused before the password is looked at, even with the right one, until enough time has passed.
 */
class LoginThrottleTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_lt_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        HttpServers::stop(self::$port);
        @unlink(sys_get_temp_dir() . '/bnt_lt_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(10);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------------ helpers

    /** A new browser: its own cookie jar, so a finished sign-in does not turn the next login page into a redirect. */
    private function freshBrowser(): void
    {
        @unlink(self::$jar);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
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

    /** One website sign-in; returns where it sent the browser and the message the login page shows afterwards, if it stayed there. */
    private function webLogin(string $email, string $password): array
    {
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => $password]);
        $message = '';
        if ($r['location'] === '/') {
            $page = $this->web('GET', '/')['body'];
            $message = preg_match('/(Invalid email or password|Too many failed logins\. Please try again in \d+ minutes?\.)/', $page, $m) ? $m[1] : '';
        }
        return ['location' => $r['location'], 'message' => $message];
    }

    private function adminLogin(string $password): array
    {
        $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => $password]);
        $message = '';
        if ($r['location'] === '/admin/login') {
            $page = $this->web('GET', '/admin/login')['body'];
            $message = preg_match('/(Invalid admin password|Too many failed logins\. Please try again in \d+ minutes?\.)/', $page, $m) ? $m[1] : '';
        }
        return ['location' => $r['location'], 'message' => $message];
    }

    /** @return array{status: int, headers: array, json: ?array} */
    private function apiLogin(string $email, string $password, string $path = '/api/v1/auth/login'): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'password' => $password])]);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $headers = [];
        foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
        }
        return ['status' => $status, 'headers' => $headers, 'json' => json_decode(substr($raw, $size), true)];
    }

    private function emailOf(int $id): string
    {
        return (string)$this->ship($id)['email'];
    }

    /** Let time pass: every stored count is moved back, so the buckets have refilled by now. */
    private function wait(int $minutes): void
    {
        $this->db()->execute("UPDATE api_rate_buckets SET updated_at = updated_at - make_interval(mins => :m)", ['m' => $minutes]);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value) VALUES (:k, :v) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value', ['k' => $key, 'v' => $value]);
    }

    private function bucketCount(string $prefix): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM api_rate_buckets WHERE bucket_key LIKE :p', ['p' => $prefix . '%'])['c'];
    }

    private function throttle(array $security): LoginThrottle
    {
        return new LoginThrottle(new RateLimiter($this->db()), ['security' => $security]);
    }

    // ------------------------------------------------------------------ the website

    public function testWebLoginIsRefusedAfterTheLimitEvenWithTheRightPassword(): void
    {
        $id = $this->makePlayer('Guessed At', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 5; $i++) {
            $r = $this->webLogin($email, 'wrong-' . $i);
            $this->assertSame('/', $r['location']);
            $this->assertSame('Invalid email or password', $r['message'], "try " . ($i + 1) . ' is still answered normally');
        }
        $r = $this->webLogin($email, 'password123');
        $this->assertSame('/', $r['location'], 'the right password is not looked at once the limit is used up');
        $this->assertTrue(preg_match('/^Too many failed logins\. Please try again in [1-9]\d* minutes?\.$/', $r["message"]) === 1, $r["message"]);
        $this->assertSame('/', $this->webLogin($email, 'password123')['location'], 'and stays refused');
    }

    public function testWebLoginWorksAgainAfterTheWait(): void
    {
        $id = $this->makePlayer('Patient', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 5; $i++) {
            $this->webLogin($email, 'nope');
        }
        $this->assertSame('/', $this->webLogin($email, 'password123')['location']);
        $this->wait(1);
        $this->assertSame('/', $this->webLogin($email, 'password123')['location'], 'a minute is not enough: a try comes back every 3 minutes');
        $this->wait(20);
        $this->freshBrowser();
        $this->assertSame('/main', $this->webLogin($email, 'password123')['location'], 'after the wait the sign-in works');
    }

    public function testCorrectLoginsNeverCountAndClearTheAccountsFailures(): void
    {
        $id = $this->makePlayer('Regular', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 12; $i++) {
            $this->freshBrowser();
            $this->assertSame('/main', $this->webLogin($email, 'password123')['location'], 'sign-in ' . ($i + 1));
        }
        $this->assertSame(0, $this->bucketCount('login:'), 'correct passwords leave nothing in the limit table');

        // Four wrong, one right, four wrong: the right one started the account's count over, so nobody is locked out.
        $this->freshBrowser();
        for ($i = 0; $i < 4; $i++) {
            $this->webLogin($email, 'nope');
        }
        $this->freshBrowser();
        $this->assertSame('/main', $this->webLogin($email, 'password123')['location']);
        $this->assertSame(0, $this->bucketCount('login:acct:'), 'the account count was cleared');
        $this->freshBrowser();
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('Invalid email or password', $this->webLogin($email, 'nope')['message']);
        }
        $this->freshBrowser();
        $this->assertSame('/main', $this->webLogin($email, 'password123')['location']);
    }

    public function testOneAddressIsLimitedAcrossAccountsOnTheWebsiteAndTheApi(): void
    {
        $id = $this->makePlayer('Innocent', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('Invalid email or password', $this->webLogin("nobody$i@example.com", 'guess')['message']);
        }
        $r = $this->webLogin($email, 'password123');
        $this->assertSame('/', $r['location'], 'the address has used up its ten, even for an account that was never guessed at');
        $this->assertTrue(str_starts_with($r['message'], 'Too many failed logins'), 'limit message');
        // The API counts the same failures.
        $api = $this->apiLogin($email, 'password123');
        $this->assertSame(429, $api['status']);
        $this->assertSame('RATE_LIMITED', $api['json']['error']['code']);
        $this->wait(20);
        $this->freshBrowser();
        $this->assertSame('/main', $this->webLogin($email, 'password123')['location']);
        $this->assertSame(200, $this->apiLogin($email, 'password123')['status']);
    }

    // ------------------------------------------------------------------ the API

    public function testApiLoginAnswers429WithRetryAfterAndRecovers(): void
    {
        $id = $this->makePlayer('Api Target', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 5; $i++) {
            $r = $this->apiLogin($email, 'wrong');
            $this->assertSame(401, $r['status']);
            $this->assertSame('INVALID_CREDENTIALS', $r['json']['error']['code']);
        }
        $limited = $this->apiLogin($email, 'password123');
        $this->assertSame(429, $limited['status'], 'the right password is refused too');
        $this->assertSame('RATE_LIMITED', $limited['json']['error']['code']);
        $this->assertTrue((int)($limited['headers']['retry-after'] ?? 0) >= 1, 'Retry-After header');
        $this->assertSame('5', $limited['headers']['x-ratelimit-limit'] ?? null);
        $this->assertSame(429, $this->apiLogin($email, 'password123', '/api/v1/auth/start-over')['status'], 'start-over takes the same credentials and the same limit');
        // The same account on the website is stopped by the same count.
        $this->assertTrue(str_starts_with($this->webLogin($email, 'password123')['message'], 'Too many failed logins'), 'limit message');
        // Another account from the same address is not (five of the address's ten are used).
        $other = $this->makePlayer('Bystander', ['sector' => 1]);
        $this->assertSame(200, $this->apiLogin($this->emailOf($other), 'password123')['status']);
        $this->wait(20);
        $ok = $this->apiLogin($email, 'password123');
        $this->assertSame(200, $ok['status']);
        $this->assertTrue(!empty($ok['json']['data']['token']), 'a token is issued');
    }

    public function testApiSuccessfulLoginsDoNotCount(): void
    {
        $id = $this->makePlayer('Frequent', ['sector' => 1]);
        $email = $this->emailOf($id);
        for ($i = 0; $i < 14; $i++) {
            $this->assertSame(200, $this->apiLogin($email, 'password123')['status'], 'sign-in ' . ($i + 1));
        }
        $this->assertSame(0, $this->bucketCount('login:'));
    }

    // ------------------------------------------------------------------ the admin login

    public function testAdminLoginHasItsOwnTighterLimit(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $r = $this->adminLogin('not-the-password');
            $this->assertSame('/admin/login', $r['location']);
            $this->assertSame('Invalid admin password', $r['message']);
        }
        $r = $this->adminLogin('secret');
        $this->assertSame('/admin/login', $r['location'], 'the right password is not looked at once the limit is used up');
        $this->assertTrue(preg_match('/^Too many failed logins\. Please try again in [1-9]\d* minutes?\.$/', $r["message"]) === 1, $r["message"]);
        $this->assertSame(0, $this->bucketCount('login:ip:'), 'the player counters are separate');
        $this->wait(20);
        $this->assertSame('/admin', $this->adminLogin('secret')['location'], 'works again after the wait');
        $this->assertSame(0, $this->bucketCount('login:admin:'), 'a correct sign-in clears the count');
    }

    public function testCorrectAdminLoginsDoNotCountAndPlayerFailuresDoNotSpendTheAdminLimit(): void
    {
        for ($i = 0; $i < 7; $i++) {
            $this->freshBrowser();
            $this->assertSame('/admin', $this->adminLogin('secret')['location']);
        }
        $this->freshBrowser();
        for ($i = 0; $i < 6; $i++) {
            $this->webLogin("nobody$i@example.com", 'guess');
        }
        $this->assertSame('/admin', $this->adminLogin('secret')['location']);
    }

    // ------------------------------------------------------------------ the limits are settings

    public function testTheLimitsAreSettingsThatTheRunningGameReads(): void
    {
        $specs = GameSettings::specs();
        foreach (['security.login_ip_failures' => 10, 'security.login_account_failures' => 5, 'security.admin_login_failures' => 5, 'security.login_window_minutes' => 15] as $key => $default) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Sign-in limits', $specs[$key]['group']);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default in config.php");
        }
        // Two failures are enough once the account limit is two; the website, not only the test, sees the change.
        $this->setSetting('security.login_account_failures', '2');
        $id = $this->makePlayer('Strict', ['sector' => 1]);
        $email = $this->emailOf($id);
        $this->webLogin($email, 'a');
        $this->webLogin($email, 'b');
        $this->assertTrue(str_starts_with($this->webLogin($email, 'password123')['message'], 'Too many failed logins'), 'limit message');
        // And 0 switches the limit off.
        $this->setSetting('security.login_account_failures', '0');
        $this->wait(20);
        for ($i = 0; $i < 8; $i++) {
            $this->webLogin($email, 'x');
        }
        $this->freshBrowser();
        $this->assertSame('/main', $this->webLogin($email, 'password123')['location']);
    }

    // ------------------------------------------------------------------ the service on its own

    public function testTheAccountLimitHoldsAcrossAddressesAndIgnoresCaseAndSpaces(): void
    {
        $t = $this->throttle(['login_ip_failures' => 10, 'login_account_failures' => 5, 'login_window_minutes' => 15]);
        foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3', '198.51.100.4', '198.51.100.5'] as $n => $ip) {
            $this->assertSame(0, $t->playerRetryAfter('Target@Example.com', $ip));
            $t->playerFailed($n % 2 ? ' target@example.com ' : 'Target@Example.com', $ip);
        }
        $retry = $t->playerRetryAfter('target@example.com', '203.0.113.99');
        $this->assertTrue($retry >= 170 && $retry <= 181, "one try comes back after about 15 / 5 = 3 minutes, got $retry s");
        $this->assertSame(0, $t->playerRetryAfter('someone-else@example.com', '203.0.113.99'), 'other accounts are not affected');
        $this->assertSame(0, $t->playerRetryAfter('someone-else@example.com', '198.51.100.3'), 'five of an address\'s ten is not the limit');
    }

    public function testTheWindowSettingStretchesTheWait(): void
    {
        $t = $this->throttle(['login_ip_failures' => 0, 'login_account_failures' => 4, 'login_window_minutes' => 60]);
        for ($i = 0; $i < 4; $i++) {
            $t->playerFailed('slow@example.com', '198.51.100.1');
        }
        $retry = $t->playerRetryAfter('slow@example.com', '198.51.100.1');
        $this->assertTrue($retry >= 890 && $retry <= 901, "60 / 4 = 15 minutes for one more try, got $retry s");
        $this->assertSame(15, LoginThrottle::minutes($retry));
        $this->assertSame(0, $t->playerRetryAfter('fresh@example.com', '198.51.100.1'), 'the address limit is off');
    }

    public function testZeroSwitchesEachLimitOff(): void
    {
        $t = $this->throttle(['login_ip_failures' => 0, 'login_account_failures' => 0, 'admin_login_failures' => 0]);
        for ($i = 0; $i < 30; $i++) {
            $t->playerFailed('a@example.com', '198.51.100.1');
            $t->adminFailed('198.51.100.1');
        }
        $this->assertSame(0, $t->playerRetryAfter('a@example.com', '198.51.100.1'));
        $this->assertSame(0, $t->adminRetryAfter('198.51.100.1'));
        $this->assertSame(0, $this->bucketCount('login:'), 'nothing is recorded while the limits are off');
        $this->assertSame(0, $t->playerLimit());
    }

    public function testPeekLooksWithoutTakingAndForgetStartsOver(): void
    {
        $limiter = new RateLimiter($this->db());
        $this->assertTrue($limiter->peek('t:peek', 2, 1 / 60)['allowed']);
        $this->assertSame(0, $this->bucketCount('t:peek'), 'looking creates nothing');
        $limiter->take('t:peek', 2, 1 / 60);
        $limiter->take('t:peek', 2, 1 / 60);
        $gone = $limiter->peek('t:peek', 2, 1 / 60);
        $this->assertFalse($gone['allowed']);
        $this->assertTrue($gone['retry_after'] >= 55 && $gone['retry_after'] <= 61);
        $this->assertFalse($limiter->take('t:peek', 2, 1 / 60)['allowed']);
        $limiter->forget('t:peek');
        $this->assertTrue($limiter->peek('t:peek', 2, 1 / 60)['allowed']);
        // consume() keeps its per-minute meaning.
        $this->assertTrue($limiter->consume('t:consume', 1)['allowed']);
        $this->assertFalse($limiter->consume('t:consume', 1)['allowed']);
    }

    public function testTheMessageCountsWholeMinutes(): void
    {
        $this->assertSame('Too many failed logins. Please try again in 1 minute.', LoginThrottle::message(1));
        $this->assertSame('Too many failed logins. Please try again in 1 minute.', LoginThrottle::message(60));
        $this->assertSame('Too many failed logins. Please try again in 3 minutes.', LoginThrottle::message(180));
        $this->assertSame('Too many failed logins. Please try again in 4 minutes.', LoginThrottle::message(181));
    }
}
