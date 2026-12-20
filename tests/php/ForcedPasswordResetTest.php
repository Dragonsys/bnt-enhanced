<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\ApiAuth;
use BNT\Services\ForcedPasswordReset;

/**
 * Admin-forced password reset (issue #269): the switch in the player editor revokes the player's API tokens and writes the
 * admin log; until the password is changed only the change-password page and logout open; changing it (on the page or with
 * a reset link) clears the switch; the API refuses the old tokens.
 */
class ForcedPasswordResetTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';
    private static string $errLog = '';
    private static string $mailLog = '';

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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_fpr_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'MAIL_DRIVER' => 'log', 'UPDATE_CHECK' => 'false',
                'MAIL_LOG_PATH' => self::$mailLog = sys_get_temp_dir() . '/bnt_fpr_mail_' . bin2hex(random_bytes(4)) . '.txt',
                'BNT_TEST_STDERR' => self::$errLog = sys_get_temp_dir() . '/bnt_fpr_err_' . bin2hex(random_bytes(4)) . '.txt',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        HttpServers::stop(self::$port);
        @unlink(self::$errLog);
        @unlink(self::$mailLog);
        @unlink(sys_get_temp_dir() . '/bnt_fpr_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------------ helpers

    private function auth(): ApiAuth
    {
        return $this->svc('apiAuth');
    }

    private function forced(): ForcedPasswordReset
    {
        return $this->svc('forcedPasswordReset');
    }

    private function flag(int $shipId): bool
    {
        return $this->db()->fetchOne('SELECT must_change_password AS f FROM ships WHERE ship_id = :i', ['i' => $shipId])['f'] === true;
    }

    private function setFlag(int $shipId, bool $on): void
    {
        $this->db()->execute('UPDATE ships SET must_change_password = :f WHERE ship_id = :i', ['f' => $on, 'i' => $shipId]);
    }

    /** @return array{status: int, body: string, location: ?string} */
    private function web(string $method, string $path, array $form = [], array $headers = [], ?string $json = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $json ?? http_build_query($form));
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

    private function login(int $shipId, string $password = 'password123'): array
    {
        return $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($shipId)['email'], 'password' => $password]);
    }

    private function adminLogin(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
    }

    /** Save the admin's player form for a player, with the switch on, off, or left out of the form. */
    private function adminSave(int $shipId, ?string $switch): array
    {
        $p = $this->ship($shipId);
        $form = ['csrf_token' => $this->csrf("/admin/players/$shipId/edit"), 'character_name' => $p['character_name'], 'email' => $p['email'],
            'score' => (string)$p['score'], 'credits' => (string)$p['credits'], 'turns' => (string)$p['turns']];
        if ($switch !== null) {
            $form['must_change_password'] = $switch;
        }
        return $this->web('POST', "/admin/players/$shipId/update", $form);
    }

    private function changePage(string $current, string $new, ?string $confirm = null): array
    {
        return $this->web('POST', '/settings/password', ['csrf_token' => $this->csrf('/settings/password'), 'current_password' => $current,
            'new_password' => $new, 'confirm_password' => $confirm ?? $new]);
    }

    // ------------------------------------------------------------------ the rules (no web server)

    public function testSwitchingItOnRevokesEveryApiToken(): void
    {
        $id = $this->makePlayer('Forced');
        $other = $this->makePlayer('Bystander');
        $mine = [$this->auth()->generateToken($id, 'App')['token'], $this->auth()->createNamedToken($id, 'Script', 10)['token']];
        $theirs = $this->auth()->generateToken($other, 'App')['token'];

        $r = $this->forced()->setRequired($id, true);
        $this->assertTrue($r['ok'] && $r['changed']);
        $this->assertSame(2, $r['tokens_revoked']);
        $this->assertTrue($this->flag($id));
        $this->assertTrue(ForcedPasswordReset::required($this->db(), $id));
        foreach ($mine as $t) {
            $this->assertNull($this->auth()->validateToken($t), 'the old token no longer works');
        }
        $this->assertSame([], $this->auth()->getShipTokens($id));
        $this->assertSame($other, (int)$this->auth()->validateToken($theirs)['ship_id'], "another player's token is untouched");
        $this->assertFalse(ForcedPasswordReset::required($this->db(), $other));

        $again = $this->forced()->setRequired($id, true);
        $this->assertTrue($again['ok'] && !$again['changed'] && $again['tokens_revoked'] === 0, 'switching it on twice changes nothing');
    }

    public function testSwitchingItOffClearsTheFlagButTheTokensStayRevoked(): void
    {
        $id = $this->makePlayer('Released');
        $old = $this->auth()->generateToken($id, 'App')['token'];
        $this->forced()->setRequired($id, true);
        $r = $this->forced()->setRequired($id, false);
        $this->assertTrue($r['ok'] && $r['changed']);
        $this->assertFalse($this->flag($id));
        $this->assertNull($this->auth()->validateToken($old), 'the revoked token stays revoked');
        $fresh = $this->auth()->generateToken($id, 'App')['token'];
        $this->assertSame($id, (int)$this->auth()->validateToken($fresh)['ship_id'], 'a new token works');
    }

    public function testNpcShipsAndMissingPlayersAreRefused(): void
    {
        $npc = $this->makePlayer('Robot', ['is_npc' => true]);
        $r = $this->forced()->setRequired($npc, true);
        $this->assertFalse($r['ok']);
        $this->assertFalse($this->flag($npc));
        $this->assertFalse($this->forced()->setRequired(999999, true)['ok']);
    }

    public function testATokenThatSurvivesTheSwitchIsStillRefused(): void
    {
        $id = $this->makePlayer('Sneaky');
        $this->setFlag($id, true);
        $t = $this->auth()->generateToken($id, 'App')['token'];   // made while the switch is on
        $this->assertNull($this->auth()->validateToken($t));
        $this->assertSame('password_change', $this->auth()->lastFailure());
        $this->setFlag($id, false);
        $this->assertSame($id, (int)$this->auth()->validateToken($t)['ship_id'], 'valid again once the switch is off');
    }

    public function testChangingThePasswordClearsTheSwitchAndRevokesTokens(): void
    {
        $id = $this->makePlayer('Changer');
        $email = $this->ship($id)['email'];
        $this->forced()->setRequired($id, true);
        $token = $this->auth()->generateToken($id, 'App')['token'];

        foreach ([
            ['wrong-current', 'a-new-password-1', 'a-new-password-1', 'current password'],
            ['password123', 'a-new-password-1', 'something-else-12', 'not the same'],
            ['password123', 'short', 'short', 'at least'],
            ['password123', str_repeat('x', 80), str_repeat('x', 80), 'at most'],
            ['password123', 'password123', 'password123', 'different'],
        ] as [$current, $new, $confirm, $expect]) {
            $r = $this->forced()->change($id, $current, $new, $confirm);
            $this->assertFalse($r['ok'], "refused: $expect");
            $this->assertContains($expect, $r['error']);
        }
        $this->assertTrue($this->flag($id), 'a refused change leaves the switch on');
        $this->assertTrue($this->svc('shipModel')->authenticate($email, 'password123') !== null, 'the old password still works');

        $this->assertTrue($this->forced()->change($id, 'password123', 'a-new-password-1', 'a-new-password-1')['ok']);
        $this->assertFalse($this->flag($id));
        $this->assertTrue($this->svc('shipModel')->authenticate($email, 'a-new-password-1') !== null);
        $this->assertNull($this->svc('shipModel')->authenticate($email, 'password123'));
        $this->assertNull($this->auth()->validateToken($token), 'tokens made in between are revoked too');
    }

    public function testAResetLinkFromTheEmailClearsTheSwitch(): void
    {
        $id = $this->makePlayer('Forgetful');
        $this->forced()->setRequired($id, true);
        $email = $this->ship($id)['email'];
        $svc = $this->svc('passwordResetService');
        $job = $svc->issueForEmail($email, null);
        $this->assertTrue(preg_match('#token=([A-Za-z0-9_-]{43})#', (string)$job['url'], $m) === 1, (string)$job['url']);
        $this->assertTrue($svc->reset($m[1], 'long-enough-now')['ok']);
        $this->assertFalse($this->flag($id));
        $this->assertFalse(ForcedPasswordReset::required($this->db(), $id));
    }

    // ------------------------------------------------------------------ the web game

    public function testTheAdminSwitchRevokesTokensAndIsLogged(): void
    {
        $id = $this->makePlayer('Target');
        $token = $this->auth()->generateToken($id, 'App')['token'];
        $this->auth()->generateToken($id, 'Second');
        $this->adminLogin();

        $page = $this->web('GET', "/admin/players/$id/edit");
        $this->assertContains('name="must_change_password"', $page['body'], 'the editor has the switch');
        $this->assertContains('Must change password at next login', $page['body']);

        $log = (string)file_get_contents(self::$errLog);
        $r = $this->adminSave($id, '1');
        $this->assertSame('/admin/players', $r['location']);
        $this->assertTrue($this->flag($id));
        $this->assertNull($this->auth()->validateToken($token), 'the token was revoked');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM api_tokens WHERE ship_id = :i', ['i' => $id])['n']);
        $list = $this->web('GET', '/admin/players')['body'];
        $this->assertContains('2 API tokens were revoked', $list, 'the admin is told');

        $new = substr((string)file_get_contents(self::$errLog), strlen($log));
        $this->assertContains("BNT admin edit: player of ship $id by admin", $new, 'written to the admin log');
        $this->assertContains('must_change_password: false -> true', $new);
        $this->assertContains('api_tokens: 2 -> 0', $new);

        $this->assertContains(' checked', $this->web('GET', "/admin/players/$id/edit")['body'], 'the switch shows as on');

        // A form that leaves the switch out changes nothing about it; saving it as off clears it and is logged.
        $this->adminSave($id, null);
        $this->assertTrue($this->flag($id));
        $this->adminSave($id, '0');
        $this->assertFalse($this->flag($id));
        $this->assertContains('must_change_password: true -> false', substr((string)file_get_contents(self::$errLog), strlen($log)));
    }

    public function testASavedFormWithTheSwitchUntouchedSaysUnchanged(): void
    {
        $id = $this->makePlayer('Steady');
        $this->adminLogin();
        $this->adminSave($id, '0');
        $this->assertContains('Player unchanged', $this->web('GET', "/admin/players/$id/edit")['body']);
    }

    public function testEveryOtherPageSendsTheForcedPlayerToTheChangePage(): void
    {
        $id = $this->makePlayer('Locked', ['sector' => 1]);
        $this->assertSame('/main', $this->login($id)['location']);
        $this->assertSame(200, $this->web('GET', '/main')['status'], 'works before the switch');
        $this->forced()->setRequired($id, true);

        foreach (['/main', '/status', '/port', '/messages', '/settings/api-tokens', '/ranking', '/help', '/news', '/'] as $path) {
            $r = $this->web('GET', $path);
            $this->assertSame('/settings/password', $r['location'], "GET $path is sent to the change-password page");
        }
        $post = $this->web('POST', '/move/2', ['csrf_token' => 'x']);
        $this->assertSame('/settings/password', $post['location'], 'a game action is refused too');
        $this->assertSame('/settings/password', $this->web('POST', '/settings/api-tokens', ['name' => 'x'])['location']);

        $page = $this->web('GET', '/settings/password');
        $this->assertSame(200, $page['status']);
        $this->assertContains('You have to choose a new password', $page['body']);
        $this->assertNotContains('href="/status"', $page['body'], 'no game menu while the switch is on');

        $out = $this->web('GET', '/logout');
        $this->assertSame('/', $out['location'], 'logout still works');
        $this->assertSame(200, $this->web('GET', '/')['status'], 'and then the front page opens');
    }

    public function testChangingThePasswordOnThePageGivesTheGameBack(): void
    {
        $id = $this->makePlayer('Returner', ['sector' => 1]);
        $this->login($id);
        $this->forced()->setRequired($id, true);
        $token = $this->auth()->generateToken($id, 'App')['token'];

        $bad = $this->changePage('wrong', 'a-new-password-1');
        $this->assertSame('/settings/password', $bad['location']);
        $this->assertContains('current password is not right', $this->web('GET', '/settings/password')['body']);
        $this->assertTrue($this->flag($id), 'a refused change keeps the switch on');
        $this->assertSame('/settings/password', $this->web('GET', '/main')['location']);

        $ok = $this->changePage('password123', 'a-new-password-1');
        $this->assertSame('/main', $ok['location']);
        $this->assertFalse($this->flag($id));
        $this->assertNull($this->auth()->validateToken($token));
        $main = $this->web('GET', '/main');
        $this->assertSame(200, $main['status'], 'the game opens again');
        $this->assertContains('Your password was changed', $main['body']);

        $this->web('GET', '/logout');
        $this->assertSame('/', $this->login($id)['location'], 'the old password no longer signs in');
        $this->assertSame('/main', $this->login($id, 'a-new-password-1')['location']);
    }

    public function testAnyPlayerCanChangeThePasswordFromTheStatusPage(): void
    {
        $id = $this->makePlayer('Voluntary', ['sector' => 1]);
        $this->login($id);
        $this->assertContains('/settings/password', $this->web('GET', '/status')['body'], 'the Status page links to it');
        $page = $this->web('GET', '/settings/password');
        $this->assertSame(200, $page['status']);
        $this->assertNotContains('You have to choose a new password', $page['body']);
        $this->assertSame('/main', $this->changePage('password123', 'another-pass-123')['location']);
        $this->assertFalse($this->flag($id));
        // Signed out, the page is not for anyone.
        $this->web('GET', '/logout');
        $this->assertSame('/', $this->web('GET', '/settings/password')['location']);
    }

    // ------------------------------------------------------------------ the API

    public function testTheApiRefusesTheOldTokensAndNewLogins(): void
    {
        $id = $this->makePlayer('Mobile', ['sector' => 1]);
        $email = $this->ship($id)['email'];
        $token = $this->auth()->generateToken($id, 'App')['token'];
        $bearer = ['Authorization: Bearer ' . $token];
        $this->assertSame(200, $this->web('GET', '/api/v1/auth/me', [], $bearer)['status'], 'the token works before the switch');

        $this->forced()->setRequired($id, true);
        $me = $this->web('GET', '/api/v1/auth/me', [], $bearer);
        $this->assertSame(401, $me['status'], 'the revoked token is refused');
        $this->assertSame(401, $this->web('GET', '/api/v1/game/status', [], $bearer)['status']);

        $login = $this->web('POST', '/api/v1/auth/login', [], ['Content-Type: application/json'], json_encode(['email' => $email, 'password' => 'password123']));
        $this->assertSame(403, $login['status'], 'no new token while the password is to be changed');
        $this->assertContains('PASSWORD_CHANGE_REQUIRED', $login['body']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM api_tokens WHERE ship_id = :i', ['i' => $id])['n']);

        // A token that somehow exists while the switch is on gets the explanatory refusal.
        $late = $this->auth()->generateToken($id, 'Late')['token'];
        $r = $this->web('GET', '/api/v1/auth/me', [], ['Authorization: Bearer ' . $late]);
        $this->assertSame(403, $r['status']);
        $this->assertContains('PASSWORD_CHANGE_REQUIRED', $r['body']);

        $this->forced()->change($id, 'password123', 'a-new-password-1', 'a-new-password-1');
        $again = $this->web('POST', '/api/v1/auth/login', [], ['Content-Type: application/json'], json_encode(['email' => $email, 'password' => 'a-new-password-1']));
        $this->assertSame(200, $again['status'], 'after the change the API signs in again');
    }

    public function testTheMigrationIsRegisteredAndInTheSchema(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_forced_password_reset', \BNT\Services\Migrator::ORDER, true));
        $this->assertTrue(is_file($root . '/database/migrations/add_forced_password_reset.sql'));
        $this->assertContains('must_change_password', (string)file_get_contents($root . '/database/schema.sql'));
        $this->assertTrue(ForcedPasswordReset::available($this->db()));
    }
}
