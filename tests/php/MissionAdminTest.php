<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\Services;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\MissionService;
use BNT\Services\PlayerCounters;

/**
 * Admin -> Missions (issue #292): per-mission on/off, goals, rewards, name and text, and the smallest trade that counts for
 * the Trader mission. A mission nobody changed plays as before; the player page, the API and claim() follow what the admin
 * saved; progress and claimed tiers are kept whatever the goals become; the page works before the database update.
 */
final class MissionAdminTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';
    private static string $adminJar = '';
    private static string $errLog = '';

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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_missadm_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
                'BNT_TEST_STDERR' => self::$errLog = sys_get_temp_dir() . '/bnt_missadm_err_' . bin2hex(random_bytes(4)) . '.txt',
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
        @unlink(self::$errLog);
        @unlink(sys_get_temp_dir() . '/bnt_missadm_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        self::$adminJar = tempnam(sys_get_temp_dir(), 'bntadm');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        @unlink(self::$adminJar);
    }

    // ------------------------------------------------------------------ helpers

    private function missions(): MissionService
    {
        return new MissionService($this->db(), self::$config, $this->svc('playerCounters'));
    }

    private function counters(): PlayerCounters
    {
        return $this->svc('playerCounters');
    }

    private function credits(int $id): int
    {
        return (int)$this->ship($id)['credits'];
    }

    private function rows(): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM mission_settings')['c'];
    }

    private function line(array $lines, string $key): ?array
    {
        foreach ($lines as $l) {
            if ($l['key'] === $key) {
                return $l;
            }
        }
        return null;
    }

    /** The admin's form for a line, as the page posts it: the defaults of the trader line with $over on top. */
    private function form(array $over = []): array
    {
        return $over + ['enabled' => '1', 'name' => '', 'text' => '', 'goals' => ['50', '250', '1000'], 'rewards' => ['20000', '60000', '200000']];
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
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        return ['status' => $status, 'body' => substr($raw, $size), 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : null];
    }

    private function csrf(string $path, bool $admin = false): string
    {
        $r = $this->web('GET', $path, [], $admin);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function adminLogin(): void
    {
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login', true), 'password' => 'secret'], true);
    }

    private function adminPost(string $path, array $form): array
    {
        return $this->web('POST', $path, ['csrf_token' => $this->csrf('/admin/missions', true)] + $form, true);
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

    private function api(string $method, string $path, string $token): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token]]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    // ------------------------------------------------------------------ the update and the defaults

    public function testTheUpdateTheMenuAndTheSettingAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_mission_settings', Migrator::ORDER, true));
        $this->assertTrue(is_file($root . '/database/migrations/add_mission_settings.sql'));
        $this->assertSame('Missions', array_merge(...array_values(\BNT\Services\PageStyle::ADMIN_MENU))['/admin/missions'] ?? null);
        $spec = GameSettings::specs()['missions.trader_min_value'];
        $this->assertSame('Missions', $spec['group']);
        $this->assertSame(1000, GameSettings::get(self::$config, 'missions.trader_min_value'), 'the default is the old 1,000');
        $this->assertSame(PlayerCounters::MIN_TRADE_VALUE, $this->missions()->traderMinimum());
    }

    public function testWithoutARowEveryMissionPlaysOnItsDefaults(): void
    {
        $this->assertSame(0, $this->rows());
        $m = $this->missions();
        $effective = $m->effective();
        $this->assertSame(array_keys(MissionService::LINES), array_keys($effective));
        foreach ($effective as $key => $e) {
            $d = $m->defaults($key);
            $this->assertTrue($e['enabled']);
            $this->assertFalse($e['custom'], "$key is not changed");
            $this->assertSame(MissionService::LINES[$key]['goals'], $e['goals'], "$key keeps its goals");
            $this->assertSame($d['rewards'], $e['rewards']);
            $base = MissionService::LINES[$key]['reward'];
            $this->assertSame([$base, $base * 3, $base * 10], $e['rewards'], "$key keeps the 1 / 3 / 10 times pattern");
            $this->assertSame(MissionService::LINES[$key]['name'], $e['name']);
        }
        $this->assertSame('Make trades at ports. A trade counts when it moves at least 1,000 credits.', $effective['trader']['text'], 'the text the game always had');

        $me = $this->makePlayer('Plain', ['credits' => 0]);
        $lines = $m->forShip($me);
        $this->assertSame(6, count($lines));
        $this->assertSame(['trader', 'merchant', 'explorer', 'builder', 'bounty_hunter', 'warrior'], array_column($lines, 'key'));
        $this->assertSame([50, 250, 1000], array_column($this->line($lines, 'trader')['tiers'], 'goal'));
        $this->assertSame([20000, 60000, 200000], array_column($this->line($lines, 'trader')['tiers'], 'reward'));

        // The reward settings of Admin -> Settings still set a mission that has no row.
        $config = self::$config;
        $config['missions']['reward_trader'] = 1000;
        $this->assertSame([1000, 3000, 10000], (new MissionService($this->db(), $config, $this->counters()))->effective()['trader']['rewards']);
    }

    // ------------------------------------------------------------------ one mission off

    public function testAMissionSwitchedOffIsHiddenAndCannotBeClaimed(): void
    {
        $me = $this->makePlayer('Off Fan', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 60);
        $this->counters()->increment($me, PlayerCounters::SHIPS_DESTROYED, 1);
        $m = $this->missions();

        $r = $m->save('trader', $this->form(['enabled' => '0']));
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('enabled: on -> off', implode('; ', $r['changes']));
        $this->assertSame(['merchant', 'explorer', 'builder', 'bounty_hunter', 'warrior'], array_column($m->forShip($me), 'key'), 'the line is gone');
        $this->assertSame(1, $m->claimableCount($me), 'only the warrior tier counts now, not the trader tier');
        $claim = $m->claim($me, 'trader');
        $this->assertSame('MISSIONS_OFF', $claim['code']);
        $this->assertContains('switched off', $claim['error']);
        $this->assertSame(0, $this->credits($me));
        $this->assertTrue($m->claim($me, 'warrior')['success'], 'the others still work');
        $this->counters()->increment($me, PlayerCounters::TRADES);
        $this->assertSame(61, $this->counters()->get($me, PlayerCounters::TRADES), 'the counter keeps counting');

        // Switched on again, the progress is still there.
        $m->save('trader', $this->form(['enabled' => '1']));
        $this->assertSame(0, $this->rows(), 'back to the defaults: the row is gone');
        $this->assertTrue($this->line($m->forShip($me), 'trader')['tiers'][0]['claimable']);
        $this->assertTrue($m->claim($me, 'trader')['success']);
    }

    public function testThePageAndTheApiFollowASwitchedOffMission(): void
    {
        $me = $this->makePlayer('Page And Api', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 60);
        $token = $this->token($me);
        $this->login($me);
        $this->assertPage($this->web('GET', '/missions'), 'before', ['name="mission" value="trader"', 'Merchant']);

        $this->missions()->save('trader', $this->form(['enabled' => '0']));
        $this->assertPage($this->web('GET', '/missions'), 'trader off', ['Merchant', 'Explorer'], ['name="mission" value="trader"', 'Make trades at ports']);
        $d = $this->api('GET', '/api/v1/game/missions', $token)['json']['data'];
        $this->assertSame(['merchant', 'explorer', 'builder', 'bounty_hunter', 'warrior'], array_column($d['missions'], 'key'));
        $claim = $this->api('POST', '/api/v1/game/missions/trader/claim', $token);
        $this->assertSame(400, $claim['status']);
        $this->assertSame('MISSIONS_OFF', $claim['json']['error']['code']);
        $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/skills'), 'mission' => 'trader']);
        $this->assertContains('switched off', $this->web('GET', '/missions')['body']);
        $this->assertSame(0, $this->credits($me));

        // Every mission off: the page says so instead of showing an empty grid.
        foreach (array_keys(MissionService::LINES) as $key) {
            $this->missions()->save($key, $this->form(['enabled' => '0', 'goals' => MissionService::LINES[$key]['goals'], 'rewards' => $this->missions()->defaults($key)['rewards']]));
        }
        $this->assertPage($this->web('GET', '/missions'), 'all off', ['No missions are open'], ['<progress']);
        $this->assertSame([], $this->api('GET', '/api/v1/game/missions', $token)['json']['data']['missions']);
    }

    // ------------------------------------------------------------------ goals and rewards

    public function testCustomGoalsRewardsNameAndTextApplyEverywhere(): void
    {
        $me = $this->makePlayer('Customer', ['credits' => 0]);
        $token = $this->token($me);
        $m = $this->missions();
        $r = $m->save('trader', $this->form(['name' => '  Dealer ', 'text' => "Sell\n  things.", 'goals' => ['5', '20', '100'], 'rewards' => ['100', '5,000', '1']]));
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(1, $this->rows());
        $e = $m->effective()['trader'];
        $this->assertTrue($e['custom']);
        $this->assertSame('Dealer', $e['name']);
        $this->assertSame('Sell things.', $e['text'], 'runs of blanks and line breaks become one space');
        $this->assertSame([5, 20, 100], $e['goals']);
        $this->assertSame([100, 5000, 1], $e['rewards'], 'a later tier may pay less: the rewards are the admin\'s');
        $this->assertSame(5000, $m->reward('trader', 2));

        $line = $this->line($m->forShip($me), 'trader');
        $this->assertSame('Dealer', $line['name']);
        $this->assertSame('Sell things.', $line['text']);
        $this->assertSame([5, 20, 100], array_column($line['tiers'], 'goal'));
        $this->assertSame('trades', $line['unit'], 'the unit stays');
        $this->assertSame(['merchant', 'explorer'], array_slice(array_column($m->forShip($me), 'key'), 1, 2), 'other lines are untouched');

        $this->counters()->increment($me, PlayerCounters::TRADES, 4);
        $early = $m->claim($me, 'trader');
        $this->assertSame('NOT_READY', $early['code']);
        $this->assertContains('4 of 5 trades', $early['error']);
        $this->counters()->increment($me, PlayerCounters::TRADES, 30);
        $first = $m->claim($me, 'trader');
        $this->assertSame(['mission' => 'trader', 'tier' => 1, 'reward' => 100, 'next_tier' => 2], $first['data']);
        $this->assertContains('Dealer mission, tier 1: 100 credits claimed', $first['message']);
        $this->assertSame(5000, $m->claim($me, 'trader')['data']['reward']);
        $this->assertSame(5100, $this->credits($me));

        $api = $this->api('GET', '/api/v1/game/missions', $token)['json']['data']['missions'][0];
        $this->assertSame('Dealer', $api['name']);
        $this->assertSame([5, 20, 100], array_column($api['tiers'], 'goal'));
        $this->assertSame([100, 5000, 1], array_column($api['tiers'], 'reward'));

        $this->login($me);
        $this->assertPage($this->web('GET', '/missions'), 'player page', ['Dealer', 'Sell things.', 'of <strong>100</strong> trades'], ['Make trades at ports']);
    }

    public function testLoweringAGoalLetsPlayersClaimAtOnce(): void
    {
        $me = $this->makePlayer('Patient', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 60);
        $m = $this->missions();
        $this->assertTrue($m->claim($me, 'trader')['success'], 'tier 1 at 50 trades');
        $this->assertFalse($this->line($m->forShip($me), 'trader')['tiers'][1]['claimable'], 'tier 2 needs 250');

        $m->save('trader', $this->form(['goals' => ['50', '55', '1000']]));
        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertSame(['claimed', 'open', 'locked'], array_column($trader['tiers'], 'state'));
        $this->assertTrue($trader['tiers'][1]['claimable'], 'the lowered goal is reached already');
        $this->assertSame(1, $m->claimableCount($me));
        $this->assertTrue($m->claim($me, 'trader')['success'], 'and can be claimed at once');
        $this->assertSame(20000 + 60000, $this->credits($me));
    }

    public function testRaisingAGoalNeverTakesBackAClaimedTier(): void
    {
        $me = $this->makePlayer('Claimed Already', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 300);
        $m = $this->missions();
        $this->assertTrue($m->claim($me, 'trader')['success']);
        $this->assertTrue($m->claim($me, 'trader')['success']);
        $this->assertSame(80000, $this->credits($me));

        $m->save('trader', $this->form(['goals' => ['500', '600', '700']]));
        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertSame(['claimed', 'claimed', 'open'], array_column($trader['tiers'], 'state'), 'the claimed tiers stay claimed');
        $this->assertSame(300, $trader['value'], 'progress is kept');
        $this->assertSame(2, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM mission_claims WHERE ship_id = :s AND mission = 'trader'", ['s' => $me])['c']);
        $this->assertSame('NOT_READY', $m->claim($me, 'trader')['code'], 'the next tier now needs 700');
        $this->assertSame(80000, $this->credits($me), 'nothing is paid back or twice');
        $this->assertContains('300 of 700 trades', $m->claim($me, 'trader')['error']);
    }

    public function testSavingTheDefaultsRemovesTheRowAndResetDoes(): void
    {
        $m = $this->missions();
        $this->assertTrue($m->save('builder', $this->form(['goals' => ['1', '3', '10'], 'rewards' => ['250000', '750000', '2500000']]))['success']);
        $this->assertSame(0, $this->rows(), 'the defaults are not stored');
        $this->assertSame([], $m->save('builder', $this->form(['goals' => ['1', '3', '10'], 'rewards' => ['250000', '750000', '2500000']]))['changes']);

        $m->save('builder', $this->form(['goals' => ['2', '3', '10'], 'rewards' => ['1', '2', '3']]));
        $m->save('warrior', $this->form(['enabled' => '0', 'goals' => ['1', '10', '50'], 'rewards' => ['50000', '150000', '500000']]));
        $this->assertSame(2, $this->rows());
        $this->assertTrue($m->effective()['builder']['custom']);
        $r = $m->reset('builder');
        $this->assertTrue($r['success']);
        $this->assertSame(['reset to defaults'], $r['changes']);
        $this->assertFalse($m->effective()['builder']['custom']);
        $this->assertSame([1, 3, 10], $m->effective()['builder']['goals']);
        $this->assertSame(1, $this->rows(), 'only the other mission keeps its row');
        $this->assertSame([], $m->reset('builder')['changes'], 'nothing to reset twice');
        $this->assertSame('NOT_FOUND', $m->reset('nonsense')['code']);
        $this->assertSame('NOT_FOUND', $m->save('nonsense', $this->form())['code']);
    }

    public function testANameCanLookLikeABooleanOrANumber(): void
    {
        $m = $this->missions();
        $this->assertTrue($m->save('explorer', $this->form(['name' => '1', 'text' => 'true', 'goals' => ['10', '20', '30'], 'rewards' => ['0', '0', '0']]))['success']);
        $row = $this->db()->fetchOne("SELECT name, description FROM mission_settings WHERE mission = 'explorer'");
        $this->assertSame('1', $row['name']);
        $this->assertSame('true', $row['description']);
        $this->assertSame('1', $m->effective()['explorer']['name']);
    }

    public function testRewardsOfZeroAreAllowedAndABlankNameMeansTheDefault(): void
    {
        $me = $this->makePlayer('Free Rider', ['credits' => 7]);
        $this->counters()->increment($me, PlayerCounters::BASES_BUILT, 1);
        $m = $this->missions();
        $m->save('builder', $this->form(['name' => 'Home Builder', 'goals' => ['1', '3', '10'], 'rewards' => ['0', '1', '2']]));
        $this->assertSame(0, $m->claim($me, 'builder')['data']['reward']);
        $this->assertSame(7, $this->credits($me));
        $m->save('builder', $this->form(['name' => '', 'goals' => ['1', '3', '10'], 'rewards' => ['0', '1', '2']]));
        $this->assertSame('Builder', $m->effective()['builder']['name'], 'a blank name is the default again');
        $this->assertTrue($m->effective()['builder']['custom']);
    }

    // ------------------------------------------------------------------ validation

    public function testBadInputIsRefusedAndNothingIsSaved(): void
    {
        $m = $this->missions();
        $bad = [
            'goals not rising' => ['goals' => ['10', '10', '20']],
            'goals falling' => ['goals' => ['30', '20', '10']],
            'goal zero' => ['goals' => ['0', '5', '9']],
            'goal text' => ['goals' => ['a', '5', '9']],
            'goal fraction' => ['goals' => ['1.5', '5', '9']],
            'goal negative' => ['goals' => ['-1', '5', '9']],
            'goal missing' => ['goals' => ['10', '20']],
            'goal too big' => ['goals' => ['10', '20', (string)(MissionService::GOAL_MAX + 1)]],
            'reward negative' => ['rewards' => ['-1', '0', '0']],
            'reward fraction' => ['rewards' => ['1.5', '0', '0']],
            'reward text' => ['rewards' => ['lots', '0', '0']],
            'reward missing' => ['rewards' => ['1', '2']],
            'reward too big' => ['rewards' => ['1', '2', (string)(MissionService::REWARD_MAX + 1)]],
            'name too long' => ['name' => str_repeat('n', MissionService::NAME_MAX + 1)],
            'text too long' => ['text' => str_repeat('t', MissionService::TEXT_MAX + 1)],
            'control character' => ['name' => "Bad\x01Name"],
            'goals not a list' => ['goals' => 'oops'],
        ];
        foreach ($bad as $label => $over) {
            $r = $m->save('trader', $this->form($over));
            $this->assertFalse($r['success'], "$label is refused");
            $this->assertSame('INVALID', $r['code'], $label);
            $this->assertContains('Nothing saved', $r['error'], $label);
            $this->assertSame(0, $this->rows(), "$label saves nothing");
        }
        // Several mistakes are all named.
        $r = $m->save('trader', $this->form(['goals' => ['5', '5', '5'], 'rewards' => ['-1', '0', '0']]));
        $this->assertContains('higher than the one before', $r['error']);
        $this->assertContains('reward for tier 1', $r['error']);

        // The limits themselves are fine, and so are commas and blanks in numbers.
        $ok = $m->save('trader', $this->form(['name' => str_repeat('n', MissionService::NAME_MAX), 'text' => str_repeat('t', MissionService::TEXT_MAX),
            'goals' => [' 1,000 ', '2,000', (string)MissionService::GOAL_MAX], 'rewards' => ['0', '1 000', (string)MissionService::REWARD_MAX]]));
        $this->assertTrue($ok['success'], $ok['error'] ?? '');
        $this->assertSame([1000, 2000, MissionService::GOAL_MAX], $m->effective()['trader']['goals']);
        $this->assertSame([0, 1000, MissionService::REWARD_MAX], $m->effective()['trader']['rewards']);

        // A refused save leaves the earlier one as it was.
        $m->save('trader', $this->form(['goals' => ['9', '8', '7']]));
        $this->assertSame([1000, 2000, MissionService::GOAL_MAX], $m->effective()['trader']['goals']);
    }

    // ------------------------------------------------------------------ the Trader minimum

    public function testTheTraderMinimumDecidesWhichTradesCount(): void
    {
        $me = $this->makePlayer('Small Trader', ['sector' => 3, 'credits' => 5000000, 'hull' => 5]);

        GameSettings::set($this->db(), 'missions.trader_min_value', 1000000);
        $high = Services::create(self::$config, $this->db());
        $this->assertSame(1000000, $high['missionService']->traderMinimum());
        $this->assertContains('at least 1,000,000 credits', $high['missionService']->effective()['trader']['text'], 'the text names the minimum');
        $big = $high['tradeService']->trade($me, 'ore', 'buy', 200);
        $this->assertTrue($big['success'], $big['error'] ?? '');
        $this->assertGreaterThan(999, -$big['credits_delta']);
        $this->assertSame(0, $this->counters()->get($me, PlayerCounters::TRADES), 'a 1,000-credit trade no longer counts');
        $this->assertSame(-$big['credits_delta'], $this->counters()->get($me, PlayerCounters::CREDITS_TRADED), 'the credits traded still add up');

        GameSettings::set($this->db(), 'missions.trader_min_value', 1);
        $low = Services::create(self::$config, $this->db());
        $this->assertTrue($low['tradeService']->trade($me, 'ore', 'buy', 5)['success']);
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::TRADES), 'with a minimum of 1 even a small trade counts');

        GameSettings::reset($this->db(), 'missions.trader_min_value');
        $default = Services::create(self::$config, $this->db());
        $this->assertSame(1000, $default['missionService']->traderMinimum());
        $this->assertTrue($default['tradeService']->trade($me, 'ore', 'buy', 5)['success']);
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::TRADES), 'back to 1,000: the small trade does not count');
        $this->assertTrue($default['tradeService']->trade($me, 'ore', 'buy', 200)['success']);
        $this->assertSame(2, $this->counters()->get($me, PlayerCounters::TRADES));

        $this->assertFalse(GameSettings::validate('missions.trader_min_value', '0')['ok'], 'a minimum of 0 is refused');
        $this->assertFalse(GameSettings::validate('missions.trader_min_value', 'many')['ok']);
        $this->assertSame(['ok' => true, 'value' => 2500], GameSettings::validate('missions.trader_min_value', '2,500'));
    }

    // ------------------------------------------------------------------ before the update

    public function testWithoutTheUpdateMissionsKeepPlayingOnTheirDefaults(): void
    {
        $root = dirname(__DIR__, 2);
        $me = $this->makePlayer('Not Updated', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 60);
        $this->db()->execute('DROP TABLE mission_settings');
        Database::forgetColumns();
        try {
            $m = $this->missions();
            $this->assertFalse($m->settingsAvailable());
            $this->assertTrue($m->available(), 'the missions themselves are there');
            $this->assertSame(6, count($m->forShip($me)));
            $this->assertSame([50, 250, 1000], $m->effective()['trader']['goals']);
            $save = $m->save('trader', $this->form(['enabled' => '0']));
            $this->assertFalse($save['success']);
            $this->assertSame('UPDATE_NEEDED', $save['code']);
            $this->assertContains('add_mission_settings', $save['error']);
            $this->assertSame('UPDATE_NEEDED', $m->reset('trader')['code']);
            $this->assertTrue($m->claim($me, 'trader')['success'], 'players can still claim');
            $this->assertSame(20000, $this->credits($me));

            $this->adminLogin();
            $page = $this->web('GET', '/admin/missions', [], true);
            $this->assertPage($page, 'admin page before the update', ['add_mission_settings', 'Trader mission: smallest trade that counts'], ['Save Trader', 'Reset to defaults']);
            $this->adminPost('/admin/missions/trader', ['enabled' => '0', 'name' => 'X', 'text' => '', 'goals' => ['1', '2', '3'], 'rewards' => ['1', '2', '3']]);
            $this->assertContains('add_mission_settings', $this->web('GET', '/admin/missions', [], true)['body'], 'the refusal is shown');
            $this->login($me);
            $this->assertPage($this->web('GET', '/missions'), 'player page before the update', ['Merchant', 'Trader']);
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents($root . '/database/migrations/add_mission_settings.sql'));
            Database::forgetColumns();
        }
        $this->assertTrue($this->missions()->settingsAvailable(), 'applying the update brings it back');
    }

    // ------------------------------------------------------------------ the admin page

    public function testThePageNeedsAnAdminAndAWorkingToken(): void
    {
        $this->assertSame('/admin/login', $this->web('GET', '/admin/missions')['location'], 'a visitor is sent to the admin login');
        $this->assertSame('/admin/login', $this->web('POST', '/admin/missions/trader', ['enabled' => '0'])['location']);
        $this->assertSame('/admin/login', $this->web('POST', '/admin/missions/settings', ['trader_min_value' => '5'])['location']);
        $this->assertSame(0, $this->rows());

        $this->adminLogin();
        $r = $this->web('POST', '/admin/missions/trader', ['csrf_token' => 'nope', 'enabled' => '0', 'goals' => ['1', '2', '3'], 'rewards' => ['1', '2', '3']], true);
        $this->assertSame('/admin/missions', $r['location']);
        $this->assertContains('That page had expired. Reload it and try again.', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->web('POST', '/admin/missions/settings', ['csrf_token' => 'nope', 'trader_min_value' => '5'], true);
        $this->web('POST', '/admin/missions/trader/reset', ['csrf_token' => 'nope'], true);
        $this->assertSame(0, $this->rows(), 'no token, nothing saved');
        $this->assertSame(1000, $this->missions()->traderMinimum());
    }

    public function testTheAdminSavesAMissionAndItIsLogged(): void
    {
        $me = $this->makePlayer('Watcher', ['credits' => 0]);
        $this->adminLogin();
        $page = $this->web('GET', '/admin/missions', [], true);
        $this->assertPage($page, 'admin page', ['<h2 style="color: #e74c3c;">', 'action="/admin/missions/trader"', 'action="/admin/missions/warrior"', 'name="goals[]"',
            'name="rewards[]"', 'name="enabled"', 'name="trader_min_value" value="1000"', 'Save Trader', 'Defaults: goals 50 / 250 / 1,000; rewards 20,000 / 60,000 / 200,000 credits'],
            ['Reset to defaults']);
        $this->assertSame(6, substr_count($page['body'], 'class="npc-form"'), 'a form for each of the six missions');

        $log = (string)file_get_contents(self::$errLog);
        $r = $this->adminPost('/admin/missions/trader', ['enabled' => '1', 'name' => 'Dealer', 'text' => 'Deal <b>fast</b>.', 'goals' => ['5', '20', '100'], 'rewards' => ['100', '200', '300']]);
        $this->assertSame('/admin/missions#mission-trader', $r['location']);
        $after = $this->web('GET', '/admin/missions', [], true);
        $this->assertPage($after, 'after saving', ['Dealer saved', '(changed)', 'Reset to defaults', 'value="5"', 'value="300"', 'Deal &lt;b&gt;fast&lt;/b&gt;.'], ['Deal <b>fast</b>']);
        $line = $this->missions()->effective()['trader'];
        $this->assertSame('Dealer', $line['name']);
        $this->assertSame('Deal <b>fast</b>.', $line['text']);

        $new = substr((string)file_get_contents(self::$errLog), strlen($log));
        $this->assertContains('BNT admin edit: mission trader by admin from', $new, 'written to the admin log');
        $this->assertContains('name: Trader -> Dealer', $new);
        $this->assertContains('goal 1: 50 -> 5', $new);
        $this->assertContains('reward 3: 200000 -> 300', $new);
        $this->assertNotContains('Deal', str_replace('Dealer', '', $new), 'the text itself stays out of the log');

        // The player sees it.
        $this->counters()->increment($me, PlayerCounters::TRADES, 5);
        $this->login($me);
        $this->assertPage($this->web('GET', '/missions'), 'player page', ['Dealer', 'Deal &lt;b&gt;fast&lt;/b&gt;.', 'Claim 100 credits']);

        // A bad form shows the reason, saves nothing and logs nothing.
        $log = (string)file_get_contents(self::$errLog);
        $this->adminPost('/admin/missions/trader', ['enabled' => '1', 'name' => 'Dealer', 'text' => '', 'goals' => ['9', '8', '7'], 'rewards' => ['1', '2', '3']]);
        $this->assertContains('higher than the one before', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->assertSame([5, 20, 100], $this->missions()->effective()['trader']['goals']);
        $this->assertNotContains('BNT admin edit', substr((string)file_get_contents(self::$errLog), strlen($log)), 'nothing logged for a refused save');

        // Switch it off from the page, then reset it.
        $this->adminPost('/admin/missions/trader', ['enabled' => '0', 'name' => 'Dealer', 'text' => 'Deal <b>fast</b>.', 'goals' => ['5', '20', '100'], 'rewards' => ['100', '200', '300']]);
        $this->assertContains('(off: hidden from players and the API)', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->assertNotContains('Claim 100 credits', $this->web('GET', '/missions')['body']);
        $log = (string)file_get_contents(self::$errLog);
        $r = $this->adminPost('/admin/missions/trader/reset', []);
        $this->assertSame('/admin/missions#mission-trader', $r['location']);
        $this->assertSame(0, $this->rows());
        $this->assertContains('mission trader by admin from', substr((string)file_get_contents(self::$errLog), strlen($log)));
        $this->assertContains('reset to defaults', substr((string)file_get_contents(self::$errLog), strlen($log)));
        $this->assertContains('is back to its defaults', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->assertContains('of <strong>50</strong> trades', $this->web('GET', '/missions')['body'], 'the player page is back on the default goal');

        // An unknown mission is refused.
        $this->adminPost('/admin/missions/nonsense', ['enabled' => '1', 'goals' => ['1', '2', '3'], 'rewards' => ['1', '2', '3']]);
        $this->assertContains('Unknown mission', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->assertSame(0, $this->rows());
    }

    public function testTheAdminSetsTheTraderMinimumOnThePage(): void
    {
        $this->adminLogin();
        $log = (string)file_get_contents(self::$errLog);
        $r = $this->adminPost('/admin/missions/settings', ['trader_min_value' => '2,500']);
        $this->assertSame('/admin/missions', $r['location']);
        $this->assertSame(2500, (int)GameSettings::get(GameSettings::apply($this->db(), self::$config), 'missions.trader_min_value'));
        $page = $this->web('GET', '/admin/missions', [], true);
        $this->assertPage($page, 'minimum saved', ['at least 2,500 credits to count', 'name="trader_min_value" value="2500"', 'at least 2,500 credits.']);
        $this->assertContains('BNT admin edit: missions by admin from', substr((string)file_get_contents(self::$errLog), strlen($log)));
        $this->assertContains('trader_min_value: 1000 -> 2500', substr((string)file_get_contents(self::$errLog), strlen($log)));
        $this->assertContains('/admin/settings', $page['body'], 'the page points at the same setting in Settings');

        // Typing the config file's value again removes the stored change; nonsense is refused.
        $this->adminPost('/admin/missions/settings', ['trader_min_value' => '1000']);
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM npc_settings WHERE key = 'missions.trader_min_value'")['c']);
        $this->adminPost('/admin/missions/settings', ['trader_min_value' => '0']);
        $this->assertContains('Nothing saved', $this->web('GET', '/admin/missions', [], true)['body']);
        $this->adminPost('/admin/missions/settings', ['trader_min_value' => 'lots']);
        $this->assertSame(1000, $this->missions()->traderMinimum());
    }

    public function testThePageAlsoShowsInTheDeepSpaceStyle(): void
    {
        $this->adminLogin();
        GameSettings::set($this->db(), 'ui.deep_space', true);
        try {
            $page = $this->web('GET', '/admin/missions', [], true);
            $this->assertPage($page, 'Deep Space admin missions', ['<nav class="ds-side" aria-label="Admin menu">', 'href="/admin/missions" class="ds-link ds-here" aria-current="page"',
                'action="/admin/missions/trader"', 'Trader mission: smallest trade that counts']);
            $this->assertNotContains('class="admin-nav"', $page['body']);
        } finally {
            GameSettings::reset($this->db(), 'ui.deep_space');
        }
        $classic = $this->web('GET', '/admin/missions', [], true);
        $this->assertPage($classic, 'classic admin missions', ['<nav class="admin-nav" aria-label="Admin menu">', 'href="/admin/missions" aria-current="page"']);
    }
}
