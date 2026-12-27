<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Models\News;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\SelfDestructService;

/**
 * Issue #273: self-destruct. A captain scuttles their ship and starts over from a brand-new ship's start. Every guard is
 * tested (the switch, the typed name, the combat lockout, the cooldown, Ironman, NPCs, a destroyed ship, a missing database
 * update), then the reset itself (the ship, the bank, bounties, planets, defences, routes, the free rebuild, the news), the
 * one transaction, and the web page and the API.
 */
final class SelfDestructTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_self_destruct_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_self_destruct_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        Database::forgetColumns();
        $this->db()->execute("DELETE FROM npc_settings WHERE key LIKE 'self_destruct.%' OR key = 'universe.modifiers'");
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        $this->db()->execute('DROP TRIGGER IF EXISTS trg_self_destruct_fail ON news');
        $this->db()->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_self_destruct_at TIMESTAMPTZ NULL');
        Database::forgetColumns();
    }

    // ------------------------------------------------------------ helpers

    /** The service on this config, with the settings of a test on top. */
    private function service(array $settings = []): SelfDestructService
    {
        $config = self::$config;
        $config['self_destruct'] = $settings + $config['self_destruct'];
        return new SelfDestructService($this->db(), $config, $this->svc('shipModel'), $this->svc('bountyService'),
            $this->svc('planetIndependence'), $this->svc('componentDamage'), $this->svc('universeModifiers'));
    }

    /** A captain whose game has gone wrong: upgraded and loaded, deep in debt, Wanted, away from home. */
    private function wreck(string $name = 'Kestrel', array $over = []): int
    {
        $id = $this->makePlayer($name, $over + [
            'hull' => 12, 'engines' => 9, 'power' => 8, 'computer' => 7, 'sensors' => 5, 'beams' => 10, 'torp_launchers' => 6, 'shields' => 9,
            'armor' => 8, 'cloak' => 4, 'credits' => 12, 'turns' => 33, 'sector' => 9, 'ship_ore' => 500, 'ship_organics' => 400,
            'ship_goods' => 300, 'ship_energy' => 77, 'ship_colonists' => 50, 'ship_fighters' => 3000, 'torps' => 120, 'armor_pts' => 9000,
            'ship_damage' => 7, 'dev_warpedit' => 2, 'dev_beacon' => 3, 'dev_emerwarp' => 1, 'dev_minedeflector' => 4, 'dev_genesis' => 1,
            'dev_escapepod' => true, 'dev_fuelscoop' => true, 'dev_lssd' => true, 'dev_surveyprobe' => 2, 'dev_shieldedholds' => 1,
            'skill_trading' => 12, 'skill_combat' => 8, 'skill_points' => 5, 'alignment' => -2500, 'infamy' => 4000,
            'wanted_until' => date('Y-m-d H:i:sP', time() + 5 * 86400), 'upgrade_target_component' => 'hull', 'upgrade_target_level' => 20,
        ]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 700, loan = 90000 WHERE ship_id = :id', ['id' => $id]);
        return $id;
    }

    private function planet(int $owner, string $name = 'Colony', int $fighters = 1000, array $over = []): int
    {
        $over += ['planet_name' => $name, 'sector_id' => 7, 'owner' => $owner, 'fighters' => $fighters, 'torps' => 100, 'colonists' => 500, 'base' => false];
        $cols = array_keys($over);
        $this->db()->execute('INSERT INTO planets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn($c) => ":$c", $cols)) . ')', $over);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function fight(int $attacker, int $defender, int $minutesAgo = 60): void
    {
        $this->db()->execute(
            "INSERT INTO attack_logs (attacker_id, attacker_name, defender_id, defender_name, attack_type, result, sector, timestamp)
             VALUES (:a, 'A', :d, 'D', 'ship', 'success', 5, now() - make_interval(mins => :m))",
            ['a' => $attacker, 'd' => $defender, 'm' => $minutesAgo]
        );
    }

    private function ironmanOn(): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24]])]);
    }

    /** The captain's ship row, to compare after a refusal that must leave it alone. */
    private function untouched(int $id): void
    {
        $s = $this->ship($id);
        $this->assertSame(9, (int)$s['sector'], 'still where it was');
        $this->assertSame(12, (int)$s['hull']);
        $this->assertSame(500, (int)$s['ship_ore']);
        $this->assertSame(90000, (int)$this->db()->fetchOne('SELECT loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['loan']);
        $this->assertNull($s['last_self_destruct_at']);
    }

    private function newsOf(string $type): array
    {
        return $this->db()->fetchAll('SELECT * FROM news WHERE news_type = :t ORDER BY news_id', ['t' => $type]);
    }

    // ------------------------------------------------------------ the setup of the feature

    public function testTheUpdateAndTheSettingsAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertSame('add_self_destruct', Migrator::ORDER[array_search('add_alert_email', Migrator::ORDER, true) - 1], 'it comes right before the newest update');
        $this->assertTrue(is_file($root . '/database/migrations/add_self_destruct.sql'));
        $this->assertContains('ADD COLUMN IF NOT EXISTS last_self_destruct_at', (string)file_get_contents($root . '/database/migrations/add_self_destruct.sql'));
        $this->assertContains('last_self_destruct_at', (string)file_get_contents($root . '/database/schema.sql'));

        $specs = GameSettings::specs();
        foreach (['self_destruct.enabled' => true, 'self_destruct.combat_lockout_hours' => 24, 'self_destruct.cooldown_days' => 7] as $key => $default) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Self-destruct', $specs[$key]['group']);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default in config.php");
        }
        $this->assertFalse(GameSettings::validate('self_destruct.combat_lockout_hours', '721')['ok']);
        $this->assertFalse(GameSettings::validate('self_destruct.cooldown_days', '-1')['ok']);
        $this->assertTrue(GameSettings::validate('self_destruct.cooldown_days', '0')['ok'], '0 days is no cooldown');

        $s = new SelfDestructService($this->db(), [], $this->svc('shipModel'), $this->svc('bountyService'), $this->svc('planetIndependence'),
            $this->svc('componentDamage'), $this->svc('universeModifiers'));
        $this->assertTrue($s->enabled(), 'a config without the section is the shipped one');
        $this->assertSame(24, $s->lockoutHours());
        $this->assertSame(7, $s->cooldownDays());
        $this->assertTrue($s->available());
    }

    // ------------------------------------------------------------ the guards

    public function testSwitchedOffRefusesAndChangesNothing(): void
    {
        $id = $this->wreck();
        $r = $this->service(['enabled' => false])->scuttle($id, 'Kestrel');
        $this->assertFalse($r['success']);
        $this->assertSame('SELF_DESTRUCT_OFF', $r['code']);
        $this->untouched($id);
        $status = $this->service(['enabled' => false])->status($this->ship($id));
        $this->assertFalse($status['enabled']);
        $this->assertFalse($status['allowed']);
    }

    public function testTheShipNameMustBeTyped(): void
    {
        $id = $this->wreck();
        foreach (['', '   ', 'Falcon', 'Kestre', 'Kestrel 2'] as $typed) {
            $r = $this->service()->scuttle($id, $typed);
            $this->assertFalse($r['success'], "'$typed' is not the name");
            $this->assertSame('CONFIRMATION_REQUIRED', $r['code']);
            $this->assertContains('Kestrel', $r['error'], 'it says what to type');
        }
        $this->untouched($id);
        $this->assertCount(0, $this->newsOf('self_destruct'));

        // A ship with a name of its own is confirmed by that name, not the captain's.
        $this->db()->execute("UPDATE ships SET ship_name = 'Night Heron' WHERE ship_id = :id", ['id' => $id]);
        $this->assertSame('CONFIRMATION_REQUIRED', $this->service()->scuttle($id, 'Kestrel')['code']);
        $this->untouched($id);
        $r = $this->service()->scuttle($id, "  nIgHt hErOn \n");
        $this->assertTrue($r['success'], 'any case, trimmed');
        $this->assertSame(1, (int)$this->ship($id)['sector']);
    }

    public function testTheCaptainsNameConfirmsAShipWithoutAName(): void
    {
        $id = $this->wreck('Wren');
        $this->assertSame('Wren', SelfDestructService::confirmName($this->ship($id)));
        $this->assertTrue($this->service()->scuttle($id, 'WREN')['success']);
    }

    public function testACombatLockoutAfterAttackingOrBeingAttacked(): void
    {
        $me = $this->wreck();
        $foe = $this->makePlayer('Foe');
        $this->fight($me, $foe, 120);
        $r = $this->service()->scuttle($me, 'Kestrel');
        $this->assertFalse($r['success']);
        $this->assertSame('COMBAT_LOCKOUT', $r['code']);
        $this->assertGreaterThan(21 * 3600, (int)$r['details']['retry_after'], 'about 22 hours to go');
        $this->assertLessThan(22 * 3600 + 5, (int)$r['details']['retry_after']);
        $this->assertContains('hours', $r['error']);
        $this->untouched($me);

        // Being attacked counts as well (a planet attack names the owner as the defender).
        $this->db()->execute('TRUNCATE attack_logs');
        $this->fight($foe, $me, 180);
        $this->assertSame('COMBAT_LOCKOUT', $this->service()->scuttle($me, 'Kestrel')['code']);

        // Someone else's fight is not mine, and an old fight is over.
        $this->db()->execute('TRUNCATE attack_logs');
        $this->fight($foe, $this->makePlayer('Third'), 60);
        $this->fight($me, $foe, 1500);
        $this->assertSame([true, 0], [$this->service()->status($this->ship($me))['allowed'], $this->service()->status($this->ship($me))['retry_after']]);

        // The lockout is a setting: shorter, and gone at 0.
        $this->db()->execute('TRUNCATE attack_logs');
        $this->fight($me, $foe, 120);
        $this->assertSame('COMBAT_LOCKOUT', $this->service(['combat_lockout_hours' => 3])->scuttle($me, 'Kestrel')['code']);
        $this->assertSame('COMBAT_LOCKOUT', $this->service(['combat_lockout_hours' => 24])->status($this->ship($me))['code']);
        $this->assertTrue($this->service(['combat_lockout_hours' => 1])->status($this->ship($me))['allowed']);
        $this->assertTrue($this->service(['combat_lockout_hours' => 0])->scuttle($me, 'Kestrel')['success'], 'no lockout at 0');
    }

    public function testACooldownBeforeTheSameAccountCanDoItAgain(): void
    {
        $id = $this->wreck();
        $this->assertTrue($this->service()->scuttle($id, 'Kestrel')['success']);
        $this->assertNotNull($this->ship($id)['last_self_destruct_at']);

        $r = $this->service()->scuttle($id, 'Kestrel');
        $this->assertFalse($r['success']);
        $this->assertSame('SELF_DESTRUCT_COOLDOWN', $r['code']);
        $this->assertGreaterThan(6 * 86400, (int)$r['details']['retry_after']);
        $this->assertContains('days', $r['error'], 'the wait is about a week');
        $this->assertContains('again in', $r['error']);

        $this->db()->execute("UPDATE ships SET last_self_destruct_at = now() - interval '8 days' WHERE ship_id = :id", ['id' => $id]);
        $this->assertTrue($this->service()->status($this->ship($id))['allowed'], 'a week has passed');
        $this->db()->execute("UPDATE ships SET last_self_destruct_at = now() - interval '2 days' WHERE ship_id = :id", ['id' => $id]);
        $this->assertSame('SELF_DESTRUCT_COOLDOWN', $this->service()->status($this->ship($id))['code']);
        $this->assertTrue($this->service(['cooldown_days' => 1])->status($this->ship($id))['allowed'], 'the length is a setting');
        $this->assertTrue($this->service(['cooldown_days' => 0])->status($this->ship($id))['allowed'], 'no cooldown at 0');
    }

    public function testIronmanNpcsAndDestroyedShipsAreRefused(): void
    {
        $id = $this->wreck();
        $this->ironmanOn();
        $r = $this->service()->scuttle($id, 'Kestrel');
        $this->assertSame('IRONMAN_ROUND', $r['code']);
        $this->assertContains('Sudden Death', $r['error']);
        $this->untouched($id);
        $this->db()->execute("DELETE FROM npc_settings WHERE key = 'universe.modifiers'");

        $npc = $this->makePlayer('Bot', ['is_npc' => true]);
        $this->assertSame('FORBIDDEN', $this->service()->scuttle($npc, 'Bot')['code']);

        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame('SHIP_DESTROYED', $this->service()->scuttle($id, 'Kestrel')['code']);
        $this->assertSame(9, (int)$this->ship($id)['sector']);

        $this->assertSame('NOT_FOUND', $this->service()->scuttle(987654, 'x')['code']);
    }

    public function testWithoutTheDatabaseUpdateTheFeatureSaysSo(): void
    {
        $id = $this->wreck();
        $this->db()->execute('ALTER TABLE ships DROP COLUMN last_self_destruct_at');
        Database::forgetColumns();
        $s = $this->service();
        $this->assertFalse($s->available());
        $status = $s->status($this->ship($id));
        $this->assertFalse($status['allowed']);
        $this->assertSame('UPDATE_NEEDED', $status['code']);
        $this->assertContains('add_self_destruct', (string)$status['reason']);
        $r = $s->scuttle($id, 'Kestrel');
        $this->assertSame('UPDATE_NEEDED', $r['code']);
        $this->assertSame(9, (int)$this->ship($id)['sector'], 'nothing changed');
        $this->assertSame(12, (int)$this->ship($id)['hull']);
    }

    // ------------------------------------------------------------ the reset

    public function testTheShipStartsOverLikeANewCaptains(): void
    {
        $id = $this->wreck('Kestrel', ['ship_type' => 'balanced', 'team' => 0]);
        $mate = $this->makePlayer('Mate');
        $this->db()->execute("INSERT INTO teams (team_name, creator) VALUES ('Flock', :c)", ['c' => $id]);
        $team = (int)$this->db()->fetchOne('SELECT id FROM teams LIMIT 1')['id'];
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id IN (:a, :b)', ['t' => $team, 'a' => $id, 'b' => $mate]);
        $this->db()->execute("INSERT INTO messages (from_id, to_id, subject, message) VALUES (:m, :i, 'Hi', 'Ahoy')", ['m' => $mate, 'i' => $id]);
        $this->svc('componentDamage')->add($id, 'hull', 2);

        $fresh = $this->makePlayer('Newcomer', ['sector' => 1]);   // what signing up gives
        $r = $this->service()->scuttle($id, 'kestrel');
        $this->assertTrue($r['success'], (string)($r['error'] ?? ''));
        $this->assertContains('new one is waiting in sector 1', $r['message']);

        $now = $this->ship($id);
        $new = $this->ship($fresh);
        $keys = array_keys($this->svc('shipModel')->startOverFields('balanced', self::$config['game']));
        $this->assertTrue(count($keys) > 40, 'the whole list is compared');
        foreach ($keys as $key) {
            if ($key === 'score') {
                continue;
            }
            $this->assertSame($new[$key], $now[$key], "$key is a new ship's");
        }
        $this->assertSame((int)\BNT\Models\Ship::startingBonuses('balanced', self::$config['game'])['credits'], (int)$now['credits'], 'the starting credits of the ship type');
        $this->assertSame(1, (int)$now['sector']);
        $this->assertFalse((bool)$now['ship_destroyed']);
        $this->assertSame(0, (int)$now['alignment'], 'a clean record');
        $this->assertNull($now['wanted_until']);
        $this->assertSame(0, (int)$now['infamy']);
        $this->assertNull($now['upgrade_target_component']);
        $this->assertNull($now['upgrade_target_level']);
        $this->assertSame([], $this->svc('componentDamage')->forShip($id), 'no damaged components');
        $this->assertSame($this->svc('shipModel')->calculateScore($fresh), (int)$now['score'], 'the score follows from the reset');

        // The account stays.
        $this->assertSame('Kestrel', $now['character_name']);
        $this->assertSame($this->ship($id)['email'], $now['email']);
        $this->assertSame($team, (int)$now['team'], 'still on the team');
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM messages WHERE to_id = :id', ['id' => $id])['n'], 'messages stay');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM attack_logs')['n'], 'no fight is logged by it');
    }

    public function testTheBankIsEmptiedAndTheDebtGoes(): void
    {
        $id = $this->wreck();
        $r = $this->service()->scuttle($id, 'Kestrel');
        $this->assertTrue($r['success']);
        $bank = $this->db()->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame([0, 0], [(int)$bank['balance'], (int)$bank['loan']]);
        $this->assertSame(90000, $r['data']['loan_cleared']);
        $this->assertSame(700, $r['data']['bank_balance_cleared']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['n'], 'the account itself stays');
    }

    public function testBountiesAreCancelledAndNobodyIsPaid(): void
    {
        $id = $this->wreck();
        $placer = $this->makePlayer('Placer');
        $hunter = $this->makePlayer('Hunter', ['credits' => 1000]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 0 WHERE ship_id = :id', ['id' => $placer]);
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount, expires_at) VALUES (:t, :p, 40000, now() + interval \'20 days\')', ['t' => $id, 'p' => $placer]);
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, NULL, 25000)', ['t' => $id]);
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount, infamy) VALUES (:t, NULL, 9000, TRUE)', ['t' => $id]);
        $other = $this->makePlayer('Other');
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, NULL, 5000)', ['t' => $other]);
        $this->assertSame(74000, $this->svc('bountyService')->openTotal($id));

        $status = $this->service()->status($this->ship($id));
        $this->assertSame(3, $status['open_bounties']);

        $r = $this->service()->scuttle($id, 'Kestrel');
        $this->assertTrue($r['success']);
        $this->assertSame(1, $r['data']['bounties_cancelled'], 'one player bounty closed');
        $this->assertSame(0, $this->svc('bountyService')->openTotal($id), 'nothing is open on the ship');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM bounties WHERE target_id = :id AND placed_by IS NULL', ['id' => $id])['n'], 'Federation and havens bounties are gone');
        $this->assertSame(5000, $this->svc('bountyService')->openTotal($other), 'other ships keep theirs');

        // The placer gets the share an expired bounty refunds (half by default) in the bank, as expiry does.
        $refund = (int)floor(40000 * $this->svc('bountyService')->refundPct() / 100);
        $this->assertSame($refund, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $placer])['balance']);
        $row = $this->db()->fetchOne('SELECT expired_at, claimed_by, refunded FROM bounties WHERE placed_by = :p', ['p' => $placer]);
        $this->assertNotNull($row['expired_at']);
        $this->assertNull($row['claimed_by'], 'nobody collected it');
        $this->assertSame($refund, (int)$row['refunded']);

        // A hunter who destroys the new ship collects nothing.
        $this->assertSame(0, $this->svc('bountyService')->claim($hunter, $id));
        $this->assertSame(1000, (int)$this->ship($hunter)['credits']);
    }

    public function testThePlanetsBreakAway(): void
    {
        $id = $this->wreck();
        $a = $this->planet($id, 'Alpha', 1000);
        $b = $this->planet($id, 'Beta', 800, ['base' => true, 'sector_id' => 8]);
        $other = $this->makePlayer('Neighbour');
        $theirs = $this->planet($other, 'Theirs', 500);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $a, 'id' => $id]);
        $this->assertSame(2, $this->service()->status($this->ship($id))['planets']);

        $r = $this->service()->scuttle($id, 'Kestrel');
        $this->assertTrue($r['success']);
        $this->assertSame(2, $r['data']['planets_released']);
        foreach ([[$a, 1000, 100], [$b, 800, 100]] as [$planet, $fighters, $torps]) {
            $row = $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $planet]);
            $this->assertNull($row['owner'], 'nobody owns it');
            $this->assertSame(0, (int)$row['corp']);
            $this->assertTrue(!empty($row['derelict']) && $row['derelict'] !== 'f', 'derelict, as when a planet breaks away');
            $this->assertNotNull($row['independent_since'], 'it says it broke away');
            $this->assertTrue((int)$row['fighters'] >= intdiv($fighters * 75, 100) && (int)$row['fighters'] <= $fighters, 'keeps 75-100 percent of its fighters');
            $this->assertTrue((int)$row['torps'] >= 75 && (int)$row['torps'] <= $torps, 'and of its torpedoes');
        }
        $this->assertTrue(!empty($this->db()->fetchOne('SELECT base FROM planets WHERE planet_id = :id', ['id' => $b])['base']), 'the base stays');
        $this->assertSame($other, (int)$this->db()->fetchOne('SELECT owner FROM planets WHERE planet_id = :id', ['id' => $theirs])['owner'], "someone else's planet is not touched");
        $ship = $this->ship($id);
        $this->assertFalse((bool)$ship['on_planet']);
        $this->assertSame(0, (int)$ship['planet_id']);
        $this->assertCount(0, $this->newsOf('planet_independence'), 'one news line for the self-destruct, none for each planet');
        $this->assertCount(1, $this->newsOf('self_destruct'));
    }

    public function testAPlanetMarketIsClosedWithItsPlanet(): void
    {
        $id = $this->wreck();
        $planet = $this->planet($id, 'Bazaar');
        $this->db()->execute('INSERT INTO planet_markets (planet_id, owner_id, is_open) VALUES (:p, :o, TRUE)', ['p' => $planet, 'o' => $id]);
        $this->assertTrue($this->service()->scuttle($id, 'Kestrel')['success']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM planet_markets WHERE planet_id = :p', ['p' => $planet])['n']);
    }

    public function testDefencesAndTradeRoutesAreRemoved(): void
    {
        $id = $this->wreck();
        $other = $this->makePlayer('Neighbour');
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:a, 6, 'F', 500), (:a2, 7, 'M', 20), (:b, 6, 'F', 50)",
            ['a' => $id, 'a2' => $id, 'b' => $other]);
        $this->db()->execute("INSERT INTO traderoutes (ship_id, source_sector, dest_sector, source_type, dest_type, move_type, name)
            VALUES (:a, 3, 4, 'port', 'port', 'realspace', 'Mine'), (:b, 3, 5, 'port', 'port', 'realspace', 'Theirs')", ['a' => $id, 'b' => $other]);
        $this->assertTrue($this->service()->scuttle($id, 'Kestrel')['success']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM sector_defence WHERE ship_id = :id', ['id' => $id])['n']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM sector_defence WHERE ship_id = :id', ['id' => $other])['n'], "another captain's defences stay");
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM traderoutes WHERE ship_id = :id', ['id' => $id])['n']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM traderoutes WHERE ship_id = :id', ['id' => $other])['n']);
    }

    public function testNoFreeRebuildAndNoShieldAfterwards(): void
    {
        $id = $this->wreck();
        $before = $this->ship($id);
        $this->assertNull($before['last_free_rebuild_at']);
        $this->assertTrue($this->service()->scuttle($id, 'Kestrel')['success']);
        $s = $this->ship($id);
        $this->assertNotNull($s['last_free_rebuild_at'], 'the free rebuild counts as just used');
        $this->assertNull($s['respawn_shield_until'], 'no respawn shield');
        $this->assertNull($s['last_respawn_shield_at']);
        $this->assertFalse($this->svc('protectionService')->isProtected($s));
        $this->assertSame($before['protection_state'], $s['protection_state'], 'newbie protection is left as it was');

        // Destroyed soon after, the little ship is gone: it was small enough, but the rebuild was used.
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $state = $this->svc('shipModel')->freeRebuildState($this->ship($id), self::$config);
        $this->assertSame('wait', $state['state']);
        $r = $this->svc('shipModel')->restartAfterDestruction($this->ship($id), self::$config);
        $this->assertSame('gone', $r['outcome']);
    }

    public function testTheNewsSaysSo(): void
    {
        $id = $this->wreck('Kestrel');
        $this->planet($id, 'Alpha');
        $this->planet($id, 'Beta');
        $this->assertTrue($this->service()->scuttle($id, 'Kestrel')['success']);
        $news = $this->newsOf('self_destruct');
        $this->assertCount(1, $news);
        $this->assertSame('Kestrel scuttles their ship', $news[0]['headline']);
        $this->assertContains('Kestrel scuttled their ship and started over.', (string)$news[0]['newstext']);
        $this->assertContains('2 planets declared independence', (string)$news[0]['newstext']);
        $this->assertSame('published', $this->db()->fetchOne('SELECT status FROM news WHERE news_type = :t', ['t' => 'self_destruct'])['status'], 'it is published at once');
        $events = array_column((new News($this->db()))->recent(20, null, 'events'), 'headline');
        $this->assertTrue(in_array('Kestrel scuttles their ship', $events, true), 'it is under the Events filter');
        $this->assertSame('front', \BNT\Services\NewsFront::sectionOf('self_destruct'));
    }

    public function testItAllHappensInOneTransaction(): void
    {
        $id = $this->wreck();
        $planet = $this->planet($id, 'Alpha');
        $placer = $this->makePlayer('Placer');
        $this->db()->execute('INSERT INTO bounties (target_id, placed_by, amount) VALUES (:t, :p, 40000)', ['t' => $id, 'p' => $placer]);
        // Make the last step fail: the news line cannot be written.
        $this->db()->getConnection()->exec("CREATE OR REPLACE FUNCTION trg_self_destruct_fail() RETURNS trigger AS \$\$ BEGIN
            IF NEW.news_type = 'self_destruct' THEN RAISE EXCEPTION 'no news today'; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
        $this->db()->getConnection()->exec('CREATE TRIGGER trg_self_destruct_fail BEFORE INSERT ON news FOR EACH ROW EXECUTE FUNCTION trg_self_destruct_fail()');
        $failed = false;
        try {
            $this->service()->scuttle($id, 'Kestrel');
        } catch (\Throwable) {
            $failed = true;
        }
        $this->assertTrue($failed, 'the failure comes up');
        $this->assertFalse($this->db()->getConnection()->inTransaction(), 'no transaction is left open');
        $this->untouched($id);
        $this->assertSame($id, (int)$this->db()->fetchOne('SELECT owner FROM planets WHERE planet_id = :id', ['id' => $planet])['owner'], 'the planet is still the captain\'s');
        $this->assertSame(40000, $this->svc('bountyService')->openTotal($id), 'the bounty is still open');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $placer])['balance'], 'nobody was refunded');
        $this->assertSame(700, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance']);
    }

    // ------------------------------------------------------------ the web page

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
        $r = $this->web('GET', $path);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function login(int $shipId): void
    {
        file_put_contents(self::$jar, '');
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

    public function testThePageExplainsAndScuttlesTheShip(): void
    {
        $this->assertSame('/', $this->web('GET', '/settings/self-destruct')['location'], 'a visitor is sent to the front page');
        $this->assertSame('/', $this->web('POST', '/settings/self-destruct', ['confirm' => 'x'])['location']);

        $id = $this->wreck('Kestrel');
        $this->planet($id, 'Alpha');
        $this->login($id);
        $this->assertContains('href="/settings/self-destruct"', $this->web('GET', '/status')['body'], 'Status links to it');
        $page = $this->web('GET', '/settings/self-destruct');
        $this->assertPage($page, 'self-destruct page', ['<h2>Self-destruct</h2>', 'What happens', 'you owe 90,000 credits', 'you own 1 now',
            'name="confirm"', 'action="/settings/self-destruct"', 'name="csrf_token"', 'type the name of your ship: <strong>Kestrel</strong>',
            'This cannot be undone', 'within 24 hours of a fight', 'you wait 7 days'], ['self-destruct-refused']);

        // Nothing happens without a valid token or the right name.
        $this->web('POST', '/settings/self-destruct', ['csrf_token' => 'nope', 'confirm' => 'Kestrel']);
        $this->assertContains('That page had expired. Reload it and try again.', $this->web('GET', '/settings/self-destruct')['body']);
        $this->untouched($id);
        $r = $this->web('POST', '/settings/self-destruct', ['csrf_token' => $this->csrf('/settings/self-destruct'), 'confirm' => 'Falcon']);
        $this->assertSame('/settings/self-destruct', $r['location']);
        $this->assertContains('Type the name of your ship, &quot;Kestrel&quot;, to confirm.', $this->web('GET', '/settings/self-destruct')['body']);
        $this->untouched($id);

        $r = $this->web('POST', '/settings/self-destruct', ['csrf_token' => $this->csrf('/settings/self-destruct'), 'confirm' => ' kestrel ']);
        $this->assertSame('/main', $r['location']);
        $this->assertSame(1, (int)$this->ship($id)['sector']);
        $this->assertSame(0, (int)$this->ship($id)['hull']);
        $this->assertContains('Your ship is scuttled', $this->web('GET', '/main')['body'], 'the main page tells what happened');

        // Right after, the page says why it is closed and has no form.
        $this->assertPage($this->web('GET', '/settings/self-destruct'), 'in the cooldown', ['id="self-destruct-refused"', 'You can self-destruct again in'], ['name="confirm"']);
        $this->web('POST', '/settings/self-destruct', ['csrf_token' => $this->csrf('/status'), 'confirm' => 'Kestrel']);
        $this->assertContains('again in', $this->web('GET', '/settings/self-destruct')['body']);
    }

    public function testThePageShowsTheReasonItIsClosed(): void
    {
        $id = $this->wreck('Kestrel');
        $foe = $this->makePlayer('Foe');
        $this->login($id);
        $this->fight($foe, $id, 90);
        $this->assertPage($this->web('GET', '/settings/self-destruct'), 'after a fight', ['id="self-destruct-refused"', 'in a fight in the last 24 hours', 'You can self-destruct in 22 hours'], ['name="confirm"']);
        $this->web('POST', '/settings/self-destruct', ['csrf_token' => $this->csrf('/status'), 'confirm' => 'Kestrel']);
        $this->untouched($id);

        GameSettings::set($this->db(), 'self_destruct.enabled', false);
        $this->assertPage($this->web('GET', '/settings/self-destruct'), 'switched off', ['switched off in this game'], ['name="confirm"']);
        GameSettings::reset($this->db(), 'self_destruct.enabled');

        $this->db()->execute('TRUNCATE attack_logs');
        $this->db()->execute('ALTER TABLE ships DROP COLUMN last_self_destruct_at');
        $this->assertPage($this->web('GET', '/settings/self-destruct'), 'update missing', ['add_self_destruct'], ['name="confirm"']);
        $this->web('POST', '/settings/self-destruct', ['csrf_token' => $this->csrf('/status'), 'confirm' => 'Kestrel']);
        $this->assertSame(12, (int)$this->ship($id)['hull'], 'nothing changed without the update');
    }

    // ------------------------------------------------------------ the API

    private function api(string $method, string $path, ?string $token, array $body = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json'] + ($token !== null ? [1 => 'Authorization: Bearer ' . $token] : []);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20]);
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    public function testTheApiReportsAndScuttles(): void
    {
        $this->assertSame(401, $this->api('GET', '/api/v1/game/self-destruct', 'bad-token')['status'], 'a token is needed');
        $this->assertSame(401, $this->api('POST', '/api/v1/game/self-destruct', null, ['confirm' => 'x'])['status']);

        $id = $this->wreck('Kestrel');
        $this->planet($id, 'Alpha');
        $token = $this->token($id);
        $d = $this->api('GET', '/api/v1/game/self-destruct', $token)['json']['data'];
        $this->assertTrue($d['allowed']);
        $this->assertTrue($d['enabled']);
        $this->assertNull($d['code']);
        $this->assertSame('Kestrel', $d['confirm_name']);
        $this->assertSame([24, 7, 1, 90000, 700], [$d['combat_lockout_hours'], $d['cooldown_days'], $d['planets'], $d['loan'], $d['bank_balance']]);

        $none = $this->api('POST', '/api/v1/game/self-destruct', $token, []);
        $this->assertSame(400, $none['status']);
        $this->assertSame('CONFIRMATION_REQUIRED', $none['json']['error']['code']);
        $wrong = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Falcon']);
        $this->assertSame('CONFIRMATION_REQUIRED', $wrong['json']['error']['code']);
        $this->untouched($id);

        $ok = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'KESTREL']);
        $this->assertSame(200, $ok['status']);
        $this->assertTrue($ok['json']['success']);
        $this->assertSame([1, 1, 0, 90000, 700, 7], [$ok['json']['data']['planets_released'], $ok['json']['data']['sector'], $ok['json']['data']['bounties_cancelled'],
            $ok['json']['data']['loan_cleared'], $ok['json']['data']['bank_balance_cleared'], $ok['json']['data']['cooldown_days']]);
        $this->assertSame(0, (int)$this->ship($id)['hull']);

        // Again at once: the cooldown, with the seconds to wait.
        $again = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Kestrel']);
        $this->assertSame(429, $again['status']);
        $this->assertSame('SELF_DESTRUCT_COOLDOWN', $again['json']['error']['code']);
        $this->assertGreaterThan(6 * 86400, (int)$again['json']['error']['details']['retry_after']);
        $d = $this->api('GET', '/api/v1/game/self-destruct', $token)['json']['data'];
        $this->assertFalse($d['allowed']);
        $this->assertSame('SELF_DESTRUCT_COOLDOWN', $d['code']);
        $this->assertGreaterThan(6 * 86400, $d['retry_after']);
    }

    public function testTheApiRefusalsHaveTheirOwnCodes(): void
    {
        $id = $this->wreck('Kestrel');
        $foe = $this->makePlayer('Foe');
        $token = $this->token($id);
        $this->fight($id, $foe, 300);
        $r = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Kestrel']);
        $this->assertSame([409, 'COMBAT_LOCKOUT'], [$r['status'], $r['json']['error']['code']]);
        $this->assertGreaterThan(18 * 3600, (int)$r['json']['error']['details']['retry_after']);
        $this->db()->execute('TRUNCATE attack_logs');

        GameSettings::set($this->db(), 'self_destruct.enabled', false);
        $r = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Kestrel']);
        $this->assertSame([403, 'SELF_DESTRUCT_OFF'], [$r['status'], $r['json']['error']['code']]);
        $this->assertFalse($this->api('GET', '/api/v1/game/self-destruct', $token)['json']['data']['enabled']);
        GameSettings::reset($this->db(), 'self_destruct.enabled');

        $this->ironmanOn();
        $r = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Kestrel']);
        $this->assertSame([403, 'IRONMAN_ROUND'], [$r['status'], $r['json']['error']['code']]);
        $this->db()->execute("DELETE FROM npc_settings WHERE key = 'universe.modifiers'");

        $npc = $this->makePlayer('Botty', ['is_npc' => true]);
        $r = $this->api('POST', '/api/v1/game/self-destruct', $this->token($npc), ['confirm' => 'Botty']);
        $this->assertSame([403, 'FORBIDDEN'], [$r['status'], $r['json']['error']['code']]);

        $this->db()->execute('ALTER TABLE ships DROP COLUMN last_self_destruct_at');
        $r = $this->api('POST', '/api/v1/game/self-destruct', $token, ['confirm' => 'Kestrel']);
        $this->assertSame([409, 'UPDATE_NEEDED'], [$r['status'], $r['json']['error']['code']]);
        $this->assertSame(12, (int)$this->ship($id)['hull']);
    }
}
