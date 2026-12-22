<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\MissionService;
use BNT\Services\PlayerCounters;

/**
 * Issue #268: goal missions with claimable rewards. Counters come from real actions (trades, new sectors, bases, kills,
 * bounties); each mission line has tiers that open one after another; a reward is claimed once; the admin's switch and
 * reward settings apply; NPC ships take no part; a universe reset starts everything over; the page and the API work.
 */
class MissionsTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_missions_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_missions_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    private function counters(): PlayerCounters
    {
        return $this->svc('playerCounters');
    }

    private function missions(array $missionConfig = []): MissionService
    {
        $config = self::$config;
        $config['missions'] = $missionConfig + ($config['missions'] ?? []);
        return new MissionService($this->db(), $config, $this->counters());
    }

    private function credits(int $id): int
    {
        return (int)$this->ship($id)['credits'];
    }

    private function line(array $lines, string $key): array
    {
        foreach ($lines as $l) {
            if ($l['key'] === $key) {
                return $l;
            }
        }
        $this->fail("no mission line $key");
    }

    private function fail(string $message): never
    {
        throw new AssertionFailed($message);
    }

    // ------------------------------------------------------------ web and API helpers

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

    /** @return array{status: int, json: ?array} */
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

    // ------------------------------------------------------------ setup of the feature

    public function testTheUpdateSettingsAndMenuAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_missions', Migrator::ORDER, true));
        $this->assertTrue(is_file($root . '/database/migrations/add_missions.sql'));

        $specs = GameSettings::specs();
        $keys = ['missions.enabled'];
        foreach (array_keys(MissionService::LINES) as $line) {
            $keys[] = 'missions.' . MissionService::rewardKey($line);
        }
        foreach ($keys as $key) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Missions', $specs[$key]['group']);
            $this->assertTrue(GameSettings::get(self::$config, $key) !== null, "$key has a default in config.php");
        }
        $this->assertSame(136, count($specs));
        $this->assertTrue(GameSettings::get(self::$config, 'missions.enabled'));
        $this->assertContains('/missions', json_encode(\BNT\Services\PageStyle::MENU));
        // The defaults the docs state.
        $defaults = ['trader' => 20000, 'merchant' => 50000, 'explorer' => 25000, 'builder' => 250000, 'bounty_hunter' => 100000, 'warrior' => 50000];
        foreach ($defaults as $line => $reward) {
            $this->assertSame($reward, $this->missions()->reward($line, 1), "$line tier 1");
            $this->assertSame($reward * 3, $this->missions()->reward($line, 2), "$line tier 2");
            $this->assertSame($reward * 10, $this->missions()->reward($line, 3), "$line tier 3");
        }
    }

    // ------------------------------------------------------------ counters from real actions

    public function testPortTradesAreCounted(): void
    {
        $me = $this->makePlayer('Trader Joe', ['sector' => 3, 'credits' => 500000, 'hull' => 5]);
        $trade = $this->svc('tradeService');
        $r = $trade->trade($me, 'ore', 'buy', 200);   // sector 3 is an ore port
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $worth = -$r['credits_delta'];
        $this->assertGreaterThan(999, $worth, 'a worthwhile trade');
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::TRADES));
        $this->assertSame($worth, $this->counters()->get($me, PlayerCounters::CREDITS_TRADED));

        // A refused trade counts nothing; a small one adds credits traded but is not a trade toward the mission.
        $this->assertFalse($trade->trade($me, 'goods', 'buy', 5)['success'], 'an ore port does not sell goods');
        $small = $trade->trade($me, 'ore', 'buy', 5);
        $this->assertTrue($small['success']);
        $this->assertLessThan(1000, -$small['credits_delta']);
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::TRADES), 'a trade under 1,000 credits is not counted');
        $this->assertSame($worth - $small['credits_delta'], $this->counters()->get($me, PlayerCounters::CREDITS_TRADED));

        // Selling counts too (sector 4 is an organics port, which buys ore).
        $this->db()->execute('UPDATE ships SET sector = 4 WHERE ship_id = :id', ['id' => $me]);
        $sold = $trade->trade($me, 'ore', 'sell', 200);
        $this->assertTrue($sold['success'], $sold['error'] ?? '');
        $this->assertSame(2, $this->counters()->get($me, PlayerCounters::TRADES));
    }

    public function testASectorCountsOnceWhenTheShipIsFirstThere(): void
    {
        $me = $this->makePlayer('Scout', ['sector' => 5]);
        $explored = $this->svc('exploredSectors');
        $explored->recordVisit($me, 5);
        $explored->recordVisit($me, 5);
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::SECTORS_EXPLORED), 'a sector counts once however often the ship returns');
        $explored->recordVisit($me, 6);
        $this->assertSame(2, $this->counters()->get($me, PlayerCounters::SECTORS_EXPLORED));

        // Seen from afar is not visited: a long-range scan and a survey probe add nothing until the ship goes there.
        $explored->recordScan($me, [['sector_id' => 7, 'defended' => false, 'links' => 2]]);
        $explored->recordSurvey($me, [8, 9]);
        $this->assertSame(2, $this->counters()->get($me, PlayerCounters::SECTORS_EXPLORED));
        $explored->recordVisit($me, 7);
        $explored->recordVisit($me, 8);
        $this->assertSame(4, $this->counters()->get($me, PlayerCounters::SECTORS_EXPLORED), 'a scanned or surveyed sector counts when the ship is there');
    }

    public function testAKillAndABountyAreCounted(): void
    {
        $a = $this->makePlayer('Hunter', $this->strong(['sector' => 6]));
        $v = $this->makePlayer('Prey', ['sector' => 6]);
        $v2 = $this->makePlayer('Prey Two', ['sector' => 6]);
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:v, NULL, 40000)', ['v' => $v]);

        $r = $this->svc('combatService')->attackShip($this->ship($a), $v);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text'] ?? '');
        $this->assertGreaterThan(0, $r['data']['bounty']);
        $this->assertSame(1, $this->counters()->get($a, PlayerCounters::SHIPS_DESTROYED));
        $this->assertSame(1, $this->counters()->get($a, PlayerCounters::BOUNTIES_COLLECTED));

        // A kill with nothing on the victim's head is a kill only.
        $r = $this->svc('combatService')->attackShip($this->ship($a), $v2);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text'] ?? '');
        $this->assertSame(0, $r['data']['bounty']);
        $this->assertSame(2, $this->counters()->get($a, PlayerCounters::SHIPS_DESTROYED));
        $this->assertSame(1, $this->counters()->get($a, PlayerCounters::BOUNTIES_COLLECTED));
        $this->assertSame(0, $this->counters()->get($v, PlayerCounters::SHIPS_DESTROYED), 'the victim counts nothing');
    }

    public function testABaseBuiltOnAPlanetIsCounted(): void
    {
        $me = $this->makePlayer('Builder Bob', ['sector' => 5]);
        $this->db()->execute(
            "INSERT INTO planets (planet_name, sector_id, owner, credits, ore, organics, goods, base) VALUES ('Site', 5, :o, 20000000, 20000, 20000, 20000, FALSE)",
            ['o' => $me]
        );
        $planet = (int)$this->db()->fetchOne('SELECT max(planet_id) AS id FROM planets')['id'];
        $this->login($me);
        $r = $this->web('POST', "/planet/base/$planet", ['csrf_token' => $this->csrf("/planet/manage/$planet")]);
        $this->assertSame("/planet/manage/$planet", $r['location']);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT base FROM planets WHERE planet_id = :p', ['p' => $planet])['base'], 'the base was built');
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::BASES_BUILT));

        // Asking again builds nothing and counts nothing.
        $this->web('POST', "/planet/base/$planet", ['csrf_token' => $this->csrf("/planet/manage/$planet")]);
        $this->assertSame(1, $this->counters()->get($me, PlayerCounters::BASES_BUILT));
    }

    public function testNpcShipsAreNotCountedAndCannotClaim(): void
    {
        $npc = $this->makePlayer('Robot', ['sector' => 3, 'credits' => 500000, 'hull' => 5, 'is_npc' => true]);
        $this->counters()->increment($npc, PlayerCounters::TRADES, 500);
        $this->assertSame(0, $this->counters()->get($npc, PlayerCounters::TRADES));
        $this->assertTrue($this->svc('tradeService')->trade($npc, 'ore', 'buy', 200)['success']);
        $this->svc('exploredSectors')->recordVisit($npc, 5);
        $this->assertSame([], $this->counters()->all($npc), 'an NPC trading and exploring leaves no counters');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM player_counters WHERE ship_id = :s', ['s' => $npc])['c']);

        // Even with a row forced in, the NPC cannot claim.
        $this->db()->execute("INSERT INTO player_counters (ship_id, counter, value) VALUES (:s, 'trades', 500)", ['s' => $npc]);
        $before = $this->credits($npc);
        $r = $this->missions()->claim($npc, 'trader');
        $this->assertSame('FORBIDDEN', $r['code']);
        $this->assertSame($before, $this->credits($npc));

        // A real player next to it is counted.
        $me = $this->makePlayer('Human', ['sector' => 3]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 2);
        $this->assertSame(2, $this->counters()->get($me, PlayerCounters::TRADES));
        // A ship that does not exist is ignored, and so is a bad key or amount.
        $this->counters()->increment(999999, PlayerCounters::TRADES);
        $this->counters()->increment($me, 'Bad Key!', 5);
        $this->counters()->increment($me, PlayerCounters::TRADES, -3);
        $this->assertSame(['trades' => 2], $this->counters()->all($me));
    }

    // ------------------------------------------------------------ tiers and claims

    public function testTiersOpenOneAfterAnotherAndPayTheirReward(): void
    {
        $me = $this->makePlayer('Climber', ['credits' => 1000]);
        $m = $this->missions();
        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertSame([50, 250, 1000], array_column($trader['tiers'], 'goal'));
        $this->assertSame(['open', 'locked', 'locked'], array_column($trader['tiers'], 'state'));
        $this->assertSame(1, $trader['tier']);

        $this->counters()->increment($me, PlayerCounters::TRADES, 49);
        $r = $m->claim($me, 'trader');
        $this->assertSame('NOT_READY', $r['code']);
        $this->assertContains('49 of 50 trades', $r['error']);
        $this->assertSame(1000, $this->credits($me));
        $this->assertFalse($this->line($m->forShip($me), 'trader')['tiers'][0]['claimable']);

        $this->counters()->increment($me, PlayerCounters::TRADES);
        $this->assertTrue($this->line($m->forShip($me), 'trader')['tiers'][0]['claimable']);
        $this->assertSame(1, $m->claimableCount($me));
        $r = $m->claim($me, 'trader');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(['mission' => 'trader', 'tier' => 1, 'reward' => 20000, 'next_tier' => 2], $r['data']);
        $this->assertSame(21000, $this->credits($me));

        // Tier 2 is open now; its goal is 250 trades of the same running total, so 50 is not enough.
        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertSame(['claimed', 'open', 'locked'], array_column($trader['tiers'], 'state'));
        $this->assertSame(2, $trader['tier']);
        $this->assertSame('NOT_READY', $m->claim($me, 'trader')['code']);

        // Progress carries over: a player who is past tier 3 claims tier 2, then tier 3, one claim at a time.
        $this->counters()->increment($me, PlayerCounters::TRADES, 1200);
        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertSame([false, true, false], array_column($trader['tiers'], 'claimable'), 'tier 3 stays shut until tier 2 is claimed');
        $this->assertSame(60000, $m->claim($me, 'trader')['data']['reward'], 'tier 2 pays 3 times the first');
        $this->assertSame(200000, $m->claim($me, 'trader')['data']['reward'], 'tier 3 pays 10 times the first');
        $this->assertSame(21000 + 60000 + 200000, $this->credits($me));

        $trader = $this->line($m->forShip($me), 'trader');
        $this->assertTrue($trader['done']);
        $this->assertNull($trader['tier']);
        $this->assertSame(['claimed', 'claimed', 'claimed'], array_column($trader['tiers'], 'state'));
        $this->assertSame('ALREADY_CLAIMED', $m->claim($me, 'trader')['code']);
        $this->assertSame(281000, $this->credits($me), 'nothing more is paid');

        // The other lines are untouched, and an unknown one is refused.
        $this->assertSame(['open', 'locked', 'locked'], array_column($this->line($m->forShip($me), 'explorer')['tiers'], 'state'));
        $this->assertSame('NOT_FOUND', $m->claim($me, 'nonsense')['code']);
    }

    public function testEveryLineHasThreeAscendingTiersAndACounterTheGameWrites(): void
    {
        $this->assertSame(6, count(MissionService::LINES));
        $known = (new \ReflectionClass(PlayerCounters::class))->getConstants();
        foreach (MissionService::LINES as $key => $line) {
            $this->assertCount(3, $line['goals'], "$key has three tiers");
            $sorted = $line['goals'];
            sort($sorted);
            $this->assertSame($sorted, $line['goals'], "$key goals ascend");
            $this->assertTrue(in_array($line['counter'], $known, true), "$key reads a counter the game writes");
            $this->assertTrue(GameSettings::get(self::$config, 'missions.' . MissionService::rewardKey($key)) !== null, "$key has a reward setting");
        }
    }

    public function testARewardIsPaidOnlyOnce(): void
    {
        $me = $this->makePlayer('Greedy', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::SHIPS_DESTROYED, 1);
        $m = $this->missions();
        $this->assertTrue($m->claim($me, 'warrior')['success']);
        $this->assertSame(50000, $this->credits($me));
        $again = $m->claim($me, 'warrior');
        $this->assertFalse($again['success']);
        $this->assertSame(50000, $this->credits($me), 'a second claim pays nothing');
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM mission_claims WHERE ship_id = :s AND mission = 'warrior'", ['s' => $me])['c']);

        // The database refuses the same tier twice, whatever the code does.
        $refused = false;
        try {
            $this->db()->execute("INSERT INTO mission_claims (ship_id, mission, tier, reward) VALUES (:s, 'warrior', 1, 50000)", ['s' => $me]);
        } catch (\Throwable) {
            $refused = true;
        }
        $this->assertTrue($refused, 'the primary key refuses a second claim of the same tier');

        // A request that lost the race (the tier was claimed between its check and its insert) pays nothing: the insert finds the row.
        $this->counters()->increment($me, PlayerCounters::SHIPS_DESTROYED, 9);
        $pdo = $this->otherConnection();
        $pdo->exec("INSERT INTO mission_claims (ship_id, mission, tier, reward) VALUES ($me, 'warrior', 2, 150000)");   // another request got there first
        $this->assertSame(0, $this->db()->getConnection()->exec(
            "INSERT INTO mission_claims (ship_id, mission, tier, reward) VALUES ($me, 'warrior', 2, 150000) ON CONFLICT (ship_id, mission, tier) DO NOTHING"
        ));
        $this->assertSame('NOT_READY', $m->claim($me, 'warrior')['code'], 'tier 2 is taken, so the next open tier is 3 and needs 50 ships');
        $this->assertSame(50000, $this->credits($me));
    }

    public function testAClaimIsAtomicWithTheCredits(): void
    {
        // Inside a caller's own transaction the claim joins it: rolling back undoes the claim and the credits together.
        $me = $this->makePlayer('Atomic', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::BASES_BUILT, 1);
        $pdo = $this->db()->getConnection();
        $pdo->beginTransaction();
        $this->assertTrue($this->missions()->claim($me, 'builder')['success']);
        $pdo->rollBack();
        $this->assertSame(0, $this->credits($me));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM mission_claims')['c']);
        $this->assertTrue($this->missions()->claim($me, 'builder')['success'], 'it can still be claimed');
        $this->assertSame(250000, $this->credits($me));
    }

    // ------------------------------------------------------------ settings

    public function testTheSwitchAndTheRewardSettingsApply(): void
    {
        $me = $this->makePlayer('Settings Fan', ['credits' => 0]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 300);

        // Off: nothing can be claimed, but the counters keep counting so switching it on later finds the progress.
        $off = $this->missions(['enabled' => false]);
        $this->assertFalse($off->enabled());
        $this->assertSame('MISSIONS_OFF', $off->claim($me, 'trader')['code']);
        $this->assertSame(0, $this->credits($me));
        $this->counters()->increment($me, PlayerCounters::TRADES, 1);
        $this->assertSame(301, $this->counters()->get($me, PlayerCounters::TRADES));

        // On, with a smaller reward: the setting sets the first tier and the others follow.
        $small = $this->missions(['reward_trader' => 1000]);
        $this->assertSame(1000, $small->claim($me, 'trader')['data']['reward']);
        $this->assertSame(3000, $small->claim($me, 'trader')['data']['reward']);
        $this->assertSame(4000, $this->credits($me));

        // A reward of 0 still completes the tier.
        $free = $this->missions(['reward_explorer' => 0]);
        $this->counters()->increment($me, PlayerCounters::SECTORS_EXPLORED, 50);
        $r = $free->claim($me, 'explorer');
        $this->assertTrue($r['success']);
        $this->assertSame(0, $r['data']['reward']);
        $this->assertSame(4000, $this->credits($me));
        $this->assertSame('claimed', $this->line($free->forShip($me), 'explorer')['tiers'][0]['state']);

        // The settings are validated like the others.
        $this->assertSame(['ok' => true, 'value' => 12345], GameSettings::validate('missions.reward_trader', '12,345'));
        $this->assertFalse(GameSettings::validate('missions.reward_trader', '-5')['ok'], 'a negative reward is refused');
        $this->assertFalse(GameSettings::validate('missions.reward_trader', '1.5')['ok'], 'so is a fraction');
    }

    public function testAUniverseResetStartsTheMissionsOver(): void
    {
        $me = $this->makePlayer('Veteran', ['sector' => 7, 'credits' => 5000]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 120);
        $this->assertTrue($this->missions()->claim($me, 'trader')['success']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM mission_claims')['c']);

        $r = $this->svc('universeGenerator')->reset('keep_players', 40, 6);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM player_counters')['c'], 'the totals start over');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM mission_claims')['c'], 'so do the claims');
        $this->assertSame(25000, $this->credits($me), 'the credits already paid stay');
        $this->assertSame(['open', 'locked', 'locked'], array_column($this->line($this->missions()->forShip($me), 'trader')['tiers'], 'state'));

        $this->counters()->increment($me, PlayerCounters::TRADES, 1);
        $this->svc('universeGenerator')->reset('wipe_all', 40, 6);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM player_counters')['c']);
    }

    public function testWithoutTheUpdateTheGamePlaysOn(): void
    {
        $root = dirname(__DIR__, 2);
        $me = $this->makePlayer('Early Bird', ['sector' => 3, 'credits' => 500000, 'hull' => 5]);
        $this->db()->execute('DROP TABLE mission_claims, player_counters');
        Database::forgetColumns();
        try {
            $this->assertFalse($this->counters()->available());
            $this->assertFalse($this->missions()->available());
            $this->assertTrue($this->svc('tradeService')->trade($me, 'ore', 'buy', 200)['success'], 'trading works');
            $this->svc('exploredSectors')->recordVisit($me, 5);
            $this->counters()->increment($me, PlayerCounters::TRADES);
            $this->assertSame([], $this->counters()->all($me));
            $this->assertSame('UPDATE_NEEDED', $this->missions()->claim($me, 'trader')['code']);
            $this->assertSame(6, count($this->missions()->forShip($me)), 'the list still renders, with nothing counted');
            $this->login($me);
            $this->assertPage($this->web('GET', '/missions'), 'missions page before the update', ['add_missions'], ['Claim ']);
            $r = $this->svc('universeGenerator')->reset('keep_players', 30, 4);
            $this->assertTrue($r['success'], 'a reset needs no mission tables: ' . ($r['error'] ?? ''));
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents($root . '/database/migrations/add_missions.sql'));
            Database::forgetColumns();
        }
        $this->assertTrue($this->counters()->available(), 'applying the update brings it back');
    }

    // ------------------------------------------------------------ the page

    public function testThePageShowsProgressAndClaims(): void
    {
        $me = $this->makePlayer('Page Reader', ['credits' => 1000]);
        $this->login($me);
        $page = $this->web('GET', '/missions');
        $this->assertPage($page, 'missions page', ['<h2>Missions</h2>', 'Trader', 'Merchant', 'Explorer', 'Builder', 'Bounty Hunter', 'Warrior',
            '<progress value="0" max="50"', '0</strong> of <strong>50</strong> trades', 'Nothing to claim right now.', 'href="/missions"'], ['Claim 20,000']);

        $this->counters()->increment($me, PlayerCounters::TRADES, 50);
        $this->counters()->increment($me, PlayerCounters::SECTORS_EXPLORED, 20);
        $page = $this->web('GET', '/missions');
        $this->assertPage($page, 'a mission ready', ['<strong>1</strong> reward is ready to claim.', 'Claim 20,000 credits', 'name="mission" value="trader"',
            '<progress value="20" max="50"', 'Ready to claim', 'In progress', 'Locked']);

        // Claim it from the page: back to the page with the message, the credits paid.
        $r = $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/skills'), 'mission' => 'trader']);
        $this->assertSame('/missions', $r['location']);
        $this->assertSame(21000, $this->credits($me));
        $after = $this->web('GET', '/missions');
        $this->assertPage($after, 'after the claim', ['Trader mission, tier 1: 20,000 credits claimed', 'Tier 2 of 3', 'of <strong>250</strong> trades', 'Claimed'], ['Claim 20,000']);

        // Claiming again, with a bad token, or for a nonsense mission pays nothing.
        $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/skills'), 'mission' => 'trader']);
        $this->assertContains('Not there yet', $this->web('GET', '/missions')['body']);
        $this->web('POST', '/missions/claim', ['csrf_token' => 'nope', 'mission' => 'trader']);
        $this->assertContains('That page had expired. Reload it and try again.', $this->web('GET', '/missions')['body']);
        $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/skills'), 'mission' => 'nonsense']);
        $this->assertContains('Unknown mission', $this->web('GET', '/missions')['body']);
        $this->assertSame(21000, $this->credits($me));
    }

    public function testThePageNeedsALoginAndSaysWhenMissionsAreOff(): void
    {
        $this->assertSame('/', $this->web('GET', '/missions')['location'], 'a visitor is sent to the front page');
        $this->assertSame('/', $this->web('POST', '/missions/claim', ['mission' => 'trader'])['location']);

        $me = $this->makePlayer('Off Duty', ['credits' => 1000]);
        $this->counters()->increment($me, PlayerCounters::TRADES, 60);
        $this->login($me);
        GameSettings::set($this->db(), 'missions.enabled', false);
        $this->assertPage($this->web('GET', '/missions'), 'missions off', ['Missions are switched off on this server'], ['Claim 20,000', '<progress']);
        $this->web('POST', '/missions/claim', ['csrf_token' => $this->csrf('/skills'), 'mission' => 'trader']);
        $this->assertContains('switched off', $this->web('GET', '/missions')['body']);
        $this->assertSame(1000, $this->credits($me));
        GameSettings::reset($this->db(), 'missions.enabled');
        $this->assertPage($this->web('GET', '/missions'), 'missions on again', ['Claim 20,000 credits']);

        GameSettings::set($this->db(), 'missions.reward_trader', 777);
        $this->assertPage($this->web('GET', '/missions'), 'a changed reward', ['Claim 777 credits']);
    }

    public function testAnNpcSeesThatMissionsAreNotForIt(): void
    {
        $npc = $this->makePlayer('Page NPC', ['is_npc' => true]);
        $r = $this->api('GET', '/api/v1/game/missions', $this->token($npc));
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['data']['npc']);
        $claim = $this->api('POST', '/api/v1/game/missions/trader/claim', $this->token($npc));
        $this->assertSame(403, $claim['status']);
        $this->assertSame('FORBIDDEN', $claim['json']['error']['code']);
    }

    // ------------------------------------------------------------ the API

    public function testTheApiListsAndClaims(): void
    {
        $me = $this->makePlayer('Api Captain', ['credits' => 1000]);
        $token = $this->token($me);
        $this->assertSame(401, $this->api('GET', '/api/v1/game/missions', 'bad-token')['status'], 'a token is needed');

        $r = $this->api('GET', '/api/v1/game/missions', $token);
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertTrue($d['enabled']);
        $this->assertTrue($d['available']);
        $this->assertFalse($d['npc']);
        $this->assertSame([1, 3, 10], $d['tier_multipliers']);
        $this->assertSame(['trader', 'merchant', 'explorer', 'builder', 'bounty_hunter', 'warrior'], array_column($d['missions'], 'key'));
        $trader = $d['missions'][0];
        $this->assertSame(['key', 'name', 'text', 'unit', 'value', 'tier', 'done', 'tiers'], array_keys($trader));
        $this->assertSame(['tier' => 1, 'goal' => 50, 'reward' => 20000, 'state' => 'open', 'progress' => 0, 'claimable' => false], $trader['tiers'][0]);
        $this->assertSame(0, count((array)$d['counters']));

        // Too early, then claimed; the answer carries the line as it is now.
        $early = $this->api('POST', '/api/v1/game/missions/trader/claim', $token);
        $this->assertSame(400, $early['status']);
        $this->assertSame('NOT_READY', $early['json']['error']['code']);
        $this->counters()->increment($me, PlayerCounters::TRADES, 55);
        $ok = $this->api('POST', '/api/v1/game/missions/trader/claim', $token);
        $this->assertSame(200, $ok['status'], json_encode($ok['json']));
        $this->assertSame(20000, $ok['json']['data']['credits_claimed']);
        $this->assertSame(2, $ok['json']['data']['mission']['tier']);
        $this->assertSame('claimed', $ok['json']['data']['mission']['tiers'][0]['state']);
        $this->assertSame(21000, $this->credits($me));
        $this->assertSame(55, (int)$this->api('GET', '/api/v1/game/missions', $token)['json']['data']['counters']['trades']);

        $this->assertSame('NOT_READY', $this->api('POST', '/api/v1/game/missions/trader/claim', $token)['json']['error']['code'], 'the next tier needs 250');
        $this->assertSame(404, $this->api('POST', '/api/v1/game/missions/nonsense/claim', $token)['status']);
        $this->assertSame(21000, $this->credits($me));

        GameSettings::set($this->db(), 'missions.enabled', false);
        $off = $this->api('GET', '/api/v1/game/missions', $token)['json']['data'];
        $this->assertFalse($off['enabled']);
        $this->assertSame([], $off['missions']);
        $this->assertSame('MISSIONS_OFF', $this->api('POST', '/api/v1/game/missions/trader/claim', $token)['json']['error']['code']);
    }
}
