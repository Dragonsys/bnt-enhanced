<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Drives the real web UI (sessions, CSRF, views) to make sure every new page renders and the new actions work. */
class WebSmokeTest extends DbTestCase
{
    private static int $port = 0;
    private static string $mailLog = '';
    private static string $jar = '';
    private static string $backupDir = '';
    private static string $tokensFile = '';
    private static string $artDir = '';
    /** @var list<string> picture files made for the Images test, deleted after each test */
    private array $artTemp = [];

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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_web_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'CONTRABAND_ENABLED' => 'true', 'RUMOURS_ENABLED' => 'true', 'NEWS_JOURNALIST_ENABLED' => 'true',
                'MAIL_DRIVER' => 'log', 'MAIL_LOG_PATH' => self::$mailLog = sys_get_temp_dir() . '/bnt_web_mail_' . bin2hex(random_bytes(4)) . '.txt',
                'BACKUP_DIR' => self::$backupDir = sys_get_temp_dir() . '/bnt_web_backups_' . bin2hex(random_bytes(4)), 'BACKUP_AUTO_HOURS' => '0',
                'ART_DIR' => self::$artDir = sys_get_temp_dir() . '/bnt_web_art_' . bin2hex(random_bytes(4)),
                'CRON_KEY' => 'test-cron-key-0123456789',
                'NPC_TOKENS_FILE' => self::$tokensFile = sys_get_temp_dir() . '/bnt_web_tokens_' . bin2hex(random_bytes(4)) . '/npc_tokens.json',
                'NPC_LOCK_FILE' => sys_get_temp_dir() . '/bnt_web_npc_' . bin2hex(random_bytes(4)) . '.lock',
                'UPDATE_CHECK' => 'false',   // never ask GitHub from the tests
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$mailLog);
        foreach (glob(self::$backupDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir(self::$backupDir);
        foreach (glob(self::$artDir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir(self::$artDir);
        HttpServers::stop(self::$port);
        @unlink(sys_get_temp_dir() . '/bnt_web_graph_' . self::$dbName . '.json');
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
        array_map('unlink', array_filter($this->artTemp, 'is_file'));
        $this->artTemp = [];
    }

    /** @return array{status: int, body: string, location: ?string} */
    private function web(string $method, string $path, array $form = [], ?int $port = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . ($port ?? self::$port) . $path);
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

    /** NpcSettings caches per instance (one instance per request in production), so read through a fresh one. */
    private function freshSettings(): \BNT\Services\NpcSettings
    {
        return new \BNT\Services\NpcSettings($this->db(), self::$config);
    }

    private function csrf(string $path = '/', ?int $port = null): string
    {
        $r = $this->web('GET', $path, [], $port);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function login(int $shipId): void
    {
        $email = $this->ship($shipId)['email'];
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login redirects to the main screen');
    }

    private function assertPage(array $r, string $label, array $contains = []): void
    {
        $this->assertSame(200, $r['status'], "$label status");
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Stack trace', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "$label must not emit PHP errors");
        }
        foreach ($contains as $c) {
            $this->assertContains($c, $r['body'], $label);
        }
    }

    /** Issue #89: the route ranking on the Trade Routes page, from saved prices. */
    public function testRouteRankingOnTradeRoutes(): void
    {
        $me = $this->makePlayer("Planner", ["sector" => 3, "hull" => 0]);
        $snap = function (int $id, int $sector, array $prices): void {
            $this->db()->execute("INSERT INTO ship_known_ports (ship_id, sector_id, seen_at, prices, priced_at) VALUES (:s, :sec, now(), CAST(:p AS JSONB), now())
                ON CONFLICT (ship_id, sector_id) DO UPDATE SET prices = EXCLUDED.prices, priced_at = now()", ["s" => $id, "sec" => $sector, "p" => json_encode($prices)]);
        };
        $snap($me, 3, ["ore" => ["buy" => 10, "sell" => 0, "stock" => 5000], "goods" => ["buy" => 0, "sell" => 50, "stock" => 0]]);
        $snap($me, 4, ["goods" => ["buy" => 20, "sell" => 0, "stock" => 5000], "ore" => ["buy" => 0, "sell" => 30, "stock" => 0]]);
        $this->login($me);
        $page = $this->web("GET", "/traderoutes");
        $this->assertPage($page, "trade routes ranking", ["Best routes from the prices you saw", "Ore 10 &rarr; 30", "Goods 20 &rarr; 50", "5,000"]);
    }

    /** Issue #94: setting an upgrade target on the Upgrades page; the main page shows the credits still needed. */
    public function testUpgradeTargetOnUpgradesAndMain(): void
    {
        $me = $this->makePlayer("Saver", ["sector" => 1, "hull" => 10, "credits" => 1000]);
        $this->login($me);
        $this->assertPage($this->web("GET", "/upgrades"), "upgrades", ["Save for level", "Set target"]);
        $r = $this->web("POST", "/upgrades/target", ["csrf_token" => $this->csrf("/upgrades"), "component" => "hull", "level" => "12"]);
        $this->assertSame("/upgrades", $r["location"]);
        $this->assertPage($this->web("GET", "/upgrades"), "upgrades, target set", ["id=\"upgrade-target\"", "Hull level 12 (2 more levels)", "Clear target", "Change target"]);
        $this->assertPage($this->web("GET", "/main"), "main, target", ["Saving for Hull level 12", "You have 1,000"]);

        $this->web("POST", "/upgrades/target", ["csrf_token" => $this->csrf("/upgrades"), "clear" => "1"]);
        $this->assertNotContains("id=\"upgrade-target\"", $this->web("GET", "/main")["body"]);
    }
    /** Issue #91: the stored-turns warning on the main and status pages, and the opt-in reminder switch. */
    public function testTurnsWarningAndReminderSwitch(): void
    {
        $max = (int)self::$config["game"]["max_turns"];
        $me = $this->makePlayer("Banker", ["sector" => 5, "turns" => $max]);
        $this->login($me);
        $full = "Turns are full (" . number_format($max) . " of " . number_format($max) . ")";
        $this->assertPage($this->web("GET", "/main"), "main, turns full", [$full, "id=\"turn-cap-notice\""]);
        $status = $this->web("GET", "/status");
        $this->assertPage($status, "status, turns full", [$full, "Remind me when my turns are full"]);

        $r = $this->web("POST", "/settings/turn-reminder", ["csrf_token" => $this->csrf("/status"), "on" => "1"]);
        $this->assertSame("/status", $r["location"]);
        $this->assertTrue((bool)$this->ship($me)["turns_full_reminder"]);
        $this->assertPage($this->web("GET", "/status"), "status, reminder on", ["Turn the reminder off"]);

        $this->db()->execute("UPDATE ships SET turns = 10 WHERE ship_id = :id", ["id" => $me]);
        $main = $this->web("GET", "/main");
        $this->assertPage($main, "main, few turns", ["of " . number_format($max) . ", full in"]);
        $this->assertNotContains("id=\"turn-cap-notice\"", $main["body"], "no notice below the warning share");
    }
    /** Issue #317: the Status page offers the alert-email checkbox (this server has a mail driver) and saves it. */
    public function testAlertEmailChoiceOnTheStatusPage(): void
    {
        $me = $this->makePlayer("Sleeper", ["sector" => 5]);
        $this->login($me);
        $status = $this->web("GET", "/status");
        $this->assertPage($status, "status, alert emails", ["id=\"alert-email\"", "Email me alerts while I'm away"]);
        $this->assertNotContains("checked", substr($status["body"], (int)strpos($status["body"], "id=\"alert-email\""), 700), "off by default");
        $this->assertFalse((bool)$this->ship($me)["alert_email"]);

        $r = $this->web("POST", "/settings/alert-email", ["csrf_token" => $this->csrf("/status"), "on" => "1"]);
        $this->assertSame("/status#alert-email", $r["location"]);
        $this->assertTrue((bool)$this->ship($me)["alert_email"]);
        $after = $this->web("GET", "/status")["body"];
        $this->assertContains("checked", substr($after, (int)strpos($after, "id=\"alert-email\""), 700), "ticked once saved");

        $this->web("POST", "/settings/alert-email", ["csrf_token" => $this->csrf("/status"), "on" => "0"]);
        $this->assertFalse((bool)$this->ship($me)["alert_email"]);
    }
    /** The status code of GET /api/v1/auth/me with a bearer token, on the smoke-test server. */
    private function apiMe(string $token): int
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . '/api/v1/auth/me');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token], CURLOPT_TIMEOUT => 30]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    /** Issue #274: the Contacts page, the profile buttons, the compose picker and a blocked player's message. */
    public function testContactsPageAndBlocking(): void
    {
        $me = $this->makePlayer('Skipper', ['sector' => 5]);
        $pal = $this->makePlayer('Wingmate', ['sector' => 6]);
        $pest = $this->makePlayer('Spammer', ['sector' => 6]);
        $this->assertSame('/', $this->web('GET', '/contacts')['location'], 'signed-out visitors are sent away');
        $this->login($me);
        $this->assertPage($this->web('GET', '/contacts'), 'contacts, empty', ['You have no contacts yet', 'You have not blocked anyone']);
        foreach (['/messages', '/messages/sent', '/messages/compose'] as $page) {
            $this->assertPage($this->web('GET', $page), $page, ['href="/contacts"']);
        }

        $csrf = $this->csrf('/contacts');
        $r = $this->web('POST', '/contacts/add', ['ship_id' => (string)$pal]);
        $this->assertSame('/contacts', $r['location'], 'a post without the CSRF token is bounced');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM player_contacts')['n']);
        $this->web('POST', '/contacts/add', ['csrf_token' => $csrf, 'ship_id' => (string)$me]);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM player_contacts')['n'], 'you cannot add yourself');
        $this->web('POST', '/contacts/block', ['csrf_token' => $csrf, 'ship_id' => (string)$me]);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM player_blocks')['n'], 'you cannot block yourself');

        // The profile has the buttons and returns to the profile.
        $profile = $this->web('GET', '/player/' . $pal);
        $this->assertPage($profile, 'profile', ['action="/contacts/add"', 'action="/contacts/block"', 'Add contact']);
        $added = $this->web('POST', '/contacts/add', ['csrf_token' => $csrf, 'ship_id' => (string)$pal, 'return_to' => 'profile']);
        $this->assertSame('/player/' . $pal, $added['location']);
        $this->assertPage($this->web('GET', '/player/' . $pal), 'profile of a contact', ['action="/contacts/remove"', 'Remove contact']);
        $page = $this->web('GET', '/contacts');
        $this->assertPage($page, 'contacts, one', ['Wingmate', 'Your contacts (1 of', '/messages/compose?to=Wingmate']);
        $this->assertPage($this->web('GET', '/messages/compose'), 'compose picker', ['<datalist id="contacts-list">', '<option value="Wingmate">']);
        $this->assertNotContains('value="Spammer"', $this->web('GET', '/messages/compose')['body'], 'only contacts are offered');

        // Adding by name from the Contacts page.
        $this->web('POST', '/contacts/add', ['csrf_token' => $csrf, 'name' => 'Spammer']);
        $this->assertTrue($this->svc('contactService')->isContact($me, $pest), 'added by exact name');
        $this->web('POST', '/contacts/remove', ['csrf_token' => $csrf, 'ship_id' => (string)$pest]);
        $this->assertFalse($this->svc('contactService')->isContact($me, $pest));

        // Blocking removes the contact, the page lists the block, and the message is not delivered.
        $this->web('POST', '/contacts/block', ['csrf_token' => $csrf, 'ship_id' => (string)$pest]);
        $this->assertPage($this->web('GET', '/contacts'), 'contacts, one block', ['Blocked captains (1 of', 'action="/contacts/unblock"']);
        $this->assertPage($this->web('GET', '/player/' . $pest), 'profile of a blocked player', ['action="/contacts/unblock"', 'You have blocked this captain']);
        $this->assertSame(1, count($this->svc('contactService')->contacts($me)), 'Wingmate is still a contact');
        $sent = $this->svc('messagingService')->send($this->ship($pest), $me, 'Buy my stuff', 'Offer');
        $this->assertTrue($sent['success'], 'the sender is told nothing');
        $this->assertNotContains('Offer', $this->web('GET', '/messages')['body'], 'the blocked message is not in the inbox');
        $this->svc('messagingService')->send($this->ship($pal), $me, 'Hello skipper', 'Greeting');
        $this->assertPage($this->web('GET', '/messages'), 'inbox', ['Greeting']);

        $this->web('POST', '/contacts/unblock', ['csrf_token' => $csrf, 'ship_id' => (string)$pest]);
        $this->assertPage($this->web('GET', '/contacts'), 'contacts, unblocked', ['You have not blocked anyone']);
    }

    /** Issue #274: before the update add_contacts_blocks is applied the pages load, say what is needed and messages still work. */
    public function testContactsPageBeforeTheUpdate(): void
    {
        $root = dirname(__DIR__, 2);
        $me = $this->makePlayer('Waiter', ['sector' => 5]);
        $other = $this->makePlayer('Neighbour2', ['sector' => 6]);
        $this->login($me);
        $this->db()->execute('DROP TABLE player_contacts, player_blocks');
        \BNT\Core\Database::forgetColumns();
        try {
            $this->assertPage($this->web('GET', '/contacts'), 'contacts before the update', ['add_contacts_blocks', 'Admin']);
            $this->assertNotContains('action="/contacts/add"', $this->web('GET', '/contacts')['body'], 'no forms before the update');
            $profile = $this->web('GET', '/player/' . $other);
            $this->assertPage($profile, 'profile before the update', ['Send Message']);
            $this->assertNotContains('id="contact-actions"', $profile['body'], 'no contact buttons');
            $compose = $this->web('GET', '/messages/compose');
            $this->assertPage($compose, 'compose before the update');
            $this->assertNotContains('contacts-list', $compose['body'], 'no contacts picker');
            $r = $this->web('POST', '/contacts/block', ['csrf_token' => $this->csrf('/status'), 'ship_id' => (string)$other]);
            $this->assertSame('/contacts', $r['location']);
            $this->assertPage($this->web('GET', '/contacts'), 'contacts after a refused change', ['add_contacts_blocks']);
            $sent = $this->svc('messagingService')->send($this->ship($other), $me, 'Hello', 'Hi');
            $this->assertTrue($sent['success'], 'player messages still send');
            $this->assertPage($this->web('GET', '/messages'), 'inbox', ['Hi']);
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents($root . '/database/migrations/add_contacts_blocks.sql'));
            \BNT\Core\Database::forgetColumns();
        }
    }

    /** Issue #270: the API token page makes, lists and revokes tokens, behind CSRF and a per-player cap. */
    public function testApiTokenPage(): void
    {
        $me = $this->makePlayer('Tokenist', ['sector' => 5]);
        $other = $this->makePlayer('Neighbour', ['sector' => 6]);
        $theirs = $this->svc('apiAuth')->createNamedToken($other, 'Not yours', 10);
        $theirId = (int)$this->db()->fetchOne('SELECT token_id FROM api_tokens WHERE ship_id = :i', ['i' => $other])['token_id'];
        $this->assertSame('/', $this->web('GET', '/settings/api-tokens')['location'], 'signed-out visitors are sent away');
        $this->login($me);
        $this->assertPage($this->web('GET', '/status'), 'status', ['href="/settings/api-tokens"']);
        $this->assertPage($this->web('GET', '/settings/api-tokens'), 'token page, empty', ['You have no API tokens', 'Make token']);

        $csrf = $this->csrf('/settings/api-tokens');
        $r = $this->web('POST', '/settings/api-tokens', ['name' => 'No csrf']);
        $this->assertSame('/settings/api-tokens', $r['location'], 'a post without the CSRF token is bounced');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM api_tokens WHERE ship_id = :i', ['i' => $me])['n']);

        $made = $this->web('POST', '/settings/api-tokens', ['csrf_token' => $csrf, 'name' => 'My script']);
        $this->assertPage($made, 'token made', ['id="new-token"', 'My script']);
        $this->assertTrue(preg_match('#id="new-token-value"[^>]*>([0-9a-f]{128})<#', $made['body'], $m) === 1, 'the token is shown');
        $token = $m[1];
        $this->assertSame(200, $this->apiMe($token), 'the new token works against the API');
        $row = $this->db()->fetchOne('SELECT * FROM api_tokens WHERE ship_id = :i', ['i' => $me]);
        $this->assertSame(hash('sha256', $token), $row['token_hash'], 'only the hash is stored');

        $list = $this->web('GET', '/settings/api-tokens');
        $this->assertPage($list, 'token page, one token', ['My script', 'Last used']);
        $this->assertNotContains($token, $list['body'], 'the token is never shown again');
        $this->assertNotContains('id="new-token"', $list['body']);

        $gone = $this->web('POST', '/settings/api-tokens/' . $theirId . '/revoke', ['csrf_token' => $csrf]);
        $this->assertSame('/settings/api-tokens', $gone['location']);
        $this->assertSame(200, $this->apiMe($theirs['token']), 'another player\'s token cannot be revoked');

        $this->web('POST', '/settings/api-tokens/' . (int)$row['token_id'] . '/revoke', ['csrf_token' => $csrf]);
        $this->assertSame(401, $this->apiMe($token), 'a revoked token fails against the API');

        $cap = (int)self::$config['api']['max_tokens_per_player'];
        $tokens = [];
        for ($i = 0; $i < $cap; $i++) {
            $tokens[] = $this->svc('apiAuth')->createNamedToken($me, 'T' . $i, $cap)['token'];
        }
        $full = $this->web('GET', '/settings/api-tokens');
        $this->assertPage($full, 'token page at the cap', ['the most tokens allowed']);
        $this->web('POST', '/settings/api-tokens', ['csrf_token' => $csrf, 'name' => 'One too many']);
        $this->assertSame($cap, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM api_tokens WHERE ship_id = :i', ['i' => $me])['n'], 'the cap holds');

        $this->web('POST', '/settings/api-tokens/revoke-all', ['csrf_token' => $csrf]);
        foreach ($tokens as $t) {
            $this->assertSame(401, $this->apiMe($t), 'revoke all signs every token out');
        }
        $this->assertSame(200, $this->apiMe($theirs['token']), 'and leaves other players alone');
    }

    public function testPlayerPagesRenderWithAlignmentInformation(): void
    {
        $me = $this->makePlayer('Skipper', ['sector' => 5]);
        $other = $this->makePlayer('Hostile Pete', ['sector' => 5]);
        $this->db()->execute('UPDATE ships SET alignment = -400 WHERE ship_id = :id', ['id' => $other]);
        $this->svc('alignmentService')->setWanted($other, 'test');
        $npc = $this->svc('npcService')->spawn('guild', ['sector' => 5, 'name' => 'Trader Joe']);
        $this->login($me);

        $main = $this->web('GET', '/main');
        $this->assertPage($main, 'main', ['Alignment:', 'Neutral', 'Hostile Pete', 'Outlaw', 'WANTED', '[Guild] Trader Joe', '[NPC]']);
        $this->assertNotContains('-400', $main['body'], 'other players\' exact alignment is never shown');
        $this->assertPage($this->web('GET', '/scan'), 'scan', ['Hostile Pete', 'Outlaw']);
        $this->assertPage($this->web('GET', '/combat'), 'combat', ['Hostile Pete']);
        $this->assertPage($this->web('GET', '/status'), 'status');
        $this->assertPage($this->web('GET', '/news'), 'news', ['Federation declares ship Wanted', 'Universe Time', 'GSD ']);   // the header's Universe Time (issue #226)
        $this->db()->execute('UPDATE ships SET score = 3000 WHERE ship_id = :id', ['id' => $other]);
        $this->svc('milestoneService')->scan();
        $this->db()->execute('UPDATE ships SET score = 11000 WHERE ship_id = :id', ['id' => $other]);
        $this->svc('milestoneService')->scan();
        $milestones = $this->web('GET', '/news?type=milestones');
        $this->assertPage($milestones, 'milestone news', ['Hostile Pete reaches a score of 10,000', 'aria-current']);
        $this->assertNotContains('Federation declares ship Wanted', $milestones['body']);
        $this->assertPage($this->web('GET', '/player/' . $other), 'profile milestones', ['Milestones', 'Score 10,000']);
        $this->assertPage($this->web('GET', '/alignment'), 'alignment', ['Tier', 'bounty board', 'How tiers work']);
        $rank = $this->web('GET', '/ranking?sort=alignment');
        $this->assertPage($rank, 'ranking', ['Alignment', 'Faction Rankings']);
        $this->assertNotContains('Trader Joe', $rank['body'], 'NPCs are not in the player top 100');
        $this->assertPage($this->web('GET', '/ranking/factions'), 'factions', ['Merchant Guild']);
        $profile = $this->web('GET', '/player/' . $other);
        $this->assertPage($profile, 'profile', ['Hostile Pete', 'Outlaw']);
        $this->assertNotContains('-400', $profile['body']);
        $npcProfile = $this->web('GET', '/player/' . $npc['ship_id']);
        $this->assertPage($npcProfile, 'npc profile', ['NPC', 'Merchant Guild']);
        $this->assertNotContains('LLM', $npcProfile['body'], 'never reveal whether an LLM controls an NPC');
        $own = $this->web('GET', '/player/' . $me);
        $this->assertPage($own, 'own profile', ['Neutral']);
    }

    public function testCombatLogsShowTiersAndWebAttackUsesTheSharedRules(): void
    {
        $me = $this->makePlayer('Skipper', $this->strong(['sector' => 6]));
        $victim = $this->makePlayer('Victim', ['sector' => 6]);
        $this->login($me);
        $r = $this->web('POST', '/combat/attack/ship/' . $victim, ['csrf_token' => $this->csrf('/combat')]);
        $this->assertSame('/combat', $r['location']);
        $combat = $this->web('GET', '/combat');
        $this->assertContains('Target destroyed', $combat['body']);
        $this->assertSame(-350, $this->alignmentOf($me));
        $logs = $this->web('GET', '/logs/made');
        $this->assertPage($logs, 'logs', ['Victim', 'Neutral']);
        // Starbase block through the web UI keeps its message.
        $this->db()->execute('UPDATE ships SET sector = 1 WHERE ship_id = :id', ['id' => $me]);
        $other = $this->makePlayer('Docked', ['sector' => 1]);
        $this->web('POST', '/combat/attack/ship/' . $other, ['csrf_token' => $this->csrf('/bounties')]);
        $this->assertContains('Combat is not allowed in starbase sectors', $this->web('GET', '/combat')['body']);
    }

    public function testPortFinePageAndBountyForm(): void
    {
        $me = $this->makePlayer('Rogue', ['sector' => 1, 'credits' => 500000]);
        $this->db()->execute("UPDATE universe SET port_type = 'ore' WHERE sector_id = 1");
        $this->svc('alignmentService')->apply($me, -400, 'bad');
        $this->svc('alignmentService')->setWanted($me, 'test');
        $this->login($me);
        $port = $this->web('GET', '/port');
        $this->assertPage($port, 'port', ['Federation Office', 'Pay fine']);
        // The port banner has its sector's tint, like the sector scene (issue #198): sector 1 is violet.
        $this->assertContains('class="world-banner sector-scene sector-violet"', $port['body'], 'sector 1 port banner tint');
        $r = $this->web('POST', '/port/fine', ['csrf_token' => $this->csrf('/port')]);
        $this->assertSame('/port', $r['location']);
        $this->assertSame(-99, $this->alignmentOf($me));
        $this->assertSame(null, $this->ship($me)['wanted_until']);
        // Pirates see the refusal banner and no fine button.
        $this->svc('alignmentService')->apply($me, -1500, 'worse');
        $port = $this->web('GET', '/port');
        $this->assertPage($port, 'pirate port', ['Service refused', 'will not accept a fine from a Pirate']);

        $target = $this->makePlayer('Mark', ['sector' => 5]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 90000 WHERE ship_id = :id', ['id' => $me]);
        $this->web('POST', '/alignment/bounty', ['csrf_token' => $this->csrf('/bounties'), 'target' => 'Mark', 'amount' => '25000']);
        $this->assertSame(25000, $this->svc('bountyService')->openTotal($target));
        $this->assertContains('Bounty of 25,000', $this->web('GET', '/alignment')['body']);
        $this->assertSame(65000, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $me])['balance']);
        // The bounty board: anonymous bounties from the board's own form hide the placer.
        $this->web('POST', '/bounties', ['csrf_token' => $this->csrf('/bounties'), 'target' => 'Mark', 'amount' => '10000', 'anonymous' => '1']);
        $this->assertSame(35000, $this->svc('bountyService')->openTotal($target));
        $this->assertSame(54000, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $me])['balance'], '10,000 + 10% fee');
        $board = $this->web('GET', '/bounties');
        $this->assertPage($board, 'bounty board', ['Bounty Board', 'Mark', '35,000', '1 anonymous', 'Bounties you placed', 'Open until']);
    }

    public function testBlackMarketPageAndWebTrade(): void
    {
        $this->db()->execute("UPDATE universe SET is_blackmarket = TRUE, port_type = 'special', port_contraband = 100 WHERE sector_id = 9");
        $me = $this->makePlayer('Dealer', ['sector' => 9, 'hull' => 5, 'credits' => 500000]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/port'), 'black market', ['Black Market: Void Relics', 'costs', 'alignment', 'class="world-banner sector-scene sector-teal"']);
        $this->web('POST', '/port/trade', ['csrf_token' => $this->csrf('/port'), 'commodity' => 'contraband', 'action' => 'buy', 'amount' => '5']);
        $this->assertSame(5, (int)$this->ship($me)['ship_contraband']);
        $this->assertSame(-200, $this->alignmentOf($me));
        $this->assertPage($this->web('GET', '/port'), 'port after trade', ['you carry 5 / 50']);
    }

    public function testEveryAdminPageHasTheSameMenuWithItsOwnPageMarked(): void
    {
        $player = $this->makePlayer('Menu Check', ['sector' => 5]);
        $planet = $this->webPlanet('Menu Planet', 6);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $pages = ['/admin' => '/admin', '/admin/players' => '/admin/players', "/admin/players/$player/edit" => '/admin/players',
            '/admin/teams' => '/admin/teams', '/admin/planets' => '/admin/planets', "/admin/planets/$planet/edit" => '/admin/planets',
            '/admin/universe' => '/admin/universe', '/admin/universe/sector/9' => '/admin/universe',
            '/admin/logs' => '/admin/logs', '/admin/statistics' => '/admin/statistics', '/admin/npcs' => '/admin/npcs',
            '/admin/npcs/global' => '/admin/npcs/global', '/admin/news' => '/admin/news', '/admin/settings' => '/admin/settings',
            '/admin/database' => '/admin/database', '/admin/images' => '/admin/images', '/admin/contact' => '/admin/contact',
            '/admin/missions' => '/admin/missions', '/admin/replays' => '/admin/replays', '/admin/game-list' => '/admin/game-list'];
        $menus = [];
        foreach ($pages as $path => $marked) {
            $page = $this->web('GET', $path);
            $this->assertPage($page, "admin page $path");
            $this->assertSame(1, preg_match('#<nav class="admin-nav" aria-label="Admin menu">(.*?)</nav>#s', $page['body'], $m), "one admin menu on $path");
            preg_match_all('#<a href="([^"]+)"#', $m[1], $links);
            $menus[$path] = $links[1];
            preg_match_all('#<a href="([^"]+)" aria-current="page"#', $m[1], $here);
            $this->assertSame([$marked], $here[1], "only $marked is marked on $path");
        }
        $first = reset($menus);
        $this->assertCount(26, $first, 'every admin page and the way back to the game');
        $this->assertContains('/admin/npcs/global', implode(' ', $first));
        foreach ($menus as $path => $links) {
            $this->assertSame($first, $links, "the menu on $path matches the dashboard's");
        }

        \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', true);
        try {
            $page = $this->web('GET', '/admin/universe');
            $this->assertPage($page, 'Deep Space admin page', ['<nav class="ds-side" aria-label="Admin menu">', '<summary>Server</summary>',
                'href="/admin/universe" class="ds-link ds-here" aria-current="page"', 'href="/admin/logout" class="ds-link"',
                'class="ds-admin-tag">Admin</span>', 'Universe Management']);
            $this->assertNotContains('class="admin-nav"', $page['body'], 'the sidebar replaces the row of links');
            $this->assertNotContains('<summary>Ship</summary>', $page['body'], 'no game menu on admin pages');
            preg_match_all('#href="([^"]+)" class="ds-link ds-here" aria-current="page"#', $this->web('GET', '/admin/npcs/global')['body'], $here);
            $this->assertSame(['/admin/npcs/global'], $here[1], 'NPC Controls alone is marked');
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
        }
    }
    public function testAdminSectorEditorTogglesBlackMarket(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $page = $this->web('GET', '/admin/universe/sector/9');
        $this->assertPage($page, 'sector editor', ['Black Market (Void Relics)', 'Contraband stock']);
        $form = fn(array $extra) => $extra + ['csrf_token' => $this->csrf('/admin/universe/sector/9'), 'sector_name' => 'Nine',
            'port_type' => 'none', 'beacon' => '', 'zone_id' => '1'];
        $this->web('POST', '/admin/universe/sector/9/update', $form(['is_blackmarket' => '1', 'port_contraband' => '75']));
        $row = $this->db()->fetchOne('SELECT is_blackmarket, port_contraband, port_type FROM universe WHERE sector_id = 9');
        $this->assertTrue((bool)$row['is_blackmarket']);
        $this->assertSame(75, (int)$row['port_contraband']);
        $this->assertSame('special', $row['port_type'], 'a port page can open');
        // Stock is capped; unticking clears the market.
        $this->web('POST', '/admin/universe/sector/9/update', $form(['is_blackmarket' => '1', 'port_type' => 'special', 'port_contraband' => '9999']));
        $this->assertSame(200, (int)$this->db()->fetchOne('SELECT port_contraband AS p FROM universe WHERE sector_id = 9')['p']);
        $this->web('POST', '/admin/universe/sector/9/update', $form(['port_type' => 'special']));
        $row = $this->db()->fetchOne('SELECT is_blackmarket, port_contraband FROM universe WHERE sector_id = 9');
        $this->assertFalse((bool)$row['is_blackmarket']);
        $this->assertSame(0, (int)$row['port_contraband']);
        // Not allowed on starbases or in Federation zones.
        $this->web('POST', '/admin/universe/sector/9/update', $form(['is_blackmarket' => '1', 'is_starbase' => '1']));
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT is_blackmarket AS b FROM universe WHERE sector_id = 9')['b']);
        $this->web('POST', '/admin/universe/sector/9/update', $form(['is_blackmarket' => '1', 'zone_id' => '2']));
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT is_blackmarket AS b FROM universe WHERE sector_id = 9')['b']);
    }

    public function testAdminCannotPlaceAPlanetInSectorOne(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $page = $this->web('GET', '/admin/universe/sector/1');
        $this->assertPage($page, 'sector 1 editor', ['Planets cannot be placed in Sector 1']);
        $this->assertNotContains('Create New Planet', $page['body'], 'no create form in sector 1');
        $before = (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planets')['c'];
        $r = $this->web('POST', '/admin/universe/sector/1/planet/create',
            ['csrf_token' => $this->csrf('/admin/universe/sector/9'), 'planet_name' => 'Sneaky']);
        $this->assertSame('/admin/universe/sector/1', $r['location']);
        $this->assertSame($before, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planets')['c'], 'nothing created in sector 1');
        $this->assertContains('Planets cannot be placed in Sector 1', $this->web('GET', '/admin/universe/sector/1')['body']);
        // Other sectors still work.
        $this->assertContains('Create New Planet', $this->web('GET', '/admin/universe/sector/9')['body']);
        $this->web('POST', '/admin/universe/sector/9/planet/create',
            ['csrf_token' => $this->csrf('/admin/universe/sector/9'), 'planet_name' => 'Allowed']);
        $this->assertSame(9, (int)$this->db()->fetchOne("SELECT sector_id FROM planets WHERE planet_name = 'Allowed'")['sector_id']);
    }

    /** The reset link from the newest email in the mail log (the web server writes it after the response is sent). */
    private function emailedResetLink(string $to): ?string
    {
        for ($i = 0; $i < 40; $i++) {
            $log = (string)@file_get_contents(self::$mailLog);
            foreach (array_reverse(explode("\n=====\n", $log)) as $mail) {
                if (str_contains($mail, "To: $to")) {
                    if (preg_match('#(http://127\.0\.0\.1:\d+/reset-password\?token=[A-Za-z0-9_-]{43})#', $mail, $m)) {
                        return $m[1];
                    }
                }
            }
            usleep(100000);
        }
        return null;
    }

    public function testForgottenPasswordWebFlow(): void
    {
        $id = $this->makePlayer('Forgetful', ['sector' => 5]);
        $email = $this->ship($id)['email'];
        $login = $this->web('GET', '/');
        $this->assertPage($login, 'login page', ['Forgot your password?', '/forgot-password']);
        $forgot = $this->web('GET', '/forgot-password');
        $this->assertPage($forgot, 'forgot page', ['Forgot your password?', 'Send reset link']);

        // Unknown and known addresses get the same answer.
        $generic = 'If that email address has an account';
        $r = $this->web('POST', '/forgot-password', ['csrf_token' => $this->csrf('/forgot-password'), 'email' => 'nobody@example.com']);
        $this->assertSame('/', $r['location']);
        $this->assertContains($generic, $this->web('GET', '/')['body']);
        $r = $this->web('POST', '/forgot-password', ['csrf_token' => $this->csrf('/forgot-password'), 'email' => $email]);
        $this->assertSame('/', $r['location']);
        $this->assertContains($generic, $this->web('GET', '/')['body']);
        $bad = $this->web('POST', '/forgot-password', ['csrf_token' => 'forged', 'email' => $email]);
        $this->assertSame('/forgot-password', $bad['location'], 'a forged form is refused');

        $link = $this->emailedResetLink($email);
        $this->assertNotNull($link, 'the email with the link arrived');
        $this->assertNotContains('nobody@example.com', (string)file_get_contents(self::$mailLog), 'nothing was sent to the unknown address');
        $path = substr($link, strpos($link, '/reset-password'));

        $page = $this->web('GET', $path);
        $this->assertPage($page, 'reset page', ['Choose a new password', 'password_confirm']);
        $this->assertNotContains('invalid, already used', $page['body']);
        $mismatch = $this->web('POST', '/reset-password', ['csrf_token' => $this->csrf($path), 'token' => substr($path, strpos($path, 'token=') + 6),
            'password' => 'brand-new-pass-1', 'password_confirm' => 'different-pass-2']);
        $this->assertContains('/reset-password?token=', (string)$mismatch['location'], 'mismatched passwords send you back to the form');
        $token = substr($path, strpos($path, 'token=') + 6);
        $done = $this->web('POST', '/reset-password', ['csrf_token' => $this->csrf($path), 'token' => $token,
            'password' => 'brand-new-pass-1', 'password_confirm' => 'brand-new-pass-1']);
        $this->assertSame('/', $done['location']);
        $this->assertContains('Your password has been changed', $this->web('GET', '/')['body']);

        // The new password logs in, the old one does not, and the link is dead.
        $old = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/', $old['location'], 'old password refused');
        $new = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'brand-new-pass-1']);
        $this->assertSame('/main', $new['location'], 'new password accepted');
        $this->assertContains('invalid, already used', $this->web('GET', $path)['body']);
    }

    public function testAdminCanEditAPlayersShip(): void
    {
        $id = $this->makePlayer('Refit Me', ['sector' => 5, 'hull' => 1]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', "/admin/players/$id/edit"), 'edit page', ['Save Ship', 'Component levels', 'Warp Editor', 'Fuel Scoop']);
        $csrf = $this->csrf("/admin/players/$id/edit");
        $r = $this->web('POST', "/admin/players/$id/ship", ['csrf_token' => $csrf, 'hull' => '7', 'ship_name' => 'Rebuilt', 'sector' => '9',
            'dev_lssd_present' => '1', 'dev_lssd' => '1']);
        $this->assertSame("/admin/players/$id/edit", $r['location']);
        $this->assertPage($this->web('GET', "/admin/players/$id/edit"), 'after saving', ['Ship saved (4 fields changed)', 'Rebuilt']);
        $ship = $this->db()->fetchOne('SELECT hull, sector, dev_lssd FROM ships WHERE ship_id = :i', ['i' => $id]);
        $this->assertSame([7, 9, true], [(int)$ship['hull'], (int)$ship['sector'], (bool)$ship['dev_lssd']]);

        $this->web('POST', "/admin/players/$id/ship", ['csrf_token' => $csrf, 'hull' => '0', 'ship_ore' => '999999']);
        $this->assertContains('Ship not saved. Cargo:', $this->web('GET', "/admin/players/$id/edit")['body']);
        $this->assertSame(7, (int)$this->db()->fetchOne('SELECT hull FROM ships WHERE ship_id = :i', ['i' => $id])['hull']);
    }

    /** Sign in as admin and post to the player or ship form of a player; returns the redirect and the edit page that follows it. */
    private function adminEditPost(int $id, string $form, array $fields, bool $withToken = true): array
    {
        $csrf = $this->csrf("/admin/players/$id/edit");
        $r = $this->web('POST', "/admin/players/$id/" . ($form === 'player' ? 'update' : 'ship'), ($withToken ? ['csrf_token' => $csrf] : []) + $fields);
        $page = $r['location'] !== null && str_starts_with($r['location'], '/admin/players/') ? $this->web('GET', $r['location']) : ['status' => 0, 'body' => ''];
        return [$r, $page];
    }

    private function playerForm(int $id, array $over = []): array
    {
        $s = $this->ship($id);
        return $over + ['character_name' => $s['character_name'], 'email' => $s['email'], 'score' => (string)$s['score'],
            'credits' => (string)$s['credits'], 'turns' => (string)$s['turns']];
    }

    /** Issue #215: both forms leave the checking to the server, so no browser hint can stop a save quietly. */
    public function testEditFormsHaveNoBrowserChecks(): void
    {
        $id = $this->makePlayer('Plain Forms', ['sector' => 5]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $body = $this->web('GET', "/admin/players/$id/edit")['body'];
        preg_match_all('#<form action="/admin/players/\d+/(update|ship)"([^>]*)>#', $body, $m);
        $this->assertSame(['update', 'ship'], $m[1]);
        foreach ($m[2] as $attrs) {
            $this->assertContains('novalidate', $attrs);
        }
        $this->assertNotContains('maxlength=', $body, 'a limit is reported by the server, not by silently cutting the text');
    }

    /** Issue #215: every way the player form can fail names what was not saved and why, saves nothing, and keeps what was typed. */
    public function testPlayerFormRefusalsShowAMessageAndKeepTheInput(): void
    {
        $id = $this->makePlayer('Editable', ['sector' => 5, 'credits' => 1000, 'turns' => 50, 'score' => 7]);
        $other = $this->makePlayer('Taken Name', ['sector' => 5]);
        $otherEmail = $this->ship($other)['email'];
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $cases = [
            'blank credits' => [['credits' => ''], 'Credits: enter a whole number'],
            'text in credits' => [['credits' => 'lots'], 'Credits: enter a whole number'],
            'decimal turns' => [['turns' => '12.5'], 'Turns: enter a whole number'],
            'negative credits' => [['credits' => '-5'], 'Credits: must be between 0 and'],
            'turns over the limit' => [['turns' => '99999999'], 'Turns: must be between 0 and'],
            'score out of range' => [['score' => '99999999999'], 'Score: must be between'],
            'blank name' => [['character_name' => '   '], 'Character name: must be 1 to 50 characters'],
            'long name' => [['character_name' => str_repeat('n', 51)], 'Character name: must be 1 to 50 characters'],
            'bad email' => [['email' => 'not-an-email'], 'Email: not a valid address'],
            'name taken' => [['character_name' => 'taken name'], 'Another player already has that character name or email address'],
            'email taken' => [['email' => $otherEmail], 'Another player already has that character name or email address'],
            'unknown field' => [['credits' => '1000', 'team' => '3'], 'is not one the player form saves'],
        ];
        foreach ($cases as $label => [$over, $expect]) {
            $typed = $over + ['character_name' => 'Typed Name'];
            [$r, $page] = $this->adminEditPost($id, 'player', $this->playerForm($id, $typed));
            $this->assertSame("/admin/players/$id/edit", $r['location'], $label);
            $this->assertPage($page, $label, ['alert alert-error', 'Player not saved. ', $expect, 'Nothing was changed, and what you typed is still in the form']);
            $this->assertContains('value="' . htmlspecialchars($typed['character_name']) . '"', $page['body'], "$label keeps the typed name");
            foreach (['credits', 'turns', 'score', 'email'] as $f) {
                if (isset($over[$f])) {
                    $this->assertContains('value="' . htmlspecialchars($over[$f]) . '"', $page['body'], "$label keeps what was typed in $f");
                }
            }
            $row = $this->db()->fetchOne('SELECT character_name, credits, turns, score FROM ships WHERE ship_id = :i', ['i' => $id]);
            $this->assertSame(['Editable', 1000, 50, 7], [$row['character_name'], (int)$row['credits'], (int)$row['turns'], (int)$row['score']], "$label saves nothing");
            $this->assertNotContains('Typed Name', $this->web('GET', "/admin/players/$id/edit")['body'], "$label: the typed values are shown once");
        }
        // A missing field is reported too, instead of being saved as 0.
        $fields = $this->playerForm($id);
        unset($fields['credits']);
        [, $page] = $this->adminEditPost($id, 'player', $fields);
        $this->assertContains('Credits: enter a whole number', $page['body']);
        $this->assertSame(1000, (int)$this->ship($id)['credits']);
        // Several problems are all listed.
        [, $page] = $this->adminEditPost($id, 'player', $this->playerForm($id, ['credits' => 'x', 'email' => 'bad']));
        $this->assertPage($page, 'several', ['Credits: enter a whole number', 'Email: not a valid address']);
    }

    /** Issue #215: a bad CSRF token no longer goes to the player list with a bare "Invalid request". */
    public function testPlayerAndShipFormsWithAnExpiredFormShowAMessageOnTheEditPage(): void
    {
        $id = $this->makePlayer('Stale Form', ['sector' => 5, 'credits' => 1000]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        foreach (['player' => ['Player', 'character_name', 'Kept Name'], 'ship' => ['Ship', 'ship_name', 'Kept Ship']] as $form => [$what, $field, $typed]) {
            $r = $this->web('POST', "/admin/players/$id/" . ($form === 'player' ? 'update' : 'ship'),
                $this->playerForm($id, [$field => $typed, 'csrf_token' => 'expired']));
            $this->assertSame("/admin/players/$id/edit", $r['location'], $form);
            $page = $this->web('GET', "/admin/players/$id/edit");
            $this->assertPage($page, $form, ["$what not saved. The form could not be verified", 'Reload the page and save again', 'value="' . $typed . '"']);
        }
        // No token at all, and a token that is not text.
        $r = $this->web('POST', "/admin/players/$id/update", $this->playerForm($id));
        $this->assertSame("/admin/players/$id/edit", $r['location']);
        $r = $this->web('POST', "/admin/players/$id/ship", ['csrf_token' => ['x'], 'hull' => '3']);
        $this->assertSame("/admin/players/$id/edit", $r['location']);
        $this->assertPage($this->web('GET', $r['location']), 'array token', ['Ship not saved. The form could not be verified']);
        $this->assertSame(1000, (int)$this->ship($id)['credits']);
    }

    /** Issue #215: a save with nothing different says so instead of reporting a save, and a changed one still saves. */
    public function testPlayerAndShipSavesThatChangeNothingSayUnchanged(): void
    {
        $id = $this->makePlayer('Same As Before', ['sector' => 5, 'credits' => 1000, 'turns' => 50, 'score' => 7]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        [$r, $page] = $this->adminEditPost($id, 'player', $this->playerForm($id));
        $this->assertSame("/admin/players/$id/edit", $r['location']);
        $this->assertPage($page, 'player unchanged', ['alert alert-success', 'Player unchanged']);
        $this->assertNotContains('Player saved', $page['body']);
        [$r, $page] = $this->adminEditPost($id, 'ship', ['ship_name' => (string)($this->ship($id)['ship_name'] ?? ''), 'hull' => (string)$this->ship($id)['hull']]);
        $this->assertSame("/admin/players/$id/edit", $r['location'], 'no #ship anchor, which would hide the message at the top');
        $this->assertPage($page, 'ship unchanged', ['Ship unchanged']);
        $r = $this->adminEditPost($id, 'player', $this->playerForm($id, ['credits' => '2000']))[0];
        $this->assertSame('/admin/players', $r['location']);
        $this->assertSame(2000, (int)$this->ship($id)['credits']);
    }

    /** Issue #215: a player deleted while the form was open, and an admin session that ended, each say so. */
    public function testEditOfAMissingPlayerOrAnEndedSessionShowsAMessage(): void
    {
        $id = $this->makePlayer('Soon Gone', ['sector' => 5]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $csrf = $this->csrf("/admin/players/$id/edit");
        $form = $this->playerForm($id, ['character_name' => 'Late Edit']);
        $this->db()->execute('DELETE FROM ships WHERE ship_id = :i', ['i' => $id]);
        foreach (['update' => 'Player', 'ship' => 'Ship'] as $path => $what) {
            $r = $this->web('POST', "/admin/players/$id/$path", ['csrf_token' => $csrf] + $form);
            $this->assertSame('/admin/players', $r['location'], $path);
            $this->assertPage($this->web('GET', '/admin/players'), "missing $path", ["$what not saved. Player $id no longer exists"]);
        }

        // Without a signed-in admin: the sign-in page says the edit was not saved.
        $id2 = $this->makePlayer('Open Form', ['sector' => 5, 'credits' => 10]);
        $this->web('GET', '/admin/logout');
        $r = $this->web('POST', "/admin/players/$id2/update", $this->playerForm($id2, ['credits' => '99', 'csrf_token' => $csrf]));
        $this->assertSame('/admin/login', $r['location']);
        $this->assertContains('Player not saved. Your admin session has ended', $this->web('GET', '/admin/login')['body']);
        $this->assertSame(10, (int)$this->ship($id2)['credits']);
        $r = $this->web('POST', "/admin/players/$id2/ship", ['csrf_token' => $csrf, 'hull' => '4']);
        $this->assertSame('/admin/login', $r['location']);
        $this->assertContains('Ship not saved. Your admin session has ended', $this->web('GET', '/admin/login')['body']);
        // After signing in again, the typed values are in the form.
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertContains('name="hull"', $this->web('GET', "/admin/players/$id2/edit")['body']);
    }

    /** A planet for the planet editor tests; returns its id. */
    private function webPlanet(string $name, int $sector = 5, ?int $owner = null, array $over = []): int
    {
        $over += ['planet_name' => $name, 'sector_id' => $sector, 'owner' => $owner];
        $cols = array_keys($over);
        $this->db()->execute('INSERT INTO planets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn($c) => ":$c", $cols)) . ')', $over);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    /** The planet form as the edit page posts it, with some values replaced. */
    private function planetForm(int $id, array $over = []): array
    {
        $p = $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :i', ['i' => $id]);
        $form = ['planet_name' => $p['planet_name'], 'owner' => $p['owner'] === null ? '' : (string)$p['owner'], 'sector' => (string)$p['sector_id'],
            'colonists' => (string)$p['colonists'], 'fighters' => (string)$p['fighters'], 'torps' => (string)$p['torps'],
            'base_present' => '1', 'defeated_present' => '1'];
        foreach (['ore', 'organics', 'goods', 'energy', 'credits'] as $c) {
            $form[$c] = (string)$p[$c];
        }
        foreach (['prod_ore', 'prod_organics', 'prod_goods', 'prod_energy', 'prod_fighters', 'prod_torp'] as $c) {
            $form[$c] = rtrim(rtrim(number_format((float)$p[$c], 2, '.', ''), '0'), '.');
        }
        foreach (['base', 'defeated'] as $flag) {
            if (!empty($p[$flag])) {
                $form[$flag] = '1';   // a checkbox sends nothing when unticked
            }
        }
        return $over + $form;
    }

    /** Post the planet form with a fresh token; returns the redirect and the page it leads to. */
    private function planetPost(int $id, array $fields, bool $withToken = true): array
    {
        $csrf = $this->csrf("/admin/planets/$id/edit");
        $r = $this->web('POST', "/admin/planets/$id/update", ($withToken ? ['csrf_token' => $csrf] : []) + $fields);
        $page = $r['location'] !== null && str_starts_with($r['location'], '/admin/planets') ? $this->web('GET', $r['location']) : ['status' => 0, 'body' => ''];
        return [$r, $page];
    }

    /** Issue #216: the Planets list pages through every planet and finds them by name, owner or sector number. */
    public function testAdminPlanetsListSearchesAndPages(): void
    {
        $owner = $this->makePlayer('Landed Gentry', ['sector' => 3]);
        $npc = $this->makePlayer('Corsair Npc', ['sector' => 3, 'is_npc' => true]);
        $a = $this->webPlanet('Alpha Prime', 4, $owner, ['colonists' => 1234567]);
        $b = $this->webPlanet('Beta Rock', 7, null);
        $this->webPlanet('Gamma NPC World', 7, $npc, ['base' => true]);
        $this->web('GET', '/admin/planets');
        $this->assertSame('/admin/login', $this->web('GET', '/admin/planets')['location'], 'sign-in is needed');
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);

        $page = $this->web('GET', '/admin/planets');
        $this->assertPage($page, 'planets list', ['Planet Management', '3 planet(s)', 'Alpha Prime', 'Beta Rock', 'Gamma NPC World', 'Landed Gentry', 'Corsair Npc', '(NPC)',
            'nobody', '1,234,567', "/admin/planets/$a/edit", "/admin/planets/$b/edit", 'name="search"']);
        $this->assertPage($this->web('GET', '/admin/planets?search=alpha'), 'by name', ['1 planet(s) matching "alpha"', 'Alpha Prime']);
        $this->assertNotContains('Beta Rock', $this->web('GET', '/admin/planets?search=alpha')['body']);
        $this->assertPage($this->web('GET', '/admin/planets?search=corsair'), 'by owner', ['Gamma NPC World']);
        $this->assertNotContains('Alpha Prime', $this->web('GET', '/admin/planets?search=corsair')['body']);
        $by = $this->web('GET', '/admin/planets?search=7');
        $this->assertPage($by, 'by sector', ['Beta Rock', 'Gamma NPC World']);
        $this->assertNotContains('Alpha Prime', $by['body'], 'sector 7 only');
        $this->assertPage($this->web('GET', '/admin/planets?search=%25'), 'a percent sign is text', ['0 planet(s)', 'No planets found.']);

        for ($i = 1; $i <= 52; $i++) {
            $this->webPlanet("Filler $i", 9);
        }
        $first = $this->web('GET', '/admin/planets');
        $this->assertPage($first, 'first page', ['55 planet(s)', 'page 1 of 2', 'Next']);
        $this->assertNotContains('Filler 52', $first['body']);
        $this->assertPage($this->web('GET', '/admin/planets?page=2'), 'second page', ['page 2 of 2', 'Filler 52', 'Previous']);
        $this->assertPage($this->web('GET', '/admin/planets?page=99'), 'a page past the end shows the last', ['page 2 of 2']);
        $this->assertPage($this->web('GET', '/admin/planets?search=filler&page=2'), 'search and page', ['52 planet(s) matching "filler"', 'search=filler']);
    }

    /** Issue #216: the sector editor links to the planet editor, which shows the planet and saves a change to it. */
    public function testAdminCanEditAPlanet(): void
    {
        $owner = $this->makePlayer('Planet Holder', ['sector' => 3]);
        $new = $this->makePlayer('Next Holder', ['sector' => 3]);
        $hold = $this->makePlayer('Guild Holdings', ['sector' => 3, 'is_npc' => true]);
        $raid = $this->makePlayer('Smoke Raider', ['sector' => 3, 'is_npc' => true]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype, state) VALUES (:id, 'guild', 'trader', '{\"planet_holder\": true}'::jsonb)", ['id' => $hold]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype) VALUES (:id, 'xenobe', 'raider')", ['id' => $raid]);
        $id = $this->webPlanet('Old Name', 6, $owner, ['colonists' => 100, 'corp' => 2]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);

        $this->assertPage($this->web('GET', '/admin/universe/sector/6'), 'sector editor', ["/admin/planets/$id/edit", 'Old Name']);
        $form = $this->web('GET', "/admin/planets/$id/edit");
        $this->assertPage($form, 'planet editor', ['Edit Planet: Old Name', 'Save Planet', 'name="planet_name" value="Old Name"', 'name="owner"', 'Planet Holder',
            'Next Holder', 'Nobody', 'name="sector" value="6"', 'name="colonists" value="100"', 'name="prod_ore" value="20"', 'name="prod_torp" value="10"',
            'name="base_present"', 'name="defeated_present"', 'name="restless_now_present"', 'Restless now: skip to the 14-day mark', 'Not editable here', 'Team sharing it', 'Derelict', 'novalidate']);
        $this->assertPage($form, 'owner groups', ['<optgroup label="Faction holders">', 'Guild Holdings (Merchant Guild)', '<optgroup label="Players and NPCs">', 'Smoke Raider (NPC, Xenobe Raiders)']);
        $this->assertTrue(strpos($form['body'], 'Faction holders') < strpos($form['body'], 'Players and NPCs') && strpos($form['body'], 'Nobody') < strpos($form['body'], 'Faction holders'), 'Nobody, then the holders, then the rest');
        $this->assertNotContains(' style="', explode('</form>', explode('id="planet"', $form['body'], 2)[1], 2)[0], 'no inline styles in the planet form');
        $this->assertTrue((bool)preg_match('#<option value="' . $owner . '"\s+selected#', $form['body']), 'the current owner is selected');

        [$r, $page] = $this->planetPost($id, $this->planetForm($id, ['planet_name' => 'Renamed', 'owner' => (string)$new, 'colonists' => '5000', 'base' => '1',
            'prod_ore' => '30', 'prod_goods' => '10']));
        $this->assertSame("/admin/planets/$id/edit", $r['location']);
        $this->assertPage($page, 'after saving', ['Planet saved (7 fields changed)', 'Renamed', 'value="5000"']);
        $p = $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :i', ['i' => $id]);
        $this->assertSame(['Renamed', $new, 5000, true, 0, 30.0, 10.0], [$p['planet_name'], (int)$p['owner'], (int)$p['colonists'], (bool)$p['base'], (int)$p['corp'],
            (float)$p['prod_ore'], (float)$p['prod_goods']]);
        $this->assertContains('Planet saved (9 fields changed)', $this->planetPost($id, $this->planetForm($id, ['planet_name' => 'Again', 'owner' => '', 'ore' => '5', 'goods' => '6', 'energy' => '7', 'credits' => '8', 'fighters' => '9', 'torps' => '10', 'sector' => '8']))[1]['body']);

        // Issue #149: the unrest checkbox is on the form (ticked by default) and unticking it saves.
        $form = $this->web('GET', "/admin/planets/$id/edit");
        $this->assertPage($form, 'unrest checkbox', ['name="unrest_enabled_present"', 'Unrest: can declare independence when neglected', 'Restless now: skip to the ', 'Not available for this planet: nobody owns it']);
        $this->assertTrue((bool)preg_match('#name="unrest_enabled" value="1"\s+checked#', $form['body']), 'ticked by default');
        $this->assertContains('Planet saved (1 field changed)', $this->planetPost($id, $this->planetForm($id, ['unrest_enabled_present' => '1']))[1]['body']);
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT unrest_enabled FROM planets WHERE planet_id = :i', ['i' => $id])['unrest_enabled']);
        $this->assertFalse((bool)preg_match('#name="unrest_enabled" value="1"\s+checked#', $this->web('GET', "/admin/planets/$id/edit")['body']), 'unticked after saving');
    }

    /** Issue #216: every way the planet form can fail names what was not saved and why, saves nothing, and keeps what was typed. */
    public function testPlanetFormRefusalsShowAMessageAndKeepTheInput(): void
    {
        $owner = $this->makePlayer('Steady Owner', ['sector' => 3]);
        $id = $this->webPlanet('Steady', 6, $owner, ['colonists' => 100]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $cases = [
            'blank name' => [['planet_name' => '  '], 'Name: must be 1 to 100 characters'],
            'text colonists' => [['colonists' => 'lots'], 'Colonists: enter a whole number'],
            'negative ore' => [['ore' => '-3'], 'Ore: must be between 0 and'],
            'huge fighters' => [['fighters' => '2147483648'], 'Fighters: must be between 0 and'],
            'sector 1' => [['sector' => '1'], 'Sector: planets cannot be placed in sector 1'],
            'no such sector' => [['sector' => '9999'], 'Sector: there is no sector 9999'],
            'no such owner' => [['owner' => '424242'], 'Owner: there is no ship 424242'],
            'production total' => [['prod_ore' => '50'], 'Production: the six shares add up to 130%'],
            'production decimals' => [['prod_ore' => '1.234'], 'Ore production: enter a number from 0 to 100 with at most two decimals'],
            'unknown field' => [['corp' => '3'], 'is not one the planet editor saves'],
        ];
        foreach ($cases as $label => [$over, $expect]) {
            $typed = $over + ['planet_name' => 'Typed Name'];
            [$r, $page] = $this->planetPost($id, $this->planetForm($id, $typed));
            $this->assertSame("/admin/planets/$id/edit", $r['location'], $label);
            $this->assertPage($page, $label, ['alert alert-error', 'Planet not saved. ', $expect, 'Nothing was changed, and what you typed is still in the form']);
            $this->assertContains('value="' . htmlspecialchars($typed['planet_name']) . '"', $page['body'], "$label keeps the typed name");
            foreach (['colonists', 'ore', 'fighters', 'sector', 'prod_ore'] as $f) {
                if (isset($over[$f])) {
                    $this->assertContains('name="' . $f . '" value="' . htmlspecialchars($over[$f]) . '"', $page['body'], "$label keeps what was typed in $f");
                }
            }
            $row = $this->db()->fetchOne('SELECT planet_name, colonists, ore, sector_id, owner FROM planets WHERE planet_id = :i', ['i' => $id]);
            $this->assertSame(['Steady', 100, 0, 6, $owner], [$row['planet_name'], (int)$row['colonists'], (int)$row['ore'], (int)$row['sector_id'], (int)$row['owner']], "$label saves nothing");
            $this->assertNotContains('Typed Name', $this->web('GET', "/admin/planets/$id/edit")['body'], "$label: the typed values are shown once");
        }
        // Several problems are all listed; a bad token is refused on the edit page with what was typed.
        [, $page] = $this->planetPost($id, $this->planetForm($id, ['colonists' => 'x', 'sector' => '9999']));
        $this->assertPage($page, 'several', ['Colonists: enter a whole number', 'Sector: there is no sector 9999']);
        $r = $this->web('POST', "/admin/planets/$id/update", $this->planetForm($id, ['planet_name' => 'Kept Name', 'csrf_token' => 'expired']));
        $this->assertSame("/admin/planets/$id/edit", $r['location']);
        $this->assertPage($this->web('GET', $r['location']), 'expired form', ['Planet not saved. The form could not be verified', 'value="Kept Name"']);
        $r = $this->web('POST', "/admin/planets/$id/update", $this->planetForm($id));
        $this->assertSame("/admin/planets/$id/edit", $r['location'], 'no token at all');
        $this->assertSame('Steady', $this->db()->fetchOne('SELECT planet_name FROM planets WHERE planet_id = :i', ['i' => $id])['planet_name']);
    }

    /** Issue #216: a save with nothing different says so, and a database error is shown on the edit page. */
    public function testPlanetSavesThatChangeNothingSayUnchangedAndDatabaseErrorsAreShown(): void
    {
        $id = $this->webPlanet('Same Planet', 6, null, ['colonists' => 10]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        [$r, $page] = $this->planetPost($id, $this->planetForm($id));
        $this->assertSame("/admin/planets/$id/edit", $r['location']);
        $this->assertPage($page, 'unchanged', ['alert alert-success', 'Planet unchanged']);
        $this->assertNotContains('Planet saved', $page['body']);

        $this->db()->query('CREATE OR REPLACE FUNCTION bnt_test_refuse_planet() RETURNS trigger AS $f$ BEGIN
            IF NEW.planet_name = \'Refused Planet\' THEN RAISE EXCEPTION \'refused by the test trigger\'; END IF; RETURN NEW; END $f$ LANGUAGE plpgsql');
        $this->db()->query('CREATE TRIGGER bnt_test_refuse_planet BEFORE UPDATE ON planets FOR EACH ROW EXECUTE FUNCTION bnt_test_refuse_planet()');
        try {
            [$r, $page] = $this->planetPost($id, $this->planetForm($id, ['planet_name' => 'Refused Planet', 'colonists' => '55']));
            $this->assertSame("/admin/planets/$id/edit", $r['location']);
            $this->assertPage($page, 'db error', ['Planet not saved. The database refused the change', 'value="Refused Planet"', 'value="55"']);
        } finally {
            $this->db()->query('DROP TRIGGER IF EXISTS bnt_test_refuse_planet ON planets');
            $this->db()->query('DROP FUNCTION IF EXISTS bnt_test_refuse_planet()');
        }
        $this->assertSame('Same Planet', $this->db()->fetchOne('SELECT planet_name FROM planets WHERE planet_id = :i', ['i' => $id])['planet_name']);
    }

    /** Issue #216: a planet deleted while the form was open, and an admin session that ended, each say so. */
    public function testEditOfAMissingPlanetOrAnEndedSessionShowsAMessage(): void
    {
        $id = $this->webPlanet('Soon Gone', 6);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $csrf = $this->csrf("/admin/planets/$id/edit");
        $form = $this->planetForm($id, ['planet_name' => 'Late Edit']);
        $this->db()->execute('DELETE FROM planets WHERE planet_id = :i', ['i' => $id]);
        $r = $this->web('POST', "/admin/planets/$id/update", ['csrf_token' => $csrf] + $form);
        $this->assertSame('/admin/planets', $r['location']);
        $this->assertPage($this->web('GET', '/admin/planets'), 'missing planet on save', ["Planet not saved. Planet $id no longer exists"]);
        $r = $this->web('GET', "/admin/planets/$id/edit");
        $this->assertSame('/admin/planets', $r['location']);
        $this->assertPage($this->web('GET', '/admin/planets'), 'missing planet on open', ['Planet not found']);

        // Without a signed-in admin: the sign-in page says the edit was not saved, and the typed values are kept.
        $id2 = $this->webPlanet('Open Form', 6, null, ['colonists' => 10]);
        $this->web('GET', '/admin/logout');
        $r = $this->web('POST', "/admin/planets/$id2/update", $this->planetForm($id2, ['colonists' => '99', 'csrf_token' => $csrf]));
        $this->assertSame('/admin/login', $r['location']);
        $this->assertContains('Planet not saved. Your admin session has ended', $this->web('GET', '/admin/login')['body']);
        $this->assertSame(10, (int)$this->db()->fetchOne('SELECT colonists FROM planets WHERE planet_id = :i', ['i' => $id2])['colonists']);
        $this->assertSame('/admin/login', $this->web('GET', "/admin/planets/$id2/edit")['location']);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertContains('name="colonists" value="99"', $this->web('GET', "/admin/planets/$id2/edit")['body']);
    }

    /** Issue #215: every way the ship form can fail names what was not saved and why, saves nothing, and keeps what was typed. */
    public function testShipFormRefusalsShowAMessageAndKeepTheInput(): void
    {
        $id = $this->makePlayer('Ship Refusals', ['sector' => 5, 'hull' => 2, 'ship_ore' => 10]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $cases = [
            'blank level' => [['hull' => ''], 'Hull level: enter a whole number'],
            'text in cargo' => [['ship_ore' => 'some'], 'Ore: enter a whole number'],
            'decimal' => [['ship_fighters' => '1.5'], 'Fighters: enter a whole number'],
            'level too high' => [['hull' => '9999'], 'Hull level: must be between 0 and'],
            'negative cargo' => [['ship_goods' => '-1'], 'Goods: must be between 0 and'],
            'sector 0' => [['sector' => '0'], 'Sector: must be between 1 and'],
            'no such sector' => [['sector' => '9999'], 'Sector: there is no sector 9999'],
            'long name' => [['ship_name' => str_repeat('s', 51)], 'Ship name: at most 50 characters'],
            'bad type' => [['ship_type' => 'raft'], 'Ship type: choose one of'],
            'device too high' => [['dev_warpedit' => '99999999'], 'must be between 0 and'],
            'cargo does not fit' => [['hull' => '0', 'ship_ore' => '999999'], 'Cargo:'],
            'unknown field' => [['hull' => '2', 'rudder' => '5'], 'is not one the ship editor saves'],
        ];
        foreach ($cases as $label => [$over, $expect]) {
            [$r, $page] = $this->adminEditPost($id, 'ship', $over + ['ship_name' => 'Typed Ship']);
            $this->assertSame("/admin/players/$id/edit", $r['location'], $label);
            $this->assertPage($page, $label, ['alert alert-error', 'Ship not saved. ', $expect, 'Nothing was changed, and what you typed is still in the form']);
            $shown = $over + ['ship_name' => 'Typed Ship'];
            $this->assertContains('value="' . htmlspecialchars($shown['ship_name']) . '"', $page['body'], "$label keeps the typed ship name");
            foreach (['hull', 'ship_ore', 'ship_fighters', 'ship_goods', 'sector', 'dev_warpedit'] as $f) {
                if (isset($over[$f])) {
                    $this->assertContains('name="' . $f . '" value="' . htmlspecialchars($over[$f]) . '"', $page['body'], "$label keeps what was typed in $f");
                }
            }
            $ship = $this->ship($id);
            $this->assertSame([2, 10, 5], [(int)$ship['hull'], (int)$ship['ship_ore'], (int)$ship['sector']], "$label saves nothing");
            $this->assertNotContains('Typed Ship', $this->web('GET', "/admin/players/$id/edit")['body'], "$label: the typed values are shown once");
        }
        // A typed ship type and an unticked device are kept too.
        [, $page] = $this->adminEditPost($id, 'ship', ['ship_type' => 'merchant', 'hull' => 'x', 'dev_lssd_present' => '1']);
        $this->assertPage($page, 'type kept', ['Hull level: enter a whole number']);
        $this->assertTrue((bool)preg_match('#<option value="merchant"\s+selected#', $page['body']), 'the typed ship type is selected again');
    }

    /** Issue #215: a database error while saving is shown on the edit page instead of an error page. */
    public function testADatabaseErrorWhileSavingIsShownOnTheEditPage(): void
    {
        $id = $this->makePlayer('Db Refuses', ['sector' => 5, 'credits' => 10]);
        $this->db()->query('CREATE OR REPLACE FUNCTION bnt_test_refuse() RETURNS trigger AS $f$ BEGIN
            IF NEW.character_name = \'Refused Name\' OR NEW.ship_name = \'Refused Ship\' THEN RAISE EXCEPTION \'refused by the test trigger\'; END IF; RETURN NEW; END $f$ LANGUAGE plpgsql');
        $this->db()->query('CREATE TRIGGER bnt_test_refuse BEFORE UPDATE ON ships FOR EACH ROW EXECUTE FUNCTION bnt_test_refuse()');
        try {
            $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
            [$r, $page] = $this->adminEditPost($id, 'player', $this->playerForm($id, ['character_name' => 'Refused Name', 'credits' => '55']));
            $this->assertSame("/admin/players/$id/edit", $r['location']);
            $this->assertPage($page, 'player db error', ['Player not saved. The database refused the change', 'value="Refused Name"', 'value="55"']);
            [$r, $page] = $this->adminEditPost($id, 'ship', ['ship_name' => 'Refused Ship', 'hull' => '3']);
            $this->assertPage($page, 'ship db error', ['Ship not saved. The database refused the change', 'value="Refused Ship"']);
        } finally {
            $this->db()->query('DROP TRIGGER IF EXISTS bnt_test_refuse ON ships');
            $this->db()->query('DROP FUNCTION IF EXISTS bnt_test_refuse()');
        }
        $this->assertSame(10, (int)$this->ship($id)['credits']);
    }

    public function testAdminCanIssueAResetLink(): void
    {
        $id = $this->makePlayer('Locked Out', ['sector' => 5]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', "/admin/players/$id/edit"), 'edit page', ['Create reset link']);
        $this->assertPage($this->web('GET', '/admin'), 'dashboard', ['Latest release:', 'Check now', \BNT\Version::CURRENT]);
        $r = $this->web('POST', "/admin/players/$id/reset-link", ['csrf_token' => $this->csrf("/admin/players/$id/edit")]);
        $this->assertSame("/admin/players/$id/edit", $r['location']);
        $page = $this->web('GET', "/admin/players/$id/edit");
        $this->assertPage($page, 'edit page with link', ['reset-password?token=']);
        $this->assertNotContains('reset-password?token=', $this->web('GET', "/admin/players/$id/edit")['body'], 'the link is shown once');
        $this->assertSame('admin', $this->db()->fetchOne('SELECT created_by FROM password_resets WHERE ship_id = :i', ['i' => $id])['created_by']);
    }

    public function testAdminPlayersLeavesOutNpcs(): void
    {
        $this->makePlayer('Listed Human', ['sector' => 5]);
        $this->makePlayer('Hidden Robot', ['sector' => 5, 'is_npc' => 'true']);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $page = $this->web('GET', '/admin/players');
        $this->assertPage($page, 'players page', ['Listed Human', 'NPCs are listed under']);
        $this->assertNotContains('Hidden Robot', $page['body'], 'NPCs are not in the players list');
        $this->assertNotContains('Hidden Robot', $this->web('GET', '/admin/players?search=Robot')['body'], 'nor in a search');
        $this->assertNotContains('Hidden Robot', $this->web('GET', '/admin')['body'], 'nor in recent activity');
    }

    private function apiJson(string $path, array $body): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_TIMEOUT => 30]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true) ?: []];
    }

    public function testForgottenPasswordApi(): void
    {
        $id = $this->makePlayer('Mobile', ['sector' => 5]);
        $email = $this->ship($id)['email'];
        $known = $this->apiJson('/api/v1/auth/forgot-password', ['email' => $email]);
        $unknown = $this->apiJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com']);
        $this->assertSame(200, $known['status']);
        $this->assertSame($known['json'], $unknown['json'], 'identical answers for known and unknown addresses');
        $this->assertSame(422, $this->apiJson('/api/v1/auth/forgot-password', ['email' => 'nonsense'])['status']);
        $link = $this->emailedResetLink($email);
        $this->assertNotNull($link);
        $token = substr($link, strpos($link, 'token=') + 6);
        $weak = $this->apiJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'short']);
        $this->assertSame(422, $weak['status']);
        $ok = $this->apiJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'api-new-password-1']);
        $this->assertSame(200, $ok['status'], json_encode($ok['json']));
        $login = $this->apiJson('/api/v1/auth/login', ['email' => $email, 'password' => 'api-new-password-1']);
        $this->assertSame(200, $login['status'], 'the app can log in with the new password');
        $this->assertSame(400, $this->apiJson('/api/v1/auth/reset-password', ['token' => $token, 'password' => 'api-new-password-2'])['status'], 'one use only');
    }

    public function testEveryPageLinksToTheSourceCode(): void
    {
        // AGPL-3.0 section 13: players of a network server must be offered the source.
        $link = 'href="https://github.com/Dragonsys/bnt-enhanced" rel="noopener"';
        $this->assertPage($this->web('GET', '/'), 'login page', [$link, 'Source code</a> (AGPL-3.0)',
            \BNT\Version::display(), 'A Modernized &amp; Enhanced Edition']);
        $front = $this->web('GET', '/')['body'];
        $this->assertNotContains(\BNT\Version::display() . '</a>', $front, 'the version text is not a link');
        $this->assertSame(1, substr_count($front, $link), 'one source link, at "Source code"');
        $this->login($this->makePlayer('Reader'));
        $this->assertPage($this->web('GET', '/main'), 'main page', [$link]);
        $this->assertContains($link, $this->web('GET', '/admin/login')['body'], 'admin login (its "Security Notice:" text rules out assertPage)');
        $this->assertContains('GNU AFFERO GENERAL PUBLIC LICENSE', (string)file_get_contents(dirname(__DIR__, 2) . '/LICENSE'));
    }

    public function testHelpAndRankingsAreOpenToVisitors(): void
    {
        $this->makePlayer('Public Pilot');
        $help = $this->web('GET', '/help');
        $this->assertPage($help, 'guest help', ['Player Guide', 'id="getting-started"', 'href="#combat"', 'Front page']);
        $this->assertContains('href="/help"', $this->web('GET', '/')['body'], 'the front page links to the guide');
        $this->assertContains('href="/round"', $this->web('GET', '/')['body'], 'and to the round and its rules');

        $rank = $this->web('GET', '/ranking');
        $this->assertPage($rank, 'guest rankings', ['Public Pilot', 'Sign in or sign up', 'Front page']);
        $this->assertNotContains('/player/search', $rank['body'], 'guests get no player search');
        $this->assertNotContains('Your Rank', $rank['body']);
        $this->assertPage($this->web('GET', '/ranking/teams'), 'guest team rankings', ['Front page']);
        $this->assertPage($this->web('GET', '/ranking/factions'), 'guest faction rankings', ['Front page']);

        $this->login($this->makePlayer('Signed Pilot'));
        $mine = $this->web('GET', '/ranking');
        $this->assertPage($mine, 'player rankings', ['Your Rank', '/player/search', 'rgba(52, 152, 219, 0.2)']);
        $this->assertNotContains('Sign in or sign up', $mine['body']);
        $this->assertPage($this->web('GET', '/help'), 'player help', ['Back to Main', 'href="/help"']);
    }

    /** Issue #263: one search box in the menu finds players, planets, sectors and the captain's own messages. */
    public function testTheMenuSearchBoxFindsPlayersPlanetsSectorsAndMessages(): void
    {
        $this->assertSame('/', $this->web('GET', '/player/search?q=nova')['location'], 'guests are sent to the front page');

        $me = $this->makePlayer('Nova Searcher', ['sector' => 5]);
        $friend = $this->makePlayer('Nova Friend', ['sector' => 6]);
        $other = $this->makePlayer('Quiet Stranger', ['sector' => 7]);
        $this->webPlanet('Nova Colony', 4, $me);
        $this->webPlanet('Nova Secret', 9, $other);
        $this->db()->execute("UPDATE universe SET sector_name = 'Nova Reach' WHERE sector_id = 8");
        $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m)', ['f' => $friend, 't' => $me, 's' => 'Nova convoy', 'm' => 'Hello']);
        $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m)', ['f' => $other, 't' => $friend, 's' => 'Nova plans', 'm' => 'Private']);
        $this->login($me);

        $main = $this->web('GET', '/main');
        $this->assertPage($main, 'main page', ['action="/player/search"', 'name="q"', 'role="search"', 'aria-label="Search players, planets, sectors and messages"']);

        $found = $this->web('GET', '/player/search?q=nova');
        $this->assertPage($found, 'search results', ['id="search-players"', 'id="search-planets"', 'id="search-sectors"', 'id="search-messages"',
            'Nova Friend', 'Nova Colony', 'Nova Reach', 'Nova convoy', '/messages/view/', '/planet/manage/', '/galaxy?sector=8', 'value="nova"']);
        $this->assertNotContains('Nova Secret', $found['body'], 'another player\'s planet never appears');
        $this->assertNotContains('Nova plans', $found['body'], 'another pair\'s message never appears');

        $this->assertPage($this->web('GET', '/player/search?q=7'), 'sector by number', ['id="search-sectors"', '/galaxy?sector=7']);
        $this->assertPage($this->web('GET', '/player/search?q=x'), 'too short', ['at least 2 characters']);
        $this->assertPage($this->web('GET', '/player/search'), 'empty search', ['Enter a player, planet, sector or message']);
        $this->assertPage($this->web('GET', '/player/search?q=zzzz'), 'nothing found', ['Nothing found matching']);
        $this->assertPage($this->web('GET', '/player/search?q[]=nova'), 'an array as the query is no query', ['Enter a player, planet, sector or message']);
        $xss = $this->web('GET', '/player/search?q=' . urlencode('<script>alert(1)</script>'));
        $this->assertPage($xss, 'markup in the query', ['&lt;script&gt;']);
        $this->assertNotContains('<script>alert(1)</script>', $xss['body'], 'the query is escaped');
    }

    public function testTheMessagesLinkStandsOutWhileMessagesAreUnread(): void
    {
        $me = $this->makePlayer('Reader', ['sector' => 5]);
        $friend = $this->makePlayer('Writer', ['sector' => 5]);
        $this->login($me);
        $this->assertNotContains('nav-unread"', $this->web('GET', '/main')['body'], 'no highlight with an empty inbox');

        foreach (['One', 'Two'] as $subject) {
            $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m)',
                ['f' => $friend, 't' => $me, 's' => $subject, 'm' => 'Hello']);
        }
        $page = $this->web('GET', '/main')['body'];
        $this->assertContains('class="nav-unread" aria-label="Messages, 2 unread"', $page);
        $this->assertContains('<span class="nav-badge" aria-hidden="true">2</span>', $page);

        // Opening one counts on the same page: the badge drops to 1, then disappears once both are read.
        $ids = array_column($this->db()->fetchAll('SELECT message_id FROM messages WHERE to_id = :t ORDER BY message_id', ['t' => $me]), 'message_id');
        $this->assertContains('aria-label="Messages, 1 unread"', $this->web('GET', "/messages/view/{$ids[0]}")['body']);
        $this->web('GET', "/messages/view/{$ids[1]}");
        $this->assertNotContains('nav-unread"', $this->web('GET', '/main')['body']);
    }

    public function testTheDeepSpaceStyleIsTheAdminsChoiceForTheWholeGame(): void
    {
        $me = $this->makePlayer('Stylist', ['sector' => 5]);
        $friend = $this->makePlayer('Pen Pal', ['sector' => 5]);
        $this->login($me);
        $classic = $this->web('GET', '/main');
        $this->assertPage($classic, 'classic style', ['<div class="nav">', '<div class="content">']);
        $this->assertNotContains('deep-space.css', $classic['body'], 'the classic style is the default');

        \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', true);
        try {
            $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m)',
                ['f' => $friend, 't' => $me, 's' => 'Hi', 'm' => 'Hello']);
            $page = $this->web('GET', '/planets');
            $this->assertPage($page, 'Deep Space style', ['/assets/css/deep-space.css', '<body class="ds">', 'class="ds-side"',
                '<summary>Ship</summary>', 'Sector 5', 'aria-label="Messages, 1 unread"', '<span class="ds-badge" aria-hidden="true">1</span>']);
            $this->assertContains('href="/planets" class="ds-link ds-here" aria-current="page"', $page['body'], 'the current page is marked');
            if (is_file(dirname(__DIR__, 2) . '/public/assets/art/background.webp')) {
                $this->assertSame(1, preg_match('#--ds-bg: url\(\'/assets/art/background\.webp\?v=\d+\'\)#', $page['body']), 'the Deep Space background, versioned');
            } else {
                $this->assertNotContains('--ds-bg', $page['body'], 'without background.webp the nebula shows');
            }
            $this->assertNotContains('href="/main" class="ds-link ds-here"', $page['body']);
            $this->assertNotContains('<div class="nav">', $page['body'], 'no classic menu row');
            $this->assertSame(1, substr_count($page['body'], 'class="ds-main content"'), 'the page content is shown once');

            $this->web('GET', '/logout');
            $this->assertPage($this->web('GET', '/'), 'Deep Space sign-in page', ['<body class="ds">', 'New Player Registration']);
            $this->assertNotContains('class="ds-side"', $this->web('GET', '/')['body'], 'no game menu before signing in');
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
        }
    }
    public function testPagesFillTheWindowUnlessTheAdminCapsTheWidth(): void
    {
        $this->login($this->makePlayer('Wide Screen', ['sector' => 5]));
        $full = $this->web('GET', '/main');
        $this->assertPage($full, 'full width', ['max-width: var(--page-max, none)']);
        $this->assertSame(1, preg_match('#href="/assets/css/space\.css\?v=\d+"#', $full['body']), 'the stylesheet link carries its version');
        $this->assertNotContains('--page-max:', $full['body'], 'no cap by default');

        try {
            \BNT\Services\GameSettings::set($this->db(), 'ui.max_width', 1200);
            $this->assertPage($this->web('GET', '/main'), 'capped width', [':root { --page-max: 1200px; }']);
            \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', true);
            $this->assertPage($this->web('GET', '/ranking'), 'capped Deep Space', [':root { --page-max: 1200px; }', '<body class="ds">']);
            \BNT\Services\GameSettings::set($this->db(), 'ui.max_width', 300);
            $this->assertContains(':root { --page-max: 800px; }', $this->web('GET', '/main')['body'], 'too narrow a cap is raised to 800');
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ui.max_width');
            \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
        }
    }
    public function testAStarbaseWithoutATradePortSellsEquipmentDevicesAndColonists(): void
    {
        // Sector 1's starbase has no trade port (port_type 'none'); these forms used to answer "No port in this sector".
        $this->db()->execute("UPDATE universe SET port_type = 'none', is_starbase = TRUE, port_colonists = 500 WHERE sector_id = 1");
        $me = $this->makePlayer('Starbase Shopper', ['sector' => 1, 'credits' => 50000000,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $this->login($me);
        // Issue #176: the sector page (before docking) and the starbase's port show the starbase picture, not the station.
        $main = $this->web('GET', '/main')['body'];
        $this->assertSame(1, preg_match('#class="scene-station" src="/assets/art/station-base\.webp\?v=\d+"#', $main), 'a starbase sector shows the starbase picture');
        $this->assertNotContains('station-orbital.webp', $main, 'not the trading station');
        $port = $this->web('GET', '/port');
        $this->assertSame(1, preg_match('#src="/assets/art/station-base\.webp\?v=\d+" alt="Orbital starbase"#', $port['body']), 'the starbase port shows the starbase too');
        $this->assertPage($port, 'starbase port', ['/port/purchase', '/port/purchase-device', '/port/colonists']);
        $before = $this->ship($me);

        $r = $this->web('POST', '/port/purchase', ['csrf_token' => $this->csrf('/port'), 'item' => 'fighters', 'amount' => '5']);
        $this->assertSame('/port', $r['location'], 'equipment: back to the port, not to the sector screen');
        $r = $this->web('POST', '/port/purchase-device', ['csrf_token' => $this->csrf('/port'), 'device' => 'emergency_warp']);
        $this->assertSame('/port', $r['location'], 'device: back to the port');
        $r = $this->web('POST', '/port/colonists', ['csrf_token' => $this->csrf('/port'), 'action' => 'load', 'amount' => '10']);
        $this->assertSame('/port', $r['location'], 'colonists: back to the port');

        $after = $this->ship($me);
        $this->assertSame((int)$before['ship_fighters'] + 5, (int)$after['ship_fighters'], 'fighters bought');
        $this->assertSame((int)$before['dev_emerwarp'] + 1, (int)$after['dev_emerwarp'], 'emergency warp bought');
        $this->assertSame((int)$before['ship_colonists'] + 10, (int)$after['ship_colonists'], 'colonists loaded');
        $this->assertTrue((int)$after['credits'] < (int)$before['credits'], 'paid for them');
        $this->assertNotContains('No port in this sector', $this->web('GET', '/port')['body']);
    }

    public function testFullHoldsAndFullRacksCannotBeFilledFurther(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'ore', is_starbase = TRUE, port_colonists = 500 WHERE sector_id = 1");
        $holds = \BNT\Models\ShipCapacity::holds(0, 'balanced');
        $me = $this->makePlayer('Packed', ['sector' => 1, 'credits' => 50000000, 'hull' => 0, 'computer' => 0,
            'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => $holds, 'ship_colonists' => 0,
            'ship_fighters' => \BNT\Models\ShipCapacity::fighters(0) - 3]);
        $this->login($me);
        $page = $this->web('GET', '/port')['body'];
        $this->assertContains('disabled title="Your cargo holds are full"', $page, 'Buy and Load are greyed out');
        $this->assertContains('of ' . number_format(\BNT\Models\ShipCapacity::fighters(0)), $page, 'fighter capacity shown');

        $csrf = $this->csrf('/port');
        $this->web('POST', '/port/purchase', ['csrf_token' => $csrf, 'item' => 'fighters', 'amount' => '5']);
        $this->assertContains('room for only 3 more fighters', $this->web('GET', '/port')['body']);
        $this->web('POST', '/port/purchase', ['csrf_token' => $csrf, 'item' => 'fighters', 'amount' => '3']);
        $this->assertSame(\BNT\Models\ShipCapacity::fighters(0), (int)$this->ship($me)['ship_fighters'], 'filled to capacity');
        $this->assertContains('disabled title="Your ship carries all the fighters it can hold"', $this->web('GET', '/port')['body']);
    }

    /** Issue #279: the trade table reads from the player's side (Selling / Buying, "costs" / "pays"), not the port's. */
    public function testPortTradeTableIsReadFromThePlayersSide(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'energy' WHERE sector_id = 1");
        $me = $this->makePlayer('Table Reader', ['sector' => 1, 'credits' => 500000, 'hull' => 5,
            'ship_ore' => 0, 'ship_organics' => 7, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $this->login($me);
        $body = $this->web('GET', '/port')['body'];
        $flat = trim((string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $body))));

        foreach (['Commodity', 'Port Status', 'Price', 'Port stock', 'In your holds', 'Trade'] as $heading) {
            $this->assertContains('<th scope="col">' . $heading . '</th>', $body, "column header $heading");
        }
        foreach (['Buy Price', 'Sell Price', 'Your Stock</th>', 'Port Stock</th>'] as $old) {
            $this->assertNotContains($old, $body, "old column $old is gone");
        }
        $this->assertContains('Energy port:', $flat, 'the port-type line');
        $this->assertContains('selling energy; buying ore, organics and goods.', $flat, 'what the port sells and buys');
        $this->assertNotContains('Port Type:', $body, 'the old notice is gone');
        $this->assertSame(1, substr_count($flat, 'Energy port'), 'the port type is shown once');

        $row = static function (string $html, string $commodity): string {
            preg_match('#<tr>\s*<th scope="row"[^>]*>' . $commodity . '</th>(.*?)</tr>#s', $html, $m);
            return trim((string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $m[1] ?? ''))));
        };
        $this->assertSame(1, preg_match('/^Selling costs [\d,]+ cr each /', $row($body, 'energy')), 'energy: ' . $row($body, 'energy'));
        $this->assertSame(1, preg_match('/^Buying pays [\d,]+ cr each /', $row($body, 'ore')), 'ore: ' . $row($body, 'ore'));
        $this->assertContains('You have no ore to sell', $row($body, 'ore'), 'nothing aboard: a note, not a form');
        $this->assertContains('aria-label="Units of energy to buy"', $body, 'the port sells energy: a Buy form');
        $this->assertNotContains('aria-label="Units of ore to sell"', $body, 'no Sell form for ore with empty holds');
        $this->assertNotContains('aria-label="Units of energy to sell"', $body, 'the port does not buy energy');
        $this->assertNotContains('aria-label="Units of ore to buy"', $body, 'the port does not sell ore');

        // With some aboard, the Sell form appears with the same field names as before.
        $this->assertContains('aria-label="Units of organics to sell"', $body, 'organics are aboard: a Sell form');
        $this->assertNotContains('You have no organics to sell', $body);
        $this->assertSame(1, preg_match('#name="action" value="sell">\s*<input type="hidden" name="commodity" value="organics">\s*<input aria-label="Units of organics to sell" type="number" name="amount" min="1" max="7" value="7"#', $body), 'sell form fields unchanged');

        // The hints are worded from the player's side.
        $this->assertContains("Buying here costs more when the port's stock is low", $flat);
        $this->assertContains("Selling here pays less when the port's stock is high", $flat);
        $this->assertNotContains('Port sells expensive', $body);
    }

    public function testSuperPortAndSpecialPortLinesAndRows(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'super' WHERE sector_id = 1");
        $me = $this->makePlayer('Super Reader', ['sector' => 1, 'credits' => 500000, 'hull' => 5,
            'ship_ore' => 3, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $this->login($me);
        $body = $this->web('GET', '/port')['body'];
        $flat = (string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $body)));
        $this->assertContains('Super port: selling ore, organics, goods and energy; buying nothing.', $flat);
        $this->assertNotContains('to sell</span>', $body, 'a Super-Port buys nothing, so no sell notes or forms');
        $this->assertNotContains('value="sell"', $body);

        $this->db()->execute("UPDATE universe SET port_type = 'special' WHERE sector_id = 1");
        $body = $this->web('GET', '/port')['body'];
        $flat = (string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $body)));
        $this->assertContains('Special port: nothing is bought or sold here.', $flat);
        $this->assertContains('Not traded here', $body);
    }

    /** Issue #281: the port type is said once, on every kind of port page. */
    public function testPortTypeIsShownOnceOnEveryKindOfPortPage(): void
    {
        $me = $this->makePlayer('Once Reader', ['sector' => 1, 'credits' => 500000, 'hull' => 5]);
        $this->login($me);
        $flatOf = static fn (string $body): string => trim((string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $body))));

        // Ordinary, Super and special ports.
        foreach (['ore' => 'Ore port:', 'super' => 'Super port:', 'special' => 'Special port:'] as $type => $line) {
            $this->db()->execute("UPDATE universe SET port_type = '$type' WHERE sector_id = 1");
            $body = $this->web('GET', '/port')['body'];
            $this->assertNotContains('Port Type:', $body, "$type port: no old notice");
            $this->assertSame(1, substr_count($flatOf($body), $line), "$type port: the type line appears once");
            $this->assertSame(1, preg_match_all('/\b(ore|super|special) port\b/i', $flatOf($body)), "$type port: no other mention of the type");
        }

        // Starbase with a trade port: the type once, and the safe-zone words still there.
        $this->db()->execute("UPDATE universe SET port_type = 'goods', is_starbase = TRUE WHERE sector_id = 1");
        $body = $this->web('GET', '/port')['body'];
        $flat = $flatOf($body);
        $this->assertNotContains('Port Type:', $body);
        $this->assertSame(1, substr_count($flat, 'Goods port:'), 'starbase with a port: the type once');
        $this->assertContains('ORBITAL STARBASE', $body);
        $this->assertContains('Starbase Services', $flat);
        $this->assertContains('Combat is prohibited', $flat, 'the safe-zone information is kept');

        // Starbase without a trade port.
        $this->db()->execute("UPDATE universe SET port_type = 'none', is_starbase = TRUE WHERE sector_id = 1");
        $body = $this->web('GET', '/port')['body'];
        $flat = $flatOf($body);
        $this->assertNotContains('Port Type:', $body);
        $this->assertNotContains('None port', $flat, 'no "None port" wording');
        $this->assertSame(1, substr_count($flat, 'No trade port: nothing is bought or sold here.'), 'starbase without a port: one line');
        $this->assertContains('Combat is prohibited', $flat);

        // Black-market sector (a special port).
        $this->db()->execute("UPDATE universe SET is_starbase = FALSE, is_blackmarket = TRUE, port_type = 'special', port_contraband = 100 WHERE sector_id = 1");
        $body = $this->web('GET', '/port')['body'];
        $flat = $flatOf($body);
        $this->assertNotContains('Port Type:', $body);
        $this->assertSame(1, substr_count($flat, 'Special port:'), 'black market: the type once');
        $this->assertContains('Black Market:', $body);
    }

    /** Issue #282: Known Ports uses the port page's wording (Selling / Buying, "costs" / "pays"). */
    public function testKnownPortsUsesSellingAndBuyingWording(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'energy' WHERE sector_id = 1");
        $this->db()->execute("UPDATE universe SET port_type = 'ore' WHERE sector_id = 2");
        $me = $this->makePlayer('Known Reader', ['sector' => 1, 'credits' => 500000, 'hull' => 5]);
        $this->login($me);
        $this->web('GET', '/port');                                                   // docking saves the prices seen
        $this->svc('tradeService')->snapshotPort($this->ship($me), 2);               // and a port elsewhere, seen earlier
        $this->db()->execute("UPDATE ship_known_ports SET priced_at = now() - interval '14 minutes' WHERE ship_id = :id AND sector_id = 2", ['id' => $me]);
        $body = $this->web('GET', '/known-ports')['body'];
        $flat = trim((string)preg_replace('/\s+/', ' ', strip_tags(str_replace('>', '> ', $body))));

        $this->assertContains('Selling', $body);
        $this->assertContains('Buying', $body);
        $this->assertSame(1, preg_match('/Selling costs [\d,]+ cr each stock [\d,]+/', $flat), 'a selling cell: ' . $flat);
        $this->assertSame(1, preg_match('/Buying pays [\d,]+ cr each/', $flat), 'a buying cell');
        $this->assertContains('title="The port is selling: you can buy it here"', $body);
        $this->assertContains('title="The port is buying: you can sell it here"', $body);
        foreach (['The port sells: you pay', 'The port buys: you receive'] as $old) {
            $this->assertNotContains($old, $body, "old tooltip $old is gone");
        }
        $this->assertSame(0, preg_match('/\b(sells|buys) [\d,]+/', $flat), 'no "sells N" / "buys N" in the port\'s own words');
        $this->assertContains('14m ago', $flat, 'the price age is kept');
        $this->assertContains('You are here', $flat, 'the live row is kept');
    }

    public function testUpgradesAreBoughtAndSoldOnlyAtAStarbase(): void
    {
        // Like the API: the Upgrades page used to sell levels anywhere.
        $this->db()->execute('UPDATE universe SET is_starbase = TRUE WHERE sector_id = 1');
        $this->db()->execute('UPDATE universe SET is_starbase = FALSE WHERE sector_id = 5');
        $me = $this->makePlayer('Refitter', ['sector' => 5, 'credits' => 50000000, 'engines' => 3]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/upgrades'), 'upgrades away from a starbase', ['Upgrades are bought and sold at a starbase']);
        $this->web('POST', '/upgrades/upgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'hull']);
        $this->web('POST', '/upgrades/downgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'engines']);
        $ship = $this->ship($me);
        $this->assertSame(0, (int)$ship['hull'], 'no upgrade away from a starbase');
        $this->assertSame(3, (int)$ship['engines'], 'no downgrade away from a starbase');

        $this->db()->execute('UPDATE ships SET sector = 1 WHERE ship_id = :id', ['id' => $me]);
        $page = $this->web('GET', '/upgrades');
        $this->assertNotContains('Upgrades are bought and sold at a starbase', $page['body']);
        $this->web('POST', '/upgrades/upgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'hull']);
        $this->web('POST', '/upgrades/downgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'engines']);
        $ship = $this->ship($me);
        $this->assertSame(1, (int)$ship['hull'], 'upgraded at the starbase');
        $this->assertSame(2, (int)$ship['engines'], 'sold back at the starbase');
        // Several levels in one order, like a commodity amount.
        $this->assertPage($this->web('GET', '/upgrades'), 'upgrades with level boxes', ['name="levels"', 'Levels of Hull to buy', 'You Can Afford', 'class="upgrade-order"', 'class="upgrade-down"']);
        $this->web('POST', '/upgrades/upgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'hull', 'levels' => '4']);
        $this->web('POST', '/upgrades/downgrade', ['csrf_token' => $this->csrf('/upgrades'), 'component' => 'engines', 'levels' => '2']);
        $ship = $this->ship($me);
        $this->assertSame([5, 0], [(int)$ship['hull'], (int)$ship['engines']], '4 hull levels bought, 2 engine levels sold');
        $this->assertSame(1, (int)$ship['skill_points'], 'reaching hull 5 earns a skill point');
    }

    public function testRefitChangesShipTypeAtAStarbase(): void
    {
        $this->db()->execute('UPDATE universe SET is_starbase = TRUE WHERE sector_id = 1');
        $me = $this->makePlayer('Shipwright', ['sector' => 1, 'credits' => 5000000, 'hull' => 5]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/upgrades'), 'refit section', ['Refit: Change Ship Type', 'Refit as Merchant', 'Refit as Warship']);
        $this->web('POST', '/upgrades/refit', ['csrf_token' => $this->csrf('/upgrades'), 'ship_type' => 'merchant']);
        $this->assertSame('merchant', $this->ship($me)['ship_type']);
        $this->assertPage($this->web('GET', '/upgrades'), 'refit wait', ['refitted as a Merchant', 'next refit is possible at', 'Refit as Balanced']);
    }

    public function testSellAllAndRefillAtAPort(): void
    {
        $me = $this->makePlayer('Hauler', ['sector' => 3, 'hull' => 5, 'credits' => 1000000, 'ship_organics' => 100, 'ship_energy' => 200]);
        $this->login($me);
        $page = $this->web('GET', '/port');
        $this->assertPage($page, 'refill preview', ['Sell All and Refill', 'Sell 100 organics', 'Buy ', 'name="expect"', 'Keep energy']);
        // Keep 30 organics, then confirm the new preview.
        $this->web('POST', '/port/refill-keep', ['csrf_token' => $this->csrf('/port'), 'keep' => ['organics' => '30', 'energy' => '200']]);
        $page = $this->web('GET', '/port');
        $this->assertPage($page, 'refill with a keep amount', ['Sell 70 organics']);
        preg_match('/name="expect" value="([0-9a-f]+)"/', $page['body'], $m);
        $this->web('POST', '/port/refill', ['csrf_token' => $this->csrf('/port'), 'expect' => $m[1]]);
        $ship = $this->ship($me);
        $this->assertSame([30, 200], [(int)$ship['ship_organics'], (int)$ship['ship_energy']]);
        $this->assertTrue((int)$ship['ship_ore'] > 0, 'the holds were refilled with ore');
        // A stale preview is refused.
        $this->web('POST', '/port/refill', ['csrf_token' => $this->csrf('/port'), 'expect' => $m[1]]);
        $this->assertSame((int)$ship['credits'], (int)$this->ship($me)['credits']);
    }

    public function testMyPlanetsTriageTableFiltersAndSorts(): void
    {
        $me = $this->makePlayer('Steward', ['sector' => 2]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, colonists, ore, fighters, torps, base) VALUES
            ('Clogged', 3, :a, 100000, 100000000, 50, 5, TRUE), ('Bare', 4, :b, 2000, 0, 0, 0, FALSE)", ['a' => $me, 'b' => $me]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/planets'), 'planet triage', ['Planet Triage', 'Idle production (1)', 'No base (1)', 'Clogged', 'Bare',
            'What the checks mean', 'aria-sort="ascending"']);
        $page = $this->web('GET', '/planets?filter=undefended&sort=colonists&dir=desc');
        $this->assertPage($page, 'filtered triage', ['Bare', 'aria-sort="descending"']);
        $this->assertFalse(str_contains($page['body'], '/planet/manage/' . (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Clogged'")['planet_id']), 'the filter hides Clogged');
    }

    public function testPlanetScreensOfferAPlotCourseButtonUnlessInThePlanetsSector(): void
    {
        // Issue #222: Plot course next to the sector of each row of /planets, linking to /navigation?to=<sector>.
        $me = $this->makePlayer('Navigator', ['sector' => 2]);
        $other = $this->makePlayer('Neighbour', ['sector' => 9]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, colonists) VALUES ('Faraway', 5, :a, 1000), ('Homeworld', 2, :a, 1000), ('Theirs', 7, :b, 1000)", ['a' => $me, 'b' => $other]);
        $id = fn(string $name): int => (int)$this->db()->fetchOne('SELECT planet_id FROM planets WHERE planet_name = :n', ['n' => $name])['planet_id'];
        $this->login($me);

        // The planet page itself only opens for a ship in the planet's sector (GameController::planet), so there the button
        // never shows; the list is the place that opens from afar (the manage page has no button, by request).
        $this->assertSame('/main', $this->web('GET', '/planet/' . $id('Faraway'))['location'], 'the planet page is for ships in its sector');
        $page = $this->web('GET', '/planet/manage/' . $id('Faraway'));
        $this->assertSame(200, $page['status'], 'planet manage page');   // it says "Warning:" until the owner lands, so not assertPage
        $this->assertNotContains('Plot course', $page['body'], 'the manage page has no Plot course button');
        $list = $this->web('GET', '/planets');
        $this->assertPage($list, 'planet list', ['<td class="planet-sector">5 <a href="/navigation?to=5" class="btn btn-compact">Plot course</a></td>']);
        $this->assertNotContains('/navigation?to=2', $list['body'], 'no Plot course for the planet in my own sector');
        $this->assertSame(1, substr_count($list['body'], 'Plot course'), 'one row needs a course');


        // In the planet's own sector the button is hidden on all three screens.
        $own = $id('Homeworld');
        $this->assertNotContains('Plot course', $this->web('GET', "/planet/$own")['body'], 'hidden on the planet page');
        $this->assertNotContains('Plot course', $this->web('GET', "/planet/manage/$own")['body'], 'hidden on the manage page');
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :s', ['s' => $me]);
        $list = $this->web('GET', '/planets');
        $this->assertNotContains('/navigation?to=5', $list['body'], 'no Plot course in the planet list once I am in its sector');
        $this->assertContains('/navigation?to=2', $list['body'], 'but the other planet now needs one');
    }

    public function testTheSectorSceneShowsTheStationAtATradingPort(): void
    {
        // Issue #193: a sector with a trading port showed no station (or the planet) in the scene at the top of /main.
        $this->db()->execute("UPDATE universe SET port_type = 'ore', is_starbase = FALSE WHERE sector_id = 5");
        $this->db()->execute("UPDATE universe SET port_type = 'none', is_starbase = FALSE WHERE sector_id IN (6, 7)");
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Dockside', 5, NULL), ('Lonely', 7, NULL)");
        $me = $this->makePlayer('Sightseer', ['sector' => 5]);
        $this->login($me);
        $scene = function (): string {
            $page = $this->web('GET', '/main');
            $this->assertPage($page, 'main');
            preg_match('~<section class="sector-scene.*?</section>~s', $page['body'], $m);
            return $m[0] ?? '';
        };

        $port = $scene();
        $this->assertSame(1, preg_match('#class="scene-station" src="/assets/art/station-orbital\.webp\?v=\d+" alt="Orbital trading station"#', $port), 'a trading port shows the station, versioned');
        $this->assertNotContains('scene-planet', $port, 'the port comes before the planet in the same sector');

        $this->db()->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $me]);
        $empty = $scene();
        $this->assertNotContains('scene-station', $empty, 'an empty sector shows no station');
        $this->assertNotContains('scene-planet', $empty, 'and no planet');

        $this->db()->execute('UPDATE ships SET sector = 7 WHERE ship_id = :id', ['id' => $me]);
        $planet = $scene();
        $this->assertContains('class="scene-planet"', $planet, 'a planet-only sector still shows the planet');
        $this->assertNotContains('scene-station', $planet);
    }

    public function testPlanetPicturesFollowTheOwner(): void
    {
        // Issue #188: the picture of a planet, on the sector scene and on its pages, follows its owner: pirate (Xenobe),
        // Federation (police), NPC (guild or free), a player (outlaws too), else the terran planet. One query brings the
        // owner kind for every planet of a sector.
        $this->db()->execute("UPDATE universe SET port_type = 'none', is_starbase = FALSE WHERE sector_id IN (7, 8, 9, 10, 11)");
        $npc = function (string $name, string $faction, int $sector): int {
            $id = $this->makePlayer($name, ['sector' => $sector]);
            $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype) VALUES (:id, :f, 'raider')", ['id' => $id, 'f' => $faction]);
            return $id;
        };
        $pirate = $npc('Corsair', 'xenobe', 8);
        $police = $npc('Marshal', 'police', 10);
        $guild = $npc('Broker', 'guild', 11);
        $outlaw = $this->makePlayer('Outlaw Owner', ['sector' => 9, 'alignment' => -900]);
        $citizen = $this->makePlayer('Citizen Owner', ['sector' => 10]);
        $this->db()->execute(
            "INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Corsair Rock', 8, :pirate), ('Outlaw Rock', 9, :outlaw), ('Free Rock', 9, NULL),
                 ('Marshal Rock', 10, :police), ('Citizen Rock', 10, :citizen), ('Broker Rock', 11, :guild), ('Colony Rock', 11, :citizen), ('Lonely Rock', 7, NULL)",
            ['pirate' => $pirate, 'outlaw' => $outlaw, 'police' => $police, 'citizen' => $citizen, 'guild' => $guild]
        );
        $planets = new \BNT\Models\Planet($this->db());
        $kinds = array_column($planets->getPlanetsInSector(10), 'owner_faction', 'planet_name');
        $this->assertSame(['police', 'player'], [$kinds['Marshal Rock'], $kinds['Citizen Rock']], 'the sector query brings the owner kind along');
        $rows = array_column($planets->getPlanetsInSector(9), 'owner_faction', 'planet_name');
        $this->assertSame([null, 'player'], [$rows['Free Rock'], $rows['Outlaw Rock']], 'a player, even an outlaw, is a player; nobody is null');
        $byName = fn (string $n) => $this->db()->fetchOne('SELECT * FROM planets WHERE planet_name = :n', ['n' => $n]);
        $this->assertSame(['xenobe', 'guild', 'player', null], array_map(fn ($n) => $planets->ownerFaction($byName($n)), ['Corsair Rock', 'Broker Rock', 'Outlaw Rock', 'Free Rock']));

        $scene = function (int $sector, string $file, string $alt): void {
            $me = $this->makePlayer('Observer' . $sector, ['sector' => $sector]);
            $this->web('GET', '/logout');
            $this->login($me);
            $main = $this->web('GET', '/main');
            $this->assertPage($main, "main in $sector");
            $this->assertSame(1, preg_match('#class="scene-planet" src="/assets/art/' . $file . '\.webp\?v=\d+" alt="' . $alt . '"#', $main['body']), "sector $sector scene: $file");
        };
        $scene(7, 'planet-terran', 'A planet in this sector');
        $scene(8, 'planet-pirate', 'A pirate-held planet');
        $scene(9, 'planet-player', 'A player colony');
        $scene(10, 'planet-federation', 'A Federation planet');   // Federation before player
        $scene(11, 'planet-npc', 'An NPC-held planet');           // NPC before player

        $banner = function (string $planet, string $file, string $alt) use ($byName): void {
            $row = $byName($planet);
            $this->web('GET', '/logout');
            $this->login($this->makePlayer('Visitor ' . $planet, ['sector' => (int)$row['sector_id']]));   // the page is for ships in the planet's sector
            $page = $this->web('GET', '/planet/' . (int)$row['planet_id']);
            $this->assertPage($page, "$planet page", [$planet]);
            $this->assertSame(1, preg_match('#src="/assets/art/' . $file . '\.webp\?v=\d+" alt="' . $alt . '"[^>]*class="world-art"#', $page['body']), "$planet banner: $file");
        };
        $banner('Corsair Rock', 'planet-pirate', 'A pirate-held planet');
        $banner('Marshal Rock', 'planet-federation', 'A Federation planet');
        $banner('Broker Rock', 'planet-npc', 'An NPC-held planet');
        $banner('Outlaw Rock', 'planet-player', 'A player colony');
        $banner('Free Rock', 'planet-terran', 'Planet seen from orbit');

        // The manage page is only for the player owner: the player colony picture, outlaws included.
        $this->web('GET', '/logout');
        $this->login($outlaw);
        $manage = $this->web('GET', '/planet/manage/' . (int)$byName('Outlaw Rock')['planet_id']);
        $this->assertSame(200, $manage['status'], 'outlaw planet manage page');   // it says "Warning:" until the owner lands, so not assertPage
        $this->assertContains('Outlaw Rock', $manage['body'], 'manage page names the planet');
        $this->assertSame(1, preg_match('#src="/assets/art/planet-player\.webp\?v=\d+" alt="A player colony"[^>]*class="world-art"#', $manage['body']), 'manage banner of a player colony');
    }

    public function testMainReturnsToThePortOrPlanetYouAreAt(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'ore', is_starbase = FALSE WHERE sector_id = 5");
        $me = $this->makePlayer('Homebody', ['sector' => 5]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Hearth', 5, :o)", ['o' => $me]);
        $mine = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Wild', 5, NULL)");
        $wild = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $this->login($me);
        $this->assertPage($this->web('GET', '/main'), 'main before docking', ['Enter Port']);

        // Docked at the port: Main brings you back until you exit.
        $this->assertPage($this->web('GET', '/port'), 'port', ['/port/exit']);
        $this->assertSame('/port', $this->web('GET', '/main')['location'], 'Main returns to the port');
        $this->assertSame('/main', $this->web('POST', '/port/exit', ['csrf_token' => $this->csrf('/port')])['location']);
        $this->assertPage($this->web('GET', '/main'), 'main after exiting the port', ['Enter Port']);

        // Docked, then moved away: Main is the sector screen again.
        $this->web('GET', '/port');
        $this->db()->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame(200, $this->web('GET', '/main')['status'], 'moved on: no longer docked');
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame(200, $this->web('GET', '/main')['status'], 'and coming back does not dock you again');

        // Landed on your planet: Main brings you back, and no longer launches you.
        $this->web('GET', '/port');
        $this->assertSame("/planet/$mine", $this->web('POST', "/land/$mine", ['csrf_token' => $this->csrf("/planet/$mine")])['location']);
        $this->assertSame("/planet/$mine", $this->web('GET', '/main')['location'], 'Main returns to the planet');
        $this->assertTrue((bool)$this->ship($me)['on_planet'], 'still landed after Main');
        $page = $this->web('GET', "/planet/$mine");
        $this->assertPage($page, 'landed planet', ['Leave Planet']);
        // The planet banner has its sector's tint, like the sector scene (issue #198): sector 5 is amber.
        $this->assertContains('class="world-banner sector-scene sector-amber"', $page['body'], 'sector 5 planet banner tint');
        $this->assertContains('class="world-banner sector-scene sector-amber"', $this->web('GET', "/planet/manage/$mine")['body'], 'sector 5 planet manage banner tint');
        $this->assertNotContains('Back to Main', $page['body'], 'no button that would only come back here');
        $this->assertSame('/main', $this->web('POST', '/leave', ['csrf_token' => $this->csrf("/planet/$mine")])['location']);
        $this->assertPage($this->web('GET', '/main'), 'main after leaving: landing undocked you', ['Enter Port']);
        $this->assertFalse((bool)$this->ship($me)['on_planet']);

        // An unowned planet you landed on offers Leave Planet too.
        $this->web('POST', "/land/$wild", ['csrf_token' => $this->csrf("/planet/$wild")]);
        $this->assertSame("/planet/$wild", $this->web('GET', '/main')['location']);
        $this->assertPage($this->web('GET', "/planet/$wild"), 'landed unowned planet', ['action="/leave"']);
    }

    public function testNewsIsOpenToVisitors(): void
    {
        $this->db()->execute("INSERT INTO news (headline, newstext, user_id, news_type, source, status)
            VALUES ('Public wire story', 'x', NULL, 'ship_destroyed', 'system', 'published'),
                   ('Held back story', 'y', NULL, 'ship_destroyed', 'system', 'pending_review')");
        $this->assertContains('href="/news"', $this->web('GET', '/')['body'], 'the front page links to the news');

        $news = $this->web('GET', '/news');
        $this->assertPage($news, 'guest news', ['Galactic News', 'Public wire story', 'Sign in or sign up', 'Front page']);
        $this->assertNotContains('Held back story', $news['body'], 'only published stories');
        $this->assertNotContains('href="/main"', $news['body'], 'guests get no game menu');
        $this->assertPage($this->web('GET', '/news?type=combat'), 'guest news filter', ['Public wire story']);

        $this->login($this->makePlayer('News Reader'));
        $mine = $this->web('GET', '/news');
        $this->assertPage($mine, 'player news', ['Public wire story', 'href="/main"', 'Back to Main']);
        $this->assertNotContains('Sign in or sign up', $mine['body']);
    }

    /** Today's paper, a day back and five days back, for the newspaper tests. The stamps follow the database's own date. */
    private function seedNewspaperDays(): void
    {
        $this->db()->execute("DELETE FROM news");
        $this->db()->execute("INSERT INTO news (headline, newstext, user_id, news_type, source, status, date) VALUES
            ('Older Courier tale', 'Older opening. Older body.', NULL, 'journalist', 'journalist', 'published', CURRENT_DATE + interval '9 hours'),
            ('Newest Courier tale', 'Newest opening. Newest body.', NULL, 'journalist', 'journalist', 'published', CURRENT_DATE + interval '10 hours'),
            ('Ship destroyed', 'Vex destroyed the ship of Rook.', NULL, 'ship_destroyed', 'system', 'published', CURRENT_DATE + interval '11 hours'),
            ('Ship destroyed', 'Ana destroyed the ship of Rook.', NULL, 'ship_destroyed', 'system', 'published', CURRENT_DATE + interval '12 hours'),
            ('Planet captured', 'Vex captured Haven.', NULL, 'planet_capture', 'system', 'published', CURRENT_DATE + interval '13 hours'),
            ('Minor milestone', 'Score reached.', NULL, 'player_milestone', 'system', 'published', CURRENT_DATE + interval '14 hours'),
            ('Federation declares ship Wanted', 'Moss is now wanted by the Federation. Reason: piracy.', NULL, 'wanted', 'system', 'published', CURRENT_DATE + interval '15 hours'),
            ('Yesterday wire', 'Quiet trading.', NULL, 'trade_milestone', 'system', 'published', CURRENT_DATE - 1 + interval '8 hours'),
            ('Old Courier tale', 'Old opening. Old body.', NULL, 'journalist', 'journalist', 'published', CURRENT_DATE - 5 + interval '8 hours')");
    }

    /** Issue #184: /news is one day's newspaper: masthead, strip with the tally, a lead story, sections in columns. */
    public function testNewsReadsLikeADailyNewspaper(): void
    {
        $this->seedNewspaperDays();
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$this->db()->fetchOne("SELECT to_char(CURRENT_DATE, 'YYYY-MM-DD') AS d")['d']);
        $page = $this->web('GET', '/news');
        $this->assertPage($page, 'newspaper', ['Galactic Courier', 'news-masthead', 'news-dateline', '>7 happenings<',
            'Today&#039;s edition', 'news-strip', 'news-tally', 'news-lead', 'news-columns', 'news-ornament']);
        // The tally counts the day's happenings by kind, and not yesterday's.
        foreach (['2</strong> ships destroyed', '1</strong> planet captured', '1</strong> wanted notice', '1</strong> milestone', '2</strong> Courier stories'] as $part) {
            $this->assertContains('news-tally-num">' . $part, $page['body'], 'tally: ' . $part);
        }
        $this->assertNotContains('galaxy event', $page['body'], 'only kinds that happened');
        // A captured planet newer than the Courier stories leads; the sections hold the rest.
        $this->assertSame(1, preg_match('/<h3[^>]*news-lead-headline[^>]*>\s*Planet captured/', $page['body']), 'a newer captured planet leads');
        foreach (['Front Page', 'Obituaries', 'Honours Board', 'Federation Bulletin'] as $title) {
            $this->assertContains('<h3 class="news-block-title">' . $title, $page['body']);
        }
        $this->assertContains('Older Courier tale', $page['body']);
        $this->assertContains('Moss</span> is now wanted by the Federation.', $page['body']);
        // Two deaths of one ship are one obituary with the stories folded away.
        $this->assertContains('<span class="news-who">Rook</span> was destroyed 2 times this day, by <span class="news-who">Vex</span> and <span class="news-who">Ana</span>.', $page['body']);
        $this->assertContains('<summary>the gory details</summary>', $page['body']);
        // Only today's news is on today's paper; the navigation points at the nearest day with news.
        $this->assertNotContains('Yesterday wire', $page['body']);
        $this->assertNotContains('Old Courier tale', $page['body']);
        $this->assertContains('rel="prev" href="/news?day=1">&larr; Previous news', $page['body']);
        $this->assertNotContains('Newer news', $page['body'], 'nothing is newer than today');

        $this->db()->execute("DELETE FROM news WHERE headline IN ('Planet captured', 'Ship destroyed')");
        $page = $this->web('GET', '/news');
        $this->assertSame(1, preg_match('/<h3[^>]*news-lead-headline[^>]*>\s*Newest Courier tale/', $page['body']), 'with no bigger event the newest Courier story leads');

        // The filters still work, and keep the day.
        $wire = $this->web('GET', '/news?source=system');
        $this->assertPage($wire, 'wire filter', ['Minor milestone', 'aria-current']);
        $this->assertNotContains('Older Courier tale', $wire['body']);
        $this->assertContains('href="/news?type=combat"', $wire['body']);
    }

    /** Issue #184: "Previous news" and "Newer news" walk the days; ?day= is validated; an empty day still has the paper and the links. */
    public function testNewsDayNavigation(): void
    {
        $this->seedNewspaperDays();
        $yesterday = $this->web('GET', '/news?day=1');
        $this->assertPage($yesterday, 'yesterday', ['Yesterday&#039;s edition', 'Yesterday wire', '1 happening<']);
        $this->assertNotContains('Newest Courier tale', $yesterday['body']);
        $this->assertContains('rel="prev" href="/news?day=5">&larr; Previous news', $yesterday['body'], 'the empty days in between are skipped');
        $this->assertContains('rel="next" href="/news">Newer news', $yesterday['body'], 'newer news leads back to today');

        $empty = $this->web('GET', '/news?day=3');
        $this->assertPage($empty, 'an empty day', ['The galaxy is quiet. No news was reported this day.', 'Back edition, 3 days ago', 'Galactic Courier', '0 happenings']);
        $this->assertContains('rel="prev" href="/news?day=5">', $empty['body']);
        $this->assertContains('rel="next" href="/news?day=1">', $empty['body']);

        $old = $this->web('GET', '/news?day=5');
        $this->assertPage($old, 'five days back', ['Old Courier tale', 'rel="next" href="/news?day=1">']);
        $this->assertNotContains('Previous news', $old['body'], 'nothing older');
        $this->assertContains('href="/news?type=combat&amp;day=5"', $old['body'], 'the filter bar keeps the day');
        $courier = $this->web('GET', '/news?source=journalist&day=5');
        $this->assertContains('Old Courier tale', $courier['body']);
        $this->assertNotContains('Yesterday wire', $courier['body']);

        // A bad ?day= is today; a huge one is capped and still a page.
        foreach (['abc', '-1', '1.5', '', '0', '1%27'] as $bad) {
            $page = $this->web('GET', '/news?day=' . $bad);
            $this->assertPage($page, "day=$bad", ['Newest Courier tale', 'Today&#039;s edition']);
        }
        $far = $this->web('GET', '/news?day=99999999999');
        $this->assertPage($far, 'far past', ['No news was reported this day', 'Back edition, ' . \BNT\Services\NewsFront::MAX_DAYS . ' days ago', 'rel="next" href="/news?day=5">']);
        $this->assertNotContains('Previous news', $far['body']);
    }

    /** Issue #184: the front page shows the latest three Courier headlines. */
    public function testTheFrontPageHasAFromTheCourierBox(): void
    {
        $this->db()->execute("DELETE FROM news");
        $this->db()->execute("INSERT INTO news (headline, newstext, user_id, news_type, source, status, date) VALUES
            ('Courier four', 'x', NULL, 'journalist', 'journalist', 'published', now() - interval '4 hours'),
            ('Courier three', 'x', NULL, 'journalist', 'journalist', 'published', now() - interval '3 hours'),
            ('Courier two', 'x', NULL, 'journalist', 'journalist', 'published', now() - interval '2 hours'),
            ('Courier one', 'x', NULL, 'journalist', 'journalist', 'published', now() - interval '1 hour'),
            ('Wire report', 'x', NULL, 'ship_destroyed', 'system', 'published', now()),
            ('Held back', 'x', NULL, 'journalist', 'journalist', 'pending_review', now())");
        $home = $this->web('GET', '/');
        $this->assertPage($home, 'front page', ['From the Courier', 'Courier one', 'Courier two', 'Courier three', 'href="/news?source=journalist"']);
        $this->assertNotContains('Courier four', $home['body'], 'only the latest three');
        $this->assertNotContains('Wire report', $home['body'], 'Courier stories only');
        $this->assertNotContains('Held back', $home['body']);

        $this->db()->execute("DELETE FROM news");
        $this->assertNotContains('From the Courier', $this->web('GET', '/')['body'], 'no box without stories');
    }

    public function testTheOtherDocumentsAreShownOnTheSite(): void
    {
        $guide = $this->web('GET', '/help')['body'];
        $this->assertContains('href="/help/rounds-and-modes"', $guide, 'the guide links to the local copy');
        $this->assertContains('href="/help/rounds-and-modes#smuggling"', $guide);
        $this->assertNotContains('/blob/main/docs/', $guide, 'no links out to the repository for documents');

        $modes = $this->web('GET', '/help/rounds-and-modes');
        $this->assertPage($modes, 'rounds and modes', ['<title>', 'id="smuggling"', 'href="/help" class="btn">Player Guide']);
        $this->assertPage($this->web('GET', '/help/scheduler'), 'a document with code blocks', ['<pre><code>']);
        foreach (['/help/nope', '/help/Player_Guide', '/help/..%2Fconfig%2Fconfig'] as $bad) {
            $r = $this->web('GET', $bad);
            $this->assertSame(404, $r['status'], $bad);
            $this->assertNotContains('<?php', $r['body'], $bad);
        }
        $this->assertSame('PLAYER_GUIDE.md', \BNT\Controllers\HelpController::fileFor('player-guide'));
        $this->assertNull(\BNT\Controllers\HelpController::fileFor('../config'));
        $this->assertSame('/help/alignment-and-npcs', \BNT\Controllers\HelpController::pathFor('ALIGNMENT_AND_NPCS.md'));
    }

    /** GET with extra request headers. @return array{status: int, body: string} */
    private function webWithHeaders(string $path, array $headers): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
        $body = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $body];
    }

    public function testCronCanRunTheTasksOverHttpWithItsKey(): void
    {
        $this->assertSame(403, $this->webWithHeaders('/cron', [])['status'], 'no key');
        $this->assertSame(403, $this->webWithHeaders('/cron', ['X-Cron-Key: wrong-key-wrong-key-1'])['status'], 'wrong key');
        $this->assertNull(\BNT\Core\GameSchedule::cronAge($this->db()), 'not run yet');

        $run = $this->webWithHeaders('/cron', ['X-Cron-Key: test-cron-key-0123456789']);
        $this->assertSame(200, $run['status'], $run['body']);
        $this->assertNotContains('failed', $run['body']);
        $this->assertLessThan(60, (int)\BNT\Core\GameSchedule::cronAge($this->db()), 'counts as a cron run');

        $list = $this->webWithHeaders('/cron?list&key=test-cron-key-0123456789', []);
        $this->assertSame(200, $list['status']);
        $this->assertContains('Cron runner: last ran', $list['body']);
        $this->assertContains('Next due', $list['body']);

        // The form a web-cron service or a NAS task uses: the key in the URL of /webcron.php.
        $this->assertSame(403, $this->webWithHeaders('/webcron.php?key=wrong-key-wrong-key-1', [])['status']);
        $web = $this->webWithHeaders('/webcron.php?key=test-cron-key-0123456789', []);
        $this->assertSame(200, $web['status'], $web['body']);
        $this->assertContains('Nothing was due.', $web['body'], 'the run a moment ago already did everything');
        // Webcron also runs the LLM worker (page loads never do).
        $list = $this->webWithHeaders('/webcron.php?list&key=test-cron-key-0123456789', [])['body'];
        $this->assertContains('llm_worker', $list);
        $this->assertContains('update_check', $list, 'webcron runs the daily update check too');
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM scheduler_tasks WHERE task_name = 'llm_worker'")['c']);
    }

    public function testTheGameHasAnIcon(): void
    {
        $this->assertPage($this->web('GET', '/'), 'front page', ['<link rel="icon" href="/favicon.ico"', 'href="/apple-touch-icon.png"']);
        $ico = $this->web('GET', '/favicon.ico');
        $this->assertSame(200, $ico['status']);
        $this->assertSame("\0\0\1\0", substr($ico['body'], 0, 4), 'an ICO file');
        $this->assertSame(6, unpack('v', $ico['body'], 4)[1], 'six sizes, 16 to 256 px');
        $png = $this->web('GET', '/apple-touch-icon.png');
        $this->assertSame([180, 180], array_slice(getimagesizefromstring($png['body']) ?: [], 0, 2));
    }

    public function testPlayingKeepsYouOnline(): void
    {
        $me = $this->makePlayer('Skipper', ['sector' => 5]);
        $this->db()->execute("UPDATE ships SET last_login = now() - interval '2 hours' WHERE ship_id = :id", ['id' => $me]);
        $this->login($me);
        // Logging in is itself recent activity, whatever time zones PHP and the database use.
        $this->assertTrue((bool)$this->db()->fetchOne("SELECT (EXTRACT(EPOCH FROM (NOW() - last_login)) <= 300) AS online FROM ships WHERE ship_id = :id", ['id' => $me])['online'], 'online right after login');
        $this->db()->execute("UPDATE ships SET last_login = now() - interval '20 minutes' WHERE ship_id = :id", ['id' => $me]);
        $this->assertPage($this->web('GET', '/status'), 'status');          // any page counts as activity
        $age = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM (now() - last_login)) AS s FROM ships WHERE ship_id = :id', ['id' => $me])['s'];
        $this->assertTrue($age < 60, "an authenticated page load refreshes last_login (age {$age}s)");
        $this->assertTrue((bool)$this->db()->fetchOne(
            "SELECT (EXTRACT(EPOCH FROM (NOW() - last_login)) <= 300) AS online FROM ships WHERE ship_id = :id", ['id' => $me])['online'], 'shown as Online');
        // Throttled: a second load within the minute does not write again.
        $stamp = $this->db()->fetchOne('SELECT last_login FROM ships WHERE ship_id = :id', ['id' => $me])['last_login'];
        $this->assertPage($this->web('GET', '/status'), 'status again');
        $this->assertSame($stamp, $this->db()->fetchOne('SELECT last_login FROM ships WHERE ship_id = :id', ['id' => $me])['last_login'], 'at most one write a minute');
    }

    public function testProtectionRumourAndJournalistPages(): void
    {
        $me = $this->makePlayer('Rookie', ['sector' => 5, 'protection_state' => 'protected', 'credits' => 50000, 'turns' => 100]);
        $this->db()->execute("UPDATE universe SET port_type = 'ore' WHERE sector_id = 5");
        $this->db()->getConnection()->prepare("INSERT INTO rumour_seeds (type, shown_facts, true_facts, truth_state, expires_at) VALUES ('rich_world', CAST(:s AS JSONB), CAST(:s AS JSONB), 'true', now() + interval '5 hours')")
            ->execute(['s' => json_encode(['sector' => 12])]);
        $press = $this->svc('pressService')->reporterId();
        $this->db()->execute("INSERT INTO news (headline, newstext, news_type, source, status, user_id) VALUES ('Courier headline', 'Talia reports.', 'journalist', 'journalist', 'published', :p)", ['p' => $press]);
        $this->login($me);

        $status = $this->web('GET', '/status');
        $this->assertPage($status, 'status', ['Protected:', 'Give up protection', 'Courier interviews']);
        $port = $this->web('GET', '/port');
        $this->assertPage($port, 'port', ['Buy a rumour', 'Tavern talk', 'Paid informant']);
        $buy = $this->web('POST', '/rumours/buy', ['csrf_token' => $this->csrf('/port'), 'tier' => 'informant']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM rumour_purchases WHERE ship_id = :i', ['i' => $me])['c'], 'bought via the web form');
        $this->assertPage($this->web('GET', '/status'), 'status with rumour log', ['sector 12']);
        $news = $this->web('GET', '/news?source=journalist');
        $this->assertPage($news, 'news', ['Courier headline', 'Talia Venn']);

        $opt = $this->web('POST', '/protection/opt-out', ['csrf_token' => $this->csrf('/status')]);
        $this->assertSame('none', $this->ship($me)['protection_state']);
        $this->assertNotContains('Give up protection', $this->web('GET', '/status')['body']);

        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        // The Journalist is on, but nothing can write its stories yet: Admin -> News says what is missing.
        $this->assertPage($this->web('GET', '/admin/news'), 'admin news', ['The Courier cannot write stories yet', 'LLM control is off',
            'has never checked in', 'There is no OpenRouter API key', 'The Courier has no valid API token']);
        (new \BNT\Services\NpcSettings($this->db(), self::$config))->set('llm_enabled', true);
        (new \BNT\Services\NpcSettings($this->db(), self::$config))->set('openrouter_api_key', 'sk-or-test-key');
        $this->db()->execute('INSERT INTO npc_worker_status (id, heartbeat_at) VALUES (1, now()) ON CONFLICT (id) DO UPDATE SET heartbeat_at = now()');
        $this->svc('npcService')->issueToken($press);
        $this->assertNotContains('The Courier cannot write stories yet', $this->web('GET', '/admin/news')['body'], 'no warning once the worker can write');
        (new \BNT\Services\NpcSettings($this->db(), self::$config))->set('llm_enabled', false);
        (new \BNT\Services\NpcSettings($this->db(), self::$config))->set('openrouter_api_key', '');
        // Rumour lines can be approved in bulk: ticked ones, or every pending line the page showed.
        foreach (['A rich world sits at {{sector}}.', 'Soil is gold at {{sector}}.', 'Settlers whisper of {{sector}}.'] as $text) {
            $this->db()->query("INSERT INTO rumour_lines (type, template) VALUES ('rich_world', :x)", ['x' => $text]);
        }
        $lineIds = array_map('intval', array_column($this->db()->fetchAll("SELECT id FROM rumour_lines WHERE type = 'rich_world' ORDER BY id"), 'id'));
        $this->assertPage($this->web('GET', '/admin/rumours'), 'admin rumours', ['Approve selected', 'Approve all pending (3)', 'name="pending_ids" value="' . implode(',', $lineIds) . '"']);
        $r = $this->web('POST', '/admin/rumours/lines/bulk', ['csrf_token' => $this->csrf('/admin/rumours'), 'action' => 'approve', 'ids' => [$lineIds[0]]]);
        $this->assertSame('/admin/rumours', $r['location']);
        $this->db()->query("INSERT INTO rumour_lines (type, template) VALUES ('rich_world', 'Arrived after the page was read: {{sector}}.')");
        $this->web('POST', '/admin/rumours/lines/bulk', ['csrf_token' => $this->csrf('/admin/rumours'), 'action' => 'approve_all', 'pending_ids' => implode(',', array_slice($lineIds, 1))]);
        $this->assertSame(3, (int)$this->db()->fetchOne("SELECT COUNT(*) AS n FROM rumour_lines WHERE type = 'rich_world' AND approved")['n'], 'ticked line plus the pending lines shown');
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS n FROM rumour_lines WHERE type = 'rich_world' AND NOT approved")['n'], 'a line submitted meanwhile is not approved unseen');
        $this->assertPage($this->web('GET', '/admin/rumours'), 'admin rumours', ['Approve all pending (1)']);
        $this->assertPage($this->web('GET', '/admin/protection'), 'admin protection');
        $r = $this->web('POST', "/admin/protection/$me/grant", ['csrf_token' => $this->csrf('/admin/protection'), 'reason' => 'support ticket']);
        $this->assertSame('protected', $this->ship($me)['protection_state'], 'admin can re-grant protection');
        $this->web('POST', "/admin/protection/$me/end", ['csrf_token' => $this->csrf('/admin/protection'), 'reason' => 'abuse']);
        $this->assertSame('none', $this->ship($me)['protection_state']);
    }

    public function testAdminNpcAndAlignmentPages(): void
    {
        $player = $this->makePlayer('Subject', ['sector' => 5]);
        $npc = $this->svc('npcService')->spawn('free', ['sector' => 5, 'controller' => 'llm', 'name' => 'Kestrel']);
        $id = $npc['ship_id'];
        $wake = '11111111-2222-4333-8444-555555555555';
        $this->db()->execute("INSERT INTO npc_action_log (ship_id, wake_id, step, tool, result) VALUES (:i, CAST(:w AS UUID), 0, '_observation', CAST(:r AS JSONB))",
            ['i' => $id, 'w' => $wake, 'r' => json_encode(['text' => 'TURN BUDGET: 99 turns'])]);
        $this->db()->execute("INSERT INTO npc_action_log (ship_id, wake_id, step, model, tool, arguments, result) VALUES (:i, CAST(:w AS UUID), 1, 'mock/m', 'go_to', CAST(:a AS JSONB), CAST(:r AS JSONB))",
            ['i' => $id, 'w' => $wake, 'a' => json_encode(['sector' => 6]), 'r' => json_encode(['ok' => true])]);
        $this->db()->execute("INSERT INTO npc_action_log (ship_id, wake_id, step, tool, result) VALUES (:i, CAST(:w AS UUID), 2, 'end_turn', CAST(:r AS JSONB))",
            ['i' => $id, 'w' => $wake, 'r' => json_encode(['ok' => true, 'summary' => 'Scouted'])]);

        $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertSame('/admin', $r['location'], 'admin login with the default password');
        $this->assertPage($this->web('GET', '/admin'), 'dashboard', ['NPCs']);
        $list = $this->web('GET', '/admin/npcs');
        $this->assertPage($list, 'npc list', ['Kestrel', 'Faction advantages', 'Merchant Guild', 'fallback']);
        $detail = $this->web('GET', '/admin/npcs/' . $id);
        $this->assertPage($detail, 'npc detail', ['Persona', 'Wake now', 'Notebook', 'Scouted', 'Replay']);
        $this->assertPage($this->web('GET', "/admin/npcs/$id/wakes/$wake"), 'replay', ['TURN BUDGET: 99 turns', 'go_to', 'Scouted']);
        $global = $this->web('GET', '/admin/npcs/global');
        $this->assertPage($global, 'global', ['Worker heartbeat', 'Enable LLM control', 'OpenRouter error rate', 'LLM worker',
            'Not set: add it below', '/webcron.php?key=', 'Issue tokens now']);

        // Edit persona/model, switch controller, wake now, toggle the LLM switch.
        $csrf = $this->csrf('/admin/npcs/' . $id);
        $this->web('POST', "/admin/npcs/$id/update", ['csrf_token' => $csrf, 'controller' => 'scripted', 'model' => 'x/y', 'fallback_models' => 'a/b, c/d',
            'temperament' => 'wry', 'speech_style' => 'dry', 'goals' => "Trade.\nStay alive."]);
        $profile = $this->svc('npcService')->profile($id);
        $this->assertSame('scripted', $profile['controller']);
        $this->assertSame('x/y', $profile['model']);
        $this->assertSame(['Trade.', 'Stay alive.'], $profile['persona']['goals']);
        $this->assertSame(['a/b', 'c/d'], $profile['persona']['fallback_models']);
        $this->web('POST', "/admin/npcs/$id/update", ['csrf_token' => $csrf, 'controller' => 'llm', 'model' => 'x/y', 'goals' => 'Trade.']);
        $this->web('POST', "/admin/npcs/$id/wake", ['csrf_token' => $csrf]);
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM npc_events WHERE ship_id = :i AND kind = 'admin_wake'", ['i' => $id])['c']);
        $csrfG = $this->csrf('/admin/npcs/global');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'enable_llm']);
        $this->assertTrue($this->freshSettings()->llmEnabled());
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'kill_switch']);
        $this->assertFalse($this->freshSettings()->llmEnabled(), 'kill switch');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'save', 'default_model' => 'm/n', 'daily_budget_usd' => '0.5', 'global_daily_budget_usd' => '5', 'wake_interval_min' => '15']);
        $this->assertSame('m/n', $this->freshSettings()->get('default_model'));
        $this->assertSame(0.5, $this->freshSettings()->get('daily_budget_usd'));
        $this->assertSame(15, $this->freshSettings()->get('wake_interval_min'));

        // The worker needs no shell or environment: its key and API address are set here, and tokens issued here.
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'save_worker', 'openrouter_api_key' => 'sk-or-v1-abcdef123456',
            'api_base_url' => 'https://game.example.com/api/v1/']);
        $this->assertSame('sk-or-v1-abcdef123456', $this->freshSettings()->get('openrouter_api_key'));
        $this->assertSame('https://game.example.com/api/v1', $this->freshSettings()->get('api_base_url'));
        $global = $this->web('GET', '/admin/npcs/global')['body'];
        $this->assertContains('Set (…3456)', $global);
        $this->assertNotContains('abcdef', $global, 'the saved key is never shown');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'save_worker', 'openrouter_api_key' => '', 'api_base_url' => '']);
        $this->assertSame('sk-or-v1-abcdef123456', $this->freshSettings()->get('openrouter_api_key'), 'an empty field keeps the key');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'save_worker', 'api_base_url' => 'ftp://nope']);
        $this->assertSame('', $this->freshSettings()->get('api_base_url'), 'a bad address is refused');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'issue_tokens']);
        $tokens = json_decode((string)@file_get_contents(self::$tokensFile), true) ?: [];
        $this->assertTrue(isset($tokens[(string)$id], $tokens[(string)$this->svc('pressService')->reporterId(false)]), 'the LLM NPC and the Courier got tokens');
        $this->web('POST', '/admin/npcs/global', ['csrf_token' => $csrfG, 'action' => 'save_worker', 'clear_key' => '1']);
        $this->assertSame('', $this->freshSettings()->get('openrouter_api_key'));

        // Spawning NPCs from the admin pages, an LLM one with its token.
        $this->web('POST', '/admin/npcs/spawn', ['csrf_token' => $this->csrf('/admin/npcs'), 'faction' => 'free', 'count' => '1', 'controller' => 'llm', 'name' => 'Vesh Arno']);
        $new = $this->db()->fetchOne("SELECT s.ship_id, p.controller FROM ships s JOIN npc_profiles p ON p.ship_id = s.ship_id WHERE s.character_name LIKE '%Vesh Arno'");
        $this->assertSame('llm', $new['controller'] ?? null);
        $this->assertTrue(isset((json_decode((string)file_get_contents(self::$tokensFile), true) ?: [])[(string)$new['ship_id']]), 'its token is in the file');
        $before = (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM npc_profiles')['c'];
        $this->web('POST', '/admin/npcs/spawn', ['csrf_token' => $this->csrf('/admin/npcs'), 'faction' => 'press', 'count' => '1']);
        $this->web('POST', '/admin/npcs/spawn', ['csrf_token' => $this->csrf('/admin/npcs'), 'faction' => 'guild', 'count' => '3']);
        $this->assertSame($before + 3, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM npc_profiles')['c'], 'no second Courier; three Guild traders');
        @unlink(self::$tokensFile);

        // Alignment tools: view, adjust (reason mandatory), clear Wanted.
        $this->svc('alignmentService')->apply($player, -300, 'bad');
        $this->svc('alignmentService')->setWanted($player, 'test');
        $page = $this->web('GET', "/admin/players/$player/alignment");
        $this->assertPage($page, 'alignment admin', ['-300', 'Outlaw', 'YES', 'Adjust alignment']);
        $csrfA = $this->csrf("/admin/players/$player/alignment");
        $this->web('POST', "/admin/players/$player/alignment", ['csrf_token' => $csrfA, 'delta' => '100', 'reason' => '']);
        $this->assertSame(-300, $this->alignmentOf($player), 'a reason is mandatory');
        $this->web('POST', "/admin/players/$player/alignment", ['csrf_token' => $csrfA, 'delta' => '100', 'reason' => 'Reversing a bug']);
        $this->assertSame(-200, $this->alignmentOf($player));
        $row = $this->db()->fetchOne("SELECT reason FROM alignment_log WHERE ship_id = :i ORDER BY id DESC LIMIT 1", ['i' => $player]);
        $this->assertContains('Reversing a bug', $row['reason']);
        $this->web('POST', "/admin/players/$player/clear-wanted", ['csrf_token' => $csrfA, 'reason' => 'appeal granted']);
        $this->assertSame(null, $this->ship($player)['wanted_until']);
        $this->assertPage($this->web('GET', '/admin/players'), 'admin players', ['Alignment']);

        // Galactic events: an admin starts a server-wide event and fires a random one; players see both.
        $this->assertPage($this->web('GET', '/admin/events'), 'admin events', ['Galactic events', 'Trade boom', 'Space plague', 'None running']);
        $csrfE = $this->csrf('/admin/events');
        $this->web('POST', '/admin/events/start', ['csrf_token' => $csrfE, 'kind' => 'trade_boom', 'hours' => '6']);
        $this->assertPage($this->web('GET', '/admin/events'), 'admin events running', ['End now', 'Ports pay 20% more']);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, colonists) VALUES ('Boomtown', 5, :o, 5000)", ['o' => $player]);
        $this->web('POST', '/admin/events/random', ['csrf_token' => $csrfE, 'kind' => 'colonist_boom']);
        $this->assertTrue((int)$this->db()->fetchOne("SELECT colonists FROM planets WHERE planet_name = 'Boomtown'")['colonists'] > 5000);
        $this->login($player);
        $this->assertPage($this->web('GET', '/events'), 'events', ['Galactic Events', 'Right now', 'Trade boom', 'Ports pay 20% more', 'colonists to Boomtown']);
        $this->assertContains('Trade boom:', $this->web('GET', '/main')['body'], 'banner on game pages');
        // Non-admin sessions are rejected.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $r = $this->web('GET', '/admin/npcs');
        $this->assertTrue($r['status'] === 302 || str_contains($r['location'] ?? '', 'login') || str_contains($r['body'], 'Admin Login'), 'admin pages require admin auth');
    }
    public function testPlayerMailPages(): void
    {
        $alice = $this->makePlayer('Mail Alice');
        $bob = $this->makePlayer('Mail Bob');
        $this->login($alice);
        $this->assertPage($this->web('GET', '/messages'), 'empty inbox', ['Messages - Inbox', 'Your inbox is empty']);
        $this->assertPage($this->web('GET', '/messages/sent'), 'empty sent', ["You haven't sent any messages yet"]);
        $this->assertPage($this->web('GET', '/messages/compose?to=Mail+Bob'), 'compose', ['Compose Message', 'value="Mail Bob"']);

        $csrf = $this->csrf('/messages/compose');
        $r = $this->web('POST', '/messages/send', ['csrf_token' => $csrf, 'recipient' => 'Mail Bob', 'subject' => 'Ore prices', 'body' => "Sector 7 buys ore.\nCome quick."]);
        $this->assertSame('/messages/sent', $r['location'], 'send redirects to Sent');
        $row = $this->db()->fetchOne('SELECT * FROM messages WHERE from_id = :a', ['a' => $alice]);
        $this->assertSame($bob, (int)$row['to_id']);
        $this->assertSame('Ore prices', $row['subject']);
        $this->assertFalse((bool)$row['read']);
        $id = (int)$row['message_id'];
        $this->assertPage($this->web('GET', '/messages/sent'), 'sent list', ['Message sent to Mail Bob', 'Ore prices', 'Mail Bob', "/messages/view/$id"]);
        $this->assertPage($this->web('GET', "/messages/view/$id"), 'sender view', ['Ore prices', 'Sector 7 buys ore.', 'Back to Sent']);
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT read FROM messages WHERE message_id = :id', ['id' => $id])['read'], 'the sender reading does not mark it read');

        // Errors: unknown player, yourself, empty body.
        foreach ([['Nobody Here', 'x', 'Player not found'], ['Mail Alice', 'x', 'cannot send a message to yourself'], ['Mail Bob', '  ', 'body is required']] as [$to, $body, $err]) {
            $r = $this->web('POST', '/messages/send', ['csrf_token' => $csrf, 'recipient' => $to, 'subject' => 'Hi', 'body' => $body]);
            $this->assertSame('/messages/compose?to=' . urlencode($to), $r['location'], "$err redirect");
            $this->assertPage($this->web('GET', $r['location']), "compose after: $err", [$err]);
        }
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages')['c'], 'nothing else was sent');

        // Bob reads, replies, marks all read and deletes.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($bob);
        $this->assertPage($this->web('GET', '/messages'), 'inbox', ['1 unread', 'Mail Alice', 'Ore prices', 'Mark All Read']);
        $this->assertPage($this->web('GET', "/messages/view/$id"), 'recipient view', ['Sector 7 buys ore.', 'Reply', 'Back to Inbox']);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT read FROM messages WHERE message_id = :id', ['id' => $id])['read'], 'viewing marks it read');
        $this->assertPage($this->web('GET', "/messages/compose?reply=$id"), 'reply form', ['Replying to:', 'value="Mail Alice"', 'Re: Ore prices', '--- Original Message ---']);
        $csrf = $this->csrf('/messages');
        $this->web('POST', '/messages/send', ['csrf_token' => $csrf, 'recipient' => 'Mail Alice', 'subject' => 'Re: Ore prices', 'body' => 'On my way.']);
        $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:a, :b, :s, :m), (:a, :b, :s2, :m)',
            ['a' => $alice, 'b' => $bob, 's' => 'Second', 's2' => 'Third', 'm' => 'more']);
        $this->assertPage($this->web('GET', '/messages'), 'inbox with unread', ['2 unread']);
        $r = $this->web('POST', '/messages/mark-all-read', ['csrf_token' => $csrf]);
        $this->assertSame('/messages', $r['location']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages WHERE to_id = :b AND NOT read', ['b' => $bob])['c'], 'all read');
        $this->assertPage($this->web('GET', '/messages'), 'inbox after mark all', ['All messages marked as read', '0 unread']);

        $r = $this->web('POST', "/messages/$id/delete", ['csrf_token' => $csrf, 'return_to' => 'inbox']);
        $this->assertSame('/messages', $r['location'], 'delete returns to the inbox');
        $inbox = $this->web('GET', '/messages');
        $this->assertPage($inbox, 'inbox after delete', ['Message deleted', 'Second']);
        $this->assertNotContains('Ore prices', $inbox['body']);
        $this->assertSame('/messages', $this->web('GET', "/messages/view/$id")['location'], 'a deleted message cannot be opened');
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT deleted_by_recipient FROM messages WHERE message_id = :id', ['id' => $id])['deleted_by_recipient']);
        $r = $this->web('POST', '/messages/' . $id . '/delete', ['csrf_token' => $csrf, 'return_to' => '../admin']);
        $this->assertSame('/messages', $r['location'], 'return_to cannot point elsewhere');

        // Alice still has it in Sent; when she deletes it too, the row goes.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($alice);
        $this->assertPage($this->web('GET', '/messages'), 'alice inbox', ['Re: Ore prices', 'Mail Bob']);
        $this->assertPage($this->web('GET', '/messages/sent'), 'alice sent', ['Ore prices']);
        $r = $this->web('POST', "/messages/$id/delete", ['csrf_token' => $this->csrf('/messages/sent'), 'return_to' => 'sent']);
        $this->assertSame('/messages/sent', $r['location']);
        $this->assertNull($this->db()->fetchOne('SELECT 1 AS x FROM messages WHERE message_id = :id', ['id' => $id]), 'deleted by both: gone');

        // The API's hourly limit applies to the web too.
        $limit = (int)self::$config['api']['player_message_limit_per_hour'];
        for ($i = 0; $i < $limit; $i++) {
            $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:a, :b, :s, :m)', ['a' => $alice, 'b' => $bob, 's' => "Spam $i", 'm' => 'x']);
        }
        $r = $this->web('POST', '/messages/send', ['csrf_token' => $this->csrf('/messages/compose'), 'recipient' => 'Mail Bob', 'subject' => 'One more', 'body' => 'x']);
        $this->assertPage($this->web('GET', $r['location']), 'rate limited', ["Message limit reached ($limit per hour)"]);
        $this->assertNull($this->db()->fetchOne("SELECT 1 AS x FROM messages WHERE subject = 'One more'"), 'not sent');

        // Signed out: back to the front page.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->assertSame('/', $this->web('GET', '/messages')['location']);
    }

    /** Issue #249: tick messages on Inbox or Sent and delete them in one go. */
    public function testPlayerMailBulkDelete(): void
    {
        $alice = $this->makePlayer('Bulk Alice');
        $bob = $this->makePlayer('Bulk Bob');
        $cara = $this->makePlayer('Bulk Cara');
        $add = function (int $from, int $to, string $subject): int {
            return (int)$this->db()->fetchOne('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m) RETURNING message_id',
                ['f' => $from, 't' => $to, 's' => $subject, 'm' => 'x'])['message_id'];
        };
        $in = [$add($bob, $alice, 'Inbox one'), $add($bob, $alice, 'Inbox two'), $add($cara, $alice, 'Inbox three')];
        $out = [$add($alice, $bob, 'Sent one'), $add($alice, $cara, 'Sent two')];
        $others = $add($bob, $cara, 'Not for Alice');
        $deleted = fn(int $id): array => $this->db()->fetchOne('SELECT deleted_by_sender AS s, deleted_by_recipient AS r FROM messages WHERE message_id = :id', ['id' => $id]) ?? ['s' => null, 'r' => null];

        $this->login($alice);
        $inbox = $this->web('GET', '/messages');
        $this->assertPage($inbox, 'inbox with checkboxes', ['id="select-all"', 'Delete selected', '/messages/delete-selected', 'name="return_to" value="inbox"',
            '/assets/js/messages.js', 'name="ids[]" value="' . $in[0] . '"', 'form="bulk-delete"']);
        $this->assertPage($this->web('GET', '/messages/sent'), 'sent with checkboxes', ['id="select-all"', 'Delete selected', 'name="return_to" value="sent"', 'name="ids[]" value="' . $out[0] . '"']);
        $this->assertSame(200, $this->web('GET', '/assets/js/messages.js')['status'], 'the script is served');
        $csrf = $this->csrf('/messages');

        // Bad CSRF changes nothing.
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => 'nope', 'return_to' => 'inbox', 'ids' => [$in[0]]]);
        $this->assertSame('/messages', $r['location']);
        $this->assertPage($this->web('GET', '/messages'), 'bad csrf', ['That page had expired. Reload it and try again.']);
        $this->assertFalse((bool)$deleted($in[0])['r'], 'bad CSRF deletes nothing');

        // Nothing selected, or only junk ids.
        foreach ([[], ['ids' => []], ['ids' => ['abc', '0', '-4']], ['ids' => 'x']] as $form) {
            $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $csrf, 'return_to' => 'inbox'] + $form);
            $this->assertSame('/messages', $r['location']);
            $this->assertPage($this->web('GET', '/messages'), 'nothing selected', ['No messages selected']);
        }
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $csrf, 'return_to' => 'inbox', 'ids' => range(1, 501)]);
        $this->assertPage($this->web('GET', $r['location']), 'too many', ['Too many messages selected']);

        // Inbox: two of hers, one that is in her Sent folder (ignored here), someone else's, and one that does not exist.
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $csrf, 'return_to' => 'inbox', 'ids' => [$in[0], $in[2], $out[0], $others, 999999]]);
        $this->assertSame('/messages', $r['location']);
        $page = $this->web('GET', '/messages');
        $this->assertPage($page, 'inbox after bulk delete', ['2 messages deleted', 'Inbox two']);
        $this->assertNotContains('Inbox one', $page['body']);
        $this->assertNotContains('Inbox three', $page['body']);
        $this->assertTrue((bool)$deleted($in[0])['r'] && !$deleted($in[0])['s'], 'recipient side only');
        $this->assertFalse((bool)$deleted($in[1])['r'], 'not ticked: kept');
        $this->assertFalse((bool)$deleted($out[0])['s'], 'a sent message is not deleted from the Inbox page');
        $this->assertTrue(!$deleted($others)['s'] && !$deleted($others)['r'], 'a message between other players is untouched');

        // Only ids that are not hers: nothing is deleted.
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $csrf, 'return_to' => 'inbox', 'ids' => [$others, $out[1]]]);
        $this->assertPage($this->web('GET', $r['location']), 'only foreign ids', ['No messages deleted']);

        // Sent: one message, by the singular wording; the recipient still has it.
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $csrf, 'return_to' => 'sent', 'ids' => [$out[0], $in[1]]]);
        $this->assertSame('/messages/sent', $r['location']);
        $page = $this->web('GET', '/messages/sent');
        $this->assertPage($page, 'sent after bulk delete', ['1 message deleted', 'Sent two']);
        $this->assertNotContains('Sent one', $page['body']);
        $this->assertTrue((bool)$deleted($out[0])['s'] && !$deleted($out[0])['r'], 'sender side only');
        $this->assertFalse((bool)$deleted($in[1])['r'], 'an inbox message is not deleted from the Sent page');

        // A message deleted on both sides is removed for good.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($bob);
        $r = $this->web('POST', '/messages/delete-selected', ['csrf_token' => $this->csrf('/messages'), 'return_to' => 'sent', 'ids' => [$in[0], $in[1], $in[2]]]);
        $this->assertPage($this->web('GET', $r['location']), 'bob sent', ['2 messages deleted']);
        $this->assertNull($this->db()->fetchOne('SELECT 1 AS x FROM messages WHERE message_id = :id', ['id' => $in[0]]), 'deleted on both sides: gone');
        $this->assertTrue((bool)$deleted($in[1])['s'] && !$deleted($in[1])['r'], 'the recipient still has the other one');
    }

    public function testTeamPagesAndTreasury(): void
    {
        $founder = $this->makePlayer('Guild Boss', ['credits' => 200000, 'turns_used' => 1000]);   // deposits meet the transfer limits (issue #265)
        $member = $this->makePlayer('Guild Hand', ['credits' => 50000]);
        $this->login($founder);
        $this->assertPage($this->web('GET', '/teams'), 'teams', ['Teams', 'shared treasury']);
        $this->assertPage($this->web('GET', '/teams/create'), 'team create');
        $r = $this->web('POST', '/teams/store', ['csrf_token' => $this->csrf('/teams/create'), 'team_name' => 'Iron Ring', 'description' => 'We trade.']);
        $teamId = (int)$this->ship($founder)['team'];
        $this->assertTrue($teamId > 0, 'team created');
        $this->assertSame("/teams/$teamId", $r['location']);
        $page = $this->web('GET', "/teams/$teamId");
        $this->assertPage($page, 'team page', ['Iron Ring', 'Team Treasury', 'Daily withdrawal limit', 'Founder Controls']);
        $csrf = $this->csrf("/teams/$teamId");
        $this->web('POST', "/teams/$teamId/invite", ['csrf_token' => $csrf, 'player_name' => 'Guild Hand']);
        $this->web('POST', '/teams/treasury/deposit', ['csrf_token' => $csrf, 'amount' => 80000]);
        $this->web('POST', '/teams/treasury/limit', ['csrf_token' => $csrf, 'limit' => 5000]);
        $this->web('POST', "/teams/$teamId/update", ['csrf_token' => $csrf, 'description' => 'We trade.', 'team_desc' => 'Meet at sector 7']);
        $this->assertSame(120000, (int)$this->ship($founder)['credits']);
        $this->assertPage($this->web('GET', "/teams/$teamId"), 'team page after deposit', ['80,000', 'Set member limit', 'Guild Hand', 'Meet at sector 7']);

        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($member);
        $teams = $this->web('GET', '/teams');
        $this->assertPage($teams, 'teams with invitation', ['Iron Ring']);
        $this->assertTrue((bool)preg_match('#/teams/invitations/(\d+)/accept#', $teams['body'], $m), 'invitation listed');
        $this->web('POST', "/teams/invitations/{$m[1]}/accept", ['csrf_token' => $this->csrf('/teams')]);
        $this->assertSame($teamId, (int)$this->ship($member)['team']);
        $page = $this->web('GET', "/teams/$teamId");
        $this->assertPage($page, 'member team page', ['Team Treasury', 'you have 5,000 left today', 'Meet at sector 7']);
        $this->assertNotContains('Founder Controls', $page['body']);
        $csrf = $this->csrf("/teams/$teamId");
        $this->web('POST', '/teams/treasury/withdraw', ['csrf_token' => $csrf, 'amount' => 6000]);
        $this->assertSame(50000, (int)$this->ship($member)['credits'], 'over the daily limit');
        $this->web('POST', '/teams/treasury/withdraw', ['csrf_token' => $csrf, 'amount' => 5000]);
        $this->assertSame(55000, (int)$this->ship($member)['credits']);
        $this->web('POST', "/teams/$teamId/messages", ['csrf_token' => $csrf, 'message' => 'Thanks boss']);
        $this->assertPage($this->web('GET', "/teams/$teamId"), 'team chat', ['Thanks boss', 'Withdrawal']);

        // Outsiders do not see the treasury.
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($this->makePlayer('Outsider'));
        $page = $this->web('GET', "/teams/$teamId");
        $this->assertPage($page, 'outsider team page', ['Iron Ring']);
        $this->assertNotContains('Team Treasury', $page['body']);
    }
    public function testNavigationComputerAndLongRangeScan(): void
    {
        $me = $this->makePlayer('Navigator', ['sector' => 5, 'turns' => 50]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/main'), 'main with plot form', ['Plot a course (warp or realspace) to sector', 'Long-range scan']);
        $this->assertPage($this->web('GET', '/galaxy?sector=12'), 'galaxy plot link', ['Plot course to selected sector', '/navigation?to=12']);
        $this->assertPage($this->web('GET', '/navigation'), 'navigation', ['Navigation Computer', 'Destination sector']);
        $plot = $this->web('GET', '/navigation?to=9');
        $this->assertPage($plot, 'plotted course', ['Course to sector 9', 'Engage autopilot', 'Sector 7']);
        $this->assertPage($this->web('GET', '/navigation?to=999'), 'no such sector', ['There is no sector 999']);
        $go = $this->web('POST', '/navigation/go', ['csrf_token' => $this->csrf('/navigation?to=9'), 'target' => 9]);
        $this->assertSame('/main', $go['location']);
        $this->assertSame(9, (int)$this->ship($me)['sector']);
        $this->assertPage($this->web('GET', '/main'), 'main after autopilot', ['Arrived in sector 9']);

        $this->assertPage($this->web('GET', '/scan'), 'sector scan', ['Sector Scan', 'Long-range scan']);
        $this->assertPage($this->web('GET', '/scan/long-range'), 'long-range scan page', ['Long-Range Scan', 'Run long-range scan']);
        $turns = (int)$this->ship($me)['turns'];
        $run = $this->web('POST', '/scan/long-range', ['csrf_token' => $this->csrf('/scan/long-range')]);
        $this->assertSame('/scan/long-range', $run['location']);
        $this->assertSame($turns - 1, (int)$this->ship($me)['turns']);
        $this->assertPage($this->web('GET', '/scan/long-range'), 'long-range results', ['Scan from sector 9', '4 sectors within 2 jumps', 'Plot course']);
    }
    public function testRealspaceJumpFromTheWeb(): void
    {
        $me = $this->makePlayer('Deep Spacer', ['sector' => 5, 'turns' => 500, 'engines' => 10]);
        $this->login($me);
        $page = $this->web('GET', '/navigation?to=15');
        $this->assertPage($page, 'navigation with realspace', ['Realspace jump to sector 15', 'light-years', 'Jump through realspace', 'Course to sector 15']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe WHERE x IS NULL')['c'], 'positions filled in on first use');
        $quote = $this->svc('realspaceService')->quote($this->ship($me), 15);
        $r = $this->web('POST', '/navigation/realspace', ['csrf_token' => $this->csrf('/navigation?to=15'), 'target' => 15]);
        $this->assertSame('/main', $r['location']);
        $this->assertSame(15, (int)$this->ship($me)['sector']);
        $this->assertSame(500 - $quote['turns_needed'], (int)$this->ship($me)['turns']);
        $this->assertPage($this->web('GET', '/main'), 'main after the jump', ['Realspace jump to sector 15']);
        $this->assertPage($this->web('GET', '/galaxy?sector=3'), 'galaxy map', ['Sectors are drawn where they are in space', 'id="map-jump"', '"realspace":{']);
        $this->assertPage($this->web('GET', '/traderoutes'), 'trade routes', ['<option value="realspace">realspace</option>']);
        $this->db()->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $me]);
        $r = $this->web('POST', '/navigation/realspace', ['csrf_token' => $this->csrf('/navigation?to=3'), 'target' => 3]);
        $this->assertSame('/navigation?to=3', $r['location']);
        $this->assertPage($this->web('GET', '/navigation?to=3'), 'refused jump', ['Not enough turns for that jump']);
    }

    public function testSharingAPlanetForTeamTradeRoutes(): void
    {
        $owner = $this->makePlayer('Planet Keeper', ['sector' => 5]);
        $member = $this->makePlayer('Route Runner', ['sector' => 5]);
        $teams = new \BNT\Models\Team($this->db());
        $teamId = (int)$teams->create($owner, 'Supply Line');
        $teams->addMember($member, $teamId);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, ore) VALUES ('Depot', 5, :o, 300)", ['o' => $owner]);
        $planetId = (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Depot'")['planet_id'];
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $planetId, 'id' => $owner]);

        $this->login($owner);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'planet manage', ['Share with your team', 'Share with Supply Line']);
        $r = $this->web('POST', "/planet/share/$planetId", ['csrf_token' => $this->csrf("/planet/manage/$planetId"), 'shared' => '1']);
        $this->assertSame("/planet/manage/$planetId", $r['location']);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'planet shared', ['Shared with Supply Line', 'Stop sharing']);
        $this->assertSame($teamId, (int)$this->db()->fetchOne('SELECT corp FROM planets WHERE planet_id = :p', ['p' => $planetId])['corp']);

        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->login($member);
        $this->assertPage($this->web('GET', '/traderoutes'), 'trade routes', ['Depot', 'team, Planet Keeper']);
    }

    public function testWebPlanetTransferUsesTheShipTypeCargoSpace(): void
    {
        // A Merchant's hull-0 holds are 200 (100 x 2.0); the web page used to allow only 100.
        $owner = $this->makePlayer('Hauler', ['sector' => 5, 'ship_type' => 'merchant', 'hull' => 0, 'ship_ore' => 0,
            'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, ore) VALUES ('Mine', 5, :o, 500)", ['o' => $owner]);
        $planetId = (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Mine'")['planet_id'];
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $planetId, 'id' => $owner]);

        $this->login($owner);
        $form = fn(int $n) => ['csrf_token' => $this->csrf("/planet/manage/$planetId"), 'direction' => 'to_ship',
            'resource_type' => 'ore', 'amount' => (string)$n];
        $this->web('POST', "/planet/transfer/$planetId", $form(150));
        $this->assertSame(150, (int)$this->ship($owner)['ship_ore'], 'a Merchant can load past 100 holds');
        $this->web('POST', "/planet/transfer/$planetId", $form(60));
        $this->assertSame(150, (int)$this->ship($owner)['ship_ore'], '150 + 60 is more than 200 holds');
        $this->web('POST', "/planet/transfer/$planetId", $form(50));
        $this->assertSame(200, (int)$this->ship($owner)['ship_ore']);
    }

    public function testWebPlanetTransferMovesFightersWithoutWarnings(): void
    {
        // Issue #223: the page read a ships.fighters column that does not exist and printed PHP warnings before the redirect.
        $owner = $this->makePlayer('Garrison', ['sector' => 5, 'ship_fighters' => 80, 'computer' => 0]);
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, fighters) VALUES ('Fort', 5, :o, 60)", ['o' => $owner]);
        $planetId = (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Fort'")['planet_id'];
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $planetId, 'id' => $owner]);

        $this->login($owner);
        $send = function (string $direction, int $n) use ($planetId): array {
            return $this->web('POST', "/planet/transfer/$planetId", ['csrf_token' => $this->csrf("/planet/manage/$planetId"),
                'direction' => $direction, 'resource_type' => 'fighters', 'amount' => (string)$n]);
        };
        $r = $send('to_planet', 30);
        $this->assertSame(302, $r['status']);
        $this->assertSame("/planet/manage/$planetId", $r['location']);
        $this->assertSame('', trim($r['body']), 'nothing is printed before the redirect');
        $this->assertSame([50, 90], [(int)$this->ship($owner)['ship_fighters'], (int)$this->db()->fetchOne('SELECT fighters FROM planets WHERE planet_id = :p', ['p' => $planetId])['fighters']]);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'flash', ['Transferred 30 fighters to planet']);

        $r = $send('to_ship', 40);
        $this->assertSame(302, $r['status']);
        $this->assertSame('', trim($r['body']));
        $this->assertSame(90, (int)$this->ship($owner)['ship_fighters']);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'flash', ['Transferred 40 fighters to ship']);

        // The computer holds 100 fighters: 90 + 20 is too many.
        $this->assertSame(302, $send('to_ship', 20)['status']);
        $this->assertSame(90, (int)$this->ship($owner)['ship_fighters']);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'refused', ['room for only 10 more fighters']);

        $send('to_planet', 0);
        $this->assertPage($this->web('GET', "/planet/manage/$planetId"), 'zero', ['Amount must be positive']);
    }
    /** Issue #268: the Missions page is in the menu and renders its six mission lines; the admin settings list its group. */
    public function testMissionsPageAndItsSettings(): void
    {
        $me = $this->makePlayer('Mission Reader', ['credits' => 1000]);
        $this->login($me);
        $page = $this->web('GET', '/missions');
        $this->assertPage($page, 'missions page', ['<h2>Missions</h2>', 'Trader', 'Merchant', 'Explorer', 'Builder', 'Bounty Hunter', 'Warrior',
            '<progress', 'Nothing to claim right now.', 'href="/missions"']);
        $this->assertContains('href="/missions"', $this->web('GET', '/main')['body'], 'the menu links to Missions on every page');

        $this->svc('playerCounters')->increment($me, 'trades', 60);
        $this->assertPage($this->web('GET', '/missions'), 'a claimable mission', ['Claim 20,000 credits']);
        $r = $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/missions'), 'mission' => 'trader']);
        $this->assertSame('/missions', $r['location']);
        $this->assertSame(21000, (int)$this->ship($me)['credits']);

        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/settings'), 'settings page', ['Goal missions with claimable rewards', 'Trader mission: reward for the first tier']);
    }

    /** Issue #266: a player writes to the admin, the admin reads, answers and closes it, and the daily limit holds. */
    public function testContactTheAdminPlayerPageAndAdminInbox(): void
    {
        $me = $this->makePlayer('Contact Writer', ['credits' => 1000]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/contact-admin'), 'contact page', ['<h2>Contact the admin</h2>', 'New request', 'Report a player',
            'You have sent <strong>0</strong> of 5', 'You have not sent any requests']);
        $this->assertContains('href="/contact-admin"', $this->web('GET', '/status')['body'], 'the Status page links to it');
        $this->assertContains('href="/contact-admin"', $this->web('GET', '/help')['body'], 'the Player Guide page links to it');

        // A form without the token is refused; one with it is stored.
        $form = ['category' => 'bug', 'subject' => 'Port page broken', 'message' => 'It will not load at sector 7.'];
        $r = $this->web('POST', '/contact-admin', $form);
        $this->assertSame('/contact-admin', $r['location']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM contact_requests')['c'], 'no token, nothing stored');
        $token = $this->csrf('/contact-admin');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM contact_requests')['c']);

        // A refused form keeps what was typed.
        $this->web('POST', '/contact-admin', ['csrf_token' => $token, 'category' => 'question', 'subject' => '', 'message' => 'Keep this text please']);
        $this->assertPage($this->web('GET', '/contact-admin'), 'refused form', ['Enter a subject', 'Keep this text please']);

        $r = $this->web('POST', '/contact-admin', ['csrf_token' => $token] + $form);
        $this->assertSame('/contact-admin', $r['location']);
        $this->assertPage($this->web('GET', '/contact-admin'), 'sent', ['Your request was sent to the admin', 'Port page broken',
            'It will not load at sector 7.', 'Waiting for the admin', 'You have sent <strong>1</strong> of 5']);
        $id = (int)$this->db()->fetchOne('SELECT id FROM contact_requests')['id'];

        // Admin side: the inbox, the dashboard reminder, reading and answering.
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/contact'), 'admin inbox', ['Port page broken', 'Contact Writer', 'Bug', 'Unread', '<strong>1</strong> open, <strong>1</strong> unread']);
        $this->assertPage($this->web('GET', '/admin'), 'dashboard', ['1 unread request from players']);
        $this->assertPage($this->web('GET', "/admin/contact/$id"), 'one request', ['Port page broken', 'It will not load at sector 7.', 'Send reply', 'Mark done without a reply']);
        $this->assertPage($this->web('GET', '/admin/contact'), 'read now', ['<strong>0</strong> unread']);
        $this->assertContains('/admin/contact', $this->web('GET', '/admin/universe')['body'], 'the admin menu links to Contact');

        $this->web('POST', "/admin/contact/$id/reply", ['reply' => 'No token', 'close' => '1']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages')['c'], 'a reply without the token sends nothing');
        $adminToken = $this->csrf("/admin/contact/$id");
        $r = $this->web('POST', "/admin/contact/$id/reply", ['csrf_token' => $adminToken, 'reply' => 'Fixed, please try again.', 'close' => '1']);
        $this->assertSame('/admin/contact', $r['location'], 'a reply that closes goes back to the inbox');
        $this->assertSame('done', $this->db()->fetchOne('SELECT status FROM contact_requests WHERE id = :i', ['i' => $id])['status']);
        $this->assertSame('Re: Port page broken', $this->db()->fetchOne('SELECT subject FROM messages WHERE to_id = :i', ['i' => $me])['subject'], 'the player got a message');
        $this->assertPage($this->web('GET', '/admin/contact'), 'open list is empty', ['Nothing here']);
        $this->assertPage($this->web('GET', '/admin/contact?show=done'), 'done list', ['Port page broken', 'Done']);
        $this->web('POST', "/admin/contact/$id/reopen", ['csrf_token' => $adminToken]);
        $this->assertSame('open', $this->db()->fetchOne('SELECT status FROM contact_requests WHERE id = :i', ['i' => $id])['status'], 'opened again');
        $this->web('POST', "/admin/contact/$id/done", ['csrf_token' => $adminToken]);
        $this->assertSame('done', $this->db()->fetchOne('SELECT status FROM contact_requests WHERE id = :i', ['i' => $id])['status'], 'marked done');
        $this->assertSame('/admin/contact', $this->web('GET', '/admin/contact/999999')['location'], 'an unknown request goes back to the inbox');

        // The player sees the answer.
        $this->assertPage($this->web('GET', '/contact-admin'), 'answered', ['Answered', 'The admin wrote:', 'Fixed, please try again.']);

        // The daily limit (the admin's setting) holds, and 0 closes the page.
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Communication', 's' => ['contact.daily_limit' => '1']]);
        $this->assertPage($this->web('GET', '/admin/settings'), 'settings page', ['Contact the admin: requests a player may send in 24 hours']);
        $this->assertPage($this->web('GET', '/contact-admin'), 'limit reached', ['You have sent <strong>1</strong> of 1', 'You have reached the limit']);
        $this->web('POST', '/contact-admin', ['csrf_token' => $token] + $form);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM contact_requests')['c'], 'over the limit, nothing stored');
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Communication', 's' => ['contact.daily_limit' => '0']]);
        $this->assertPage($this->web('GET', '/contact-admin'), 'switched off', ['switched off on this server']);
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Communication', 's' => ['contact.daily_limit' => '5']]);
    }
    public function testAdminSettingsEditor(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/settings'), 'settings page',
            ['Game Settings', 'Starting armour points', 'Interest on deposits, per tick', 'value="0.03"', 'Save bank', '0 changed from the defaults']);

        $r = $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'New players',
            's' => ['game.start_armor' => '55', 'game.start_turns' => (string)self::$config['game']['start_turns']]]);
        $this->assertSame('/admin/settings#New%20players', $r['location']);
        $this->assertPage($this->web('GET', '/admin/settings'), 'saved', ['Saved: Starting armour points = 55', 'value="55"', '1 changed from the defaults', 'reset</button>']);

        // A whole group is refused when one value is wrong.
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Bank',
            's' => ['ibank.interest' => '0.05', 'ibank.transfer_fee' => '150']]);
        $this->assertPage($this->web('GET', '/admin/settings'), 'refused', ['Nothing saved. Fee on player-to-player transfers: must be between 0% and 100%']);
        $this->assertNull($this->db()->fetchOne("SELECT value FROM npc_settings WHERE key = 'ibank.interest'") ?: null);

        // A setting from another group in the same post is ignored.
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Bank',
            's' => ['ibank.interest' => '0.05', 'game.max_turns' => '1']]);
        $this->assertSame('0.0005', $this->db()->fetchOne("SELECT value FROM npc_settings WHERE key = 'ibank.interest'")['value']);
        $this->assertNull($this->db()->fetchOne("SELECT value FROM npc_settings WHERE key = 'game.max_turns'") ?: null);

        // New players get the changed value at once.
        $jar = self::$jar;
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->web('POST', '/register', ['csrf_token' => $this->csrf('/'), 'email' => 'fresh@example.com', 'password' => 'password123',
            'character_name' => 'Fresh Face', 'ship_type' => 'balanced']);
        @unlink(self::$jar);
        self::$jar = $jar;
        $this->assertSame(55, (int)$this->db()->fetchOne("SELECT armor_pts FROM ships WHERE email = 'fresh@example.com'")['armor_pts']);

        // Reset, and saving the default value also removes the change.
        $this->web('POST', '/admin/settings/reset', ['csrf_token' => $this->csrf('/admin/settings'), 'reset' => 'game.start_armor']);
        $this->assertPage($this->web('GET', '/admin/settings'), 'reset', ['Starting armour points is back to its default']);
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Bank', 's' => ['ibank.interest' => '0.03']]);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM npc_settings')['c']);

        // Feature switches set here and on their own pages are the same setting.
        $this->web('POST', '/admin/settings', ['csrf_token' => $this->csrf('/admin/settings'), 'group' => 'Features', 's' => ['events.enabled' => '0']]);
        $this->assertSame('false', $this->db()->fetchOne("SELECT value FROM npc_settings WHERE key = 'events.enabled'")['value']);
    }

    public function testAdminBansAnnouncementsAndMaintenance(): void
    {
        $player = $this->makePlayer('Rule Breaker');
        $adminJar = self::$jar;
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/bans'), 'admin bans', ['Ban a player or address', 'No active bans', 'Announcements', 'Maintenance']);
        $this->assertPage($this->web('GET', '/admin/announcements'), 'admin announcements', ['New announcement', 'No announcements yet']);
        $this->assertPage($this->web('GET', '/admin/maintenance'), 'admin maintenance', ['Turn on maintenance mode']);
        $this->assertPage($this->web('GET', "/admin/players/$player/edit"), 'player edit', ["/admin/bans?ship=$player"]);
        $this->assertPage($this->web('GET', "/admin/bans?ship=$player"), 'ban form prefilled', ['value="Rule Breaker"']);

        // Announcement banner on game pages.
        $this->web('POST', '/admin/announcements', ['csrf_token' => $this->csrf('/admin/announcements'), 'message' => 'Server restart at 18:00',
            'level' => 'warning', 'hours' => '6', 'post_news' => '1']);
        $this->assertPage($this->web('GET', '/admin/announcements'), 'announcement listed', ['Server restart at 18:00', 'Showing']);
        // The "Show for" list offers 2 and 12 hours in order, and the server stores the matching expiry.
        $this->assertPage($this->web('GET', '/admin/announcements'), 'announcement lengths', [
            '<option value="1">1 hour</option><option value="2">2 hours</option><option value="6">6 hours</option>'
                . '<option value="12">12 hours</option><option value="24" selected>1 day</option>',
        ]);
        foreach ([2, 12] as $hours) {
            $this->web('POST', '/admin/announcements', ['csrf_token' => $this->csrf('/admin/announcements'), 'message' => "Length test $hours",
                'level' => 'info', 'hours' => (string)$hours]);
            $row = $this->db()->fetchOne("SELECT extract(epoch FROM (expires_at - now())) / 60 AS mins FROM announcements WHERE message = :m", ['m' => "Length test $hours"]);
            $this->assertNotNull($row, "announcement for $hours hours stored");
            $this->assertTrue(abs($hours * 60 - (float)$row['mins']) < 2.0, "$hours hours expiry: {$row['mins']} minutes left");
        }
        $this->db()->execute("DELETE FROM announcements WHERE message LIKE 'Length test %'");
        $playerJar = tempnam(sys_get_temp_dir(), 'bntjar');
        self::$jar = $playerJar;
        $this->login($player);
        $this->assertPage($this->web('GET', '/main'), 'main with announcement', ['Important:</strong> Server restart at 18:00']);
        $this->assertPage($this->web('GET', '/news'), 'news', ['Announcement: Server restart at 18:00']);

        // A ban signs the player out and blocks logging in again.
        self::$jar = $adminJar;
        $r = $this->web('POST', '/admin/bans', ['csrf_token' => $this->csrf('/admin/bans'), 'player' => 'rule breaker', 'ip' => '',
            'reason' => 'Botting', 'duration' => '72']);
        $this->assertSame('/admin/bans', $r['location']);
        $this->assertPage($this->web('GET', '/admin/bans'), 'ban listed', ['Rule Breaker banned until', 'Botting', 'Lift']);
        $this->assertPage($this->web('GET', '/admin/players'), 'players list', ['Banned']);
        self::$jar = $playerJar;
        $r = $this->web('GET', '/main');
        $this->assertSame(403, $r['status']);
        $this->assertContains('This account is suspended until', $r['body']);
        $this->assertContains('Reason: Botting', $r['body']);
        $this->assertSame('/', $this->web('GET', '/main')['location'], 'signed out');
        $email = $this->ship($player)['email'];
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/', $r['location']);
        $this->assertContains('This account is suspended', $this->web('GET', '/')['body']);

        self::$jar = $adminJar;
        $banId = (int)$this->db()->fetchOne('SELECT id FROM bans')['id'];
        $this->web('POST', "/admin/bans/$banId/lift", ['csrf_token' => $this->csrf('/admin/bans'), 'note' => 'Appeal']);
        $this->assertPage($this->web('GET', '/admin/bans'), 'ban lifted', ['No active bans', 'Lifted', 'Appeal']);
        self::$jar = $playerJar;
        $this->login($player);

        // Maintenance mode locks players out; the admin can still play.
        self::$jar = $adminJar;
        $this->web('POST', '/admin/maintenance', ['csrf_token' => $this->csrf('/admin/maintenance'), 'enabled' => '1',
            'message' => 'Upgrading the servers.', 'until' => '18:00 UTC']);
        $this->assertPage($this->web('GET', '/admin/maintenance'), 'maintenance on', ['Maintenance mode is ON', 'Upgrading the servers.']);
        self::$jar = $playerJar;
        foreach (['/main', '/'] as $path) {
            $r = $this->web('GET', $path);
            $this->assertSame(503, $r['status'], "$path during maintenance");
            $this->assertContains('Upgrading the servers. Expected back: 18:00 UTC.', $r['body']);
        }
        self::$jar = $adminJar;
        $this->login($player);
        $this->assertPage($this->web('GET', '/main'), 'admin plays during maintenance', ['Maintenance mode is on']);
        $this->web('POST', '/admin/maintenance', ['csrf_token' => $this->csrf('/admin/maintenance'), 'enabled' => '0']);
        self::$jar = $playerJar;
        $page = $this->web('GET', '/main');
        $this->assertPage($page, 'reopened');
        $this->assertNotContains('Maintenance mode is on', $page['body']);
    }
    public function testIronmanFallenCommander(): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24]])]);
        $gone = $this->makePlayer('Gone');
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, fighters) VALUES ('Ruin', 5, :o, 40)", ['o' => $gone]);
        $ruin = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $player = $this->makePlayer('Victim', ['sector' => 5, 'ship_colonists' => 200]);
        $this->login($player);

        // Derelict planets are fought for: no landing or colonising while their fighters stand.
        $this->svc('combatModel')->destroyShip($gone);
        $this->assertPage($this->web('GET', '/main'), 'main', ['Derelict', 'Salvage', 'Wreck of', 'Scoop (1 turn)']);
        $credits = (int)$this->ship($player)['credits'];
        $wreck = (int)$this->db()->fetchOne('SELECT salvage_id FROM salvage')['salvage_id'];
        $this->assertSame('/main', $this->web('POST', "/salvage/$wreck/claim", ['csrf_token' => $this->csrf('/main')])['location']);
        $this->assertContains('You scooped', $this->web('GET', '/main')['body']);
        $this->assertTrue((int)$this->ship($player)['credits'] > $credits, 'salvage credits');
        $r = $this->web('POST', "/planet/colonize/$ruin", ['csrf_token' => $this->csrf("/planet/$ruin")]);
        $this->assertContains('still has 40 fighters', $this->web('GET', "/planet/$ruin")['body']);
        $this->web('POST', "/land/$ruin", ['csrf_token' => $this->csrf('/main')]);
        $this->assertContains('fighters still guard it', $this->web('GET', '/main')['body']);
        $this->assertFalse((bool)$this->ship($player)['on_planet']);

        // Once destroyed the player sees only the Fallen Commander page, the news and the rankings.
        $this->svc('combatModel')->destroyShip($player);
        $this->assertSame('/fallen', $this->web('GET', '/main')['location']);
        $this->assertSame('/fallen', $this->web('GET', '/port')['location']);
        $this->assertPage($this->web('GET', '/fallen'), 'fallen', ['Fallen Commander', 'Sudden Death / Ironman', 'You can start over with a new ship at']);
        $this->assertPage($this->web('GET', '/news'), 'news while fallen');
        $this->assertPage($this->web('GET', '/ranking'), 'rankings while fallen');
        $this->assertNotContains('/fallen/restart', $this->web('GET', '/fallen')['body'], 'no restart button during the cooldown');

        // Signing in again lands on the same page; after the cooldown they start over.
        $this->web('GET', '/logout');
        $email = $this->ship($player)['email'];
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $email, 'password' => 'password123']);
        $this->assertSame('/fallen', $r['location']);
        $this->db()->execute("UPDATE ships SET respawn_at = now() - interval '1 minute' WHERE ship_id = :id", ['id' => $player]);
        $this->assertPage($this->web('GET', '/fallen'), 'ready', ['Start over']);
        $this->assertSame('/main', $this->web('POST', '/fallen/restart', ['csrf_token' => $this->csrf('/fallen')])['location']);
        $this->assertPage($this->web('GET', '/main'), 'back in the game', ['A new ship is waiting for you in sector 1']);
        $this->assertSame('/main', $this->web('GET', '/fallen')['location'], 'the page is only for the fallen');
    }

    public function testUniverseCanBeCreatedAndResetFromTheAdminPages(): void
    {
        // A fresh install: no universe yet.
        $this->db()->execute('TRUNCATE universe, links, planets, planet_scans, planet_market_goods, planet_markets, sector_defence, traderoutes, salvage RESTART IDENTITY');
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin'), 'dashboard', ['No universe yet']);
        $this->assertPage($this->web('GET', '/admin/universe'), 'universe page empty', ['Create the universe', 'Create universe', 'Map layout',
            '<option value="concentric_rings">Concentric Rings</option>', '<option value="the_gauntlet">The Gauntlet</option>',
            '<option value="dead_end_tycoon">Dead-End Tycoon</option>', 'name="modifiers[ironman]"', 'Sudden Death / Ironman', 'name="modifiers[scarcity]"', 'name="modifiers[scarcity_quota_min]"', 'name="modifiers[fuel_starved]"', 'name="modifiers[fuel_starved_energy_per_jump]"', 'name="modifiers[wreck_fields]"', 'name="modifiers[wreck_fields_percent]"',
            'Game mode', '<option value="standard" selected>Standard - The classic game</option>', 'name="round[blitz][target_score]"',
            '<option value="citadel_control">Citadel Control - King of the hill</option>', '<option value="xenobe_swarm">Xenobe Swarm - Co-op against the Xenobe</option>', '<option value="cold_war">Cold War - The tech race</option>', '<option value="pirate_havens">Pirate Havens - The no-port economy</option>',
            // A mode with variants: the variant is picked next.
            '<select name="game_variant[xenobe_swarm]" class="game-variant-select"', '<option value="xenobe_swarm">Extermination - Co-op extermination</option>',
            '<option value="xenobe_last_stand">Last Stand - Co-op defence</option>', '<option value="cold_war_ascension">Ascension - The upgrade race</option>',
            '<option value="pirate_bounty_target">Bounty Target - Most wanted</option>', 'name="round[xenobe_last_stand][core_raiders]"', '<option value="asymmetric_factions">Asymmetric Factions - Empire against Rebels</option>']);
        $r = $this->web('POST', '/admin/universe/create', ['csrf_token' => $this->csrf('/admin/universe'), 'sectors' => '3', 'planets' => '5']);
        $this->assertSame('/admin/universe', $r['location']);
        $this->assertContains('needs 10 to', $this->web('GET', '/admin/universe')['body']);
        $this->web('POST', '/admin/universe/create', ['csrf_token' => $this->csrf('/admin/universe'), 'sectors' => '30', 'planets' => '5']);
        $page = $this->web('GET', '/admin/universe');
        $this->assertPage($page, 'universe created', ['Universe created: 30 sectors, 5 planets (Standard, Random Web (standard map))', 'Danger zone: reset the universe', 'Round 1:</strong> Standard']);
        $this->assertNotContains('No universe yet', $this->web('GET', '/admin')['body']);

        // Reset: the admin password and the word RESET are both required.
        $player = $this->makePlayer('Survivor', ['sector' => 12, 'credits' => 4242]);
        $form = fn(array $over) => $over + ['csrf_token' => $this->csrf('/admin/universe'), 'mode' => 'keep_players',
            'sectors' => '25', 'planets' => '3', 'admin_password' => 'secret', 'confirm' => 'RESET'];
        $this->web('POST', '/admin/universe/regenerate', $form(['admin_password' => 'guess']));
        $this->assertContains('Wrong admin password', $this->web('GET', '/admin/universe')['body']);
        $this->web('POST', '/admin/universe/regenerate', $form(['confirm' => 'reset please']));
        $this->assertContains('Type RESET to confirm', $this->web('GET', '/admin/universe')['body']);
        $this->web('POST', '/admin/universe/regenerate', $form(['mode' => '']));
        $this->assertSame(30, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe')['c'], 'nothing changed yet');

        // An unknown mode or a setting out of range changes nothing.
        $this->web('POST', '/admin/universe/regenerate', $form(['game_mode' => 'chess']));
        $this->assertContains('Choose a game mode', $this->web('GET', '/admin/universe')['body']);
        $this->web('POST', '/admin/universe/regenerate', $form(['game_mode' => 'blitz', 'round' => ['blitz' => ['round_hours' => '0']]]));
        $this->assertContains('Round length (hours) must be a whole number from 1 to 8,760', $this->web('GET', '/admin/universe')['body']);
        $this->assertSame(30, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe')['c']);

        // Only the chosen mode's fields count: Blitz with a 24-hour round, the Standard fields ignored.
        $this->web('POST', '/admin/universe/regenerate', $form(['layout' => 'concentric_rings', 'game_mode' => 'blitz',
            'round' => ['blitz' => ['round_hours' => '24', 'max_turns' => '300'], 'standard' => ['round_hours' => '5']]]));
        $this->assertPage($this->web('GET', '/admin/universe'), 'universe reset', ['A new universe of 25 sectors and 3 planets (Blitz, Concentric Rings) was created',
            'Concentric Rings, 25 sectors', '<option value="concentric_rings" selected>', 'Round 2:</strong> Blitz',
            '<option value="blitz" selected>', 'name="round[blitz][max_turns]" min="1" max="1000000" step="1" value="300"']);
        $round = $this->db()->fetchOne('SELECT game_mode, settings FROM rounds ORDER BY round_id DESC LIMIT 1');
        $this->assertSame('blitz', $round['game_mode']);
        $this->assertSame(24, json_decode($round['settings'], true)['round_hours']);
        $this->assertSame('super', $this->db()->fetchOne('SELECT port_type FROM universe WHERE sector_id = 1')['port_type']);
        $this->assertSame(25, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe')['c']);
        $this->assertSame(1, (int)$this->ship($player)['sector']);
        $this->assertSame(4242, (int)$this->ship($player)['credits']);
        $this->login($player);
        $this->assertPage($this->web('GET', '/main'), 'player after reset', ['Sector 1', 'Blitz</strong> round', 'Round details']);
        $this->assertPage($this->web('GET', '/round'), 'round page', ['This Round: Blitz', 'First to the billions',
            'Concentric Rings', 'Most turns a ship can bank', '300', 'Target team score', '100,000', 'Production (times normal)', '5x']);

        // A variant: Xenobe Swarm, then Last Stand; only the variant's fields count.
        $this->web('POST', '/admin/universe/regenerate', $form(['game_mode' => 'xenobe_swarm', 'game_variant' => ['xenobe_swarm' => 'xenobe_last_stand'],
            'round' => ['xenobe_last_stand' => ['wave_size' => '5'], 'xenobe_swarm' => ['hives' => '9']]]));
        $this->assertPage($this->web('GET', '/admin/universe'), 'variant reset', ['(Xenobe Swarm: Last Stand, Random Web (standard map)', 'Round 3:</strong> Xenobe Swarm: Last Stand',
            '<option value="xenobe_swarm" selected>', '<option value="xenobe_last_stand" selected>']);
        $round = $this->db()->fetchOne('SELECT game_mode, settings, swarm_core FROM rounds ORDER BY round_id DESC LIMIT 1');
        $this->assertSame(['xenobe_last_stand', 5], [$round['game_mode'], json_decode($round['settings'], true)['wave_size']]);
        $this->assertSame(5, count(json_decode((string)$round['swarm_core'], true)));
        $this->assertPage($this->web('GET', '/round'), 'last stand round page', ['This Round: Xenobe Swarm: Last Stand', 'The last stand', 'No wave has come in yet']);
    }

    public function testTheRoundsRulesAreShownWhereTheyApply(): void
    {
        $me = $this->makePlayer('Diplomat', ['sector' => 3]);
        \BNT\Services\GameRules::startRound($this->db(), 'cold_war', ['round_hours' => 720, 'ceasefire_percent' => 50, 'upgrade_cost_percent' => 200], 'random_web', []);
        $this->login($me);
        $this->assertPage($this->web('GET', '/combat'), 'combat rules', ['data-rule="no_pvp"', 'ceasefire holds for another', 'All the rules this round']);
        $this->assertPage($this->web('GET', '/upgrades'), 'upgrade rules', ['data-rule="upgrade_prices"', 'Ship upgrades cost 200% of the normal price this round.']);
        $this->assertNotContains('rule-notices', $this->web('GET', '/messages')['body']);
        $this->assertNotContains('data-rule="upgrade_prices"', $this->web('GET', '/combat')['body']);
        $this->assertPage($this->web('GET', '/round'), 'round rules', ['Rules this round', '(shown on Combat, Defenses)', '(shown on Upgrades)']);
    }

    public function testEndingTheRoundLocksTheGameAndShowsTheResults(): void
    {
        $player = $this->makePlayer('Victor', ['credits' => 9000000]);
        $this->makePlayer('Runner Up', ['credits' => 1000]);
        \BNT\Services\GameRules::startRound($this->db(), 'blitz', ['round_hours' => 48, 'target_score' => 100000], 'random_web', []);
        $this->login($player);
        $this->assertPage($this->web('GET', '/round'), 'standings while running', ['Standings', 'Victor', 'Runner Up', 'updated every minute']);
        $this->assertPage($this->web('GET', '/hall-of-fame'), 'empty hall', ['Hall of Fame', 'No round has finished yet']);

        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/universe'), 'end round form', ['End the round now', '/admin/universe/end-round']);
        $this->web('POST', '/admin/universe/end-round', ['csrf_token' => $this->csrf('/admin/universe'), 'admin_password' => 'guess']);
        $this->assertContains('Wrong admin password: the round was not ended', $this->web('GET', '/admin/universe')['body']);
        $this->web('POST', '/admin/universe/end-round', ['csrf_token' => $this->csrf('/admin/universe'), 'admin_password' => 'secret']);
        $page = $this->web('GET', '/admin/universe');
        $this->assertPage($page, 'round ended', ['The round is over: Victor wins', 'Victor won with', 'The game is locked until you start the next round']);
        $this->assertNotContains('/admin/universe/end-round', $page['body']);
        $this->web('GET', '/admin/logout');

        $this->assertPage($this->web('GET', '/main'), 'banner', ['The round is over.', 'Victor won with a score of', 'Blitz</strong> round &middot; over']);
        $r = $this->web('POST', '/move/6', ['csrf_token' => $this->csrf('/main')]);
        $this->assertSame(409, $r['status']);
        $this->assertContains('No more moves, trades or fights until the next round starts', $r['body']);
        $this->assertSame(5, (int)$this->ship($player)['sector']);
        $this->assertPage($this->web('GET', '/round'), 'results', ['The round is over.', 'Victor won: they led when the administrators closed the round',
            'Final standings', 'Runner Up']);
        $this->assertPage($this->web('GET', '/hall-of-fame'), 'hall', ['Round 1: Blitz', 'Winner: Victor', 'Runner Up']);
        $this->assertPage($this->web('GET', '/news'), 'news', ['Victor wins the round']);
    }

    public function testAdminPerformanceAndBackupPages(): void
    {
        // The performance page lists only the ten slowest and busiest routes, so start from an empty tally: the earlier tests' traffic
        // (which grows with every test added) must not push the admin login out of those lists.
        $this->db()->execute('TRUNCATE request_metrics');
        $this->assertSame('/admin/login', $this->web('GET', '/admin/backups')['location'], 'admin only');
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/performance'), 'performance', ['Server performance', 'Last 24 hours', 'Slowest routes',
            '<code>POST /admin/login</code>', 'Scheduled tasks', 'Last result', 'Largest tables', 'PHP and the machine', '/admin/backups']);
        $this->assertGreaterThan(0, (int)$this->db()->fetchOne("SELECT SUM(requests) AS n FROM request_metrics WHERE method = 'POST' AND route = '/admin/login'")['n'],
            'requests are timed by route pattern');

        $this->assertPage($this->web('GET', '/admin/backups'), 'backups', ['No backups yet', 'Back up the game', 'Automatic backups are off']);
        $this->makePlayer('Before');
        $r = $this->web('POST', '/admin/backups', ['csrf_token' => $this->csrf('/admin/backups'), 'note' => 'web test']);
        $this->assertSame('/admin/backups', $r['location']);
        $page = $this->web('GET', '/admin/backups');
        $this->assertPage($page, 'backup made', ['Backup bnt-', 'By hand', 'web test', 'Restore this backup']);
        preg_match('/<code>(bnt-[^<]+-manual\.bnt\.gz)<\/code>/', $page['body'], $m);
        $name = $m[1];

        $download = $this->web('GET', "/admin/backups/$name/download");
        $this->assertSame([200, "\x1f\x8b"], [$download['status'], substr($download['body'], 0, 2)], 'a gzip file');

        $this->makePlayer('After');
        $this->web('POST', "/admin/backups/$name/restore", ['csrf_token' => $this->csrf('/admin/backups'), 'confirm' => 'yes']);
        $this->assertPage($this->web('GET', '/admin/backups'), 'not confirmed', ['Nothing restored: type RESTORE to confirm']);
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM ships')['c']);
        $this->web('POST', "/admin/backups/$name/restore", ['csrf_token' => $this->csrf('/admin/backups'), 'confirm' => 'RESTORE']);
        $this->assertPage($this->web('GET', '/admin/backups'), 'restored', ["Restored $name", 'Before a restore']);
        $this->assertSame(['Before'], array_column($this->db()->fetchAll('SELECT character_name FROM ships'), 'character_name'));

        $this->web('POST', "/admin/backups/$name/delete", ['csrf_token' => $this->csrf('/admin/backups')]);
        $this->assertPage($this->web('GET', '/admin/backups'), 'deleted', ["Deleted $name"]);
        $this->assertSame(302, $this->web('GET', "/admin/backups/$name/download")['status'], 'gone');
        $this->assertSame('/admin/backups', $this->web('GET', '/admin/backups/..%2F..%2Fconfig%2Fconfig.php/download')['location'], 'only backup files');
    }

    /** POST a form with one file in a real multipart request. @return array{status: int, body: string, location: ?string} */
    private function webUpload(string $path, array $fields, ?string $file, string $name = 'picture.png'): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        if ($file !== null) {
            $fields['picture'] = new \CURLFile($file, 'image/png', $name);   // the browser's claim is wrong on purpose in some tests
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) ? $m[1] : null];
    }

    /** A picture file for the upload tests (a transparent corner, a solid middle). */
    private function artFile(string $format, int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int)imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, (int)($w / 4), (int)($h / 4), (int)($w * 3 / 4), (int)($h * 3 / 4), (int)imagecolorallocatealpha($img, 30, 160, 90, 0));
        $file = tempnam(sys_get_temp_dir(), 'bntart');
        $this->artTemp[] = $file;
        $format === 'jpeg' ? imagejpeg($img, $file) : imagepng($img, $file);
        return $file;
    }

    /** Issue #166 (part 2): Admin -> Images replaces the game's pictures and restores the shipped ones. */
    public function testAdminImagesPageUploadsAndRestoresPictures(): void
    {
        if (!\BNT\Core\ArtImages::engine()) {
            return;   // this PHP cannot make the test pictures (ArtImagesTest covers the no-WebP case)
        }
        $this->assertSame('/admin/login', $this->web('GET', '/admin/images')['location'], 'admin only');
        $this->assertSame('/admin/login', $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => 'x'], $this->artFile('png', 600, 500))['location'], 'uploading is admin only');
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'nothing stored without admin rights');

        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $page = $this->web('GET', '/admin/images');
        $this->assertPage($page, 'images page', ['Replace any picture', 'Original', 'enctype="multipart/form-data"', 'id="slot-ship-scout"',
            'id="slot-background"', 'id="slot-planet-player"', 'Deep Space background', 'Sector nebula', 'Shipped: 1162 x 1111 px']);
        $this->assertSame(16, substr_count($page['body'], 'class="art-card"'), 'every slot has a card');
        $this->assertPage($page, 'logo card', ['id="slot-logo"', 'Game logo', 'Shipped: 1200 x 403 px']);
        $this->assertNotContains('Restore original</button>', $page['body'], 'no restore button while nothing is uploaded');
        $this->assertNotContains('Custom upload', $page['body']);

        $me = $this->makePlayer('Painter', ['sector' => 5, 'ship_type' => 'scout']);
        $this->login($me);
        $status = $this->web('GET', '/status');
        $this->assertSame(1, preg_match('#class="ship-portrait" src="(/assets/art/ship-scout\.webp\?v=\d+)"#', $status['body'], $shipped), 'the shipped scout picture');
        $originalBytes = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/art/ship-scout.webp');

        // The form needs its token.
        $r = $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => 'wrong'], $this->artFile('png', 600, 500));
        $this->assertSame('/admin/images#slot-ship-scout', $r['location']);
        $this->assertPage($this->web('GET', '/admin/images'), 'bad token', ['That page had expired. Reload it and try again.']);
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'nothing stored with a bad token');
        $r = $this->web('POST', '/admin/images/ship-scout/restore', ['csrf_token' => 'wrong']);
        $this->assertSame('/admin/images#slot-ship-scout', $r['location']);
        $this->assertPage($this->web('GET', '/admin/images'), 'bad token on restore', ['That page had expired. Reload it and try again.']);

        // A refused file is explained and changes nothing: a text file named .png, a wide picture in a square slot.
        $text = tempnam(sys_get_temp_dir(), 'bnttxt');
        file_put_contents($text, '<?php echo "not a picture";');
        $this->artTemp[] = $text;
        $csrf = $this->csrf('/admin/images');
        $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => $csrf], $text, 'evil.png');
        $this->assertPage($this->web('GET', '/admin/images'), 'text refused', ['Scout ship: This is not a PNG, JPEG or WebP picture']);
        $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => $csrf], $this->artFile('png', 1600, 900));
        $this->assertPage($this->web('GET', '/admin/images'), 'wrong shape refused', ['nearly square picture', '1600 x 900']);
        $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => $csrf], null);
        $this->assertPage($this->web('GET', '/admin/images'), 'no file', ['Choose a picture file first']);
        $this->webUpload('/admin/images/not-a-slot/upload', ['csrf_token' => $csrf], $this->artFile('png', 600, 500));
        $this->assertPage($this->web('GET', '/admin/images'), 'unknown slot', ['There is no such picture slot']);
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'nothing was stored');

        // A PNG sent under a .jpg name and a wrong browser type is accepted as the PNG it is.
        $r = $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => $csrf], $this->artFile('png', 600, 500), 'my ship.jpg');
        $this->assertSame('/admin/images#slot-ship-scout', $r['location']);
        $page = $this->web('GET', '/admin/images');
        $this->assertPage($page, 'uploaded', ['Scout ship replaced', 'Custom upload', 'Restore original', 'Your picture: 600 x 500 px']);
        $this->assertSame(1, substr_count($page['body'], 'Restore original</button>'), 'a restore button for the one upload');
        $this->assertSame(['ship-scout.webp'], array_map('basename', glob(self::$artDir . '/*.webp') ?: []), 'stored under the slot name, not the file name');

        // The game shows it, with a version, and /art streams the stored WebP.
        $status = $this->web('GET', '/status');
        $this->assertSame(1, preg_match('#class="ship-portrait" src="(/art/ship-scout\.webp\?v=(\d+))"#', $status['body'], $m), 'the status page shows the upload');
        [, $link, $version] = $m;
        $this->assertSame(1, preg_match('#class="scene-ship" src="/art/ship-scout\.webp\?v=\d+"#', $this->web('GET', '/main')['body']), 'and so does the sector scene');
        $art = $this->artRequest($link);
        $this->assertSame(200, $art['status']);
        $this->assertSame('image/webp', $art['type']);
        $this->assertContains('immutable', $art['cache'], 'a versioned link is kept');
        $this->assertSame(['RIFF', 'WEBP'], [substr($art['body'], 0, 4), substr($art['body'], 8, 4)]);
        $this->assertSame(IMAGETYPE_WEBP, getimagesizefromstring($art['body'])[2]);
        $this->assertSame(304, $this->artRequest($link, ['If-None-Match: ' . $art['etag']])['status'], 'a matching ETag is a 304');
        $this->assertSame('', $this->artRequest($link, [], 'HEAD')['body'], 'HEAD has no body');

        // A new picture in the same slot shows a new version at once.
        $this->webUpload('/admin/images/ship-scout/upload', ['csrf_token' => $csrf], $this->artFile('jpeg', 640, 640), 'second.png');
        $this->assertSame(1, preg_match('#class="ship-portrait" src="/art/ship-scout\.webp\?v=(\d+)"#', $this->web('GET', '/status')['body'], $m2));
        $this->assertTrue((int)$m2[1] > (int)$version, 'the version is newer: ' . $version . ' then ' . $m2[1]);

        // Restore brings the original back; the shipped file was never touched.
        $this->web('POST', '/admin/images/ship-scout/restore', ['csrf_token' => $csrf]);
        $this->assertPage($this->web('GET', '/admin/images'), 'restored', ['the original picture is back', 'Shipped: 1162 x 1111 px']);
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'the upload is deleted');
        $this->assertSame(1, preg_match('#class="ship-portrait" src="([^"]+)"#', $this->web('GET', '/status')['body'], $again), 'the status page shows a picture');
        $this->assertSame($shipped[1], $again[1], 'the shipped link is back');
        $this->assertSame($originalBytes, (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/art/ship-scout.webp'), 'the shipped file is untouched');
        $this->assertSame($originalBytes, $this->artRequest('/art/ship-scout.webp?v=1')['body'], 'an old /art link shows the original again');
        $this->assertSame(404, $this->artRequest('/art/no-such-slot.webp')['status'], 'only slots are served');
        $this->assertSame(404, $this->web('GET', '/art/..%2Fconfig%2Fconfig.webp')['status'], 'no way out of the folder');
        $this->web('POST', '/admin/images/ship-scout/restore', ['csrf_token' => $csrf]);
        $this->assertPage($this->web('GET', '/admin/images'), 'nothing to restore', ['already shows the original picture']);

        // The Deep Space background and the nebula are set in the page's head.
        \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', true);
        try {
            $this->assertSame(1, preg_match('#--ds-bg: url\(\'/assets/art/background\.webp\?v=\d+\'\)#', $this->web('GET', '/planets')['body']), 'the shipped background to start with');
            $this->webUpload('/admin/images/background/upload', ['csrf_token' => $csrf], $this->artFile('png', 1600, 900));
            $this->webUpload('/admin/images/sector-nebula/upload', ['csrf_token' => $csrf], $this->artFile('png', 1536, 1024));
            $planets = $this->web('GET', '/planets');
            $this->assertSame(1, preg_match('#--ds-bg: url\(\'/art/background\.webp\?v=\d+\'\)#', $planets['body']), 'the Deep Space background is the upload');
            $this->assertSame(1, preg_match('#:root \{ --art-nebula: url\(\'/art/sector-nebula\.webp\?v=\d+\'\); \}#', $planets['body']), 'the nebula is the upload');
            $this->assertSame(200, $this->artRequest('/art/background.webp')['status']);
            $this->web('POST', '/admin/images/background/restore', ['csrf_token' => $csrf]);
            $this->web('POST', '/admin/images/sector-nebula/restore', ['csrf_token' => $csrf]);
            $planets = $this->web('GET', '/planets');
            $this->assertSame(1, preg_match('#--ds-bg: url\(\'/assets/art/background\.webp\?v=\d+\'\)#', $planets['body']), 'the shipped background is back');
            $this->assertNotContains('--art-nebula', $planets['body'], 'and the shipped nebula');
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
        }

        // Stations and planets follow the same way: an uploaded planet shows on the planet pages of its owner kind.
        $this->webUpload('/admin/images/planet-player/upload', ['csrf_token' => $csrf], $this->artFile('png', 700, 700));
        $this->webUpload('/admin/images/station-orbital/upload', ['csrf_token' => $csrf], $this->artFile('png', 700, 700));
        $this->db()->execute("UPDATE universe SET port_type = 'ore', is_starbase = FALSE WHERE sector_id = 5");
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Painted', 5, :o)", ['o' => $me]);
        $scene = $this->web('GET', '/main')['body'];
        $this->assertSame(1, preg_match('#class="scene-station" src="/art/station-orbital\.webp\?v=\d+"#', $scene), 'the station upload shows at the port');
        $planet = (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Painted'")['planet_id'];
        $this->assertSame(1, preg_match('#src="/art/planet-player\.webp\?v=\d+"#', $this->web('GET', "/planet/manage/$planet")['body']), 'the player planet upload shows on the management page');
        foreach (['planet-player', 'station-orbital'] as $slot) {
            $this->web('POST', "/admin/images/$slot/restore", ['csrf_token' => $csrf]);
        }
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'no test pictures are left behind');
    }

    /**
     * Issue #309: the front page (the player login) and the admin sign-in page show the game logo in the page's h1, in both page
     * styles, the shipped one to start with and then the admin's upload with its version, and the shipped one again after a restore.
     */
    public function testTheFrontPageAndAdminLoginShowTheLogo(): void
    {
        $shipped = '#<h1 class="front-logo"><img src="(/assets/art/logo\.webp\?v=\d+)" alt="BlackNova Traders" width="(\d+)" height="(\d+)"#';
        $custom = '#<h1 class="front-logo"><img src="(/art/logo\.webp\?v=\d+)" alt="BlackNova Traders" width="(\d+)" height="(\d+)"#';
        $file = dirname(__DIR__, 2) . '/public/assets/art/logo.webp';
        $info = getimagesize($file);
        foreach ([false, true] as $deepSpace) {
            \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', $deepSpace);
            try {
                foreach (['/', '/admin/login'] as $path) {
                    $page = $this->web('GET', $path);
                    $label = "$path in the " . ($deepSpace ? 'Deep Space' : 'classic') . ' style';
                    $this->assertSame(200, $page['status'], "$label status");
                    $this->assertNotContains('Fatal error', $page['body'], "$label must not fail");
                    $this->assertContains($deepSpace ? '<body class="ds">' : '<body>', $page['body'], "$label: the page style");
                    $this->assertSame(1, preg_match($shipped, $page['body'], $m), "$label shows the shipped logo as the heading");
                    $this->assertSame([$info[0], $info[1]], [(int)$m[2], (int)$m[3]], "$label: width and height match the file");
                    $this->assertSame(1, substr_count($page['body'], '<h1'), "$label has one h1");
                    $this->assertSame(200, $this->artRequest($m[1])['status'], "$label: the logo link works");
                }
            } finally {
                \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
            }
        }
        $this->assertContains('/assets/css/space.css', $this->web('GET', '/')['body']);

        if (!\BNT\Core\ArtImages::engine()) {
            return;   // this PHP cannot make the test pictures (ArtImagesTest covers the no-WebP case)
        }
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $csrf = $this->csrf('/admin/images');
        $this->webUpload('/admin/images/logo/upload', ['csrf_token' => $csrf], $this->artFile('png', 800, 800));
        $this->assertPage($this->web('GET', '/admin/images'), 'square refused', ['Game logo: This slot needs a wide picture']);
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'a square picture is not kept as the logo');
        $this->webUpload('/admin/images/logo/upload', ['csrf_token' => $csrf], $this->artFile('png', 900, 300));
        $this->assertPage($this->web('GET', '/admin/images'), 'logo uploaded', ['Game logo replaced', 'Your picture: 900 x 300 px']);

        // The pages are for people who are not signed in: start a new session.
        $signedIn = self::$jar;
        self::$jar = (string)tempnam(sys_get_temp_dir(), 'bntjar');
        foreach (['/', '/admin/login'] as $path) {
            $page = $this->web('GET', $path);
            $this->assertSame(1, preg_match($custom, $page['body'], $m), "$path shows the uploaded logo");
            $this->assertSame([900, 300], [(int)$m[2], (int)$m[3]], "$path: the upload's own size");
            $this->assertSame(200, $this->artRequest($m[1])['status']);
            $this->assertNotContains('/assets/art/logo.webp', $page['body'], "$path no longer links the shipped logo");
        }
        @unlink(self::$jar);
        self::$jar = $signedIn;
        $this->web('POST', '/admin/images/logo/restore', ['csrf_token' => $csrf]);
        $this->assertSame([], glob(self::$artDir . '/*.webp') ?: [], 'the upload is deleted');
        self::$jar = (string)tempnam(sys_get_temp_dir(), 'bntjar');
        $this->assertSame(1, preg_match($shipped, $this->web('GET', '/')['body']), 'the shipped logo is back');
    }

    /** GET or HEAD a picture without a session. @return array{status: int, body: string, type: string, cache: string, etag: string} */
    private function artRequest(string $path, array $headers = [], string $method = 'GET'): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 30,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_NOBODY => $method === 'HEAD']);
        $raw = (string)curl_exec($ch);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        $header = fn(string $name): string => preg_match('/^' . $name . ':\s*(.*?)\r?$/mi', $head, $m) ? $m[1] : '';
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size), 'type' => $header('Content-Type'),
            'cache' => $header('Cache-Control'), 'etag' => $header('ETag')];
    }

    public function testAdminDatabasePageListsAndAppliesMigrations(): void
    {
        $this->db()->execute('TRUNCATE schema_migrations');   // a server set up before migrations were tracked
        $total = count(\BNT\Services\Migrator::ORDER);
        $r = $this->web('GET', '/admin/database');
        $this->assertSame(302, $r['status'], 'admin only');
        $this->assertSame('/admin/login', $r['location']);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin'), 'dashboard', ["$total database migrations pending", '/admin/database']);
        $this->assertPage($this->web('GET', '/admin/database'), 'database page',
            ['add_admin_tools.sql', 'Pending', "Apply $total pending migrations", 'no record of applied migrations', 'add_schema_migrations.sql']);

        // Bad CSRF changes nothing.
        $this->web('POST', '/admin/database/migrate', ['csrf_token' => 'nope']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM schema_migrations')['c']);

        // One file on its own, then the rest.
        $r = $this->web('POST', '/admin/database/migrate', ['csrf_token' => $this->csrf('/admin/database'), 'name' => 'add_admin_tools']);
        $this->assertSame('/admin/database', $r['location']);
        $page = $this->web('GET', '/admin/database');
        $this->assertPage($page, 'one applied', ['Applied 1 migration.', 'migration-results', 'Apply ' . ($total - 1) . ' pending migrations']);
        $this->web('POST', '/admin/database/migrate', ['csrf_token' => $this->csrf('/admin/database')]);
        $page = $this->web('GET', '/admin/database');
        $this->assertPage($page, 'all applied', ['Applied ' . ($total - 1) . ' migrations.', 'Up to date']);
        $this->assertNotContains('Failed:', $page['body']);
        $this->assertNotContains('Pending</span>', $page['body']);
        $this->assertNotContains('database migration', $this->web('GET', '/admin')['body'], 'no reminder once up to date');
        $this->assertSame($total, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM schema_migrations')['c']);
        $this->login($this->makePlayer('Migrated'));
        $this->assertPage($this->web('GET', '/main'), 'game still works after migrating');
    }

    public function testAdminDatabasePageListsAndEndsOpenTransactions(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertNotContains('Open transactions', $this->web('GET', '/admin/database')['body'], 'nothing is listed while no transaction is open');

        $holder = $this->otherConnection();
        try {
            $holder->exec('BEGIN');
            $holderPid = (int)$holder->query('SELECT pg_backend_pid()')->fetchColumn();
            $this->assertNotContains('Open transactions', $this->web('GET', '/admin/database')['body'], 'a transaction that only just began is not listed');
            sleep(\BNT\Services\Migrator::OPEN_TRANSACTION_MIN_AGE + 1);
            $page = $this->web('GET', '/admin/database');
            $this->assertPage($page, 'open transactions', ['Open transactions', 'id="open-transactions"', "<code>$holderPid</code>", 'idle in transaction',
                'action="/admin/database/terminate"', 'name="pid" value="' . $holderPid . '"', 'End connection']);

            // Bad CSRF and a pid that is not listed change nothing.
            $this->web('POST', '/admin/database/terminate', ['csrf_token' => 'nope', 'pid' => (string)$holderPid]);
            $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM pg_stat_activity WHERE pid = :p', ['p' => $holderPid])['c']);
            $r = $this->web('POST', '/admin/database/terminate', ['csrf_token' => $this->csrf('/admin/database'), 'pid' => '1']);
            $this->assertSame('/admin/database', $r['location']);
            $this->assertContains('was left alone', $this->web('GET', '/admin/database')['body']);
            $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM pg_stat_activity WHERE pid = :p', ['p' => $holderPid])['c']);

            // The listed one is ended.
            $this->web('POST', '/admin/database/terminate', ['csrf_token' => $this->csrf('/admin/database'), 'pid' => (string)$holderPid]);
            $page = $this->web('GET', '/admin/database');
            $this->assertPage($page, 'after ending', ["Connection $holderPid was ended"]);
            usleep(300000);
            $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM pg_stat_activity WHERE pid = :p', ['p' => $holderPid])['c']);
            $this->assertNotContains('id="open-transactions"', $this->web('GET', '/admin/database')['body']);
        } finally {
            $holder = null;
        }
    }
    /** Issue #157: the Planet credits section on the IGB page and its move and sweep forms. */
    public function testIbankPlanetCreditsMoveAndSweep(): void
    {
        $me = $this->makePlayer('Treasurer', ['turns' => 50]);
        $this->login($me);
        $this->assertPage($this->web('GET', '/ibank'), 'IGB without planets', ['Planet credits', 'You do not own any planets yet']);

        $planet = function (string $name, int $credits, bool $base) use ($me): int {
            $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, credits, base) VALUES (:n, 5, :o, :c, :b)',
                ['n' => $name, 'o' => $me, 'c' => $credits, 'b' => $base ? 'true' : 'false']);
            return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        };
        $a = $planet('Treasury', 10000, true);
        $this->assertPage($this->web('GET', '/ibank'), 'IGB with one base', ['You need at least two planets with a base']);
        $b = $planet('Vault', 500, true);
        $c = $planet('Outpost', 3000, false);
        $d = $planet('Mine', 4000, true);

        $page = $this->web('GET', '/ibank');
        $this->assertPage($page, 'IGB planet credits', ['id="planet-credits"', 'Planet credits', 'action="/ibank/planet-move"', 'action="/ibank/planet-sweep"',
            'name="from_planet"', 'name="to_planet"', 'name="min"', 'name="max"', 'Move Credits', 'Sweep Credits', 'Treasury (sector 5, 10,000 CR)',
            'Your planets', 'The bank keeps <strong>5%</strong>', '<strong>1 turn</strong>', 'You have 50 turns']);
        $this->assertNotContains('left today', $page['body'], 'no cap line while the cap is 0');

        // Move 2,000 from Treasury to Vault: 100 fee, 1,900 arrive, one turn.
        $r = $this->web('POST', '/ibank/planet-move', ['csrf_token' => $this->csrf('/ibank'), 'from_planet' => (string)$a, 'to_planet' => (string)$b, 'amount' => '2000']);
        $this->assertSame('/ibank', $r['location']);
        $this->assertPage($this->web('GET', '/ibank'), 'after the move', ['Moved 2,000 credits from Treasury to Vault']);
        $credits = fn(int $id): int => (int)$this->db()->fetchOne('SELECT credits FROM planets WHERE planet_id = :id', ['id' => $id])['credits'];
        $this->assertSame([8000, 2400, 49], [$credits($a), $credits($b), (int)$this->ship($me)['turns']]);

        // A planet without a base is refused, and so is a bad token.
        $this->web('POST', '/ibank/planet-move', ['csrf_token' => $this->csrf('/ibank'), 'from_planet' => (string)$c, 'to_planet' => (string)$b, 'amount' => '100']);
        $this->assertPage($this->web('GET', '/ibank'), 'no base', ['Outpost has no base']);
        $this->web('POST', '/ibank/planet-move', ['csrf_token' => 'wrong', 'from_planet' => (string)$a, 'to_planet' => (string)$b, 'amount' => '100']);
        $this->assertPage($this->web('GET', '/ibank'), 'bad token', ['That page had expired. Reload it and try again.']);
        $this->assertSame([8000, 2400], [$credits($a), $credits($b)]);

        // Sweep into Vault, only planets holding at least 5,000: Treasury (8,000) gives at most 6,000; Mine (4,000) is below the minimum.
        $this->web('POST', '/ibank/planet-sweep', ['csrf_token' => $this->csrf('/ibank'), 'to_planet' => (string)$b, 'min' => '5000', 'max' => '6000']);
        $this->assertPage($this->web('GET', '/ibank'), 'after the sweep', ['Swept 6,000 credits from 1 planet into Vault', 'Skipped 1 planet without a base']);
        $this->assertSame([2000, 2400 + 5700, 4000, 3000, 48], [$credits($a), $credits($b), $credits($d), $credits($c), (int)$this->ship($me)['turns']]);

        // The daily cap shows on the page.
        \BNT\Services\GameSettings::set($this->db(), 'ibank.planet_daily_cap', 20000);
        try {
            $this->assertPage($this->web('GET', '/ibank'), 'cap', ['at most <strong>20,000</strong> credits', '<strong>12,000</strong> left today', 'only what is left of the daily limit']);
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ibank.planet_daily_cap');
        }

        // The Deep Space style carries the same section.
        \BNT\Services\GameSettings::set($this->db(), 'ui.deep_space', true);
        try {
            $this->assertPage($this->web('GET', '/ibank'), 'Deep Space IGB', ['class="ds-side"', 'id="planet-credits"', 'Sweep Credits']);
        } finally {
            \BNT\Services\GameSettings::reset($this->db(), 'ui.deep_space');
        }
    }

    /** Issue #264: the Dump cargo form on the Ship Status page leaves debris on the main page; Federation space refuses it. */
    public function testDumpCargoFormOnTheShipPage(): void
    {
        $id = $this->makePlayer('Dumper', ['sector' => 5, 'turns' => 10, 'ship_ore' => 100, 'ship_colonists' => 20]);
        $this->login($id);
        $status = $this->web('GET', '/status');
        $this->assertPage($status, 'status', ['Dump cargo', 'action="/dump"', 'name="ore"', 'name="colonists"', 'costs 1 turn', 'Spacing colonists costs 10 alignment']);

        $post = $this->web('POST', '/dump', ['csrf_token' => $this->csrf('/status'), 'ore' => '25', 'colonists' => '4', 'goods' => '']);
        $this->assertSame('/status', $post['location']);
        $this->assertPage($this->web('GET', '/status'), 'status after the dump', ['You dumped 25 ore, 4 colonists']);
        $ship = $this->ship($id);
        $this->assertSame(75, (int)$ship['ship_ore']);
        $this->assertSame(16, (int)$ship['ship_colonists']);
        $this->assertSame(9, (int)$ship['turns']);
        $this->assertPage($this->web('GET', '/main'), 'main', ['Salvage', 'Jettisoned cargo', '25 ore, 4 colonists', 'Scoop (1 turn)']);

        // Bad amounts are refused with a message and change nothing.
        $this->web('POST', '/dump', ['csrf_token' => $this->csrf('/status'), 'ore' => '9999']);
        $this->assertContains('You only have 75 ore', $this->web('GET', '/status')['body']);
        $this->web('POST', '/dump', ['csrf_token' => 'wrong', 'ore' => '1']);
        $this->assertSame(75, (int)$this->ship($id)['ship_ore']);

        // In Federation space the form is replaced by the reason, and a posted dump is refused.
        $this->db()->execute('UPDATE ships SET sector = 2 WHERE ship_id = :id', ['id' => $id]);
        $this->assertPage($this->web('GET', '/status'), 'status in Federation space', ['You cannot dump cargo in Federation space']);
        $this->assertNotContains('action="/dump"', $this->web('GET', '/status')['body']);
        $this->web('POST', '/dump', ['csrf_token' => $this->csrf('/status'), 'ore' => '1']);
        $this->assertSame(75, (int)$this->ship($id)['ship_ore']);
    }

    public function testWebInstallerSetsUpANewServerAndDeletesItself(): void
    {
        $root = dirname(__DIR__, 2);
        $pgBin = getenv('PG_BIN') ?: '';
        $bin = fn(string $b) => ($pgBin ? rtrim($pgBin, '/') . '/' : '') . $b;
        $name = self::$dbName . '_setup';
        exec('LC_ALL=en_US.UTF-8 ' . escapeshellarg($bin('createdb')) . ' ' . escapeshellarg($name) . ' 2>&1');
        // A copy of public/ (so the installer deletes its copy, not this checkout's) whose src/ and config/ lead back here.
        $tree = sys_get_temp_dir() . '/bnt_install_' . bin2hex(random_bytes(4));
        mkdir($tree . '/public/setup', 0777, true);
        mkdir($tree . '/src');
        mkdir($tree . '/config');
        foreach (['index.php', 'router.php', 'setup/index.php'] as $f) {
            copy($root . '/public/' . $f, $tree . '/public/' . $f);
        }
        file_put_contents($tree . '/src/autoload.php', '<?php require ' . var_export($root . '/src/autoload.php', true) . ';');
        file_put_contents($tree . '/config/config.php', '<?php return require ' . var_export($root . '/config/config.php', true) . ';');
        $local = $tree . '/config/local.php';
        $port = HttpServers::start($tree . '/public', $tree . '/public/router.php', [
            'DB_HOST' => null, 'DB_PORT' => null, 'DB_NAME' => null, 'DB_USER' => null, 'DB_PASS' => null,
            'ADMIN_PASSWORD_HASH' => null, 'BNT_SETUP_KEEP' => null, 'BNT_LOCAL_CONFIG' => $local, 'display_errors' => '1',
        ], $tree);
        $psql = fn(string $sql) => trim((string)shell_exec(escapeshellarg($bin('psql')) . ' -X -At -d ' . escapeshellarg($name) . ' -c ' . escapeshellarg($sql) . ' 2>&1'));
        $db = self::$config['database'];
        $form = fn(array $over = []) => array_replace([
            'csrf_token' => $this->csrf('/setup/', $port), 'db_host' => $db['host'], 'db_port' => (string)$db['port'], 'db_name' => $name,
            'db_user' => $db['username'], 'db_pass' => $db['password'], 'password' => 'n3w-admin-pw', 'password_confirm' => 'n3w-admin-pw',
        ], $over);
        try {
            // A new server has no database settings: every page sends it to the installer; the API says so in JSON.
            $this->assertSame('/setup/', $this->web('GET', '/', [], $port)['location']);
            $this->assertSame('/setup/', $this->web('GET', '/admin/login', [], $port)['location']);
            $api = $this->web('GET', '/api/v1/game/status', [], $port);
            $this->assertSame(503, $api['status']);
            $this->assertContains('NOT_INSTALLED', $api['body']);

            $this->assertPage($this->web('GET', '/setup/', [], $port), 'installer form',
                ['Install BlackNova Traders', 'name="db_name"', 'name="db_pass"', 'name="password_confirm"', 'deletes itself']);

            $bad = [
                'passwords differ' => [['password_confirm' => 'something-else'], 'do not match'],
                'short password' => [['password' => 'short', 'password_confirm' => 'short'], '8 to 72 characters'],
                'no such database' => [['db_name' => $name . '_missing'], 'Could not connect to the database'],
                'bad port' => [['db_port' => 'abc'], 'must be a number'],
                'forged form' => [['csrf_token' => 'forged'], 'The form expired'],
            ];
            foreach ($bad as $label => [$over, $message]) {
                $r = $this->web('POST', '/setup/', $form($over), $port);
                $this->assertTrue(in_array($r['status'], [400, 422], true), "$label refused ({$r['status']})");
                $this->assertContains($message, $r['body'], $label);
            }
            $this->assertSame('0', $psql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public'"), 'nothing installed');
            $this->assertFalse(is_file($local), 'nothing saved');

            $r = $this->web('POST', '/setup/', $form(), $port);
            $this->assertPage($r, 'installed', ['Installed', 'Schema installed', 'Settings saved', 'deleted itself', 'href="/admin/universe#universe-setup"']);
            $this->assertSame('t', $psql("SELECT to_regclass('public.ships') IS NOT NULL"));
            $this->assertSame((string)count(\BNT\Services\Migrator::ORDER), $psql('SELECT COUNT(*) FROM schema_migrations'));
            $this->assertFalse(is_dir($tree . '/public/setup'), 'the installer deleted its folder');
            $saved = require $local;
            $this->assertSame($name, $saved['database']['database']);
            $this->assertSame((int)$db['port'], $saved['database']['port']);
            $this->assertTrue(password_verify('n3w-admin-pw', $saved['security']['admin_password']), 'the admin password hash is saved');
            $this->assertNotContains('n3w-admin-pw', (string)file_get_contents($local), 'never the password itself');

            // The game now runs from the saved settings; the installer signed the admin in.
            $this->assertPage($this->web('GET', '/admin/database', [], $port), 'database page', ['Up to date']);
            $universe = $this->web('GET', '/admin/universe', [], $port);
            $this->assertSame(200, $universe['status'], 'next step: the universe page opens');
            $this->assertContains('Create universe', $universe['body'], 'an empty universe offers the create form');
            $this->assertNotContains('Install BlackNova Traders', $this->web('GET', '/setup/', [], $port)['body'], 'the installer is gone');

            $this->web('GET', '/admin/logout', [], $port);
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'secret'], $port);
            $this->assertSame('/admin/login', $r['location'], 'the old default password does not work');
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'n3w-admin-pw'], $port);
            $this->assertSame('/admin', $r['location'], 'the chosen password works');
        } finally {
            HttpServers::stop($port);
            exec(escapeshellarg($bin('dropdb')) . ' --if-exists ' . escapeshellarg($name) . ' 2>&1');
            exec('rm -rf ' . escapeshellarg($tree));
        }
    }

    public function testAdminCanChangeThePasswordOnTheWeb(): void
    {
        // The main test server sets ADMIN_PASSWORD_HASH, which the form refuses to fight.
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $this->assertPage($this->web('GET', '/admin/settings'), 'settings, env password', ['ADMIN_PASSWORD_HASH', 'change it there']);
        $r = $this->web('POST', '/admin/settings/password', ['csrf_token' => $this->csrf('/admin/settings'), 'current_password' => 'secret',
            'new_password' => 'another-pw-1', 'confirm_password' => 'another-pw-1']);
        $this->assertContains('only be changed there', $this->web('GET', '/admin/settings')['body']);

        // A server whose password is in config/local.php, as the installer leaves it.
        $root = dirname(__DIR__, 2);
        $local = sys_get_temp_dir() . '/bnt_local_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($local, "<?php\nreturn ['security' => ['admin_password' => " . var_export(password_hash('old-admin-pw', PASSWORD_DEFAULT), true)
            . "], 'mail' => ['from_name' => 'Kept Section']];\n");
        $port = HttpServers::start($root . '/public', $root . '/public/router.php', [
            'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
            'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
            'ADMIN_PASSWORD_HASH' => null, 'BNT_LOCAL_CONFIG' => $local, 'display_errors' => '1',
        ], $root);
        try {
            $this->web('GET', '/admin/logout', [], $port);
            $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'old-admin-pw'], $port);
            $this->assertPage($this->web('GET', '/admin/settings', [], $port), 'settings', ['Admin password', 'Change admin password']);
            $post = fn(array $f) => $this->web('POST', '/admin/settings/password', $f + ['csrf_token' => $this->csrf('/admin/settings', $port)], $port);
            $post(['current_password' => 'wrong-pw', 'new_password' => 'new-admin-pw', 'confirm_password' => 'new-admin-pw']);
            $this->assertContains('current admin password is wrong', $this->web('GET', '/admin/settings', [], $port)['body']);
            $post(['current_password' => 'old-admin-pw', 'new_password' => 'short', 'confirm_password' => 'short']);
            $this->assertContains('must be 8 to', $this->web('GET', '/admin/settings', [], $port)['body']);
            $post(['current_password' => 'old-admin-pw', 'new_password' => 'new-admin-pw', 'confirm_password' => 'new-admin-px']);
            $this->assertContains('do not match', $this->web('GET', '/admin/settings', [], $port)['body']);
            $this->assertTrue(password_verify('old-admin-pw', (require $local)['security']['admin_password']), 'nothing changed yet');

            $r = $post(['current_password' => 'old-admin-pw', 'new_password' => 'new-admin-pw', 'confirm_password' => 'new-admin-pw']);
            $this->assertSame('/admin/settings#admin-password', $r['location']);
            $this->assertContains('Admin password changed', $this->web('GET', '/admin/settings', [], $port)['body'], 'still signed in');
            clearstatcache();
            $saved = require $local;
            $this->assertTrue(password_verify('new-admin-pw', $saved['security']['admin_password']));
            $this->assertSame('Kept Section', $saved['mail']['from_name'], 'the rest of local.php is kept');
            $this->assertNotContains('new-admin-pw', (string)file_get_contents($local), 'only the hash is saved');

            $this->web('GET', '/admin/logout', [], $port);
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'old-admin-pw'], $port);
            $this->assertSame('/admin/login', $r['location'], 'the old password no longer works');
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'new-admin-pw'], $port);
            $this->assertSame('/admin', $r['location'], 'the new one does');
        } finally {
            HttpServers::stop($port);
            @unlink($local);
        }
    }

    public function testInstallerRefusesAnInstalledGameAndReplacesTheOldDefaultPassword(): void
    {
        $root = dirname(__DIR__, 2);
        $local = sys_get_temp_dir() . '/bnt_local_' . bin2hex(random_bytes(4)) . '.php';
        // An installed game that relied on the old built-in password: no ADMIN_PASSWORD_HASH and no saved one.
        $port = HttpServers::start($root . '/public', $root . '/public/router.php', [
            'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
            'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
            'ADMIN_PASSWORD_HASH' => null, 'BNT_LOCAL_CONFIG' => $local, 'display_errors' => '1',
        ], $root);
        try {
            $this->web('GET', '/admin/logout', [], $port);
            $login = $this->web('GET', '/admin/login', [], $port);   // the page says "Security Notice:", so no assertPage
            $this->assertSame(200, $login['status']);
            $this->assertContains('No admin password has been set', $login['body']);
            $this->assertContains('href="/setup/"', $login['body']);
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'secret'], $port);
            $this->assertSame('/admin/login', $r['location'], 'no built-in admin password any more');

            $this->assertPage($this->web('GET', '/setup/', [], $port), 'password form', ['Set an admin password', 'name="current_password"']);
            $r = $this->web('POST', '/setup/', ['csrf_token' => $this->csrf('/setup/', $port), 'current_password' => 'guess',
                'password' => 'n3w-admin-pw', 'password_confirm' => 'n3w-admin-pw'], $port);
            $this->assertSame(422, $r['status']);
            $this->assertContains('not the old admin password', $r['body']);
            $this->assertFalse(is_file($local));

            $r = $this->web('POST', '/setup/', ['csrf_token' => $this->csrf('/setup/', $port), 'current_password' => 'secret',
                'password' => 'n3w-admin-pw', 'password_confirm' => 'n3w-admin-pw'], $port);
            $this->assertPage($r, 'password set', ['Admin password set', 'Settings saved', 'BNT_SETUP_KEEP']);
            $this->assertTrue(is_dir($root . '/public/setup'), 'a development checkout keeps its installer (BNT_SETUP_KEEP)');
            $this->assertTrue(password_verify('n3w-admin-pw', (require $local)['security']['admin_password']));
            $this->assertFalse(isset((require $local)['database']), 'database settings come from the environment, so none are saved');

            // From now on the installer refuses to run, and the new password signs in.
            $this->assertPage($this->web('GET', '/setup/', [], $port), 'installer refused', ['Already installed', '/admin/database']);
            $r = $this->web('POST', '/setup/', ['csrf_token' => 'any', 'password' => 'x', 'password_confirm' => 'x'], $port);
            $this->assertSame(409, $r['status']);
            $this->web('GET', '/admin/logout', [], $port);
            $r = $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', $port), 'password' => 'n3w-admin-pw'], $port);
            $this->assertSame('/admin', $r['location']);
        } finally {
            HttpServers::stop($port);
            @unlink($local);
        }
    }
    /** The position of each needle in the page, in the order given: the order of rows a sort produced. */
    private function order(string $body, array $needles): array
    {
        $at = [];
        foreach ($needles as $n) {
            $p = strpos($body, $n);
            $this->assertTrue($p !== false, "$n is on the page");
            $at[$n] = (int)$p;
        }
        asort($at);
        return array_keys($at);
    }

    /** Issue #283: the shared script sorts the short tables in the browser, so each page loads it and marks its table. */
    public function testClientSortedTablesLoadTheSharedScript(): void
    {
        $script = $this->web('GET', '/assets/js/sortable.js');
        $this->assertSame(200, $script['status'], 'the script is served');
        $this->assertContains('aria-sort', $script['body']);
        $this->assertContains("createElement('button')", $script['body'], 'the headers become buttons');

        $this->db()->execute("UPDATE universe SET port_type = 'energy' WHERE sector_id = 1");
        $me = $this->makePlayer('Sorter', ['sector' => 1, 'credits' => 500000, 'hull' => 5]);
        $this->login($me);
        $this->web('GET', '/port');
        $ports = $this->web('GET', '/known-ports');
        $this->assertPage($ports, 'known ports', ['<table class="sortable">', '/assets/js/sortable.js', 'data-sort-value="1"', 'data-sort-value="0"']);
        $this->assertSame(1, substr_count($ports['body'], '/assets/js/sortable.js'), 'the script is loaded once');

        $target = $this->makePlayer('Bounty Target', ['sector' => 5]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 90000 WHERE ship_id = :id', ['id' => $me]);
        $this->web('POST', '/bounties', ['csrf_token' => $this->csrf('/bounties'), 'target' => 'Bounty Target', 'amount' => '25000']);
        $this->assertPage($this->web('GET', '/bounties'), 'bounty board', ['class="sortable"', '/assets/js/sortable.js', 'Bounty Target', 'data-sort-value="']);

        $this->svc('attackLogModel')->logAttack($me, 'Sorter', $target, 'Bounty Target', 'ship', 'success', 40, 5);
        $this->assertPage($this->web('GET', '/logs'), 'recent activity', ['<table class="sortable">', '/assets/js/sortable.js', 'data-sort-value="attacked"']);
    }

    /** Issue #283: Attacks Made and Received sort on the server, so a sort covers every page and paging keeps it. */
    public function testAttackLogsSortOnTheServerAcrossPages(): void
    {
        $me = $this->makePlayer('Logger', ['sector' => 5]);
        $foe = $this->makePlayer('Foe', ['sector' => 5]);
        $log = $this->svc('attackLogModel');
        for ($i = 1; $i <= 30; $i++) {
            $id = $log->logAttack($me, 'Logger', $foe, 'Foe', 'ship', 'success', 1000 + $i * 11, 5);
            $this->db()->execute("UPDATE attack_logs SET timestamp = now() - (:s * interval '1 minute') WHERE log_id = :id", ['s' => 100 - $i, 'id' => $id]);
            $log->logAttack($foe, 'Foe', $me, 'Logger', 'ship', $i === 1 ? 'destroyed' : 'failure', $i * 7, 5);
        }
        $this->login($me);
        $dmg = static fn(int $i): string => number_format(1000 + $i * 11);

        // The newest attack comes first until a header is clicked; 25 to a page.
        $def = $this->web('GET', '/logs/made');
        $this->assertPage($def, 'made, default', ['aria-sort="descending"', 'Page 1 of 2', 'href="/logs/made?sort=time&amp;dir=asc"']);
        $this->assertContains('href="/logs/made?page=2"', $def['body'], 'plain paging links while the default order is kept');

        // Damage, largest first: the top of page 1 is the biggest hit and page 2 ends on the smallest, not just the first 25 re-sorted.
        $p1 = $this->web('GET', '/logs/made?sort=damage&dir=desc');
        $this->assertPage($p1, 'made by damage', ['Page 1 of 2', '<th scope="col" aria-sort="descending" style="width: 120px;">', 'page=2&amp;sort=damage&amp;dir=desc']);
        $this->assertContains($dmg(30), $p1['body']);
        $this->assertNotContains($dmg(1), $p1['body'], 'the smallest hit is not on the first page');
        $this->assertSame([$dmg(30), $dmg(29), $dmg(6)], $this->order($p1['body'], [$dmg(6), $dmg(29), $dmg(30)]));
        $p2 = $this->web('GET', '/logs/made?sort=damage&dir=desc&page=2');
        $this->assertPage($p2, 'made by damage, page 2', ['Page 2 of 2', 'page=1&amp;sort=damage&amp;dir=desc']);
        $this->assertContains($dmg(1), $p2['body']);
        $this->assertNotContains($dmg(30), $p2['body']);

        // Ascending, and the header now offers the reverse.
        $asc = $this->web('GET', '/logs/made?sort=damage&dir=asc');
        $this->assertPage($asc, 'made ascending', ['aria-sort="ascending"', 'sort=damage&amp;dir=desc']);
        $this->assertContains($dmg(1), $asc['body']);
        $this->assertNotContains($dmg(30), $asc['body']);

        // Received sorts too, by its own wording: Defended (failure) before Destroyed, Hit last.
        $rec = $this->web('GET', '/logs/received?sort=result&dir=asc');
        $this->assertPage($rec, 'received by result', ['aria-sort="ascending"', 'Defended', 'Page 1 of 2']);
        $this->assertNotContains('💀', $rec['body'], 'the one destroyed entry sorts after 29 Defended ones, off page 1');
        $this->assertContains('💀', $this->web('GET', '/logs/received?sort=result&dir=asc&page=2')['body']);
        $this->assertContains('💀', $this->web('GET', '/logs/received?sort=result&dir=desc')['body'], 'and first when reversed');

        // A bad key or direction falls back to the newest first and is never put into the query.
        foreach (['sort=bogus', 'sort=damage%3BDROP%20TABLE%20ships', 'sort=damage&dir=sideways', 'sort[]=damage', 'dir=desc&sort='] as $q) {
            $r = $this->web('GET', '/logs/made?' . $q);
            $this->assertPage($r, "made with $q");
            $this->assertContains('Page 1 of 2', $r['body'], $q);
        }
        $this->assertContains('aria-sort="descending"', $this->web('GET', '/logs/made?sort=bogus')['body']);
        $this->assertContains('sort=time&amp;dir=asc', $this->web('GET', '/logs/made?sort=bogus')['body'], 'the fallback is the Time column');
        $this->assertSame(60, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM attack_logs')['c'], 'nothing typed reached the database');
    }

    /** Issue #283: Admin Players sorts on the server (before the 100 are cut), and the search stays in the header links. */
    public function testAdminPlayersSortOnTheServer(): void
    {
        $this->makePlayer('Poor Pilot', ['credits' => 10]);
        $this->makePlayer('Rich Pilot', ['credits' => 9000000]);
        $this->makePlayer('Mid Pilot', ['credits' => 5000]);
        $this->makePlayer('Someone Else', ['credits' => 99]);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        $names = ['Poor Pilot', 'Rich Pilot', 'Mid Pilot'];

        $desc = $this->web('GET', '/admin/players?sort=credits&dir=desc');
        $this->assertPage($desc, 'players by credits', ['<th scope="col" aria-sort="descending">', 'sort=credits&amp;dir=asc']);
        $this->assertSame(['Rich Pilot', 'Mid Pilot', 'Poor Pilot'], $this->order($desc['body'], $names));
        $this->assertSame(['Poor Pilot', 'Mid Pilot', 'Rich Pilot'], $this->order($this->web('GET', '/admin/players?sort=credits&dir=asc')['body'], $names));
        $this->assertSame(['Mid Pilot', 'Poor Pilot', 'Rich Pilot'], $this->order($this->web('GET', '/admin/players?sort=name&dir=asc')['body'], $names));

        $found = $this->web('GET', '/admin/players?search=pilot&sort=credits&dir=desc');
        $this->assertPage($found, 'sorted search', ['search=pilot&amp;sort=name&amp;dir=asc']);
        $this->assertNotContains('Someone Else', $found['body']);
        $this->assertSame(['Rich Pilot', 'Mid Pilot', 'Poor Pilot'], $this->order($found['body'], $names));

        foreach (['sort=nope', 'sort=credits%3B--', 'dir=desc', 'sort=credits&dir=up'] as $q) {
            $this->assertPage($this->web('GET', '/admin/players?' . $q), "players with $q", ['Rich Pilot']);
        }
        $this->assertContains('aria-sort="descending"', $this->web('GET', '/admin/players?sort=nope')['body'], 'the fallback is the last login, newest first');
    }

    /** Issue #283: Admin Planets sorts every page, and Next / Previous keep the sort and the search. */
    public function testAdminPlanetsSortAcrossPages(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
        for ($i = 1; $i <= 55; $i++) {
            $this->webPlanet(sprintf('Rock %02d', $i), 9, null, ['colonists' => $i * 1000]);
        }
        $p1 = $this->web('GET', '/admin/planets?sort=colonists&dir=desc');
        $this->assertPage($p1, 'planets by colonists', ['page 1 of 2', '<th scope="col" aria-sort="descending">', 'page=2&amp;sort=colonists&amp;dir=desc']);
        $this->assertContains('Rock 55', $p1['body']);
        $this->assertNotContains('Rock 01<', $p1['body']);
        $this->assertSame(['Rock 55', 'Rock 54', 'Rock 30'], $this->order($p1['body'], ['Rock 30', 'Rock 54', 'Rock 55']));
        $p2 = $this->web('GET', '/admin/planets?sort=colonists&dir=desc&page=2');
        $this->assertPage($p2, 'page 2', ['page 2 of 2', 'Rock 01', 'sort=colonists&amp;dir=desc']);
        $this->assertNotContains('Rock 55', $p2['body']);

        $name = $this->web('GET', '/admin/planets?search=rock&sort=name&dir=desc');
        $this->assertPage($name, 'by name', ['55 planet(s) matching "rock"', 'search=rock&amp;page=2&amp;sort=name&amp;dir=desc', 'search=rock&amp;sort=name&amp;dir=asc']);
        $this->assertSame(['Rock 55', 'Rock 06'], $this->order($name['body'], ['Rock 06', 'Rock 55']), 'Z to A puts the last name first');
        $this->assertPage($this->web('GET', '/admin/planets?sort=owner;drop&dir=desc'), 'a bad key', ['page 1 of 2', 'Rock 01']);
        $this->assertContains('aria-sort="ascending"', $this->web('GET', '/admin/planets?sort=zzz')['body'], 'the fallback is the ID, lowest first');
    }
}
