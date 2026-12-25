<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\PlanetEditor;
use BNT\Services\PlanetIndependenceService;
use BNT\Services\PlanetMarketService;
use BNT\Services\PlayerAlerts;
use BNT\Services\TradeService;

/**
 * Issue #158: a planet's owner can open it as a market. Ships in the same sector buy its goods, the credits go into the
 * planet, and the owner is told about each sale. The market closes when the planet changes hands.
 */
class PlanetMarketTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_market_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_market_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        $this->courier = (int)$this->svc('pressService')->reporterId();
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    private int $courier = 0;

    // ------------------------------------------------------------ helpers

    private function market(array $over = []): PlanetMarketService
    {
        if (!$over) {
            return $this->svc('planetMarketService');
        }
        $config = self::$config;
        foreach ($over as $section => $values) {
            $config[$section] = $values + ($config[$section] ?? []);
        }
        return new PlanetMarketService($this->db(), $config, $this->svc('bountyService'), new PlayerAlerts($this->db(), $config, $this->svc('pressService')));
    }

    /** A planet with known stock: 1000 ore, 500 organics, 300 goods, 200 energy, 100 credits, in sector 5 unless told otherwise. */
    private function planet(?int $owner, array $over = []): int
    {
        $over += ['sector' => 5, 'ore' => 1000, 'organics' => 500, 'goods' => 300, 'energy' => 200, 'credits' => 100, 'name' => 'Nova'];
        $this->db()->execute(
            'INSERT INTO planets (planet_name, sector_id, owner, ore, organics, goods, energy, credits) VALUES (:n, :s, :o, :ore, :org, :g, :e, :c)',
            ['n' => $over['name'], 's' => $over['sector'], 'o' => $owner, 'ore' => $over['ore'], 'org' => $over['organics'], 'g' => $over['goods'],
                'e' => $over['energy'], 'c' => $over['credits']]
        );
        return (int)$this->db()->fetchOne('SELECT max(planet_id) AS id FROM planets')['id'];
    }

    private function planetRow(int $planetId): array
    {
        return $this->svc('planetModel')->find($planetId);
    }

    /** Settings as the service takes them: a market that sells ore at 20 and goods at 40, with a reserve on the ore. */
    private function settings(array $over = []): array
    {
        return $over + ['open' => true, 'access' => 'all', 'refuse_bounty' => false, 'goods' => [
            'ore' => ['price' => '20', 'reserve' => '100'], 'organics' => ['price' => '', 'reserve' => ''],
            'goods' => ['price' => '40', 'reserve' => '0'], 'energy' => ['price' => '0', 'reserve' => '50']]];
    }

    /** An owner and a planet with an open market (the default settings above). */
    private function openMarket(array $planetOver = [], array $settingsOver = []): array
    {
        $owner = $this->makePlayer($planetOver['owner_name'] ?? 'Owner', ['sector' => 9]);
        $planetId = $this->planet($owner, $planetOver);
        $r = $this->market()->save($owner, $planetId, $this->settings($settingsOver));
        $this->assertTrue($r['success'], json_encode($r));
        return [$owner, $planetId];
    }

    /** A buyer in sector 5 with plenty of holds and credits unless told otherwise. */
    private function buyer(string $name = 'Kestrel', array $over = []): int
    {
        return $this->makePlayer($name, $over + ['sector' => 5, 'hull' => 10, 'credits' => 100000, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0,
            'ship_energy' => 0, 'ship_colonists' => 0]);
    }

    private function inbox(int $shipId): array
    {
        return $this->db()->fetchAll('SELECT * FROM messages WHERE to_id = :id ORDER BY message_id', ['id' => $shipId]);
    }

    private function marketRows(): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planet_markets')['c'];
    }

    private function setBounty(int $targetId, int $amount = 20000): void
    {
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, NULL, :a)', ['t' => $targetId, 'a' => $amount]);
    }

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

    /** @return array{status: int, json: ?array} */
    private function api(string $method, string $path, string $token, ?array $body = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    // ------------------------------------------------------------ the owner's settings

    public function testAPlanetStartsWithAClosedMarketAndThePortsBasePrices(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $planet = $this->planetRow($this->planet($owner));
        $s = $this->market()->settings($planet);
        $this->assertFalse($s['open']);
        $this->assertFalse($s['configured']);
        $this->assertSame('all', $s['access']);
        $this->assertFalse($s['refuse_bounty']);
        $base = [];
        foreach (TradeService::COMMODITIES as $good) {
            $base[$good] = (int)self::$config['trading'][$good]['price'];
            $this->assertSame($base[$good], $s['goods'][$good]['price'], "$good starts at the port's base price");
            $this->assertSame(0, $s['goods'][$good]['reserve']);
        }
        $this->assertSame(11, $base['ore'], 'the base price comes from the trading config');
        $this->assertSame(1000, $s['max_price']);
        $this->assertSame(0, $this->marketRows(), 'looking at the form saves nothing');
    }

    public function testSavingKeepsEveryChoiceAndABlankPriceMeansNotForSale(): void
    {
        [$owner, $pid] = $this->openMarket([], ['access' => 'team', 'refuse_bounty' => true]);
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertTrue($s['open']);
        $this->assertTrue($s['configured']);
        $this->assertSame('team', $s['access']);
        $this->assertTrue($s['refuse_bounty']);
        $this->assertSame([20, 100], [$s['goods']['ore']['price'], $s['goods']['ore']['reserve']]);
        $this->assertSame([0, 0], [$s['goods']['organics']['price'], $s['goods']['organics']['reserve']], 'blank is 0: not for sale');
        $this->assertSame([40, 0], [$s['goods']['goods']['price'], $s['goods']['goods']['reserve']]);
        $this->assertSame([0, 50], [$s['goods']['energy']['price'], $s['goods']['energy']['reserve']], 'a reserve is kept even with no price');

        // Saving again replaces the settings; closing keeps the prices.
        $r = $this->market()->save($owner, $pid, $this->settings(['open' => false, 'access' => 'all', 'refuse_bounty' => false]));
        $this->assertTrue($r['success']);
        $this->assertContains('is closed', $r['message']);
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertFalse($s['open']);
        $this->assertSame('all', $s['access']);
        $this->assertFalse($s['refuse_bounty']);
        $this->assertSame(20, $s['goods']['ore']['price']);
        $this->assertSame(1, $this->marketRows(), 'one row per planet');
        $this->assertSame(4, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planet_market_goods')['c']);
    }

    public function testThePricesAndReservesAreChecked(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $pid = $this->planet($owner);
        $bad = [
            'a price of 1001 (the cap is 1,000)' => ['ore', 'price', '1001', 'Ore price'],
            'a negative price' => ['goods', 'price', '-5', 'Goods price'],
            'a price with a decimal' => ['energy', 'price', '2.5', 'Energy price'],
            'a price in words' => ['organics', 'price', 'cheap', 'Organics price'],
            'a negative reserve' => ['ore', 'reserve', '-1', 'Ore reserve'],
            'a reserve with a decimal' => ['goods', 'reserve', '1.5', 'Goods reserve'],
            'a reserve in words' => ['energy', 'reserve', 'lots', 'Energy reserve'],
        ];
        foreach ($bad as $label => [$good, $field, $value, $starts]) {
            $input = $this->settings();
            $input['goods'][$good][$field] = $value;
            $r = $this->market()->save($owner, $pid, $input);
            $this->assertFalse($r['success'], $label);
            $this->assertSame('INVALID', $r['code'], $label);
            $this->assertContains($starts, $r['error'], $label);
            $this->assertSame(0, $this->marketRows(), "$label: nothing is saved");
        }
        $input = $this->settings();
        $input['goods']['ore']['price'] = '1000';
        $this->assertTrue($this->market()->save($owner, $pid, $input)['success'], '1,000 is allowed');
        $input['access'] = 'friends';
        $r = $this->market()->save($owner, $pid, $input);
        $this->assertSame('INVALID', $r['code'], 'only everyone or team');

        // The cap is a setting.
        $cheap = $this->market(['planet_market' => ['max_price' => 50]]);
        $input = $this->settings();
        $input['goods']['ore']['price'] = '51';
        $this->assertSame('INVALID', $cheap->save($owner, $pid, $input)['code']);
        $input['goods']['ore']['price'] = '50';
        $this->assertTrue($cheap->save($owner, $pid, $input)['success']);
    }

    public function testOnlyTheOwnerCanSetTheMarket(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $other = $this->makePlayer('Other', ['sector' => 9]);
        $pid = $this->planet($owner);
        $this->assertSame('NOT_OWNER', $this->market()->save($other, $pid, $this->settings())['code']);
        $this->assertSame('PLANET_NOT_FOUND', $this->market()->save($owner, 99999, $this->settings())['code']);
        $this->assertSame('NOT_OWNER', $this->market()->save($owner, $this->planet(null), $this->settings())['code'], 'an unowned planet has no owner to set it');
        $this->assertSame(0, $this->marketRows());
    }

    public function testSavingTheMarketTendsThePlanet(): void
    {
        [$owner, $pid] = $this->openMarket();
        $this->db()->execute("UPDATE planets SET last_tended_at = now() - interval '9 days' WHERE planet_id = :p", ['p' => $pid]);
        $this->assertTrue($this->market()->save($owner, $pid, $this->settings())['success']);
        $age = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM now() - last_tended_at) AS a FROM planets WHERE planet_id = :p', ['p' => $pid])['a'];
        $this->assertLessThan(120, $age, 'the owner just looked after the planet');
    }

    // ------------------------------------------------------------ buying

    public function testABuyMovesGoodsAndCreditsAndMessagesTheOwner(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $r = $this->market()->buy($buyer, $pid, 'ore', 200);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(4000, $r['data']['cost']);
        $this->assertSame(20, $r['data']['unit_price']);
        $this->assertContains('You bought 200 ore at Nova for 4,000 credits', $r['message']);

        $planet = $this->planetRow($pid);
        $this->assertSame([800, 4100], [(int)$planet['ore'], (int)$planet['credits']], 'the planet lost the ore and gained the credits');
        $ship = $this->ship($buyer);
        $this->assertSame([96000, 200], [(int)$ship['credits'], (int)$ship['ship_ore']]);

        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail);
        $this->assertSame($this->courier, (int)$mail[0]['from_id']);
        $this->assertSame('Sales at your planet Nova', $mail[0]['subject']);
        $this->assertSame('Kestrel bought 200 ore at your planet Nova for 4,000 credits.', $mail[0]['message']);
        $this->assertCount(0, $this->inbox($buyer), 'the buyer is told nothing but the page message');
    }

    public function testRepeatSalesFoldIntoTheUnreadMessage(): void
    {
        [$owner, $pid] = $this->openMarket();
        $a = $this->buyer('Kestrel');
        $b = $this->buyer('Moth');
        $this->assertTrue($this->market()->buy($a, $pid, 'ore', 100)['success']);
        $this->assertTrue($this->market()->buy($b, $pid, 'goods', 50)['success']);
        $this->assertTrue($this->market()->buy($a, $pid, 'goods', 10)['success']);
        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail, 'the owner gets one tidy message, not three');
        $this->assertSame("Your planet Nova sold goods 3 times in the last hour, to Kestrel and Moth, for 4,400 credits in all.\n\n"
            . "Kestrel: 2 purchases, 2,400 credits\nMoth: 1 purchase, 2,000 credits", $mail[0]['message']);
    }

    public function testTheSaleMessageHasItsOwnSwitch(): void
    {
        [$owner, $pid] = $this->openMarket();
        $quiet = $this->market(['alerts' => ['market_sale' => false]]);
        $this->assertTrue($quiet->buy($this->buyer(), $pid, 'ore', 10)['success']);
        $this->assertCount(0, $this->inbox($owner), 'switched off: the sale still happens, nobody is messaged');
        $specs = GameSettings::specs();
        $this->assertSame(['bool', 'Player alerts'], [$specs['alerts.market_sale']['type'], $specs['alerts.market_sale']['group']]);
        $this->assertTrue(GameSettings::get(self::$config, 'alerts.market_sale'), 'on by default');
    }

    public function testTheReserveIsNeverSold(): void
    {
        [$owner, $pid] = $this->openMarket();   // 1000 ore, reserve 100: 900 for sale
        $buyer = $this->buyer();
        $r = $this->market()->buy($buyer, $pid, 'ore', 901);
        $this->assertSame(['PLANET_STOCK', false], [$r['code'], $r['success']]);
        $this->assertContains('only 900 ore', $r['error']);
        $this->assertTrue($this->market()->buy($buyer, $pid, 'ore', 900)['success']);
        $this->assertSame(100, (int)$this->planetRow($pid)['ore'], 'exactly the reserve is left');
        $r = $this->market()->buy($buyer, $pid, 'ore', 1);
        $this->assertSame('PLANET_STOCK', $r['code']);
        $this->assertContains('no ore to sell', $r['error']);
    }

    public function testTwoBuyersCannotSellTheSameUnitsTwice(): void
    {
        [$owner, $pid] = $this->openMarket(['goods' => 100]);   // goods: 100 held, no reserve
        $a = $this->buyer('Kestrel');
        $b = $this->buyer('Moth');
        $this->assertTrue($this->market()->buy($a, $pid, 'goods', 70)['success']);
        $r = $this->market()->buy($b, $pid, 'goods', 70);
        $this->assertSame('PLANET_STOCK', $r['code'], 'only 30 are left');
        $this->assertSame(0, (int)$this->ship($b)['ship_goods']);
        $this->assertSame(100000, (int)$this->ship($b)['credits']);
        $this->assertSame(30, (int)$this->planetRow($pid)['goods']);
        // The sale locks the planet: another client holding it makes a buy wait rather than read a stale stock.
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->exec('SELECT planet_id FROM planets WHERE planet_id = ' . $pid . ' FOR UPDATE');
        $this->db()->execute("SET lock_timeout = '300ms'");
        try {
            $threw = false;
            try {
                $this->market()->buy($b, $pid, 'goods', 10);
            } catch (\Throwable $e) {
                $threw = true;
            }
            $this->assertTrue($threw, 'a buy waits for the planet row lock');
        } finally {
            $other->rollBack();
            $this->db()->execute('SET lock_timeout = 0');
        }
    }

    public function testTheBuyIsCappedByFreeHoldsAndCredits(): void
    {
        [$owner, $pid] = $this->openMarket();
        $room = TradeService::holds(10, 'balanced');
        $full = $this->buyer('Full', ['ship_organics' => $room - 30]);   // room for 30 units
        $r = $this->market()->buy($full, $pid, 'goods', 31);
        $this->assertSame('NO_CARGO_SPACE', $r['code']);
        $this->assertSame(0, (int)$this->ship($full)['ship_goods']);
        $this->assertTrue($this->market()->buy($full, $pid, 'goods', 30)['success']);
        $this->assertSame('NO_CARGO_SPACE', $this->market()->buy($full, $pid, 'goods', 1)['code'], 'now the holds are full');

        $poor = $this->buyer('Poor', ['credits' => 399]);   // goods cost 40 each: 9 units are 360, 10 are 400
        $r = $this->market()->buy($poor, $pid, 'goods', 10);
        $this->assertSame('INSUFFICIENT_CREDITS', $r['code']);
        $this->assertContains('400 credits', $r['error']);
        $this->assertSame(399, (int)$this->ship($poor)['credits']);
        $this->assertTrue($this->market()->buy($poor, $pid, 'goods', 9)['success']);
        $this->assertSame(39, (int)$this->ship($poor)['credits']);
        $this->assertCount(1, $this->inbox($owner), 'the one sale that went through was reported');
    }

    public function testAFailedBuyChangesNothing(): void
    {
        [$owner, $pid] = $this->openMarket();
        $before = [$this->planetRow($pid)['ore'], $this->planetRow($pid)['credits']];
        $buyer = $this->buyer('Poor', ['credits' => 5]);
        $this->assertFalse($this->market()->buy($buyer, $pid, 'ore', 50)['success']);
        $after = $this->planetRow($pid);
        $this->assertSame($before, [$after['ore'], $after['credits']]);
        $this->assertSame(5, (int)$this->ship($buyer)['credits']);
        $this->assertCount(0, $this->inbox($owner), 'a refused buy sends no message');
    }

    public function testOnlyGoodsThatAreForSaleCanBeBought(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $this->assertSame('NOT_FOR_SALE', $this->market()->buy($buyer, $pid, 'organics', 5)['code'], 'blank price');
        $this->assertSame('NOT_FOR_SALE', $this->market()->buy($buyer, $pid, 'energy', 5)['code'], 'price 0');
        $this->assertSame('INVALID_COMMODITY', $this->market()->buy($buyer, $pid, 'colonists', 5)['code']);
        $this->assertSame('INVALID_COMMODITY', $this->market()->buy($buyer, $pid, 'ship_ore; DROP TABLE ships', 5)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->market()->buy($buyer, $pid, 'ore', 0)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->market()->buy($buyer, $pid, 'ore', -3)['code']);
    }

    public function testYouMustBeInTheSectorAndCannotBuyFromYourselfOrNobody(): void
    {
        [$owner, $pid] = $this->openMarket();
        $far = $this->buyer('Far', ['sector' => 6]);
        $this->assertSame('WRONG_SECTOR', $this->market()->buy($far, $pid, 'ore', 5)['code']);
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $owner]);
        $this->assertSame('OWN_PLANET', $this->market()->buy($owner, $pid, 'ore', 5)['code']);
        $this->assertSame('PLANET_NOT_FOUND', $this->market()->buy($this->buyer(), 99999, 'ore', 5)['code']);
        $none = $this->planet(null);
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($this->buyer('Other'), $none, 'ore', 5)['code'], 'nobody is selling on an unowned planet');
    }

    public function testAClosedMarketSellsNothing(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['open' => false]))['success']);
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($buyer, $pid, 'ore', 5)['code']);
        $this->assertNull($this->market()->offer($this->ship($buyer), $this->planetRow($pid)), 'a closed market shows nothing');
        $never = $this->planet($owner, ['name' => 'Plain']);
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($buyer, $never, 'ore', 5)['code'], 'never set up');
    }

    public function testADestroyedShipCannotBuy(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer('Wreck', ['ship_destroyed' => 'true']);
        $this->assertSame('FORBIDDEN', $this->market()->buy($buyer, $pid, 'ore', 5)['code']);
    }

    // ------------------------------------------------------------ who may buy

    public function testATeamOnlyMarketSellsToTheOwnersTeamAlone(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9, 'team' => 7]);
        $pid = $this->planet($owner);
        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['access' => 'team']))['success']);
        $mate = $this->buyer('Mate', ['team' => 7]);
        $stranger = $this->buyer('Stranger', ['team' => 8]);
        $loner = $this->buyer('Loner', ['team' => 0]);

        $this->assertTrue($this->market()->buy($mate, $pid, 'ore', 10)['success']);
        foreach ([$stranger, $loner] as $no) {
            $r = $this->market()->buy($no, $pid, 'ore', 10);
            $this->assertSame('TEAM_ONLY', $r['code']);
            $this->assertContains('team only', $r['error']);
            $this->assertSame(0, (int)$this->ship($no)['ship_ore']);
        }
        // What the page shows follows the same rule.
        $this->assertTrue($this->market()->offer($this->ship($mate), $this->planetRow($pid))['allowed']);
        $offer = $this->market()->offer($this->ship($stranger), $this->planetRow($pid));
        $this->assertFalse($offer['allowed']);
        $this->assertContains('team only', (string)$offer['reason']);
        // The owner leaving the team changes who qualifies: the rule follows the owner's team today.
        $this->db()->execute('UPDATE ships SET team = 0 WHERE ship_id = :id', ['id' => $owner]);
        $this->assertSame('TEAM_ONLY', $this->market()->buy($mate, $pid, 'ore', 10)['code']);
        // Everyone again.
        $this->db()->execute('UPDATE ships SET team = 7 WHERE ship_id = :id', ['id' => $owner]);
        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['access' => 'all']))['success']);
        $this->assertTrue($this->market()->buy($stranger, $pid, 'ore', 10)['success']);
    }

    public function testAMarketCanRefuseShipsWithABountyOnThem(): void
    {
        [$owner, $pid] = $this->openMarket([], ['refuse_bounty' => true]);
        $clean = $this->buyer('Clean');
        $wanted = $this->buyer('Wanted');
        $this->setBounty($wanted);
        $this->assertTrue($this->market()->buy($clean, $pid, 'ore', 10)['success']);
        $r = $this->market()->buy($wanted, $pid, 'ore', 10);
        $this->assertSame('BOUNTY_REFUSED', $r['code']);
        $this->assertContains('bounty', $r['error']);
        $this->assertSame(0, (int)$this->ship($wanted)['ship_ore']);
        $this->assertFalse($this->market()->offer($this->ship($wanted), $this->planetRow($pid))['allowed']);

        // A claimed or expired bounty no longer counts; with the box cleared the wanted ship may buy.
        $this->db()->execute('UPDATE bounties SET claimed_by = :c WHERE target_id = :t', ['c' => $clean, 't' => $wanted]);
        $this->assertTrue($this->market()->buy($wanted, $pid, 'ore', 10)['success'], 'no open bounty any more');
        $this->setBounty($wanted);
        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['refuse_bounty' => false]))['success']);
        $this->assertTrue($this->market()->buy($wanted, $pid, 'ore', 10)['success'], 'bounty ships are welcome when the box is off');
    }

    public function testWhatAVisitorIsOffered(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer('Kestrel', ['credits' => 120, 'ship_ore' => TradeService::holds(10, 'balanced') - 5]);   // 5 free holds, 120 credits
        $offer = $this->market()->offer($this->ship($buyer), $this->planetRow($pid));
        $this->assertTrue($offer['open']);
        $this->assertTrue($offer['allowed']);
        $this->assertSame(['ore', 'goods'], array_column($offer['goods'], 'commodity'), 'only the goods with a price');
        $ore = $offer['goods'][0];
        $this->assertSame([20, 900, 5], [$ore['price'], $ore['available'], $ore['max']], 'for sale is stock above the reserve; max is held to the 5 free holds');
        $goods = $offer['goods'][1];
        $this->assertSame([40, 300, 3], [$goods['price'], $goods['available'], $goods['max']], 'the credits pay for 3 of them');
        $this->assertNull($this->market()->offer($this->ship($owner), $this->planetRow($pid)), 'the owner gets the settings, not an offer');
        $this->assertNull($this->market()->offer($this->ship($buyer), $this->planetRow($this->planet(null))), 'an unowned planet sells nothing');
    }

    // ------------------------------------------------------------ the planet changes hands

    public function testACapturedPlanetStartsWithAClosedMarket(): void
    {
        [$owner, $pid] = $this->openMarket();
        $captor = $this->makePlayer('Captor', ['sector' => 5]);
        $this->assertTrue($this->svc('planetModel')->capture($pid, $captor));
        $this->assertSame(0, $this->marketRows(), 'the market and its prices are gone');
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertFalse($s['open']);
        $this->assertFalse($s['configured']);
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($this->buyer(), $pid, 'ore', 5)['code']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planet_market_goods')['c']);
    }

    public function testAMarketNeverSurvivesAChangeOfOwnerEvenWhereNothingClosedIt(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $heir = $this->makePlayer('Heir', ['sector' => 5]);
        // A change made behind the game's back, with no call to close(): the old owner's settings must not apply.
        $this->db()->execute('UPDATE planets SET owner = :o WHERE planet_id = :p', ['o' => $heir, 'p' => $pid]);
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($buyer, $pid, 'ore', 5)['code']);
        $this->assertNull($this->market()->offer($this->ship($buyer), $this->planetRow($pid)));
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertFalse($s['open'], 'the new owner sees a closed market');
        $this->assertSame(11, $s['goods']['ore']['price'], 'with the starting prices, not the old owner\'s');
        // The new owner's save takes the row over.
        $this->assertTrue($this->market()->save($heir, $pid, $this->settings(['access' => 'all']))['success']);
        $this->assertSame($heir, (int)$this->db()->fetchOne('SELECT owner_id FROM planet_markets WHERE planet_id = :p', ['p' => $pid])['owner_id']);
        $this->assertTrue($this->market()->buy($buyer, $pid, 'ore', 5)['success']);
    }

    public function testTheAdminsPlanetEditorClosesTheMarketWhenTheOwnerChanges(): void
    {
        [$owner, $pid] = $this->openMarket();
        $new = $this->makePlayer('Heir', ['sector' => 5]);
        $row = $this->planetRow($pid);
        $form = ['planet_name' => $row['planet_name'], 'owner' => (string)$new, 'sector' => (string)$row['sector_id'], 'colonists' => (string)$row['colonists'],
            'fighters' => (string)$row['fighters'], 'torps' => (string)$row['torps'], 'base_present' => '1', 'defeated_present' => '1'];
        foreach (array_keys(PlanetEditor::STORES) as $c) {
            $form[$c] = (string)$row[$c];
        }
        foreach (array_keys(PlanetEditor::PRODUCTION) as $c) {
            $form[$c] = rtrim(rtrim(number_format((float)$row[$c], 2, '.', ''), '0'), '.');
        }
        $r = (new PlanetEditor($this->db(), self::$config))->apply($pid, $form);
        $this->assertTrue($r['success'], json_encode($r['errors']));
        $this->assertSame($new, (int)$this->planetRow($pid)['owner']);
        $this->assertSame(0, $this->marketRows());

        // Saving the same owner again leaves a market alone.
        $this->assertTrue($this->market()->save($new, $pid, $this->settings())['success']);
        $form['planet_name'] = 'Renamed';
        $this->assertTrue((new PlanetEditor($this->db(), self::$config))->apply($pid, $form)['success']);
        $this->assertSame(1, $this->marketRows(), 'a rename keeps the market');
    }

    /** The admin's planet form as the page posts it (the planet's own fields), with the market fields added when given. */
    private function adminForm(int $pid, array $market = [], array $over = []): array
    {
        $row = $this->planetRow($pid);
        $form = ['planet_name' => $row['planet_name'], 'owner' => $row['owner'] === null ? '' : (string)$row['owner'], 'sector' => (string)$row['sector_id'],
            'colonists' => (string)$row['colonists'], 'fighters' => (string)$row['fighters'], 'torps' => (string)$row['torps'], 'base_present' => '1', 'defeated_present' => '1'];
        foreach (array_keys(PlanetEditor::STORES) as $c) {
            $form[$c] = (string)$row[$c];
        }
        foreach (array_keys(PlanetEditor::PRODUCTION) as $c) {
            $form[$c] = rtrim(rtrim(number_format((float)$row[$c], 2, '.', ''), '0'), '.');
        }
        if ($market) {
            $market += ['market_present' => '1'];
        }
        return $over + $market + $form;
    }

    /** The market part of the admin form for the default test settings (ore 20 with a reserve of 100, goods 40, energy reserve 50), some values replaced. */
    private function adminMarket(array $over = []): array
    {
        return $over + ['market_present' => '1', 'market_open' => '1', 'market_access' => 'all',
            'market_price_ore' => '20', 'market_reserve_ore' => '100', 'market_price_organics' => '', 'market_reserve_organics' => '',
            'market_price_goods' => '40', 'market_reserve_goods' => '0', 'market_price_energy' => '0', 'market_reserve_energy' => '50'];
    }

    public function testTheAdminOpensAndChangesAMarketInThePlanetEditor(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $pid = $this->planet($owner);
        $this->db()->execute("UPDATE planets SET last_tended_at = now() - interval '5 days' WHERE planet_id = :p", ['p' => $pid]);
        $editor = new PlanetEditor($this->db(), self::$config);

        $form = $editor->marketForm($this->planetRow($pid));
        $this->assertSame('ready', $form['state']);
        $this->assertFalse($form['settings']['open']);

        $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket(['market_refuse_bounty' => '1', 'market_access' => 'team'])));
        $this->assertTrue($r['success'], json_encode($r['errors']));
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertSame([true, 'team', true], [$s['open'], $s['access'], $s['refuse_bounty']]);
        $this->assertSame([20, 100], [$s['goods']['ore']['price'], $s['goods']['ore']['reserve']]);
        $this->assertSame([40, 0], [$s['goods']['goods']['price'], $s['goods']['goods']['reserve']]);
        $this->assertSame($owner, (int)$this->db()->fetchOne('SELECT owner_id FROM planet_markets WHERE planet_id = :p', ['p' => $pid])['owner_id']);
        foreach (['market_open', 'market_access', 'market_refuse_bounty', 'market_price_ore', 'market_reserve_ore', 'market_price_goods'] as $field) {
            $this->assertTrue(array_key_exists($field, $r['changed']), "$field goes in the change log");
        }
        $this->assertSame([false, true], $r['changed']['market_open']);
        $this->assertSame([0, 100], $r['changed']['market_reserve_ore']);
        $this->assertFalse(array_key_exists('market_reserve_goods', $r['changed']), 'only real changes are listed');
        $tended = (int)$this->db()->fetchOne("SELECT EXTRACT(EPOCH FROM now() - last_tended_at) AS s FROM planets WHERE planet_id = :p", ['p' => $pid])['s'];
        $this->assertGreaterThan(4 * 86400, $tended, 'the admin saving a market does not count as the owner tending the planet');

        // One change: only that change is reported, and the other settings stay.
        $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket(['market_refuse_bounty' => '1', 'market_access' => 'team', 'market_price_ore' => '25'])));
        $this->assertTrue($r['success']);
        $this->assertSame(['market_price_ore' => [20, 25]], $r['changed']);
        $this->assertSame(100, $this->market()->settings($this->planetRow($pid))['goods']['ore']['reserve']);

        // The same form again changes nothing; closing the market is a change too.
        $same = $this->adminForm($pid, $this->adminMarket(['market_refuse_bounty' => '1', 'market_access' => 'team', 'market_price_ore' => '25']));
        $this->assertSame([], $editor->apply($pid, $same)['changed']);
        unset($same['market_open']);
        $r = $editor->apply($pid, $same);
        $this->assertSame(['market_open' => [true, false]], $r['changed']);
        $this->assertFalse($this->market()->settings($this->planetRow($pid))['open']);
        $this->assertSame(25, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price'], 'the prices are kept');

        // A form without the market box leaves the market alone.
        $r = $editor->apply($pid, $this->adminForm($pid, [], ['planet_name' => 'Renamed']));
        $this->assertSame(['planet_name'], array_keys($r['changed']));
        $this->assertSame(25, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price']);
    }

    public function testTheAdminsMarketValuesAreCheckedLikeTheOwnersAndNothingIsSavedWhenOneIsWrong(): void
    {
        [$owner, $pid] = $this->openMarket();
        $editor = new PlanetEditor($this->db(), self::$config);
        $bad = [
            'a price over the cap' => [['market_price_ore' => '5000'], 'Market: Ore price must be'],
            'a negative price' => [['market_price_goods' => '-5'], 'Market: Goods price must be'],
            'a price with a decimal' => [['market_price_energy' => '2.5'], 'Market: Energy price must be'],
            'a negative reserve' => [['market_reserve_ore' => '-1'], 'Market: Ore reserve must be'],
            'a reserve in words' => [['market_reserve_organics' => 'lots'], 'Market: Organics reserve must be'],
            'an unknown buyer group' => [['market_access' => 'friends'], 'Market: Choose who may buy'],
            'a list instead of a number' => [['market_price_ore' => ['1']], 'Market: Ore price must be'],
        ];
        foreach ($bad as $label => [$market, $starts]) {
            $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket($market), ['planet_name' => 'Should not stick']));
            $this->assertFalse($r['success'], $label);
            $this->assertContains($starts, implode(' | ', $r['errors']), $label);
            $this->assertSame('Nova', $this->planetRow($pid)['planet_name'], "$label: the planet is not saved either");
            $this->assertSame(20, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price'], "$label: the market is not saved");
        }
        // The same limit as the owner's: the price cap setting.
        $cheap = new PlanetEditor($this->db(), ['planet_market' => ['max_price' => 50]] + self::$config);
        $this->assertFalse($cheap->apply($pid, $this->adminForm($pid, $this->adminMarket(['market_price_ore' => '51'])))['success']);
        $this->assertTrue($cheap->apply($pid, $this->adminForm($pid, $this->adminMarket(['market_price_ore' => '50'])))['success']);
    }

    public function testAnUnownedPlanetHasNoMarketToEdit(): void
    {
        $pid = $this->planet(null);
        $editor = new PlanetEditor($this->db(), self::$config);
        $form = $editor->marketForm($this->planetRow($pid));
        $this->assertSame('unowned', $form['state']);
        $this->assertContains('needs an owner', $form['reason']);
        $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket(), ['planet_name' => 'Still saved']));
        $this->assertTrue($r['success'], 'the rest of the planet saves');
        $this->assertSame('Still saved', $this->planetRow($pid)['planet_name']);
        $this->assertSame(0, $this->marketRows(), 'no market is made for a planet without an owner');
        $this->assertSame(['planet_name'], array_keys($r['changed']));
    }

    public function testANewOwnerInTheSameSaveClosesTheMarketAndIgnoresTheSubmittedOne(): void
    {
        [$owner, $pid] = $this->openMarket();
        $heir = $this->makePlayer('Heir', ['sector' => 5]);
        $editor = new PlanetEditor($this->db(), self::$config);
        $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket(['market_price_ore' => '999999', 'market_access' => 'team']), ['owner' => (string)$heir]));
        $this->assertTrue($r['success'], 'even a wrong market value is ignored with a new owner: ' . json_encode($r['errors']));
        $this->assertSame($heir, (int)$this->planetRow($pid)['owner']);
        $this->assertSame(0, $this->marketRows(), 'the market closes and resets for the new owner');
        $this->assertSame([], array_filter(array_keys($r['changed']), static fn(string $k): bool => str_starts_with($k, 'market_')));
        $fresh = $this->market()->settings($this->planetRow($pid));
        $this->assertFalse($fresh['open']);
        $this->assertSame('all', $fresh['access']);

        // Taking the owner away works the same way.
        [$owner2, $pid2] = $this->openMarket(['name' => 'Second', 'owner_name' => 'Other']);
        $this->assertTrue($editor->apply($pid2, $this->adminForm($pid2, $this->adminMarket(), ['owner' => '']))['success']);
        $this->assertSame(0, $this->marketRows());
    }

    public function testThePlanetStillSavesWithoutTheMarketUpdateOrWithMarketsSwitchedOff(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $pid = $this->planet($owner);
        $root = dirname(__DIR__, 2);

        // Switched off: the box says so, the market fields are ignored, the rest saves.
        $off = new PlanetEditor($this->db(), ['planet_market' => ['enabled' => false]] + self::$config);
        $form = $off->marketForm($this->planetRow($pid));
        $this->assertSame('off', $form['state']);
        $this->assertContains('switched off', $form['reason']);
        $r = $off->apply($pid, $this->adminForm($pid, $this->adminMarket(), ['planet_name' => 'Saved while off']));
        $this->assertTrue($r['success'], json_encode($r['errors']));
        $this->assertSame('Saved while off', $this->planetRow($pid)['planet_name']);
        $this->assertSame(0, $this->marketRows());

        // The database update missing: the same.
        $this->db()->execute('DROP TABLE planet_market_goods');
        $this->db()->execute('DROP TABLE planet_markets');
        Database::forgetColumns();
        try {
            $editor = new PlanetEditor($this->db(), self::$config);
            $form = $editor->marketForm($this->planetRow($pid));
            $this->assertSame('off', $form['state']);
            $this->assertContains('add_planet_markets', $form['reason']);
            $r = $editor->apply($pid, $this->adminForm($pid, $this->adminMarket(), ['planet_name' => 'Saved without tables']));
            $this->assertTrue($r['success'], json_encode($r['errors']));
            $this->assertSame('Saved without tables', $this->planetRow($pid)['planet_name']);
            $this->assertSame(['planet_name'], array_keys($r['changed']));
            // A new owner still works too: closing the market is a no-op without the tables.
            $heir = $this->makePlayer('Heir', ['sector' => 5]);
            $this->assertTrue($editor->apply($pid, $this->adminForm($pid, [], ['owner' => (string)$heir]))['success']);
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents($root . '/database/migrations/add_planet_markets.sql'));
            Database::forgetColumns();
        }
    }

    public function testTheAdminEditPageShowsAndSavesTheMarket(): void
    {
        [$owner, $pid] = $this->openMarket();
        $none = $this->planet(null, ['name' => 'Empty']);
        $this->web('POST', '/admin/login', ['csrf_token' => $this->csrf('/admin/login'), 'password' => 'secret']);

        $page = $this->web('GET', "/admin/planets/$pid/edit");
        $this->assertSame(200, $page['status']);
        foreach (['id="pl-market"', 'name="market_present"', 'name="market_open" value="1" checked', 'name="market_price_ore"', 'value="20"', 'name="market_reserve_energy"',
            'name="market_access"', 'name="market_refuse_bounty"', 'a different owner'] as $needle) {
            $this->assertContains($needle, $page['body'], $needle);
        }

        $token = $this->csrf("/admin/planets/$pid/edit");
        $r = $this->web('POST', "/admin/planets/$pid/update", $this->adminForm($pid, $this->adminMarket(['market_price_ore' => '33']), ['csrf_token' => $token]));
        $this->assertSame("/admin/planets/$pid/edit", $r['location']);
        $this->assertSame(33, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price']);
        $this->assertContains('Planet saved (1 field changed)', $this->web('GET', "/admin/planets/$pid/edit")['body']);

        // A wrong value is refused, said so, and what was typed stays in the box.
        $r = $this->web('POST', "/admin/planets/$pid/update", $this->adminForm($pid, $this->adminMarket(['market_price_ore' => '77777']), ['csrf_token' => $this->csrf("/admin/planets/$pid/edit")]));
        $body = $this->web('GET', "/admin/planets/$pid/edit")['body'];
        $this->assertContains('Planet not saved. Market: Ore price must be', $body);
        $this->assertContains('value="77777"', $body);
        $this->assertSame(33, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price']);

        // An unowned planet shows the note instead of the fields.
        $page = $this->web('GET', "/admin/planets/$none/edit");
        $this->assertContains('needs an owner to run a market', $page['body']);
        $this->assertNotContains('name="market_open"', $page['body']);
    }
    public function testAPlanetThatBreaksAwayStopsSelling(): void
    {
        [$owner, $pid] = $this->openMarket();
        $this->db()->execute("UPDATE planets SET last_tended_at = now() - interval '40 days' WHERE planet_id = :p", ['p' => $pid]);
        $config = self::$config;
        $independence = new PlanetIndependenceService($this->db(), $config, $this->svc('pressService'));
        $independence->setRoller(static fn(): bool => true);
        $this->assertContains('broke away 1', $independence->tick());
        $this->assertNull($this->planetRow($pid)['owner']);
        $this->assertSame(0, $this->marketRows());
        $this->assertSame('MARKET_CLOSED', $this->market()->buy($this->buyer(), $pid, 'ore', 5)['code']);
    }

    public function testAPlayerWhoLosesEverythingClosesTheirMarkets(): void
    {
        [$owner, $pid] = $this->openMarket();
        [, $other] = $this->openMarket(['name' => 'Elsewhere', 'owner_name' => 'Second Owner']);
        $this->assertSame(2, $this->marketRows());
        PlanetMarketService::closeOwnedBy($this->db(), $owner);
        $this->assertSame(1, $this->marketRows(), 'only that owner\'s market closed');
        PlanetMarketService::close($this->db(), $other);
        $this->assertSame(0, $this->marketRows());
        PlanetMarketService::close($this->db());   // nothing to close is fine
    }

    public function testClaimingAPlanetWithTheColonizeFormLeavesNoMarketBehind(): void
    {
        $settler = $this->makePlayer('Settler', ['sector' => 5, 'ship_colonists' => 500]);
        $pid = $this->planet(null);
        // A stale row, as an earlier owner could have left before this release closed markets on every change.
        $this->db()->execute('INSERT INTO planet_markets (planet_id, owner_id, is_open) VALUES (:p, :o, TRUE)', ['p' => $pid, 'o' => $settler]);
        $this->login($settler);
        $r = $this->web('POST', '/planet/colonize/' . $pid, ['csrf_token' => $this->csrf('/planet/' . $pid)]);
        $this->assertSame('/planet/' . $pid, $r['location']);
        $this->assertSame($settler, (int)$this->planetRow($pid)['owner'], 'the planet was colonized');
        $this->assertSame(0, $this->marketRows());
    }

    public function testDeletingAPlanetOrAShipTakesTheMarketWithIt(): void
    {
        [$owner, $pid] = $this->openMarket();
        $this->db()->execute('DELETE FROM planets WHERE planet_id = :p', ['p' => $pid]);
        $this->assertSame(0, $this->marketRows());
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM planet_market_goods')['c']);
        [$owner2, $pid2] = $this->openMarket(['name' => 'Second', 'owner_name' => 'Second Owner']);
        $this->db()->execute('UPDATE planets SET owner = NULL WHERE planet_id = :p', ['p' => $pid2]);
        $this->db()->execute('DELETE FROM ships WHERE ship_id = :s', ['s' => $owner2]);
        $this->assertSame(0, $this->marketRows(), 'a deleted owner takes the market row with it');
    }

    // ------------------------------------------------------------ switches and the database update

    public function testTheSwitchTurnsTheWholeFeatureOff(): void
    {
        [$owner, $pid] = $this->openMarket();
        $off = $this->market(['planet_market' => ['enabled' => false]]);
        $this->assertFalse($off->active());
        $this->assertContains('switched off', (string)$off->closedReason());
        $this->assertSame('MARKET_OFF', $off->buy($this->buyer(), $pid, 'ore', 5)['code']);
        $this->assertSame('MARKET_OFF', $off->save($owner, $pid, $this->settings())['code']);
        $this->assertNull($off->offer($this->ship($this->buyer('Other')), $this->planetRow($pid)));
        $this->assertSame(1000, (int)$this->planetRow($pid)['ore'], 'nothing changed');
    }

    public function testTheSettingsAreOnAdminSettings(): void
    {
        $specs = GameSettings::specs();
        $this->assertSame(['bool', 'Planets'], [$specs['planet_market.enabled']['type'], $specs['planet_market.enabled']['group']]);
        $this->assertSame(['int', 1, 1000000], [$specs['planet_market.max_price']['type'], $specs['planet_market.max_price']['min'], $specs['planet_market.max_price']['max']]);
        $this->assertTrue(GameSettings::get(self::$config, 'planet_market.enabled'), 'on by default');
        $this->assertSame(1000, GameSettings::get(self::$config, 'planet_market.max_price'));
        $this->assertFalse(GameSettings::validate('planet_market.max_price', '0')['ok']);
        $this->assertFalse(GameSettings::validate('planet_market.max_price', '1000001')['ok']);
        $this->assertTrue(GameSettings::validate('planet_market.max_price', '250')['ok']);
        $this->assertSame(1000, (new PlanetMarketService($this->db(), []))->maxPrice(), 'a config without the section is the shipped one');
        $this->assertSame(1, $this->market(['planet_market' => ['max_price' => -4]])->maxPrice());
        $this->assertSame(1000000, $this->market(['planet_market' => ['max_price' => 99999999]])->maxPrice());
        $this->assertTrue(in_array('add_planet_markets', Migrator::ORDER, true));
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/database/migrations/add_planet_markets.sql'));
    }

    public function testTheGameWorksUntilTheDatabaseUpdateIsApplied(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $root = dirname(__DIR__, 2);
        $this->db()->execute('DROP TABLE planet_market_goods');
        $this->db()->execute('DROP TABLE planet_markets');
        Database::forgetColumns();
        try {
            $m = $this->market();
            $this->assertFalse($m->available());
            $this->assertFalse($m->active());
            $this->assertContains('add_planet_markets', (string)$m->closedReason());
            $this->assertNull($m->offer($this->ship($buyer), $this->planetRow($pid)), 'no market shows');
            $this->assertFalse($m->settings($this->planetRow($pid))['configured']);
            $this->assertSame('UPDATE_NEEDED', $m->buy($buyer, $pid, 'ore', 5)['code']);
            $this->assertSame('UPDATE_NEEDED', $m->save($owner, $pid, $this->settings())['code']);
            // Ownership changes still work: closing is a no-op without the tables.
            $captor = $this->makePlayer('Captor', ['sector' => 5]);
            $this->assertTrue($this->svc('planetModel')->capture($pid, $captor));
            PlanetMarketService::close($this->db(), $pid);
            PlanetMarketService::closeOwnedBy($this->db(), $owner);
            // The pages still load and say why.
            $this->login($captor);
            $manage = $this->web('GET', '/planet/manage/' . $pid);
            $this->assertSame(200, $manage['status']);
            $this->assertNotContains('Fatal error', $manage['body']);
        } finally {
            $sql = (string)file_get_contents($root . '/database/migrations/add_planet_markets.sql');
            $this->db()->getConnection()->exec($sql);
            Database::forgetColumns();
        }
        $this->assertTrue($this->market()->available(), 'the update brings it back');
        $this->assertTrue($this->market()->save($captor, $pid, $this->settings())['success']);
    }

    public function testTheMigrationCanBeRunTwice(): void
    {
        $sql = (string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_planet_markets.sql');
        $this->db()->getConnection()->exec($sql);
        $this->db()->getConnection()->exec($sql);
        $this->assertTrue($this->market()->available());
    }

    // ------------------------------------------------------------ the pages

    public function testTheVisitorSeesTheMarketAndBuysFromThePage(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $this->login($buyer);
        $page = $this->web('GET', '/planet/' . $pid);
        $this->assertSame(200, $page['status']);
        foreach (['id="planet-market"', 'Ore', '20 cr', '900', 'Goods', '40 cr', 'name="amount"', '/planet/' . $pid . '/buy'] as $needle) {
            $this->assertContains($needle, $page['body'], $needle);
        }
        $this->assertNotContains('Organics</td>', substr($page['body'], (int)strpos($page['body'], 'id="planet-market"')), 'a good with no price is not listed');
        $this->assertNotContains('Fatal error', $page['body']);

        $r = $this->web('POST', '/planet/' . $pid . '/buy', ['csrf_token' => $this->csrf('/planet/' . $pid), 'commodity' => 'ore', 'amount' => '50']);
        $this->assertSame('/planet/' . $pid, $r['location']);
        $this->assertSame(50, (int)$this->ship($buyer)['ship_ore']);
        $this->assertSame(1100, (int)$this->planetRow($pid)['credits']);
        $this->assertContains('You bought 50 ore at Nova for 1,000 credits', $this->web('GET', '/planet/' . $pid)['body'], 'the page confirms it');

        // A form with a stale token buys nothing.
        $r = $this->web('POST', '/planet/' . $pid . '/buy', ['csrf_token' => 'nope', 'commodity' => 'ore', 'amount' => '5']);
        $this->assertSame(50, (int)$this->ship($buyer)['ship_ore']);
        $this->assertContains('expired', $this->web('GET', '/planet/' . $pid)['body']);
    }

    public function testARefusedVisitorIsToldWhy(): void
    {
        [$owner, $pid] = $this->openMarket([], ['refuse_bounty' => true]);
        $wanted = $this->buyer('Wanted');
        $this->setBounty($wanted);
        $this->login($wanted);
        $page = $this->web('GET', '/planet/' . $pid);
        $this->assertContains('id="planet-market-refused"', $page['body']);
        $this->assertContains('bounty on them', $page['body']);
        $this->assertNotContains('name="amount"', $page['body'], 'no buy form for a refused ship');
    }

    public function testAClosedMarketAddsNothingToThePlanetPage(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $pid = $this->planet($owner);
        $buyer = $this->buyer();
        $this->login($buyer);
        $this->assertNotContains('id="planet-market"', $this->web('GET', '/planet/' . $pid)['body']);
    }

    public function testTheOwnerSetsTheMarketOnTheManagePage(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 5]);
        $pid = $this->planet($owner);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :s', ['p' => $pid, 's' => $owner]);
        $this->login($owner);
        $page = $this->web('GET', '/planet/manage/' . $pid);
        $this->assertSame(200, $page['status']);
        foreach (['id="planet-market-settings"', 'name="market_open"', 'name="price_ore"', 'value="11"', 'name="reserve_energy"', 'name="access"', 'name="refuse_bounty"', '/planet/market/' . $pid] as $needle) {
            $this->assertContains($needle, $page['body'], $needle);
        }

        $r = $this->web('POST', '/planet/market/' . $pid, ['csrf_token' => $this->csrf('/planet/manage/' . $pid), 'market_open' => '1', 'access' => 'team',
            'refuse_bounty' => '1', 'price_ore' => '25', 'reserve_ore' => '300', 'price_organics' => '', 'reserve_organics' => '', 'price_goods' => '35',
            'reserve_goods' => '', 'price_energy' => '0', 'reserve_energy' => '']);
        $this->assertSame('/planet/manage/' . $pid, $r['location']);
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertSame([true, 'team', true], [$s['open'], $s['access'], $s['refuse_bounty']]);
        $this->assertSame([25, 300], [$s['goods']['ore']['price'], $s['goods']['ore']['reserve']]);
        $this->assertSame([0, 35], [$s['goods']['organics']['price'], $s['goods']['goods']['price']]);
        $this->assertContains('The market on Nova is open with 2 goods for sale', $this->web('GET', '/planet/manage/' . $pid)['body']);

        // A wrong price is refused with a message and saves nothing.
        $r = $this->web('POST', '/planet/market/' . $pid, ['csrf_token' => $this->csrf('/planet/manage/' . $pid), 'market_open' => '1', 'access' => 'all',
            'price_ore' => '5000', 'reserve_ore' => '0']);
        $this->assertContains('Ore price must be', $this->web('GET', '/planet/manage/' . $pid)['body']);
        $this->assertSame(25, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price']);

        // Somebody else's planet cannot be set from the form.
        $other = $this->makePlayer('Other', ['sector' => 5]);
        $this->web('GET', '/logout');
        $this->login($other);
        $this->web('POST', '/planet/market/' . $pid, ['csrf_token' => $this->csrf('/main'), 'market_open' => '1', 'access' => 'all', 'price_ore' => '1']);
        $this->assertSame(25, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price'], 'not theirs: nothing changed');
    }

    // ------------------------------------------------------------ the API

    public function testTheApiShowsTheMarketToVisitorsAndTheSettingsToTheOwner(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $r = $this->api('GET', '/api/v1/game/planet/' . $pid, $this->token($buyer));
        $this->assertSame(200, $r['status']);
        $m = $r['json']['data']['market'];
        $this->assertTrue($m['open']);
        $this->assertTrue($m['allowed']);
        $this->assertSame(['ore', 'goods'], array_column($m['goods'], 'commodity'));
        $this->assertSame([20, 900], [$m['goods'][0]['price'], $m['goods'][0]['available']], 'available is stock above the reserve');
        $this->assertNotContains('"reserve"', json_encode($m), 'the reserve itself stays private');

        // The owner gets the settings.
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $owner]);
        $r = $this->api('GET', '/api/v1/game/planet/' . $pid, $this->token($owner));
        $m = $r['json']['data']['market'];
        $this->assertSame([true, 'all'], [$m['open'], $m['access']]);
        $this->assertSame([20, 100], [$m['goods']['ore']['price'], $m['goods']['ore']['reserve']]);

        // A planet with no market open: the open flag says so.
        $plain = $this->planet($this->makePlayer('Plain', ['sector' => 9]), ['name' => 'Plain']);
        $r = $this->api('GET', '/api/v1/game/planet/' . $plain, $this->token($buyer));
        $this->assertSame(['open' => false, 'goods' => []], $r['json']['data']['market']);
    }

    public function testTheApiBuyEndpoint(): void
    {
        [$owner, $pid] = $this->openMarket();
        $buyer = $this->buyer();
        $token = $this->token($buyer);
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', $token, ['commodity' => 'ore', 'amount' => 100]);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertTrue($r['json']['success']);
        $this->assertSame([100, 20, 2000], [$r['json']['data']['amount'], $r['json']['data']['unit_price'], $r['json']['data']['cost']]);
        $this->assertSame(98000, (int)$r['json']['data']['ship']['credits']);
        $this->assertSame(100, (int)$this->ship($buyer)['ship_ore']);

        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', $token, ['commodity' => 'ore', 'amount' => 5000]);
        $this->assertSame([400, 'PLANET_STOCK'], [$r['status'], $r['json']['error']['code'] ?? null]);
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', $token, ['commodity' => 'organics', 'amount' => 1]);
        $this->assertSame('NOT_FOR_SALE', $r['json']['error']['code'] ?? null);
        $r = $this->api('POST', '/api/v1/game/planet/99999/buy', $token, ['commodity' => 'ore', 'amount' => 1]);
        $this->assertSame([404, 'PLANET_NOT_FOUND'], [$r['status'], $r['json']['error']['code'] ?? null]);

        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['open' => false]))['success']);
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', $token, ['commodity' => 'ore', 'amount' => 1]);
        $this->assertSame([409, 'MARKET_CLOSED'], [$r['status'], $r['json']['error']['code'] ?? null]);

        $this->assertTrue($this->market()->save($owner, $pid, $this->settings(['access' => 'team']))['success']);
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', $token, ['commodity' => 'ore', 'amount' => 1]);
        $this->assertSame([403, 'TEAM_ONLY'], [$r['status'], $r['json']['error']['code'] ?? null]);
        $this->assertSame(401, $this->api('POST', '/api/v1/game/planet/' . $pid . '/buy', 'bad-token', ['commodity' => 'ore', 'amount' => 1])['status']);
    }

    public function testTheApiLetsTheOwnerSetTheMarket(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $pid = $this->planet($owner);
        $token = $this->token($owner);
        $body = ['open' => true, 'access' => 'team', 'refuse_bounty' => true, 'goods' => [
            'ore' => ['price' => 30, 'reserve' => 200], 'goods' => ['price' => '45'], 'energy' => ['price' => 0, 'reserve' => 10]]];
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/market', $token, $body);
        $this->assertSame(200, $r['status'], json_encode($r['json']));
        $this->assertTrue($r['json']['data']['market']['open']);
        $s = $this->market()->settings($this->planetRow($pid));
        $this->assertSame([true, 'team', true], [$s['open'], $s['access'], $s['refuse_bounty']]);
        $this->assertSame([30, 200], [$s['goods']['ore']['price'], $s['goods']['ore']['reserve']]);
        $this->assertSame([45, 0], [$s['goods']['goods']['price'], $s['goods']['goods']['reserve']]);
        $this->assertSame(0, $s['goods']['organics']['price'], 'a good that was left out is not for sale');

        $body['goods']['ore']['price'] = 99999;
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/market', $token, $body);
        $this->assertSame([400, 'INVALID'], [$r['status'], $r['json']['error']['code'] ?? null]);
        $this->assertSame(30, $this->market()->settings($this->planetRow($pid))['goods']['ore']['price'], 'nothing saved');

        $other = $this->makePlayer('Other', ['sector' => 9]);
        $r = $this->api('POST', '/api/v1/game/planet/' . $pid . '/market', $this->token($other), ['open' => true]);
        $this->assertSame([403, 'NOT_OWNER'], [$r['status'], $r['json']['error']['code'] ?? null]);
    }
}
