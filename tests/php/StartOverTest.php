<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Models\Ship;

/**
 * Issue #328: a ship destroyed with no escape pod and no free rebuild due used to be "gone" with "Please create a new
 * account", yet registering again said "Email already registered". Now the captain signs in to a start-over page (web) or
 * POST /api/v1/auth/start-over (API), picks a new name and ship type and plays on as a brand-new captain: a new ship row with the
 * same email and password hash, while the old ship stays in the rankings. Until then the access gate lets
 * only that page, logout, the news, the rankings and the help open. An Ironman elimination keeps its Fallen Commander page.
 */
final class StartOverTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_start_over_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_start_over_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------ helpers

    /** A destroyed ship that is too big for a free rebuild, with a load, devices, planets and a bank account to lose. */
    private function gone(string $name = 'Lost Captain', array $over = []): int
    {
        $id = $this->makePlayer($name, $over + [
            'hull' => 15, 'engines' => 12, 'power' => 12, 'computer' => 10, 'sensors' => 8, 'beams' => 8, 'torp_launchers' => 5, 'shields' => 9,
            'armor' => 9, 'cloak' => 4, 'ship_destroyed' => true, 'dev_escapepod' => false, 'sector' => 9, 'credits' => 4321, 'turns' => 17,
            'ship_ore' => 50, 'ship_organics' => 40, 'ship_goods' => 30, 'ship_energy' => 7, 'ship_colonists' => 20, 'ship_fighters' => 3, 'torps' => 6,
            'armor_pts' => 2, 'dev_fuelscoop' => true, 'dev_lssd' => true, 'dev_warpedit' => 2, 'dev_beacon' => 3, 'dev_minedeflector' => 4,
            'skill_trading' => 12, 'skill_points' => 5, 'alignment' => -2500, 'infamy' => 4000, 'score' => 77777,
        ]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 700, loan = 90000 WHERE ship_id = :id', ['id' => $id]);
        return $id;
    }

    private function planet(int $owner, string $name = 'Colony'): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, fighters, torps, colonists, base) VALUES (:n, 7, :o, 1000, 100, 500, FALSE)',
            ['n' => $name, 'o' => $owner]);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function ironman(): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24]])]);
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

    private function csrf(string $path): string
    {
        preg_match('/name="csrf_token" value="([^"]+)"/', $this->web('GET', $path)['body'], $m);
        $this->assertTrue(isset($m[1]), "a csrf token on $path");
        return $m[1];
    }

    private function webLogin(int $id): array
    {
        file_put_contents(self::$jar, '');   // a new browser: the last sign-in's session would redirect the front page
        return $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($id)['email'], 'password' => 'password123']);
    }

    /** @return array{status: int, json: ?array} */
    private function api(string $path, array $body, ?string $token = null, string $method = 'POST'): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($token !== null) {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_TIMEOUT => 30]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function creds(int $id, array $more = []): array
    {
        return ['email' => $this->ship($id)['email'], 'password' => 'password123'] + $more;
    }

    // ------------------------------------------------------------ web: signing in and the gate

    public function testSigningInWithAGoneShipLeadsToTheStartOverPage(): void
    {
        $id = $this->gone();
        $r = $this->webLogin($id);
        $this->assertSame('/start-over', $r['location']);
        $page = $this->web('GET', '/start-over');
        $this->assertSame(200, $page['status']);
        $this->assertContains('Your ship was destroyed', $page['body']);
        $this->assertContains('Lost Captain', $page['body']);
        $this->assertContains('name="ship_type" value="warship"', $page['body'], 'every ship type is offered');
        $this->assertContains('Start over', $page['body']);
        $this->assertNotContains('create a new account', $page['body']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed'], 'nothing happens until the captain picks');
        // Registering with the same email still says it is taken: starting over is the way back, not a second account.
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE email = :e', ['e' => $this->ship($id)['email']])['n']);
    }

    public function testTheFreeRebuildWaitIsStillShownOnThePage(): void
    {
        $id = $this->gone('Rebuilt Lately', ['hull' => 8, 'engines' => 8, 'power' => 8, 'computer' => 8, 'sensors' => 8, 'beams' => 8,
            'torp_launchers' => 8, 'shields' => 8, 'armor' => 8, 'cloak' => 8]);
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '1 day' WHERE ship_id = :id", ['id' => $id]);
        $this->assertSame('/start-over', $this->webLogin($id)['location']);
        $this->assertContains('small enough for a free rebuild, but you had one lately', $this->web('GET', '/start-over')['body']);
    }

    public function testTheGateKeepsAGoneShipOnTheStartOverPage(): void
    {
        $id = $this->gone();
        $this->webLogin($id);
        foreach (['/main', '/port', '/galaxy', '/status', '/planets', '/', '/messages', '/ibank'] as $path) {
            $this->assertSame('/start-over', $this->web('GET', $path)['location'], "$path is closed until the captain has started over");
        }
        $this->assertSame('/start-over', $this->web('POST', '/move/3', ['csrf_token' => 'x'])['location']);
        foreach (['/start-over', '/news', '/ranking', '/help'] as $path) {
            $this->assertSame(200, $this->web('GET', $path)['status'], "$path stays open");
        }
        $this->assertSame('/', $this->web('GET', '/logout')['location']);
        $this->assertSame(200, $this->web('GET', '/')['status'], 'signed out, the front page shows');
    }

    public function testASignedInShipThatIsDestroyedLaterIsSentThereToo(): void
    {
        $id = $this->gone('Mid Game', ['ship_destroyed' => false]);   // too big for a free rebuild once it is destroyed
        $this->webLogin($id);
        $this->assertSame(200, $this->web('GET', '/status')['status']);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('/start-over', $this->web('GET', '/status')['location']);
        $this->assertContains('Your ship was destroyed', $this->web('GET', '/start-over')['body']);
    }

    public function testAnEscapePodIsAppliedByThePageInsteadOfOfferingAFreshStart(): void
    {
        $id = $this->gone('Pod Pilot', ['dev_escapepod' => true]);
        $this->planet($id);
        // Signed in when the ship was destroyed: the next page load goes to /start-over, which rebuilds the ship from the pod.
        $this->db()->execute('UPDATE ships SET ship_destroyed = FALSE WHERE ship_id = :id', ['id' => $id]);
        $this->webLogin($id);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('/start-over', $this->web('GET', '/main')['location']);
        $this->assertSame('/main', $this->web('GET', '/start-over')['location']);
        $this->assertFalse((bool)$this->ship($id)['ship_destroyed']);
        $this->assertSame(0, (int)$this->ship($id)['hull'], 'the pod ship starts at level 0');
        $this->assertSame(700, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance'], 'the bank is kept');
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM planets WHERE owner = :id', ['id' => $id])['n'], 'the planets are kept');
        $this->assertContains('escape pod has saved you', $this->web('GET', '/main')['body']);
    }

    public function testAShipInPlayHasNothingToStartOver(): void
    {
        $id = $this->makePlayer('Alive');
        $this->webLogin($id);
        $this->assertSame('/main', $this->web('GET', '/start-over')['location']);
        $this->assertSame('/main', $this->web('POST', '/start-over', ['csrf_token' => $this->csrf('/main'), 'ship_type' => 'scout'])['location']);
        $this->assertSame('balanced', $this->ship($id)['ship_type'], 'a ship in play is left alone');
    }

    public function testThePostNeedsTheFormsToken(): void
    {
        $id = $this->gone();
        $this->webLogin($id);
        $r = $this->web('POST', '/start-over', ['csrf_token' => 'wrong', 'ship_type' => 'scout']);
        $this->assertSame('/start-over', $r['location']);
        $this->assertContains('That page had expired', $this->web('GET', '/start-over')['body']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    // ------------------------------------------------------------ web: starting over

    private function startOver(string $name, string $type = 'balanced', string $from = '/start-over'): array
    {
        return $this->web('POST', '/start-over', ['csrf_token' => $this->csrf($from), 'character_name' => $name, 'ship_type' => $type]);
    }

    private function newShipId(string $email): int
    {
        return (int)$this->db()->fetchOne('SELECT ship_id FROM ships WHERE email = :e', ['e' => $email])['ship_id'];
    }

    public function testStartingOverCreatesABrandNewShipOnTheSameLogin(): void
    {
        $id = $this->gone();
        $email = (string)$this->ship($id)['email'];
        $hash = (string)$this->ship($id)['password_hash'];
        $team = (int)$this->db()->fetchOne('INSERT INTO teams (team_name, creator) VALUES (:n, :c) RETURNING id', ['n' => 'Keepers', 'c' => $id])['id'];
        $this->db()->execute('UPDATE ships SET team = :t, alert_email = TRUE WHERE ship_id = :id', ['t' => $team, 'id' => $id]);
        $other = $this->makePlayer('Friend');
        $this->db()->execute("INSERT INTO messages (from_id, to_id, subject, message) VALUES (:o, :i, 'Hi', 'Hello')", ['o' => $other, 'i' => $id]);
        $planet = $this->planet($id);
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:id, 6, 'F', 500)", ['id' => $id]);
        $this->db()->execute("UPDATE ships SET last_free_rebuild_at = now() - interval '2 days' WHERE ship_id = :id", ['id' => $id]);
        $before = $this->ship($id);

        $this->webLogin($id);
        $r = $this->startOver('Phoenix Rising', 'warship');
        $this->assertSame('/main', $r['location']);

        // A new row, with the account's email and password hash.
        $new = $this->newShipId($email);
        $this->assertTrue($new !== $id && $new > $id, 'a new ship row');
        $s = $this->ship($new);
        $this->assertSame('Phoenix Rising', $s['character_name']);
        $this->assertSame($hash, $s['password_hash'], 'the same password');
        $this->assertSame('warship', $s['ship_type']);
        $bonus = Ship::startingBonuses('warship', self::$config['game']);
        $this->assertFalse((bool)$s['ship_destroyed']);
        $this->assertSame((int)$bonus['credits'], (int)$s['credits']);
        $this->assertSame((int)$bonus['turns'], (int)$s['turns']);
        $this->assertSame(1, (int)$s['sector']);
        foreach (Ship::COMPONENTS as $component) {
            $this->assertSame(0, (int)$s[$component], "$component starts at 0");
        }
        foreach (['ship_ore', 'ship_organics', 'ship_goods', 'skill_trading', 'skill_points', 'infamy', 'alignment', 'team'] as $col) {
            $this->assertSame(0, (int)$s[$col], "$col starts at 0: nothing carries over");
        }
        $this->assertFalse((bool)$s['alert_email']);
        $bank = $this->db()->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $new]);
        $this->assertSame([0, 0], [(int)$bank['balance'], (int)$bank['loan']]);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM messages WHERE to_id = :id', ['id' => $new])['n'], 'no messages');
        $this->assertNotNull($s['signup_ip'], 'the signup is recorded as for any registration');
        $this->assertSame(substr((string)$before['last_free_rebuild_at'], 0, 16), substr((string)$s['last_free_rebuild_at'], 0, 16), 'the free rebuild clock carries over');

        // The old ship is left as it was, but cleared and no longer the login.
        $old = $this->ship($id);
        $this->assertTrue((bool)$old['ship_destroyed']);
        $this->assertSame('Lost Captain', $old['character_name']);
        $this->assertSame(77777, (int)$old['score'], 'the frozen score stays');
        $this->assertSame(\BNT\Services\StartOverService::retiredEmail($id), $old['email']);
        $this->assertFalse((bool)$old['alert_email']);
        $this->assertSame($team, (int)$old['team'], 'the old row stays where it was');
        $p = $this->db()->fetchOne('SELECT owner, derelict FROM planets WHERE planet_id = :id', ['id' => $planet]);
        $this->assertNull($p['owner'], 'the planet broke away');
        $this->assertTrue((bool)$p['derelict']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM sector_defence WHERE ship_id = :id', ['id' => $id])['n']);
        $this->assertSame([0, 0], array_map('intval', array_values($this->db()->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $id]))));
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS n FROM news WHERE news_type = 'self_destruct'")['n'], 'no scuttle news line');

        // The old email signs in to the new ship only, never to the old row.
        $this->assertSame($new, (int)$this->svc('shipModel')->authenticate($email, 'password123')['ship_id']);
        $this->assertSame($id, (int)$this->svc('shipModel')->findByEmail(\BNT\Services\StartOverService::retiredEmail($id))['ship_id'], 'only the placeholder points at the old row');
        $this->assertNull($this->svc('shipModel')->authenticate(\BNT\Services\StartOverService::retiredEmail($id), 'password123'), 'nobody can sign in to the old row');

        // The session follows to the new ship: the game opens and the gate lets go.
        $this->assertContains('Phoenix Rising', $this->web('GET', '/main')['body']);
        $this->assertSame('/main', $this->web('GET', '/start-over')['location']);
        $this->web('GET', '/logout');
        $this->assertSame('/main', $this->webLogin($new)['location']);
    }

    public function testTheOldShipStaysInTheRankingsWithItsNameAndScore(): void
    {
        $id = $this->gone('Ranked Ghost');
        $this->webLogin($id);
        $page = $this->web('GET', '/ranking')['body'];
        $this->assertContains('Ranked Ghost', $page);
        $this->assertContains('77,777', $page, 'the frozen score');
        $this->startOver('Ranked Phoenix');
        $page = $this->web('GET', '/ranking')['body'];
        $this->assertContains('Ranked Ghost', $page, 'the old ship is still listed');
        $this->assertContains('77,777', $page, 'with its old score');
        $this->assertContains('Destroyed', $page);
        $this->assertContains('Ranked Phoenix', $page, 'next to the new captain');
        $rows = (new \BNT\Models\Ranking($this->db()))->getRankings('score', 100, false);
        $this->assertSame(2, count($rows));
    }

    public function testTheNewNameIsRequiredAndUnique(): void
    {
        $id = $this->gone('Old Name');
        $this->makePlayer('Taken Name');
        $this->webLogin($id);
        foreach (['', 'ab', str_repeat('x', 51), 'Taken Name', 'Old Name'] as $bad) {
            $r = $this->startOver($bad);
            $this->assertSame('/start-over', $r['location'], "'$bad' is refused");
            $this->assertTrue((bool)$this->ship($id)['ship_destroyed'], 'nothing changed');
        }
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE character_name = :n', ['n' => 'Old Name'])['n']);
        $this->assertContains('already taken', $this->web('GET', '/start-over')['body']);
        $this->assertSame('/main', $this->startOver('Fresh Name')['location']);
    }

    public function testAnUnknownShipTypeFallsBackToBalanced(): void
    {
        $id = $this->gone('Odd Pick', ['ship_type' => 'scout']);
        $email = (string)$this->ship($id)['email'];
        $this->webLogin($id);
        $this->startOver('Odd Pick Again', 'battlecruiser');
        $this->assertSame('balanced', $this->ship($this->newShipId($email))['ship_type']);
    }

    public function testStartingOverWorksBeforeTheFreeRebuildUpdate(): void
    {
        $id = $this->gone();
        $email = (string)$this->ship($id)['email'];
        $this->db()->execute('ALTER TABLE ships DROP COLUMN IF EXISTS last_free_rebuild_at');
        Database::forgetColumns();
        try {
            $this->assertSame('/start-over', $this->webLogin($id)['location']);
            $this->assertSame('/main', $this->startOver('No Column Captain', 'scout')['location']);
            $this->assertSame('scout', $this->ship($this->newShipId($email))['ship_type']);
        } finally {
            $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_free_rebuild_at TIMESTAMPTZ NULL');
            Database::forgetColumns();
        }
    }

    public function testABannedAccountCannotStartOver(): void
    {
        $id = $this->gone('Banned One');
        $email = (string)$this->ship($id)['email'];
        $this->webLogin($id);
        $this->db()->execute("INSERT INTO bans (ship_id, reason) VALUES (:id, 'cheating')", ['id' => $id]);
        // The gate already shuts a banned player out, and the service refuses on its own too.
        $this->assertSame(403, $this->web('GET', '/start-over')['status']);
        $r = $this->svc('startOverService')->startOver($id, 'Ban Dodger', 'scout');
        $this->assertFalse($r['success']);
        $this->assertSame('BANNED', $r['code']);
        $this->assertSame($email, $this->ship($id)['email'], 'the old row is untouched');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE character_name = :n', ['n' => 'Ban Dodger'])['n']);
        // Web and API sign-in refuse the banned ship before it gets this far.
        $this->assertSame('/', $this->webLogin($id)['location']);
        $api = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'Ban Dodger', 'ship_type' => 'scout']));
        $this->assertSame(403, $api['status']);
        $this->assertSame('BANNED', $api['json']['error']['code']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE character_name = :n', ['n' => 'Ban Dodger'])['n']);
    }

    // ------------------------------------------------------------ Ironman keeps its own page

    public function testIronmanEliminationsStillGoToTheFallenCommanderPage(): void
    {
        $this->ironman();
        $id = $this->gone('Fallen One', ['eliminated_at' => date('c', time() - 3600), 'respawn_at' => date('c', time() + 3600)]);
        $this->assertSame('/fallen', $this->webLogin($id)['location']);
        $this->assertSame('/fallen', $this->web('GET', '/main')['location']);
        $this->assertSame('/fallen', $this->web('GET', '/start-over')['location'], 'the start-over page is not for an Ironman elimination');
        $this->assertSame('/fallen', $this->web('POST', '/start-over', ['csrf_token' => 'x', 'character_name' => 'Nope', 'ship_type' => 'scout'])['location']);
        $fp = $this->web('GET', '/fallen');
        $this->assertContains('Fallen Commander', $fp['body']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
        $this->assertSame('balanced', $this->ship($id)['ship_type']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE email = :e', ['e' => $this->ship($id)['email']])['n']);
    }

    // ------------------------------------------------------------ the service

    public function testTheServiceRefusesWhatIsNotAGoneShip(): void
    {
        $service = $this->svc('startOverService');
        $alive = $this->makePlayer('Alive');
        $r = $service->startOver($alive, 'Brand New', 'scout');
        $this->assertFalse($r['success']);
        $this->assertSame('NOT_DESTROYED', $r['code']);
        $this->ironman();
        $out = $this->gone('Eliminated', ['eliminated_at' => date('c', time() - 60)]);
        $this->assertSame('ELIMINATED', $service->startOver($out, 'Brand New', 'scout')['code']);
        $this->assertTrue((bool)$this->ship($out)['ship_destroyed']);
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 6]);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $npc['ship_id']]);
        $this->assertSame('NOT_DESTROYED', $service->startOver((int)$npc['ship_id'], 'Brand New', 'scout')['code'], 'NPCs respawn by their own rules');
    }

    // ------------------------------------------------------------ API

    public function testApiLoginForAGoneShipPointsToTheStartOverCall(): void
    {
        $id = $this->gone();
        $r = $this->api('/api/v1/auth/login', $this->creds($id));
        $this->assertSame(403, $r['status']);
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
        $this->assertNotContains('create a new account', $r['json']['error']['message']);
        $this->assertContains('start over on this account', $r['json']['error']['message']);
        $this->assertSame('/api/v1/auth/start-over', $r['json']['error']['details']['start_over']);
    }

    public function testApiStartOverGivesATokenForTheNewShip(): void
    {
        $id = $this->gone();
        $planet = $this->planet($id);
        $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'Api Phoenix', 'ship_type' => 'merchant']));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $data = $r['json']['data'];
        $this->assertSame('new_ship', $data['restart']['type']);
        $this->assertTrue((string)$data['token'] !== '', 'a token is issued');
        $this->assertTrue((int)$data['ship']['ship_id'] !== $id, 'for the new ship');
        $this->assertSame('Api Phoenix', $data['ship']['character_name']);
        $this->assertFalse((bool)$data['ship']['ship_destroyed']);
        $this->assertSame('merchant', $data['ship']['ship_type']);
        $this->assertSame(1, (int)$data['ship']['sector']);
        $this->assertSame(0, (int)$data['ship']['hull']);
        $this->assertFalse(isset($data['ship']['password_hash']));
        $bonus = Ship::startingBonuses('merchant', self::$config['game']);
        $this->assertSame((int)$bonus['credits'], (int)$data['ship']['credits']);
        $this->assertNull($this->db()->fetchOne('SELECT owner FROM planets WHERE planet_id = :id', ['id' => $planet])['owner']);
        $this->assertSame('Lost Captain', $this->ship($id)['character_name'], 'the old ship keeps its name');
        // The token works, and the next sign-in is the new ship's, with no restart.
        $me = $this->api('/api/v1/auth/me', [], $data['token'], 'GET');
        $this->assertSame(200, $me['status']);
        $this->assertSame((int)$data['ship']['ship_id'], (int)$me['json']['data']['ship']['ship_id']);
        $again = $this->api('/api/v1/auth/login', ['email' => $this->newEmail($data), 'password' => 'password123']);
        $this->assertSame(200, $again['status']);
        $this->assertSame((int)$data['ship']['ship_id'], (int)$again['json']['data']['ship']['ship_id']);
        $this->assertFalse(isset($again['json']['data']['restart']));
    }

    /** The email the account signs in with now: the new ship's. */
    private function newEmail(array $data): string
    {
        return (string)$this->ship((int)$data['ship']['ship_id'])['email'];
    }

    public function testApiStartOverChecksTheCredentialsTheNameAndTheShip(): void
    {
        $id = $this->gone();
        $email = (string)$this->ship($id)['email'];
        $r = $this->api('/api/v1/auth/start-over', ['email' => $email, 'password' => 'wrong-password', 'character_name' => 'Api Name', 'ship_type' => 'scout']);
        $this->assertSame(401, $r['status']);
        $this->assertSame('INVALID_CREDENTIALS', $r['json']['error']['code']);
        $this->assertSame(422, $this->api('/api/v1/auth/start-over', ['ship_type' => 'scout'])['status']);

        // The name is required, long enough and unique.
        $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['ship_type' => 'scout']));
        $this->assertSame(422, $r['status']);
        $this->assertTrue(isset($r['json']['error']['details']['fields']['character_name']));
        $this->assertSame(422, $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'ab']))['status']);
        $this->makePlayer('Taken Name');
        foreach (['Taken Name', 'Lost Captain'] as $taken) {
            $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => $taken]));
            $this->assertSame(409, $r['status']);
            $this->assertSame('NAME_EXISTS', $r['json']['error']['code']);
        }
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
        $this->assertSame($email, $this->ship($id)['email'], 'a refused name changes nothing');

        $alive = $this->makePlayer('Alive');
        $r = $this->api('/api/v1/auth/start-over', $this->creds($alive, ['character_name' => 'Spare Name', 'ship_type' => 'scout']));
        $this->assertSame(409, $r['status']);
        $this->assertSame('NOT_DESTROYED', $r['json']['error']['code']);

        // An unknown type means balanced.
        $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'Api Name', 'ship_type' => 'nonsense']));
        $this->assertSame(200, $r['status']);
        $this->assertSame('balanced', $r['json']['data']['ship']['ship_type']);
        // The account cannot start over twice: the new ship is alive.
        $r = $this->api('/api/v1/auth/start-over', ['email' => $email, 'password' => 'password123', 'character_name' => 'Api Name Two']);
        $this->assertSame(409, $r['status']);
    }

    public function testApiStartOverAppliesAPodInsteadOfStartingANewCaptain(): void
    {
        $id = $this->gone('Pod Pilot', ['dev_escapepod' => true]);
        $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'Unused Name', 'ship_type' => 'scout']));
        $this->assertSame(200, $r['status']);
        $this->assertSame('pod', $r['json']['data']['restart']['type']);
        $this->assertSame($id, (int)$r['json']['data']['ship']['ship_id'], 'the pod rebuilds the same ship');
        $this->assertSame('balanced', $this->ship($id)['ship_type']);
        $this->assertSame(700, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ships WHERE character_name = :n', ['n' => 'Unused Name'])['n']);
    }

    public function testApiIronmanEliminationStaysOnTheWebsite(): void
    {
        $this->ironman();
        $id = $this->gone('Fallen One', ['eliminated_at' => date('c', time() - 3600)]);
        $r = $this->api('/api/v1/auth/login', $this->creds($id));
        $this->assertSame(403, $r['status']);
        $this->assertSame('SHIP_DESTROYED', $r['json']['error']['code']);
        $this->assertNotContains('create a new account', $r['json']['error']['message']);
        $this->assertFalse(isset($r['json']['error']['details']['start_over']));
        $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'Nope Nope', 'ship_type' => 'scout']));
        $this->assertSame(409, $r['status']);
        $this->assertSame('ELIMINATED', $r['json']['error']['code']);
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    // ------------------------------------------------------------ bans belong to the account

    /** Starts the gone ship over through the API and returns the new ship's id. */
    private function restartAs(int $oldId, string $name): int
    {
        $r = $this->api('/api/v1/auth/start-over', $this->creds($oldId, ['character_name' => $name, 'ship_type' => 'balanced']));
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        return (int)$r['json']['data']['ship']['ship_id'];
    }

    /** A live ship made gone again (destroyed, too big for a free rebuild), so its captain can start over once more. */
    private function destroyAgain(int $id): void
    {
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE, hull = 15, engines = 15, power = 15, computer = 15, sensors = 15, beams = 15, torp_launchers = 15, shields = 15, armor = 15, cloak = 15 WHERE ship_id = :id', ['id' => $id]);
    }

    public function testTheRetiredShipPointsAtItsReplacement(): void
    {
        $id = $this->gone();
        $new = $this->restartAs($id, 'Linked Captain');
        $this->assertSame($new, (int)$this->ship($id)['replaced_by']);
        $this->assertNull($this->ship($new)['replaced_by']);
        $this->assertSame($new, \BNT\Services\ShipAccount::liveId($this->db(), $id));
        $this->assertSame($new, \BNT\Services\ShipAccount::liveId($this->db(), $new));
        $this->assertSame('Linked Captain', \BNT\Services\ShipAccount::replacement($this->db(), $id)['character_name']);
        $this->assertNull(\BNT\Services\ShipAccount::replacement($this->db(), $new));
    }

    public function testBanningARetiredShipBansTheLiveAccount(): void
    {
        $id = $this->gone('Old Griefer');
        $new = $this->restartAs($id, 'New Griefer');
        $bans = $this->svc('banService');
        $r = $bans->ban($id, null, 'Harassing players', 72);
        $this->assertTrue($r['success']);
        $this->assertContains('New Griefer', $r['message'], 'the confirmation names the captain it landed on');
        $this->assertContains('Old Griefer', $r['message']);
        $active = $bans->active();
        $this->assertSame(1, count($active));
        $this->assertSame($new, (int)$active[0]['ship_id'], 'the ban sits on the live row');
        $this->assertNotNull($bans->activeFor($new, null));
        $this->assertNotNull($bans->activeFor($id, null), 'asking about the retired row finds the same ban');
        // The new captain is shut out on the web and over the API.
        $this->assertSame('/', $this->webLogin($new)['location']);
        $this->assertSame(403, $this->api('/api/v1/auth/login', ['email' => $this->ship($new)['email'], 'password' => 'password123'])['status']);
        // A second ban from either row replaces it; lifting it frees the account.
        $this->assertTrue($bans->ban($new, null, 'Still at it', null)['success']);
        $this->assertSame(1, count($bans->active()));
        $this->assertTrue($bans->lift((int)$bans->active()[0]['id'], 'Appeal accepted')['success']);
        $this->assertNull($bans->activeFor($new, null));
    }

    public function testAnOldBanOnARetiredRowStillBlocksTheNewCaptain(): void
    {
        $id = $this->gone('Banned Before');
        $new = $this->restartAs($id, 'Fresh Face');
        $this->assertNull($this->svc('banService')->activeFor($new, null));
        // A ban that sits on the retired row (placed before the link existed, or by hand) still applies to the account.
        $this->db()->execute("INSERT INTO bans (ship_id, reason) VALUES (:id, 'Old ban')", ['id' => $id]);
        $ban = $this->svc('banService')->activeFor($new, null);
        $this->assertSame('Old ban', $ban['reason']);
        $this->assertSame('/', $this->webLogin($new)['location']);
        $this->assertSame(403, $this->api('/api/v1/auth/login', ['email' => $this->ship($new)['email'], 'password' => 'password123'])['status']);
        $this->assertSame([$new], array_map('intval', array_column($this->db()->fetchAll(
            "SELECT ship_id FROM ships WHERE character_name = 'Fresh Face'"), 'ship_id')));
        // Lifting that ban lifts it for the account.
        $this->assertSame('Ban lifted for the account of Fresh Face', $this->svc('banService')->lift((int)$this->svc('banService')->active()[0]['id'])['message']);
        $this->assertNull($this->svc('banService')->activeFor($new, null));
        $this->assertSame('/main', $this->webLogin($new)['location']);
    }

    public function testStartingOverTwiceFollowsTheChain(): void
    {
        $first = $this->gone('First Life');
        $second = $this->restartAs($first, 'Second Life');
        $this->destroyAgain($second);
        $third = $this->restartAs($second, 'Third Life');
        $this->assertSame($second, (int)$this->ship($first)['replaced_by']);
        $this->assertSame($third, (int)$this->ship($second)['replaced_by']);
        foreach ([$first, $second, $third] as $id) {
            $this->assertSame($third, \BNT\Services\ShipAccount::liveId($this->db(), $id));
        }
        $ids = \BNT\Services\ShipAccount::chainIds($this->db(), $third);
        sort($ids);
        $this->assertSame([$first, $second, $third], $ids);
        // The two retired rows keep their names and scores in the rankings.
        $this->assertSame(['First Life', 'Second Life', 'Third Life'], array_column($this->db()->fetchAll(
            'SELECT character_name FROM ships WHERE ship_id IN (:a, :b, :c) ORDER BY ship_id', ['a' => $first, 'b' => $second, 'c' => $third]), 'character_name'));
        // A ban from the oldest row lands on the newest; a ban on the middle row blocks it too.
        $bans = $this->svc('banService');
        $this->assertTrue($bans->ban($first, null, 'From the first', 24)['success']);
        $this->assertSame($third, (int)$bans->active()[0]['ship_id']);
        $bans->lift((int)$bans->active()[0]['id']);
        $this->db()->execute("INSERT INTO bans (ship_id, reason) VALUES (:id, 'Middle ban')", ['id' => $second]);
        $this->assertSame('Middle ban', $bans->activeFor($third, null)['reason']);
    }

    public function testALoopInTheLinksDoesNotRunAway(): void
    {
        $a = $this->makePlayer('Loop A');
        $b = $this->makePlayer('Loop B');
        $this->db()->execute('UPDATE ships SET replaced_by = :b WHERE ship_id = :a', ['a' => $a, 'b' => $b]);
        $this->db()->execute('UPDATE ships SET replaced_by = :a WHERE ship_id = :b', ['a' => $a, 'b' => $b]);
        $this->assertTrue(in_array(\BNT\Services\ShipAccount::liveId($this->db(), $a), [$a, $b], true));
        $ids = \BNT\Services\ShipAccount::chainIds($this->db(), $a);
        sort($ids);
        $this->assertSame([$a, $b], $ids);
        $this->db()->execute("INSERT INTO bans (ship_id, reason) VALUES (:id, 'Loop ban')", ['id' => $b]);
        $this->assertNotNull($this->svc('banService')->activeFor($a, null));
    }

    public function testTheAdminPagesShowWhereARetiredShipMoved(): void
    {
        $id = $this->gone('Retired One');
        $new = $this->restartAs($id, 'Moved Here');
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $page = $this->web('GET', "/admin/players/$id/edit");
        $this->assertSame(200, $page['status']);
        $this->assertContains('Retired ship', $page['body']);
        $this->assertContains("/admin/players/$new/edit", $page['body']);
        $this->assertContains('Moved Here', $page['body']);
        $this->assertContains("/admin/bans?ship=$new", $page['body'], 'the ban link goes to the live ship');
        $this->assertNotContains('Retired ship', $this->web('GET', "/admin/players/$new/edit")['body']);
        $list = $this->web('GET', '/admin/players')['body'];
        $this->assertContains('moved to', $list);
        // The Bans page opened from the retired ship offers the live one, and banning by the old name lands on it.
        $this->assertContains('Moved Here', $this->web('GET', "/admin/bans?ship=$id")['body']);
        $this->web('POST', '/admin/bans', ['csrf_token' => $this->csrf('/admin/bans'), 'player' => 'Retired One', 'reason' => 'Spam', 'duration' => '24']);
        $this->assertSame($new, (int)$this->svc('banService')->active()[0]['ship_id']);
        $this->assertContains('Banned', $this->web('GET', '/admin/players')['body']);
    }

    public function testStartingOverWorksWithoutTheLinkColumn(): void
    {
        $id = $this->gone('No Link');
        $email = (string)$this->ship($id)['email'];
        $this->db()->execute('ALTER TABLE ships DROP COLUMN IF EXISTS replaced_by');
        Database::forgetColumns();
        try {
            $r = $this->api('/api/v1/auth/start-over', $this->creds($id, ['character_name' => 'No Link Again', 'ship_type' => 'scout']));
            $this->assertSame(200, $r['status'], json_encode($r['json']));
            $new = (int)$r['json']['data']['ship']['ship_id'];
            $this->assertSame($new, $this->newShipId($email));
            $this->assertSame($id, \BNT\Services\ShipAccount::liveId($this->db(), $id), 'with no link, every row is its own account');
            $this->assertSame([$id], \BNT\Services\ShipAccount::chainIds($this->db(), $id));
            // Bans behave as they always did: a ban on the retired row stays on that row, and nothing breaks.
            $bans = $this->svc('banService');
            $this->assertTrue($bans->ban($id, null, 'No link', 24)['success']);
            $this->assertSame($id, (int)$bans->active()[0]['ship_id']);
            $this->assertNull($bans->activeFor($new, null));
            $this->assertNotNull($bans->activeFor($id, null));
        } finally {
            $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS replaced_by INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL');
            Database::forgetColumns();
        }
    }

    public function testTheMigrationIsRegistered(): void
    {
        $this->assertTrue(in_array('add_ship_replaced_by', \BNT\Services\Migrator::ORDER, true));
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/database/migrations/add_ship_replaced_by.sql'));
    }
}
