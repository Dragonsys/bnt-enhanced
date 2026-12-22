<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\CurlListTransport;
use BNT\Services\GameList;
use BNT\Services\GameListing;
use BNT\Services\GameListRegistrar;
use BNT\Services\GameRules;
use BNT\Services\GameSettings;
use BNT\Services\ListTransport;
use BNT\Services\MaintenanceMode;
use BNT\Services\StreamListTransport;
use BNT\Version;

/**
 * The game list (issue #164, RealmForge's docs/GAME_LIST.md, format 1): the opt-in and its checks, the listing file
 * (/.well-known/game-listing.json: off is a plain 404, on is the JSON, never a cookie), registering and unregistering with a
 * fake transport and with a mock list over HTTP, the result messages, Register again, the footer link, and the real curl and
 * stream transports against the mock list.
 */
final class GameListTest extends DbTestCase
{
    private const ADDRESS = 'https://bnt.example.test';

    private static int $port = 0;
    private static int $mockPort = 0;
    private static string $mockDir = '';
    private static string $jar = '';
    private static string $errLog = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        try {
            self::$mockDir = sys_get_temp_dir() . '/bnt_gamelist_mock_' . bin2hex(random_bytes(4));
            mkdir(self::$mockDir);
            self::$mockPort = HttpServers::start($root . '/tests', $root . '/tests/mock_game_list.php', ['MOCK_DIR' => self::$mockDir], $root);
            self::$port = HttpServers::start($root . '/public', $root . '/public/router.php', [
                'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
                'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_gamelist_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false', 'APP_URL' => null,
                'BNT_TEST_STDERR' => self::$errLog = sys_get_temp_dir() . '/bnt_gamelist_err_' . bin2hex(random_bytes(4)) . '.txt',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach ([self::$port, self::$mockPort] as $port) {
            if ($port) {
                HttpServers::stop($port);
            }
        }
        foreach (glob(self::$mockDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir(self::$mockDir);
        @unlink(self::$errLog);
        @unlink(sys_get_temp_dir() . '/bnt_gamelist_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        foreach (glob(self::$mockDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------------ helpers

    private function list(array $config = []): GameList
    {
        return new GameList(self::$db, $config + ['app_url' => ''] + self::$config);
    }

    /** Opt in directly (what a saved form stores). */
    private function enable(array $over = []): void
    {
        $this->list()->save($over + ['enabled' => true, 'description' => 'A test game.', 'show_players' => true, 'show_active' => true, 'list_url' => '', 'app_url' => self::ADDRESS]);
    }

    /** What the listing's address answers, for a request with these $_SERVER values. */
    private function answer(array $server = [], array $config = []): array
    {
        return GameListing::answer(self::$db, $config + ['app_url' => ''] + self::$config, $server + ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => GameListing::PATH, 'HTTP_HOST' => 'game.example.test']);
    }

    private function json(array $answer): array
    {
        $this->assertSame(200, $answer['status']);
        $data = json_decode($answer['body'], true);
        $this->assertTrue(is_array($data), 'the body is JSON');
        return $data;
    }

    private function mockRequests(): array
    {
        return json_decode((string)@file_get_contents(self::$mockDir . '/requests.json'), true) ?: [];
    }

    private function mockAnswer(array $answers): void
    {
        file_put_contents(self::$mockDir . '/answer.json', json_encode($answers));
    }

    private function mockUrl(): string
    {
        return 'http://127.0.0.1:' . self::$mockPort;
    }

    /** @return array{status: int, body: string, location: ?string, head: string} */
    private function web(string $method, string $path, array $form = [], bool $session = true): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30];
        if ($session) {
            $opts += [CURLOPT_COOKIEJAR => self::$jar, CURLOPT_COOKIEFILE => self::$jar];
        }
        if ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        }
        if ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = http_build_query($form);
        }
        curl_setopt_array($ch, $opts);
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        return ['status' => $status, 'body' => substr($raw, $size), 'head' => $head, 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : null];
    }

    private function csrf(string $path): string
    {
        $r = $this->web('GET', $path);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function adminLogin(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);
    }

    private function save(array $form, ?string $token = null): array
    {
        return $this->web('POST', '/admin/game-list', ['csrf_token' => $token ?? $this->csrf('/admin/game-list')] + $form);
    }

    private function form(array $over = []): array
    {
        return $over + ['enabled' => '1', 'description' => 'A test game.', 'show_players' => '1', 'show_active' => '1', 'list_url' => $this->mockUrl(), 'app_url' => self::ADDRESS];
    }

    // ------------------------------------------------------------------ the checks

    public function testTheListsAddressRules(): void
    {
        $ok = [
            '' => 'https://games.dragonsys.org', 'https://games.dragonsys.org' => 'https://games.dragonsys.org',
            'https://Games.Dragonsys.org/' => 'https://games.dragonsys.org', 'https://list.example.org:8443' => 'https://list.example.org:8443',
            'https://list.example.org:8443/' => 'https://list.example.org:8443', 'http://localhost:8080' => 'http://localhost:8080',
            'http://list.localhost' => 'http://list.localhost', 'http://games.test/' => 'http://games.test', 'http://127.0.0.1:9' => 'http://127.0.0.1:9',
            'http://127.12.0.5' => 'http://127.12.0.5',
        ];
        foreach ($ok as $in => $out) {
            $this->assertSame($out, GameList::normaliseListUrl($in), "'$in'");
        }
        foreach (['http://example.com', 'http://128.0.0.1', 'http://localhost.example.com', 'https://x.example/path', 'https://x.example/a/', 'https://x.example/?a=1',
            'https://x.example?a=1', 'https://x.example/#f', 'https://x.example#f', 'https://user@x.example', 'https://user:pw@x.example', 'ftp://x.example',
            'games.dragonsys.org', 'https://', 'https://x.example:0', 'https://x.example:99999', 'https://x .example', "https://x.\nexample", 'https://x.example\\a',
            'javascript:alert(1)', 'https://' . str_repeat('a', 260) . '.example'] as $bad) {
            $this->assertNull(GameList::normaliseListUrl($bad), "'$bad' is refused");
        }
    }

    public function testTheGamesAddressRules(): void
    {
        $this->assertSame('https://bnt.example.com', GameList::normaliseAppUrl('https://bnt.example.com'));
        $this->assertSame('https://bnt.example.com', GameList::normaliseAppUrl('https://BNT.example.com/'));
        $this->assertSame('https://bnt.example.com', GameList::normaliseAppUrl('https://bnt.example.com:443'), 'port 443 is the default and is dropped');
        $this->assertSame('https://bnt.example.com/game-1/a.b_c~d', GameList::normaliseAppUrl('https://Bnt.example.com/game-1/a.b_c~d/'), 'a sub-folder path');
        foreach (['http://bnt.example.com', 'https://bnt.example.com:8443', 'https://bnt.example.com/game/..', 'https://bnt.example.com/a b', 'https://bnt.example.com/a//b', 'https://bnt.example.com/?a=1', 'https://u@bnt.example.com',
            'bnt.example.com', 'https://bnt', '', 'https://'] as $bad) {
            $this->assertNull(GameList::normaliseAppUrl($bad), "'$bad' is refused");
        }
    }

    public function testTheFormIsCheckedAndAnyBadValueSavesNothing(): void
    {
        $l = $this->list();
        $base = ['enabled' => '1', 'description' => 'Hello', 'show_players' => '1', 'show_active' => '1', 'list_url' => '', 'app_url' => ''];
        $r = $l->validate($base);
        $this->assertTrue($r['ok']);
        $this->assertSame(['enabled' => true, 'description' => 'Hello', 'show_players' => true, 'show_active' => true, 'list_url' => '', 'app_url' => ''], $r['values']);

        $off = $l->validate(['description' => '', 'enabled' => '0']);
        $this->assertTrue($off['ok'], 'off needs no description');
        $this->assertFalse($off['values']['enabled']);
        $this->assertFalse($off['values']['show_players'] || $off['values']['show_active'], 'a form without the switches has both off');
        $one = $l->validate(['show_players' => '1', 'show_active' => '0'] + $base);
        $this->assertSame([true, false], [$one['values']['show_players'], $one['values']['show_active']], 'the two switches are independent');

        $this->assertFalse($l->validate(['description' => '   ', 'enabled' => '1'])['ok'], 'a description is needed while listed');
        $this->assertTrue($l->validate(['description' => str_repeat('é', 500)] + $base)['ok'], '500 characters are fine');
        $this->assertFalse($l->validate(['description' => str_repeat('é', 501)] + $base)['ok'], '501 are not');
        $this->assertFalse($l->validate(['description' => "bell\x07"] + $base)['ok']);
        $this->assertFalse($l->validate(['description' => "n\x00ul"] + $base)['ok']);
        $this->assertFalse($l->validate(['description' => "flip \u{202E}text"] + $base)['ok'], 'a text-direction override');
        $this->assertFalse($l->validate(['description' => "bad \xff bytes"] + $base)['ok'], 'not UTF-8');
        $this->assertSame("one\ntwo\tthree", $l->validate(['description' => "one\r\ntwo\tthree\n"] + $base)['values']['description'], 'line breaks and tabs stay');
        $this->assertSame("a\nb", $l->validate(['description' => "a\rb"] + $base)['values']['description']);

        $bad = $l->validate(['list_url' => 'http://example.com', 'app_url' => 'http://x.example.com'] + $base);
        $this->assertFalse($bad['ok']);
        $this->assertSame(2, count($bad['errors']), 'each bad value is named');
        $this->assertSame('', $l->validate(['list_url' => 'https://games.dragonsys.org/'] + $base)['values']['list_url'], 'the default list is stored as empty');
        $this->assertSame('http://127.0.0.1:81', $l->validate(['list_url' => 'http://127.0.0.1:81/'] + $base)['values']['list_url']);
        $this->assertSame('https://bnt.example.com', $l->validate(['app_url' => ' https://bnt.example.com/ '] + $base)['values']['app_url']);
        $this->assertFalse($l->validate(['description' => ['x'], 'enabled' => '1'])['ok']);
    }

    public function testTheOptInAndTheResultSurviveTheSettingsPageReset(): void
    {
        $this->enable();
        $this->list()->saveResult(['action' => 'register', 'at' => '2026-12-18T05:10:00Z', 'list' => 'https://games.dragonsys.org', 'ok' => true,
            'kind' => 'answered', 'status' => 'added', 'name' => 'X', 'reason' => '']);
        foreach (array_keys(GameSettings::specs()) as $key) {
            GameSettings::reset(self::$db, $key);
        }
        $this->assertSame([], array_filter(array_keys(GameSettings::overrides(self::$db)), fn($k) => str_starts_with($k, 'game_list')), 'not a setting of the Settings page');
        $this->assertTrue($this->list()->settings()['enabled'], 'still opted in');
        $this->assertSame('added', $this->list()->result()['status']);
        $this->assertSame(0, (int)self::$db->fetchOne("SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_name LIKE '%game_list%'")['c'], 'no table of its own: no migration');
    }

    // ------------------------------------------------------------------ the listing

    public function testWhileNotListedTheListingIs404(): void
    {
        $a = $this->answer();
        $this->assertSame(404, $a['status']);
        $this->assertSame('Not found', $a['body']);
        $this->assertSame('text/plain; charset=utf-8', $a['headers']['Content-Type']);
        $this->assertFalse(isset($a['headers']['Access-Control-Allow-Origin']));

        $this->enable(['enabled' => false]);
        $this->assertSame(404, $this->answer()['status'], 'a description alone does not list the game');
        $this->enable(['description' => '']);
        $this->assertSame(404, $this->answer()['status'], 'neither does a switch without a description');
        foreach (['POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH'] as $method) {
            $this->enable();
            $this->assertSame(404, $this->answer(['REQUEST_METHOD' => $method])['status'], "$method is not answered");
        }
        $this->assertTrue($this->answer(['REQUEST_METHOD' => 'HEAD'])['status'] === 200, 'HEAD is answered like GET');
    }

    public function testTheListingHasTheFieldsOfFormat1(): void
    {
        GameRules::startRound(self::$db, 'citadel_control', ['round_hours' => 48], 'random_web', []);
        $alice = $this->makePlayer('Alice');
        $bob = $this->makePlayer('Bob');
        $cara = $this->makePlayer('Cara');
        $npc = $this->makePlayer('Npc Captain');
        self::$db->execute('UPDATE ships SET is_npc = TRUE WHERE ship_id = :id', ['id' => $npc]);
        self::$db->execute("UPDATE ships SET last_login = now() - interval '10 days' WHERE ship_id IN (:a, :b)", ['a' => $bob, 'b' => $cara]);
        self::$db->execute('UPDATE ships SET last_login = now() WHERE ship_id = :a', ['a' => $alice]);
        $this->enable(['description' => "Line one\nLine é two"]);

        $a = $this->answer();
        $this->assertSame(200, $a['status']);
        $this->assertSame('application/json; charset=utf-8', $a['headers']['Content-Type']);
        $this->assertSame('*', $a['headers']['Access-Control-Allow-Origin']);
        $this->assertSame('public, max-age=300', $a['headers']['Cache-Control']);
        $this->assertNotContains('\\/', $a['body'], 'slashes are not escaped');
        $this->assertNotContains('\\u00e9', $a['body'], 'unicode is not escaped');
        $this->assertTrue(strlen($a['body']) < 16 * 1024);

        $l = $this->json($a);
        $this->assertSame(1, $l['format']);
        $this->assertSame(self::ADDRESS, $l['url']);
        $this->assertSame('BlackNova Traders', $l['name']);
        $this->assertSame("Line one\nLine é two", $l['description']);
        $this->assertSame('en', $l['language']);
        $this->assertSame('bnt-enhanced', $l['engine']['key']);
        $this->assertSame(Version::NAME, $l['engine']['name']);
        $this->assertSame(explode('-', Version::CURRENT)[0], $l['engine']['version']);
        $this->assertSame(1, preg_match('/\A\d+\.\d+\.\d+\z/', $l['engine']['version']), 'no pre-release suffix');
        $this->assertSame(['key' => 'citadel-control', 'name' => 'Citadel Control'], $l['game']);
        $this->assertTrue($l['signup_open']);
        $this->assertSame(3, $l['players'], 'players without the NPC');
        $this->assertSame(1, $l['active_players'], 'those who played in the last 7 days');
        $this->assertSame('Round 1', $l['round']['name']);
        $this->assertSame(1, preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $l['round']['starts_at']));
        $this->assertSame(48 * 3600, strtotime($l['round']['ends_at']) - strtotime($l['round']['starts_at']));
        $this->assertTrue(abs(strtotime($l['round']['starts_at']) - time()) < 120, 'the round start is in UTC, not the database\'s clock');
        $this->assertSame(1, preg_match('#\Ahttps://bnt\.example\.test/(apple-touch-icon\.png|favicon\.ico)\?v=[0-9a-f]{8}\z#', $l['icon']));
        $this->assertSame(1, preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $l['updated_at']));
        $this->assertSame('20', $l['extra']['Sectors']);
        $this->assertSame('1,440', $l['extra']['Turns a day']);
        $this->assertSame('Random Web (standard map)', $l['extra']['Map layout']);
        $this->assertTrue(count($l['extra']) <= 8);
        foreach ($l['extra'] as $name => $value) {
            $this->assertTrue(mb_strlen($name) <= 32 && mb_strlen($value) <= 100);
        }
    }

    public function testTheModeKeyAndTheModifiersAreTheRoundsOwn(): void
    {
        GameRules::startRound(self::$db, 'xenobe_last_stand', ['round_hours' => 24], 'concentric_rings', ['scarcity' => ['restock_percent' => 50, 'quota_min' => 1, 'quota_max' => 2], 'smuggling' => []]);
        $this->enable();
        $l = $this->json($this->answer());
        $this->assertSame('xenobe-last-stand', $l['game']['key']);
        $this->assertSame('Xenobe Swarm: Last Stand', $l['game']['name']);
        $this->assertSame('Scarcity, Smuggling', $l['extra']['Modifiers']);
        $this->assertSame('Concentric Rings', $l['extra']['Map layout']);
        foreach (array_keys(GameRules::modes()) as $mode) {
            $key = strtolower(str_replace('_', '-', $mode));
            $this->assertSame(1, preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $key), "$mode is a valid key");
        }
    }

    public function testEachCountIsShownOrHiddenOnItsOwn(): void
    {
        $a = $this->makePlayer('Alice');
        $b = $this->makePlayer('Bob');
        $this->makePlayer('Cara');
        self::$db->execute("UPDATE ships SET last_login = now() - interval '10 days' WHERE ship_id IN (:b)", ['b' => $b]);
        self::$db->execute("UPDATE ships SET last_login = now() - interval '10 days' WHERE ship_id = :a", ['a' => $a]);
        $cases = [
            'both' => [true, true, 3, 1], 'players only' => [true, false, 3, null], 'active only' => [false, true, null, 1], 'neither' => [false, false, null, null],
        ];
        foreach ($cases as $label => [$showPlayers, $showActive, $players, $active]) {
            $this->enable(['show_players' => $showPlayers, 'show_active' => $showActive]);
            $l = $this->json($this->answer());
            $this->assertTrue(array_key_exists('players', $l) && array_key_exists('active_players', $l), "$label: both keys are always there");
            $this->assertSame($players, $l['players'], "$label: players");
            $this->assertSame($active, $l['active_players'], "$label: active_players");
            $this->assertSame([], GameListing::problems($l), $label);
        }
        $this->assertSame([5, 5], GameListing::counts(5, 9), 'active is never more than players when both are numbers');
        $this->assertSame([null, 9], GameListing::counts(null, 9), 'nothing to compare with a hidden count');
        $this->assertSame([5, null], GameListing::counts(5, null));
        $this->assertSame([null, null], GameListing::counts(null, null));
        $this->assertSame([GameListing::COUNT_MAX, 0], GameListing::counts(2000000000, -4));
    }

    public function testTheListingKeepsToTheListsLimits(): void
    {
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 24], 'random_web', ['scarcity' => ['restock_percent' => 50, 'quota_min' => 1, 'quota_max' => 2]]);
        $this->enable(['description' => "Tabs\tand\nlines are fine"]);
        $l = $this->json($this->answer());
        $this->assertSame([], GameListing::problems($l), 'a normal listing breaks no limit');
        $this->assertTrue(strlen(json_encode($l)) <= 16384);

        $break = [
            'format' => fn($x) => ['format' => 2] + $x, 'http url' => fn($x) => ['url' => 'http://bnt.example.test'] + $x,
            'url port' => fn($x) => ['url' => 'https://bnt.example.test:8443'] + $x, 'url slash' => fn($x) => ['url' => 'https://bnt.example.test/'] + $x,
            'url upper' => fn($x) => ['url' => 'https://BNT.example.test'] + $x, 'blank name' => fn($x) => ['name' => '  '] + $x,
            'long name' => fn($x) => ['name' => str_repeat('n', 81)] + $x, 'control in name' => fn($x) => ['name' => "a\nb"] + $x,
            'bidi in name' => fn($x) => ['name' => "a\u{202E}b"] + $x, 'language' => fn($x) => ['language' => 'e'] + $x,
            'language chars' => fn($x) => ['language' => 'en_US'] + $x, 'dev version' => fn($x) => ['engine' => ['version' => '3.3.0-dev'] + $x['engine']] + $x,
            'long version' => fn($x) => ['engine' => ['version' => '1234567.0.0'] + $x['engine']] + $x,
            'engine key' => fn($x) => ['engine' => ['key' => 'Bnt'] + $x['engine']] + $x, 'signup text' => fn($x) => ['signup_open' => 'yes'] + $x,
            'players text' => fn($x) => ['players' => '3'] + $x, 'players float' => fn($x) => ['players' => 3.0] + $x,
            'players negative' => fn($x) => ['players' => -1] + $x, 'players huge' => fn($x) => ['players' => 1000000001] + $x,
            'players missing' => fn($x) => array_diff_key($x, ['players' => 1]), 'active over players' => fn($x) => ['players' => 2, 'active_players' => 3] + $x,
            'time not UTC' => fn($x) => ['updated_at' => '2026-12-21T10:00:00+01:00'] + $x,
            'round time' => fn($x) => ['round' => ['name' => 'R', 'starts_at' => 'yesterday'] + $x['round']] + $x,
            'icon http' => fn($x) => ['icon' => 'http://bnt.example.test/a.png'] + $x, 'icon space' => fn($x) => ['icon' => 'https://bnt.example.test/a b.png'] + $x,
            'icon host' => fn($x) => ['icon' => 'https://elsewhere.example.org/a.png'] + $x,
            'nine extra' => fn($x) => ['extra' => array_combine(range('a', 'i'), range(1, 9))] + $x, 'empty extra' => fn($x) => ['extra' => ['A' => '']] + $x,
            'long extra name' => fn($x) => ['extra' => [str_repeat('n', 33) => 'v']] + $x, 'long extra value' => fn($x) => ['extra' => ['n' => str_repeat('v', 101)]] + $x,
            'game key' => fn($x) => ['game' => ['key' => 'a_b', 'name' => 'x']] + $x,
            'description bell' => fn($x) => ['description' => "bell\x07"] + $x,
        ];
        foreach ($break as $label => $change) {
            $this->assertTrue(GameListing::problems($change($l)) !== [], "$label is a limit the list enforces");
        }
        foreach (['https://bnt.example.test/game-1/a.b_c~d', 'https://bnt.example.test'] as $ok) {
            $this->assertSame($ok, GameList::normaliseAppUrl($ok), $ok);
        }
        $big = ['extra' => ['A' => 'x']] + $l;
        $big['description'] = str_repeat('é', 500);
        $this->assertSame([], GameListing::problems($big));
        $big['round']['name'] = str_repeat('z', 80);
        $big['name'] = str_repeat('y', 80);
        $this->assertSame([], GameListing::problems($big), 'at the limits, still valid');
    }

    public function testTheNameIsCleanedAndAListingThatBreaksALimitIsNotPublished(): void
    {
        $this->enable();
        $name = ['game' => ['name' => "  Cool\n Game\u{202E} "] + self::$config['game']];
        $this->assertSame('Cool Game', $this->json($this->answer([], $name))['name'], 'control characters and direction marks are cleaned out of the name');
        $this->assertSame(str_repeat('n', 80), $this->json($this->answer([], ['game' => ['name' => str_repeat('n', 200)] + self::$config['game']]))['name']);
        $this->assertSame('BlackNova Traders', $this->json($this->answer([], ['game' => ['name' => " \n "] + self::$config['game']]))['name'], 'a blank name falls back to the engine\'s');
        $this->enable(['description' => "bell\x07"]);
        $a = $this->answer();
        $this->assertSame(404, $a['status'], 'a listing the list would refuse is not published');
        $listing = new GameListing(self::$db, self::$config, $this->list());
        $this->assertContains('description', (string)$listing->why(['HTTP_HOST' => 'x']), 'and the admin page can say why');
    }

    public function testSignupIsOpenWhileTheRoundRunsAndTheGameIsOpen(): void
    {
        $this->enable();
        $l = $this->json($this->answer());
        $this->assertFalse(isset($l['game']) || isset($l['round']), 'no round: no game and no round field');
        $this->assertTrue($l['signup_open'], 'a universe from before rounds is playable');
        $this->assertSame(0, $l['players']);
        $this->assertSame(0, $l['active_players']);

        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        $this->assertSame('standard', $this->json($this->answer())['game']['key']);
        $this->assertTrue($this->json($this->answer())['signup_open']);
        (new MaintenanceMode(self::$db, self::$config))->enable('Back soon');
        $this->assertFalse($this->json($this->answer())['signup_open'], 'maintenance closes sign-up but the listing still answers');
        (new MaintenanceMode(self::$db, self::$config))->disable();
        self::$db->execute("UPDATE rounds SET state = 'ended', ended_at = now()");
        $this->assertFalse($this->json($this->answer())['signup_open'], 'a finished round takes no new players');
        $this->assertSame(0, $this->json($this->answer())['active_players']);
    }

    public function testTheListingsUpdatedAtIsTheLaterOfTheSaveAndTheRoundStart(): void
    {
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        self::$db->execute("UPDATE rounds SET started_at = now() - interval '3 days'");
        $this->enable();
        $this->assertTrue(abs(strtotime($this->json($this->answer())['updated_at']) - time()) < 120, 'the save is the later');
        $json = json_encode(['enabled' => true, 'description' => 'x', 'show_players' => true, 'show_active' => true, 'list_url' => '', 'app_url' => self::ADDRESS, 'saved_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 10 * 86400)]);
        self::$db->execute('UPDATE npc_settings SET value = :v WHERE key = :k', ['v' => $json, 'k' => GameList::SETTINGS_KEY]);
        $this->assertTrue(abs(strtotime($this->json($this->answer())['updated_at']) - (time() - 3 * 86400)) < 120, 'the round start is the later');
    }

    public function testTheListingsAddress(): void
    {
        $this->enable(['app_url' => '']);
        $this->assertSame(404, $this->answer()['status'], 'no address set and a plain http request: not an address the list reads');
        $this->assertSame('https://game.example.test', $this->json($this->answer(['HTTPS' => 'on']))['url'], 'no address set: the request\'s own, over https');
        $this->assertSame('https://game.example.test', $this->json($this->answer(['HTTP_X_FORWARDED_PROTO' => 'https']))['url']);
        $this->assertSame('https://game.example.test', $this->json($this->answer(['HTTPS' => 'on', 'HTTP_HOST' => 'Game.Example.TEST']))['url'], 'the host in lower case');
        $this->assertSame('https://game.example.test', $this->json($this->answer(['HTTPS' => 'on', 'HTTP_HOST' => 'game.example.test:443']))['url'], 'port 443 is dropped');
        $this->assertSame(1, preg_match('#\Ahttps://game\.example\.test/(apple-touch-icon\.png|favicon\.ico)\?v=[0-9a-f]{8}\z#', $this->json($this->answer(['HTTPS' => 'on']))['icon']));
        foreach (['game.example.test:8443', 'game.example.test:80', 'bad host!', 'a/b', '', 'a b', 'host:99999x', '[::1]', 'localhost', str_repeat('a', 300)] as $host) {
            $this->assertSame(404, $this->answer(['HTTPS' => 'on', 'HTTP_HOST' => $host])['status'], "host '$host' is not published");
        }

        $this->assertSame(self::ADDRESS, $this->json($this->answer([], ['app_url' => self::ADDRESS]))['url'], 'config app_url');
        $this->assertSame(404, $this->answer([], ['app_url' => 'http://insecure.example.com'])['status'], 'a bad app_url is not replaced by a guess');
        $this->assertSame(404, $this->answer([], ['app_url' => 'https://x.example.com/a b'])['status']);
        $this->assertSame(404, $this->answer([], ['app_url' => 'https://x.example.com:8443'])['status']);
        $this->assertSame('https://x.example.com/game', $this->json($this->answer([], ['app_url' => 'https://X.example.com/game/']))['url'], 'a sub-folder path, host in lower case, slash dropped');
        $this->assertSame('https://x.example.com/game/apple-touch-icon.png', explode('?', $this->json($this->answer([], ['app_url' => 'https://x.example.com/game']))['icon'])[0]);
        $this->enable(['app_url' => 'https://other.example.org']);
        $this->assertSame('https://other.example.org', $this->json($this->answer([], ['app_url' => self::ADDRESS]))['url'], 'the page\'s setting wins over the config');
        $this->assertSame(1, preg_match('#\Ahttps://other\.example\.org/#', $this->json($this->answer())['icon']), 'the icon is on the same host');
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/public/apple-touch-icon.png'), 'the icon is a real file, served without a redirect');
    }

    public function testAnUnreadableDatabaseIs503NotAnOptOut(): void
    {
        $this->enable();
        $bad = ['database' => ['host' => '127.0.0.1', 'port' => 1] + self::$config['database']] + self::$config;
        $ref = new \ReflectionProperty(\BNT\Core\Database::class, 'connection');
        $saved = $ref->getValue();
        $ref->setValue(null, null);
        try {
            $a = GameListing::answer(new \BNT\Core\Database($bad), $bad, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => GameListing::PATH, 'HTTP_HOST' => 'x.example.test']);
        } finally {
            $ref->setValue(null, $saved);
        }
        $this->assertSame(503, $a['status']);
        $this->assertSame('300', $a['headers']['Retry-After']);
    }

    // ------------------------------------------------------------------ registering (fake transport)

    private function registrar(callable $answer, ?FakeListTransport &$fake = null): GameListRegistrar
    {
        $fake = new FakeListTransport($answer);
        return new GameListRegistrar($this->list(), $fake);
    }

    private static function reply(int $status, array|string $body): array
    {
        return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body), 'error' => null];
    }

    public function testRegisteringSendsTheAddressAndKeepsTheAnswer(): void
    {
        $r = $this->registrar(fn() => self::reply(201, ['ok' => true, 'status' => 'added', 'name' => 'Ashen Test']), $fake)
            ->send('register', 'https://games.dragonsys.org', self::ADDRESS);
        $this->assertSame(1, count($fake->calls));
        $c = $fake->calls[0];
        $this->assertSame('https://games.dragonsys.org/register', $c['url']);
        $this->assertSame('url=https%3A%2F%2Fbnt.example.test', $c['body']);
        $this->assertTrue(in_array('User-Agent: bnt-enhanced/' . Version::CURRENT . ' (+' . self::ADDRESS . ')', $c['headers'], true));
        $this->assertTrue(in_array('Accept: application/json', $c['headers'], true));
        $this->assertTrue(in_array('Content-Type: application/x-www-form-urlencoded', $c['headers'], true));
        $this->assertSame(10, $c['timeout']);
        $this->assertSame(16384, $c['maxBytes']);
        $this->assertSame(['register', 'answered', 'added', 'Ashen Test', true], [$r['action'], $r['kind'], $r['status'], $r['name'], $r['ok']]);
        $this->assertSame($r, $this->list()->result(), 'the result is kept');
        $text = GameList::describe($r);
        $this->assertSame(1, preg_match('/\AListed on games\.dragonsys\.org \(added \d{4}-\d\d-\d\d \d\d:\d\d UTC\)\z/', $text), $text);

        $u = $this->registrar(fn() => self::reply(200, ['ok' => true, 'status' => 'updated', 'name' => 'Ashen Test']))->send('register', 'https://games.dragonsys.org', self::ADDRESS);
        $this->assertSame(1, preg_match('/\AListed on games\.dragonsys\.org \(updated \d{4}-\d\d-\d\d \d\d:\d\d UTC\)\z/', GameList::describe($u)));
    }

    public function testUnregisteringAndItsThreeAnswers(): void
    {
        $expect = ['removed' => '/\ARemoved from games\.dragonsys\.org \(\d{4}-\d\d-\d\d \d\d:\d\d UTC\)\z/',
            'still-listed' => '/\Agames\.dragonsys\.org still lists the game, because its listing still answers \(\d{4}/',
            'not-listed' => '/\AThe game was not on games\.dragonsys\.org \(\d{4}/'];
        foreach ($expect as $status => $pattern) {
            $r = $this->registrar(fn() => self::reply(200, ['ok' => true, 'status' => $status]), $fake)->send('unregister', 'https://games.dragonsys.org', self::ADDRESS);
            $this->assertSame('https://games.dragonsys.org/unregister', $fake->calls[0]['url']);
            $this->assertSame(['unregister', 'answered', $status], [$r['action'], $r['kind'], $r['status']]);
            $this->assertSame(1, preg_match($pattern, GameList::describe($r)), GameList::describe($r));
            $this->assertFalse(GameList::isListedOnList($r));
        }
        // register's statuses are not unregister's
        $r = $this->registrar(fn() => self::reply(200, ['ok' => true, 'status' => 'added']))->send('unregister', 'https://games.dragonsys.org', self::ADDRESS);
        $this->assertSame('unreachable', $r['kind']);
    }

    public function testTheListRefusingItShowsItsReasonWhateverTheStatus(): void
    {
        foreach ([404, 422, 400, 429, 502, 503, 200] as $http) {
            $r = $this->registrar(fn() => self::reply($http, ['ok' => false, 'error' => "The listing says\nno <b>way</b>\t" . str_repeat('x', 400)]))
                ->send('register', 'https://games.dragonsys.org', self::ADDRESS);
            $this->assertSame(['refused', false], [$r['kind'], $r['ok']], "HTTP $http");
            $this->assertNotContains("\n", $r['reason']);
            $this->assertNotContains("\t", $r['reason']);
            $this->assertTrue(mb_strlen($r['reason']) <= 300, 'cut to 300 characters');
            $this->assertSame(1, preg_match('/\AThe list refused it: The listing says no <b>way<\/b> x+… \(\d{4}/u', GameList::describe($r)), GameList::describe($r));
        }
        $r = $this->registrar(fn() => self::reply(400, ['ok' => false]))->send('register', 'https://games.dragonsys.org', self::ADDRESS);
        $this->assertSame('refused', $r['kind']);
        $this->assertContains('HTTP 400', $r['reason']);
    }

    public function testNoAnswerTheWrongAnswerAndAnythingElseIsUnreachableAndNeverThrows(): void
    {
        $cases = [
            'timeout' => [fn() => ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 10001 milliseconds'], 'timed out'],
            'html' => [fn() => self::reply(200, '<html>Parked domain</html>'), 'not the list\'s JSON (HTTP 200)'],
            'redirect' => [fn() => self::reply(301, ''), 'redirect'],
            'unknown status' => [fn() => self::reply(200, ['ok' => true, 'status' => 'mystery']), 'mystery'],
            'no status' => [fn() => self::reply(200, ['ok' => true]), 'status'],
            'ok not a bool' => [fn() => self::reply(200, ['ok' => 'yes', 'status' => 'added']), 'not the list\'s JSON'],
            'throws' => [function () { throw new \RuntimeException("Boom\nsecond line"); }, 'Boom second line'],
            'too big' => [fn() => self::reply(200, str_repeat(' ', 20000) . '{"ok":true,"status":"added"}'), 'not the list\'s JSON'],
        ];
        foreach ($cases as $label => [$answer, $reasonHas]) {
            $r = $this->registrar($answer)->send('register', 'https://games.dragonsys.org', self::ADDRESS);
            $this->assertSame(['unreachable', false], [$r['kind'], $r['ok']], $label);
            $this->assertContains($reasonHas, $r['reason'], $label);
            $this->assertSame(1, preg_match('/\ACould not reach the list: .+ \(\d{4}-\d\d-\d\d \d\d:\d\d UTC\)\z/u', GameList::describe($r)), $label);
        }
    }

    public function testWithoutAGoodAddressOrListNothingIsSent(): void
    {
        $r = $this->registrar(fn() => self::reply(201, ['ok' => true, 'status' => 'added']), $fake)
            ->send('register', 'https://games.dragonsys.org', null, 'Set the address first.');
        $this->assertSame(0, count($fake->calls));
        $this->assertSame(['skipped', false, 'Set the address first.'], [$r['kind'], $r['ok'], $r['reason']]);
        $this->assertSame('Set the address first.', GameList::describe($r));
        $this->assertSame('skipped', $this->list()->result()['kind']);

        foreach (['http://example.com', 'https://x.example/path', '', 'games.dragonsys.org'] as $badList) {
            $r = $this->registrar(fn() => self::reply(201, ['ok' => true, 'status' => 'added']), $fake)->send('register', $badList, self::ADDRESS);
            $this->assertSame(0, count($fake->calls), "'$badList' is not a list address");
            $this->assertSame('skipped', $r['kind']);
        }
        $local = $this->registrar(fn() => self::reply(201, ['ok' => true, 'status' => 'added']), $fake)->send('register', 'http://127.0.0.1:8081', self::ADDRESS);
        $this->assertSame('answered', $local['kind'], 'a list on this computer may use http');
        $this->assertSame('http://127.0.0.1:8081/register', $fake->calls[0]['url']);
    }

    public function testTheAddressWithoutAGoodAppUrlSaysWhy(): void
    {
        $none = $this->list()->address($this->list()->settings());
        $this->assertNull($none['url']);
        $this->assertSame('none', $none['source']);
        $this->assertContains('no public address', $none['reason']);
        $badConfig = $this->list(['app_url' => 'http://insecure.example.com'])->address($this->list()->settings());
        $this->assertNull($badConfig['url']);
        $this->assertSame('config', $badConfig['source']);
        $this->assertContains('https://', $badConfig['reason']);
        $good = $this->list(['app_url' => 'https://bnt.example.com'])->address($this->list()->settings());
        $this->assertSame(['https://bnt.example.com', 'config'], [$good['url'], $good['source']]);
        $this->enable(['app_url' => 'https://page.example.com']);
        $page = $this->list(['app_url' => 'https://bnt.example.com'])->address($this->list()->settings());
        $this->assertSame(['https://page.example.com', 'page'], [$page['url'], $page['source']], 'the page\'s address wins');
    }

    // ------------------------------------------------------------------ the real transports against a mock list

    /** @return array<string, ListTransport> */
    private function transports(): array
    {
        return ['curl' => new CurlListTransport(), 'stream' => new StreamListTransport()];
    }

    public function testBothTransportsPostToAListOnThisComputer(): void
    {
        $headers = ['User-Agent: bnt-enhanced/test', 'Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'];
        foreach ($this->transports() as $name => $t) {
            $a = $t->post($this->mockUrl() . '/register', 'url=https%3A%2F%2Fbnt.example.test', $headers, 10, 16384);
            $this->assertSame([201, null], [$a['status'], $a['error']], $name);
            $this->assertSame('added', json_decode($a['body'], true)['status'], $name);
        }
        $seen = $this->mockRequests();
        $this->assertSame(2, count($seen));
        foreach ($seen as $req) {
            $this->assertSame(['POST', '/register', 'url=https%3A%2F%2Fbnt.example.test', 'bnt-enhanced/test', 'application/json', 'application/x-www-form-urlencoded'],
                [$req['method'], $req['path'], $req['body'], $req['user_agent'], $req['accept'], $req['content_type']]);
            $this->assertFalse($req['cookie'], 'no cookie');
        }
    }

    public function testTheTransportsFollowNoRedirectRefuseHttpAndCapTheAnswer(): void
    {
        $this->mockAnswer(['/register' => ['status' => 302, 'location' => $this->mockUrl() . '/elsewhere', 'body' => ''],
            '/unregister' => ['status' => 200, 'body' => '{"ok":true,"status":"removed","pad":"' . str_repeat('x', 20000) . '"}']]);
        foreach ($this->transports() as $name => $t) {
            $a = $t->post($this->mockUrl() . '/register', 'url=x', [], 10, 16384);
            $this->assertSame([302, null], [$a['status'], $a['error']], "$name: the redirect is the answer");

            $big = $t->post($this->mockUrl() . '/unregister', 'url=x', [], 10, 16384);
            $this->assertContains('larger than 16 KB', (string)$big['error'], "$name: the answer is capped");
            $this->assertSame('', $big['body']);

            $http = $t->post('http://example.com/register', 'url=x', [], 10, 16384);
            $this->assertSame(0, $http['status'], "$name: plain http only to this computer");
            $this->assertContains('only https', (string)$http['error']);
            $this->assertSame(0, $t->post('ftp://127.0.0.1/register', 'url=x', [], 10, 16384)['status']);

            $down = $t->post('http://127.0.0.1:1/register', 'url=x', [], 5, 16384);
            $this->assertSame(0, $down['status'], "$name: a refused connection");
            $this->assertTrue((string)$down['error'] !== '');
        }
        $this->assertSame([], array_values(array_filter($this->mockRequests(), fn($r) => $r['path'] === '/elsewhere')), 'a redirect is never followed');
    }

    public function testTheDefaultTransportIsCurlWhenTheExtensionIsThere(): void
    {
        $this->assertSame(function_exists('curl_init') ? CurlListTransport::class : StreamListTransport::class, GameListRegistrar::defaultTransport()::class);
    }

    // ------------------------------------------------------------------ the web: listing, admin page, registering

    public function testTheListingFileIsServedBeforeAnySessionAndNeverSetsACookie(): void
    {
        $off = $this->web('GET', GameListing::PATH, [], false);
        $this->assertSame(404, $off['status']);
        $this->assertSame('Not found', $off['body']);
        $this->assertNotContains('Set-Cookie', $off['head'], 'no cookie while off');
        $this->assertNotContains('Location:', $off['head']);

        $this->enable(['app_url' => '']);
        $this->assertSame(404, $this->web('GET', GameListing::PATH, [], false)['status'], 'listed but no address the list reads (plain http here): 404, not a guess');
        $this->enable();
        $on = $this->web('GET', GameListing::PATH . '?x=1', [], false);
        $this->assertSame(200, $on['status']);
        $this->assertNotContains('Set-Cookie', $on['head'], 'no session cookie');
        $this->assertSame(1, preg_match('/^Content-Type: application\/json; charset=utf-8\r$/mi', $on['head']));
        $this->assertSame(1, preg_match('/^Access-Control-Allow-Origin: \*\r$/mi', $on['head']));
        $this->assertSame(1, preg_match('/^Cache-Control: public, max-age=300\r$/mi', $on['head']));
        $l = json_decode($on['body'], true);
        $this->assertSame(self::ADDRESS, $l['url']);
        $this->assertSame('bnt-enhanced', $l['engine']['key']);
        $this->assertNotContains('<html', $on['body'], 'no layout');

        $head = $this->web('HEAD', GameListing::PATH, [], false);
        $this->assertSame([200, ''], [$head['status'], $head['body']]);
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $r = $this->web($method, GameListing::PATH, [], false);
            $this->assertSame([404, 'Not found'], [$r['status'], $r['body']], $method);
        }
        $other = $this->web('GET', '/.well-known/acme-challenge/token', [], false);
        $this->assertNotContains('"engine"', $other['body'], 'the rest of /.well-known/ is not the listing');
        $this->assertSame(404, $other['status']);

        (new MaintenanceMode(self::$db, self::$config))->enable('Back soon');
        $this->assertSame(200, $this->web('GET', GameListing::PATH, [], false)['status'], 'maintenance does not hide the listing');
        $this->assertSame(503, $this->web('GET', '/', [], false)['status'], 'while a page does');
        (new MaintenanceMode(self::$db, self::$config))->disable();
    }

    public function testTheAdminPageIsAdminOnlyAndShowsTheDefaults(): void
    {
        $this->assertSame('/admin/login', $this->web('GET', '/admin/game-list')['location']);
        $this->assertSame('/admin/login', $this->web('POST', '/admin/game-list', ['enabled' => '1'])['location']);
        $this->assertSame('/admin/login', $this->web('POST', '/admin/game-list/register', [])['location']);
        $this->assertSame([], $this->mockRequests());

        $this->adminLogin();
        $page = $this->web('GET', '/admin/game-list');
        $this->assertSame(200, $page['status']);
        foreach (['Game list', 'List this game', 'Description', 'Show the number of players', 'Show the number of active players', 'https://games.dragonsys.org', 'The game has no public address',
            'description you write', 'By hand', 'href="/admin/game-list"'] as $needle) {
            $this->assertContains($needle, $page['body'], $needle);
        }
        $this->assertNotContains('Register again', $page['body'], 'nothing to register while off');
        $this->assertNotContains('Fatal error', $page['body']);
        $this->assertSame(1, preg_match('/name="enabled" value="1"(?! checked)/', $page['body']), 'off by default');
        $this->assertSame(1, preg_match('/name="show_players" value="1" checked/', $page['body']), 'the counts are on by default');
        $this->assertSame(1, preg_match('/name="show_active" value="1" checked/', $page['body']));
    }

    public function testSavingRegistersTurnsOffUnregistersAndAFailureNeverBlocksTheSave(): void
    {
        $this->adminLogin();
        $list = $this->list();

        // A bad value stores nothing and sends nothing.
        $bad = $this->save($this->form(['description' => '', 'list_url' => 'http://example.com']));
        $this->assertSame(422, $bad['status']);
        $this->assertContains('Nothing saved', $bad['body']);
        $this->assertContains('A test game.', $this->save($this->form(['app_url' => 'http://x.example.com']))['body'], 'the form comes back with what was typed');
        $this->assertFalse($list->settings()['enabled']);
        $this->assertNull($list->settings()['saved_at'], 'nothing was stored');
        $this->assertSame([], $this->mockRequests());

        // A wrong form token changes nothing.
        $r = $this->save($this->form(), 'wrong');
        $this->assertSame('/admin/game-list', $r['location']);
        $this->assertFalse($list->settings()['enabled']);
        $this->assertSame([], $this->mockRequests());

        // On: saved first, then the list is told.
        $r = $this->save($this->form(['description' => "Line one\r\nLine two"]));
        $this->assertSame('/admin/game-list', $r['location']);
        $s = $list->settings();
        $this->assertSame([true, "Line one\nLine two", true, $this->mockUrl(), self::ADDRESS], [$s['enabled'], $s['description'], $s['show_players'] && $s['show_active'], $s['list_url'], $s['app_url']]);
        $seen = $this->mockRequests();
        $this->assertSame(1, count($seen));
        $this->assertSame(['POST', '/register', 'url=https%3A%2F%2Fbnt.example.test'], [$seen[0]['method'], $seen[0]['path'], $seen[0]['body']]);
        $this->assertSame('bnt-enhanced/' . Version::CURRENT . ' (+' . self::ADDRESS . ')', $seen[0]['user_agent']);
        $this->assertFalse($seen[0]['cookie']);

        $page = $this->web('GET', '/admin/game-list');
        $this->assertContains('Saved. Listed on 127.0.0.1:' . self::$mockPort . ' (added ', $page['body'], 'the flash says what the list said');
        $this->assertSame(1, preg_match('/Listed on 127\.0\.0\.1:' . self::$mockPort . ' \(added \d{4}-\d\d-\d\d \d\d:\d\d UTC\)/', $page['body']));
        $this->assertContains('href="' . $this->mockUrl() . '/bnt-enhanced"', $page['body'], 'See the game on the list');
        $this->assertContains('See the game on the list', $page['body']);
        $this->assertContains('Register again', $page['body']);
        $this->assertContains('&quot;format&quot;: 1', $page['body'], 'the listing as published, escaped');
        $this->assertContains('&quot;url&quot;: &quot;https://bnt.example.test&quot;', $page['body']);
        $this->assertContains('href="' . $this->mockUrl() . '/join?url=https%3A%2F%2Fbnt.example.test"', $page['body']);
        $this->assertContains('href="' . $this->mockUrl() . '/leave?url=https%3A%2F%2Fbnt.example.test"', $page['body']);
        $this->assertContains('https://bnt.example.test', $page['body']);

        // The footer's "Find other games" link, only while listed.
        $front = $this->web('GET', '/');
        $this->assertContains('Find other games', $front['body']);
        $this->assertContains('href="' . $this->mockUrl() . '/bnt-enhanced"', $front['body']);

        // Saved again while on: the list reads the game again.
        $this->save($this->form(['description' => 'Changed text.']));
        $this->assertSame(2, count($this->mockRequests()));
        $this->assertSame('/register', $this->mockRequests()[1]['path']);
        $this->assertSame('Changed text.', $list->settings()['description']);

        // Register again.
        $r = $this->web('POST', '/admin/game-list/register', ['csrf_token' => $this->csrf('/admin/game-list')]);
        $this->assertSame('/admin/game-list', $r['location']);
        $this->assertSame(3, count($this->mockRequests()));
        $this->assertSame('/register', $this->mockRequests()[2]['path']);
        $wrong = $this->web('POST', '/admin/game-list/register', ['csrf_token' => 'wrong']);
        $this->assertSame(3, count($this->mockRequests()), 'a wrong token sends nothing');

        // The list refuses: the save still happens, the page says why.
        $this->mockAnswer(['/register' => ['status' => 404, 'body' => ['ok' => false, 'error' => 'The game\'s listing answers 404 (<script>)']]]);
        $this->save($this->form(['description' => 'Saved despite the refusal.']));
        $this->assertSame('Saved despite the refusal.', $list->settings()['description']);
        $page = $this->web('GET', '/admin/game-list');
        $this->assertContains('Saved. The list refused it: The game&#039;s listing answers 404 (&lt;script&gt;)', $page['body'], 'the list\'s text is escaped');
        $this->assertNotContains('<script>', $page['body']);
        $this->assertNotContains('See the game on the list', $page['body'], 'no link after a refusal');

        // Not reachable at all: still saved.
        $before = count($this->mockRequests());
        $this->save($this->form(['description' => 'Saved while the list is down.', 'list_url' => 'http://127.0.0.1:1']));
        $this->assertSame('Saved while the list is down.', $list->settings()['description']);
        $this->assertSame($before, count($this->mockRequests()), 'changing the list while on registers with the new one only and leaves the old list as it was');
        $this->assertContains('Saved. Could not reach the list: ', $this->web('GET', '/admin/game-list')['body']);

        // Back to the mock list, then off: unregister to the list it was on.
        $this->mockAnswer([]);
        $this->save($this->form());
        $before = count($this->mockRequests());
        $this->save($this->form(['enabled' => '0']));
        $seen = $this->mockRequests();
        $this->assertSame($before + 1, count($seen));
        $last = end($seen);
        $this->assertSame(['POST', '/unregister', 'url=https%3A%2F%2Fbnt.example.test'], [$last['method'], $last['path'], $last['body']]);
        $this->assertFalse($list->settings()['enabled']);
        $page = $this->web('GET', '/admin/game-list');
        $this->assertSame(1, preg_match('/Saved\. Removed from 127\.0\.0\.1:' . self::$mockPort . ' \(\d{4}/', $page['body']));
        $this->assertNotContains('Register again', $page['body']);
        $this->assertNotContains('Find other games', $this->web('GET', '/')['body'], 'the footer link goes with the listing');
        $this->assertSame(404, $this->web('GET', GameListing::PATH, [], false)['status']);

        // Off and still off: nothing is sent. Register again is refused with a note.
        $this->save($this->form(['enabled' => '0']));
        $this->assertSame($before + 1, count($this->mockRequests()));
        $r = $this->web('POST', '/admin/game-list/register', ['csrf_token' => $this->csrf('/admin/game-list')]);
        $this->assertSame('/admin/game-list', $r['location']);
        $this->assertContains('The game is not listed', $this->web('GET', '/admin/game-list')['body']);
        $this->assertSame($before + 1, count($this->mockRequests()), 'refused while not listed');
    }

    public function testWithoutAGoodAddressNothingIsSentAndThePageSaysWhy(): void
    {
        $this->adminLogin();
        $this->save($this->form(['app_url' => '']));
        $this->assertTrue($this->list()->settings()['enabled'], 'saved');
        $this->assertSame([], $this->mockRequests(), 'nothing is sent without a public address');
        $page = $this->web('GET', '/admin/game-list');
        $this->assertContains('The game has no public address', $page['body']);
        $this->assertSame('skipped', $this->list()->result()['kind']);
        $this->assertContains('Find other games', $this->web('GET', '/')['body'], 'the listing is on, so the footer link is');
        $this->assertSame(404, $this->web('GET', GameListing::PATH, [], false)['status'], 'over plain http on a port there is no address the list reads');
        $this->assertContains('the listing file answers 404 because', $page['body']);
        $this->assertNotContains('/join?url=', $page['body'], 'no address to give the join link');
        $r = $this->web('POST', '/admin/game-list/register', ['csrf_token' => $this->csrf('/admin/game-list')]);
        $this->assertSame([], $this->mockRequests());
        $this->assertContains('The game has no public address', $this->web('GET', '/admin/game-list')['body']);
    }

    public function testTheListingNeverNamesPlayersOrAdmins(): void
    {
        $this->makePlayer('Secret Captain Zed');
        $this->enable();
        $body = $this->answer()['body'];
        $this->assertNotContains('Secret Captain Zed', $body);
        $this->assertNotContains('@example.com', $body);
    }
}

/** A list transport that answers from a callable and remembers every request. */
final class FakeListTransport implements ListTransport
{
    /** @var list<array{url: string, body: string, headers: array, timeout: int, maxBytes: int}> */
    public array $calls = [];

    /** @param callable(): array{status: int, body: string, error: ?string} $answer */
    public function __construct(private $answer) {}

    public function post(string $url, string $body, array $headers, int $timeout, int $maxBytes): array
    {
        $this->calls[] = compact('url', 'body', 'headers', 'timeout', 'maxBytes');
        return ($this->answer)();
    }
}
