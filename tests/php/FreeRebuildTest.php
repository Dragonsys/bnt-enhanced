<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\GameSettings;

/**
 * Free rebuild for small ships (GitHub issue #160): a ship destroyed without an escape pod and with a small average
 * component level starts over as the same ship at the next sign-in, once per cooldown, with no respawn shield. The
 * escape pod path, Sudden Death / Ironman rounds and NPCs keep their own rules, and a server that has not applied the
 * database update add_free_rebuild behaves as before.
 */
final class FreeRebuildTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_free_rebuild_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        HttpServers::stop(self::$port);
        @unlink(sys_get_temp_dir() . '/bnt_free_rebuild_graph_' . self::$dbName . '.json');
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
        $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_free_rebuild_at TIMESTAMPTZ NULL');
        Database::forgetColumns();
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------ helpers

    private function shipModel(): \BNT\Models\Ship
    {
        return $this->svc('shipModel');
    }

    /** A destroyed player ship with a load and devices to lose; $levels are the ten components (default: average 8.0). */
    private function destroyed(array $over = []): int
    {
        static $n = 0;
        $n++;
        $over += ['hull' => 20, 'engines' => 20, 'power' => 20, 'computer' => 20, 'sensors' => 0, 'beams' => 0,
            'torp_launchers' => 0, 'shields' => 0, 'armor' => 0, 'cloak' => 0,
            'ship_destroyed' => true, 'dev_escapepod' => false, 'sector' => 9, 'credits' => 4321,
            'ship_ore' => 50, 'ship_organics' => 40, 'ship_goods' => 30, 'ship_energy' => 7, 'ship_colonists' => 20,
            'ship_fighters' => 3, 'torps' => 6, 'armor_pts' => 2, 'ship_damage' => 5,
            'dev_fuelscoop' => true, 'dev_lssd' => true, 'dev_warpedit' => 2, 'dev_beacon' => 3, 'dev_emerwarp' => 1,
            'dev_minedeflector' => 4, 'dev_genesis' => 1, 'dev_surveyprobe' => 2];
        return $this->makePlayer("Rebuilt $n", $over);
    }

    private function restart(int $id, ?array $config = null): array
    {
        return $this->shipModel()->restartAfterDestruction($this->ship($id), $config ?? self::$config);
    }

    private function setSetting(string $key, string $value): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value', ['k' => $key, 'v' => $value]);
    }

    private function ironman(): void
    {
        $this->setSetting('universe.modifiers', json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24]]));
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
    private function api(string $path, array $body): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 30]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    /** Sign in on the web; returns the login response (the redirect, or the front page's error after it). */
    private function webLogin(int $id): array
    {
        file_put_contents(self::$jar, '');   // a new browser: the last sign-in's session would redirect the front page
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->web('GET', '/')['body'], $m);
        $this->assertTrue(isset($m[1]), 'csrf token');
        return $this->web('POST', '/login', ['csrf_token' => $m[1], 'email' => $this->ship($id)['email'], 'password' => 'password123']);
    }

    private function apiLogin(int $id): array
    {
        return $this->api('/api/v1/auth/login', ['email' => $this->ship($id)['email'], 'password' => 'password123']);
    }

    private function dropColumn(): void
    {
        $this->db()->execute('ALTER TABLE ships DROP COLUMN IF EXISTS last_free_rebuild_at');
        Database::forgetColumns();
    }

    // ------------------------------------------------------------ the rebuild itself

    public function testSmallShipIsRebuiltAsTheSameShip(): void
    {
        $id = $this->destroyed();   // levels 20 + 20 + 20 + 20 over ten components: an average of exactly 8
        $r = $this->restart($id);
        $this->assertSame('rebuild', $r['outcome']);
        $this->assertContains('free rebuild', $r['message']);
        $this->assertContains('sector 1', $r['message']);
        $this->assertContains('7 days', $r['message'], 'tells when the next free rebuild is');
        $s = $this->ship($id);
        $this->assertFalse((bool)$s['ship_destroyed']);
        foreach (['hull' => 20, 'engines' => 20, 'power' => 20, 'computer' => 20, 'sensors' => 0, 'beams' => 0, 'torp_launchers' => 0, 'shields' => 0, 'armor' => 0, 'cloak' => 0] as $c => $level) {
            $this->assertSame($level, (int)$s[$c], "$c keeps its level");
        }
        $this->assertSame(1, (int)$s['sector']);
        $this->assertSame(0, (int)$s['ship_damage'], 'repaired');
        $this->assertSame(100, (int)$s['armor_pts']);
        $this->assertSame(100, (int)$s['ship_fighters']);
        $this->assertSame(1000, (int)$s['ship_energy']);
        $this->assertSame(0, (int)$s['torps']);
        foreach (['ship_ore', 'ship_organics', 'ship_goods', 'ship_colonists', 'dev_warpedit', 'dev_beacon', 'dev_emerwarp', 'dev_minedeflector', 'dev_genesis', 'dev_surveyprobe'] as $c) {
            $this->assertSame(0, (int)$s[$c], "$c is lost");
        }
        $this->assertFalse((bool)$s['dev_fuelscoop']);
        $this->assertFalse((bool)$s['dev_lssd']);
        $this->assertFalse((bool)$s['dev_escapepod']);
        $this->assertSame(4321, (int)$s['credits'], 'credits are kept');
        $this->assertNotNull($s['last_free_rebuild_at'], 'the rebuild is recorded');
    }

    public function testNoRespawnShieldOnAFreeRebuild(): void
    {
        $id = $this->destroyed();
        $this->assertSame('rebuild', $this->restart($id)['outcome']);
        $s = $this->ship($id);
        $this->assertNull($s['respawn_shield_until']);
        $this->assertNull($s['last_respawn_shield_at']);
        $this->assertFalse($this->svc('protectionService')->isProtected($s));
    }

    public function testAverageJustAboveTheLimitIsNotRebuilt(): void
    {
        $id = $this->destroyed(['sensors' => 1]);   // 81 over ten components: 8.1
        $r = $this->restart($id);
        $this->assertSame('gone', $r['outcome']);
        $this->assertContains('start over on this account', $r['message']);
        $this->assertSame('', $r['note'], 'no cooldown note for a ship that was too big');
        $s = $this->ship($id);
        $this->assertTrue((bool)$s['ship_destroyed'], 'still destroyed');
        $this->assertSame(9, (int)$s['sector']);
        $this->assertNull($s['last_free_rebuild_at']);
    }

    public function testTheLimitComesFromTheSetting(): void
    {
        $id = $this->destroyed(['sensors' => 1]);   // 8.1
        $config = self::$config;
        $config['rebuild']['max_average_level'] = 8.1;
        $this->assertSame('rebuild', $this->restart($id, $config)['outcome']);
        // The admin's change on Admin -> Settings reaches the config the same way.
        $this->setSetting('rebuild.max_average_level', '2');
        $this->setSetting('rebuild.cooldown_days', '3');
        $applied = GameSettings::apply($this->db(), self::$config);
        $this->assertSame(2.0, (float)$applied['rebuild']['max_average_level']);
        $this->assertSame(3, $applied['rebuild']['cooldown_days']);
        $this->assertSame('gone', $this->restart($this->destroyed(), $applied)['outcome'], 'average 8 is above the new limit of 2');
    }

    public function testEscapePodStillWinsAndKeepsItsOwnRules(): void
    {
        $id = $this->destroyed(['dev_escapepod' => true]);
        $r = $this->restart($id);
        $this->assertSame('pod', $r['outcome']);
        $this->assertSame('Your escape pod has saved you! Starting over...', $r['message']);
        $s = $this->ship($id);
        foreach (['hull', 'engines', 'power', 'computer', 'sensors', 'beams', 'torp_launchers', 'shields', 'armor', 'cloak'] as $c) {
            $this->assertSame(0, (int)$s[$c], "$c goes back to 0");
        }
        $this->assertFalse((bool)$s['ship_destroyed']);
        $this->assertFalse((bool)$s['dev_escapepod'], 'the pod is used up');
        $this->assertSame(1, (int)$s['sector']);
        $this->assertSame(100, (int)$s['armor_pts']);
        $this->assertSame(100, (int)$s['ship_fighters']);
        $this->assertSame(1000, (int)$s['ship_energy']);
        $this->assertSame(0, (int)$s['dev_beacon']);
        $this->assertSame(4321, (int)$s['credits']);
        $this->assertNotNull($s['respawn_shield_until'], 'the pod path grants the respawn shield');
        $this->assertTrue($this->svc('protectionService')->isProtected($s));
        $this->assertNull($s['last_free_rebuild_at'], 'a pod is not a free rebuild');
        // A big ship with a pod works the same.
        $big = $this->destroyed(['dev_escapepod' => true, 'hull' => 30, 'engines' => 30, 'power' => 30]);
        $this->assertSame('pod', $this->restart($big)['outcome']);
    }

    public function testOneFreeRebuildPerCooldown(): void
    {
        $id = $this->destroyed();
        $this->assertSame('rebuild', $this->restart($id)['outcome']);
        // Destroyed again the next day: the old outcome, with a note about when it is possible again.
        $this->db()->execute("UPDATE ships SET ship_destroyed = TRUE, last_free_rebuild_at = now() - interval '1 day' WHERE ship_id = :id", ['id' => $id]);
        $r = $this->restart($id);
        $this->assertSame('gone', $r['outcome']);
        $this->assertContains('start over on this account', $r['message']);
        $this->assertContains('free rebuild', $r['note']);
        $this->assertContains('6 days', $r['note'], 'six days are left');
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
        // Just inside the cooldown.
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '6 days 23 hours' WHERE ship_id = :id", ['id' => $id]);
        $this->assertSame('gone', $this->restart($id)['outcome']);
        // After the cooldown the same ship is rebuilt again, with its levels.
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '7 days 1 hour' WHERE ship_id = :id", ['id' => $id]);
        $this->assertSame('rebuild', $this->restart($id)['outcome']);
        $this->assertSame(20, (int)$this->ship($id)['hull']);
        $this->assertFalse((bool)$this->ship($id)['ship_destroyed']);
    }

    public function testCooldownFollowsTheSetting(): void
    {
        $id = $this->destroyed();
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '2 days' WHERE ship_id = :id", ['id' => $id]);
        $config = self::$config;
        $config['rebuild']['cooldown_days'] = 1;
        $this->assertSame('rebuild', $this->restart($id, $config)['outcome']);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $config['rebuild']['cooldown_days'] = 0;
        $this->assertSame('rebuild', $this->restart($id, $config)['outcome'], 'no cooldown at all');
    }

    public function testSwitchedOffMeansNoFreeRebuild(): void
    {
        $id = $this->destroyed();
        $config = self::$config;
        $config['rebuild']['enabled'] = false;
        $r = $this->restart($id, $config);
        $this->assertSame('gone', $r['outcome']);
        $this->assertSame('', $r['note']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    public function testBeforeTheDatabaseUpdateThereIsNoFreeRebuildAndNoError(): void
    {
        $id = $this->destroyed();
        $this->dropColumn();
        $r = $this->restart($id);
        $this->assertSame('gone', $r['outcome']);
        $this->assertContains('start over on this account', $r['message']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
        // The escape pod path does not need the column.
        $pod = $this->destroyed(['dev_escapepod' => true]);
        $this->assertSame('pod', $this->restart($pod)['outcome']);
        $this->assertFalse((bool)$this->ship($pod)['ship_destroyed']);
        // Applying the update takes effect at once.
        $this->db()->execute('ALTER TABLE ships ADD COLUMN last_free_rebuild_at TIMESTAMPTZ NULL');
        $this->assertSame('rebuild', $this->restart($id)['outcome']);
    }

    public function testIronmanKeepsItsOwnRules(): void
    {
        $this->ironman();
        // A knocked-out captain (eliminated_at set) is never rebuilt, and neither is a destroyed ship in an Ironman round.
        $out = $this->destroyed(['eliminated_at' => date('c', time() - 7200)]);
        $this->assertSame('gone', $this->restart($out)['outcome']);
        $plain = $this->destroyed();
        $this->assertSame('gone', $this->restart($plain)['outcome']);
        $this->assertTrue((bool)$this->ship($plain)['ship_destroyed']);
        $this->assertSame('off', $this->shipModel()->freeRebuildState($this->ship($plain), self::$config)['state']);
    }

    public function testNpcShipsAreNotAffected(): void
    {
        $id = $this->destroyed();
        $state = $this->shipModel()->freeRebuildState(['is_npc' => true] + $this->ship($id), self::$config);
        $this->assertSame('off', $state['state']);
        // NPCs never sign in, so authenticate() finds no NPC account.
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 6]);
        $this->assertNull($this->shipModel()->authenticate((string)$this->ship($npc['ship_id'])['email'], 'password123'));
    }

    // ------------------------------------------------------------ web and API sign-in

    public function testWebSignInRebuildsASmallShip(): void
    {
        $id = $this->destroyed();
        $r = $this->webLogin($id);
        $this->assertSame('/main', $r['location'], 'signed in');
        $this->assertFalse((bool)$this->ship($id)['ship_destroyed']);
        $this->assertSame(20, (int)$this->ship($id)['hull']);
        $this->assertSame(1, (int)$this->ship($id)['sector']);
        $this->assertNull($this->ship($id)['respawn_shield_until']);
        $this->assertContains('free rebuild', $this->web('GET', '/main')['body'], 'the message is shown');
    }

    public function testWebSignInStillRefusesABigShipAndTellsAboutTheCooldown(): void
    {
        $big = $this->destroyed(['sensors' => 5]);
        $r = $this->webLogin($big);
        $this->assertSame('/start-over', $r['location'], 'the captain starts over on the same account');
        $page = $this->web('GET', '/start-over')['body'];
        $this->assertContains('Your ship was destroyed', $page);
        $this->assertNotContains('create a new account', $page);
        $this->assertNotContains('small enough for a free rebuild', $page);
        $this->assertTrue((bool)$this->ship($big)['ship_destroyed']);

        $small = $this->destroyed();
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '1 day' WHERE ship_id = :id", ['id' => $small]);
        $this->assertSame('/start-over', $this->webLogin($small)['location']);
        $page = $this->web('GET', '/start-over')['body'];
        $this->assertNotContains('create a new account', $page);
        $this->assertContains('small enough for a free rebuild', $page);
        $this->assertTrue((bool)$this->ship($small)['ship_destroyed']);
    }

    public function testWebSignInWithAPodAndInIronman(): void
    {
        $pod = $this->destroyed(['dev_escapepod' => true]);
        $this->assertSame('/main', $this->webLogin($pod)['location']);
        $this->assertSame(0, (int)$this->ship($pod)['hull']);
        $this->assertNotNull($this->ship($pod)['respawn_shield_until']);

        $this->ironman();
        $out = $this->destroyed(['eliminated_at' => date('c', time() - 3600), 'respawn_at' => date('c', time() + 3600)]);
        $this->assertSame('/fallen', $this->webLogin($out)['location'], 'the Fallen Commander page, as before');
        $this->assertTrue((bool)$this->ship($out)['ship_destroyed']);
    }

    public function testWebSignInBeforeTheUpdateIsTheOldOutcome(): void
    {
        $id = $this->destroyed();
        $this->dropColumn();
        $this->assertSame('/start-over', $this->webLogin($id)['location']);
        $this->assertContains('Your ship was destroyed', $this->web('GET', '/start-over')['body']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    public function testApiSignInRebuildsASmallShip(): void
    {
        $id = $this->destroyed();
        $r = $this->apiLogin($id);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertSame('rebuild', $r['json']['data']['restart']['type']);
        $this->assertContains('free rebuild', $r['json']['data']['restart']['message']);
        $this->assertFalse((bool)$r['json']['data']['ship']['ship_destroyed']);
        $this->assertSame(20, (int)$r['json']['data']['ship']['hull']);
        $this->assertSame(1, (int)$r['json']['data']['ship']['sector']);
        $this->assertNull($this->ship($id)['respawn_shield_until']);
        // A normal sign-in has no restart.
        $again = $this->apiLogin($id);
        $this->assertSame(200, $again['status']);
        $this->assertFalse(isset($again['json']['data']['restart']));
    }

    public function testApiSignInRefusesBigAndRecentlyRebuiltShips(): void
    {
        $big = $this->destroyed(['sensors' => 5]);
        $r = $this->apiLogin($big);
        $this->assertSame(403, $r['status']);
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
        $this->assertContains('start over on this account', $r['json']['error']['message']);
        $this->assertNotContains('create a new account', $r['json']['error']['message']);
        $this->assertSame('/api/v1/auth/start-over', $r['json']['error']['details']['start_over']);

        $small = $this->destroyed();
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '2 days' + interval '30 minutes' WHERE ship_id = :id", ['id' => $small]); // the margin keeps "5 days" when the sign-in is slow
        $r = $this->apiLogin($small);
        $this->assertSame(403, $r['status']);
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
        $this->assertContains('start over on this account', $r['json']['error']['message']);
        $this->assertContains('the next is in 5 days', $r['json']['error']['message']);
    }

    public function testApiSignInWithAPodAndInIronmanAndBeforeTheUpdate(): void
    {
        $pod = $this->destroyed(['dev_escapepod' => true]);
        $r = $this->apiLogin($pod);
        $this->assertSame(200, $r['status']);
        $this->assertSame('pod', $r['json']['data']['restart']['type']);
        $this->assertSame(0, (int)$r['json']['data']['ship']['hull']);
        $this->assertNotNull($this->ship($pod)['respawn_shield_until']);

        $this->ironman();
        $out = $this->destroyed(['eliminated_at' => date('c', time() - 3600)]);
        $r = $this->apiLogin($out);
        $this->assertSame(403, $r['status'], 'no free rebuild for a knocked-out Ironman captain');
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
        $this->assertTrue((bool)$this->ship($out)['ship_destroyed']);

        $this->db()->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => 'universe.modifiers']);
        $old = $this->destroyed();
        $this->dropColumn();
        $r = $this->apiLogin($old);
        $this->assertSame(403, $r['status']);
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
    }

    public function testApiSignInWithTheSettingOff(): void
    {
        $this->setSetting('rebuild.enabled', '0');
        $id = $this->destroyed();
        $r = $this->apiLogin($id);
        $this->assertSame(403, $r['status']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    // ------------------------------------------------------------ settings and migration

    public function testTheSettingsAreListedAndTheMigrationIsRegistered(): void
    {
        $specs = GameSettings::specs();
        foreach (['rebuild.enabled', 'rebuild.max_average_level', 'rebuild.cooldown_days'] as $key) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
        }
        $this->assertSame(176, count($specs));
        $this->assertSame(8, GameSettings::get(self::$config, 'rebuild.max_average_level'));
        $this->assertSame(7, GameSettings::get(self::$config, 'rebuild.cooldown_days'));
        $this->assertTrue(GameSettings::get(self::$config, 'rebuild.enabled'));
        $this->assertTrue(in_array('add_free_rebuild', \BNT\Services\Migrator::ORDER, true));
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/database/migrations/add_free_rebuild.sql'));
    }
}
