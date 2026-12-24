<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Models\Combat;
use BNT\Services\CombatChance;
use BNT\Services\CombatRng;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;

/**
 * Chance in combat (issue #142): the seedable random source, the four rolls (hit chance with damage spread, component
 * damage, lucky return hit, escape chance), each with its own switch under a master switch that is off by default (a fight
 * is then exactly the fixed one), and the stored seed that lets Admin -> Replays play a fight again without changing it.
 */
final class CombatChanceTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';
    private static string $adminJar = '';

    /** Every roll certain to hit and nothing random in the damage: a base to switch single rolls on from (put overrides first in a + merge). */
    private const SURE_HIT = ['hit_base_pct' => 100, 'hit_min_pct' => 100, 'hit_max_pct' => 100, 'spread_pct' => 0, 'damage_enabled' => false,
        'lucky_enabled' => false, 'escape_enabled' => false];

    private const MISS = ['hit_base_pct' => 0, 'hit_min_pct' => 0, 'hit_max_pct' => 0];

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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_chance_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_chance_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(20);
        Database::forgetColumns();
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
        self::$adminJar = tempnam(sys_get_temp_dir(), 'bntadm');
        $this->db()->execute('DELETE FROM npc_settings WHERE key LIKE \'combat_chance.%\'');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        @unlink(self::$adminJar);
        // The services are shared between tests: chance goes back to the shipped (off) settings, and a test that dropped
        // the replay columns or the damage table puts them back.
        $this->svc('combatService')->setChance(new CombatChance(self::$config), $this->svc('componentDamage'));
        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_combat_replay.sql'));
        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_component_damage.sql'));
        Database::forgetColumns();
    }

    // ------------------------------------------------------------------ helpers

    private function combat(): Combat
    {
        return $this->svc('combatModel');
    }

    /** The chance settings with $over on top of the defaults, master switch on unless $over says otherwise. */
    private function settings(array $over = []): array
    {
        return (new CombatChance(['combat_chance' => $over + ['enabled' => true]]))->settings();
    }

    /** Make the shared combat service use these settings (and the seed, once, when given). */
    private function useChance(array $over, ?int $seed = null): CombatChance
    {
        $chance = new CombatChance(['combat_chance' => $over + ['enabled' => true]]);
        $chance->useSeed($seed);
        $this->svc('combatService')->setChance($chance, $this->svc('componentDamage'));
        return $chance;
    }

    /** A balanced pair that fights without anyone being destroyed or escaping; the fixed fight does 281 and takes 344 back. */
    private function pair(array $attacker = [], array $defender = [], string $attackerType = 'balanced'): array
    {
        $a = $this->makePlayer('Gunner' . bin2hex(random_bytes(2)), $attacker + ['sector' => 6, 'beams' => 4, 'shields' => 2, 'armor' => 8, 'armor_pts' => 5000,
            'ship_fighters' => 0, 'torps' => 0, 'ship_type' => $attackerType]);
        $d = $this->makePlayer('Target' . bin2hex(random_bytes(2)), $defender + ['sector' => 6, 'beams' => 6, 'shields' => 2, 'armor' => 6, 'armor_pts' => 5000,
            'ship_fighters' => 0, 'torps' => 0]);
        return [$a, $d];
    }

    private function attack(int $attacker, int $target): array
    {
        return $this->svc('combatService')->attackShip($this->ship($attacker), $target);
    }

    private function damageRows(int $id): array
    {
        return $this->svc('componentDamage')->forShip($id);
    }

    private function sortedKeys(array $a): array
    {
        ksort($a);
        return array_keys($a);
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
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
            'location' => preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m) ? $m[1] : null];
    }

    private function adminLogin(): void
    {
        $page = $this->web('GET', '/admin/login', [], true);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        $this->assertTrue(isset($m[1]), 'csrf token on the admin sign-in');
        $this->web('POST', '/admin/login', ['csrf_token' => $m[1], 'password' => 'secret'], true);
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

    private function setSetting(string $key, string $value): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value', ['k' => $key, 'v' => $value]);
    }

    // ------------------------------------------------------------------ the update and the settings

    public function testTheUpdateAndTheSettingsAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_combat_replay', Migrator::ORDER, true));
        $this->assertTrue(is_file($root . '/database/migrations/add_combat_replay.sql'));
        $specs = GameSettings::specs();
        $keys = array_keys(array_filter($specs, fn(array $s): bool => $s['group'] === 'Chance in combat'));
        $this->assertCount(count(CombatChance::DEFAULTS), $keys);
        foreach (CombatChance::DEFAULTS as $key => $default) {
            $this->assertTrue(isset($specs['combat_chance.' . $key]), "combat_chance.$key is on Admin -> Settings");
            $this->assertSame($default, GameSettings::get(self::$config, 'combat_chance.' . $key), "$key default in config.php");
        }
        $this->assertFalse(GameSettings::get(self::$config, 'combat_chance.enabled'), 'chance in combat is off by default');
        $this->assertSame(150, count($specs));
        $this->assertSame(18, count(GameSettings::GROUPS));
        $this->assertFalse((new CombatChance(self::$config))->enabled());
        $this->assertFalse((new CombatChance([]))->enabled(), 'a config without the section is the shipped one');
        $this->assertSame(CombatChance::DEFAULTS, (new CombatChance([]))->settings());
        // A roll counts only while the master switch is on.
        $this->assertFalse((new CombatChance(['combat_chance' => ['enabled' => false, 'hit_enabled' => true]]))->on('hit'));
        $this->assertTrue((new CombatChance(['combat_chance' => ['enabled' => true]]))->on('hit'));
        $this->assertFalse((new CombatChance(['combat_chance' => ['enabled' => true, 'lucky_enabled' => false]]))->on('lucky'));
        // Bad values are refused like every setting.
        $this->assertFalse(GameSettings::validate('combat_chance.hit_base_pct', '101')['ok']);
        $this->assertFalse(GameSettings::validate('combat_chance.damage_max_levels', '0')['ok']);
        $this->assertTrue(GameSettings::validate('combat_chance.lucky_multiplier', '2.5')['ok']);
    }

    // ------------------------------------------------------------------ the random source

    public function testTheRandomSourceIsSeedableAndSteady(): void
    {
        $a = new CombatRng(1234);
        $b = new CombatRng(1234);
        for ($i = 0; $i < 50; $i++) {
            $this->assertSame($a->float(), $b->float());
        }
        $this->assertSame(50, $a->draws());
        $this->assertTrue((new CombatRng(1))->float() !== (new CombatRng(2))->float(), 'another seed, other numbers');
        // Pinned numbers: a seed gives the same rolls on every PHP version (plain integer arithmetic, no PHP random state).
        $r = new CombatRng(1);
        $this->assertSame([0.927306, 0.639284, 0.260954], [round($r->float(), 6), round($r->float(), 6), round($r->float(), 6)]);
        $r = new CombatRng(42);
        $this->assertSame([0.960644, 0.988994, 0.374324], [round($r->float(), 6), round($r->float(), 6), round($r->float(), 6)]);
        // The stored seed builds the same generator again.
        $this->assertSame(42, (new CombatRng(42))->seed());
        $this->assertSame(CombatRng::MAX_SEED, (new CombatRng(0))->seed());
        $this->assertSame((new CombatRng(0))->float(), (new CombatRng((new CombatRng(0))->seed()))->float());
        // Ranges.
        $r = new CombatRng(99);
        $seen = [];
        for ($i = 0; $i < 400; $i++) {
            $f = $r->float();
            $this->assertTrue($f >= 0.0 && $f < 1.0, 'a float is 0 up to 1');
            $seen[$r->int(3, 6)] = true;
        }
        $this->assertSame([3, 4, 5, 6], $this->sortedKeys($seen));
        $this->assertSame(7, (new CombatRng(5))->int(7, 7));
        $this->assertTrue(in_array((new CombatRng(5))->pick(['x', 'y', 'z']), ['x', 'y', 'z'], true));
        // It does not touch PHP's random state.
        mt_srand(777);
        $first = mt_rand();
        mt_srand(777);
        (new CombatRng(5))->float();
        $this->assertSame($first, mt_rand());
        // About one in two rolls under 0.5.
        $r = new CombatRng(2024);
        $yes = 0;
        for ($i = 0; $i < 2000; $i++) {
            $yes += $r->chance(0.5) ? 1 : 0;
        }
        $this->assertTrue($yes > 900 && $yes < 1100, "a fair coin ($yes of 2000)");
    }

    // ------------------------------------------------------------------ off: the fixed fight, unchanged

    public function testWithChanceOffEveryFightIsTheFixedOne(): void
    {
        [$a, $d] = $this->pair();
        $fixed = $this->combat()->shipVsShip($this->ship($a), $this->ship($d));
        $this->assertSame(281, $fixed['defender_damage']);
        $this->assertSame(344, $fixed['attacker_damage']);

        // A generator and settings with the master switch off change nothing.
        $rng = new CombatRng(5);
        $this->assertSame($fixed, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), $rng, $this->settings(['enabled' => false])));
        $this->assertSame(0, $rng->draws(), 'and draw no numbers');
        // Settings without a generator, or the reverse, change nothing either.
        $this->assertSame($fixed, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), null, $this->settings()));
        $this->assertSame($fixed, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(5), null));

        // Through the service, as shipped and with the switch explicitly off: the same numbers, nothing stored, no extra text.
        foreach ([null, ['enabled' => false]] as $over) {
            if ($over !== null) {
                $this->useChance($over);
            }
            [$a, $d] = $this->pair();
            $r = $this->attack($a, $d);
            $this->assertTrue($r['success'], $r['text']);
            $this->assertSame('damaged', $r['data']['outcome']);
            $this->assertSame(281, $r['data']['damage']);
            $this->assertTrue(!isset($r['data']['chance']), 'no chance details');
            $this->assertNotContains('roll', strtolower($r['text']));
            $this->assertSame(5000 - 281, (int)$this->ship($d)['armor_pts']);
            $this->assertSame(5000 - 344, (int)$this->ship($a)['armor_pts']);
            $log = $this->db()->fetchOne('SELECT seed, replay FROM attack_logs ORDER BY log_id DESC LIMIT 1');
            $this->assertNull($log['seed']);
            $this->assertNull($log['replay']);
            $this->assertSame([], $this->damageRows($d));
        }

        // The escape check and the attack rating NPCs use are the deterministic ones whatever the settings.
        $quick = $this->makePlayer('Quick', ['engines' => 9, 'sector' => 6]);
        $slow = $this->makePlayer('Slow', ['engines' => 1, 'sector' => 6]);
        $this->assertTrue($this->combat()->canEscape($this->ship($slow), $this->ship($quick)));
        $this->assertFalse($this->combat()->canEscape($this->ship($quick), $this->ship($slow)));
        $before = $this->svc('combatRating')->rate($this->ship($a));
        $this->useChance([]);
        $this->assertSame($before, $this->svc('combatRating')->rate($this->ship($a)), 'NPCs keep rating fights by the expected values');
        $this->assertTrue($this->combat()->canEscape($this->ship($slow), $this->ship($quick)));
        $this->assertFalse($this->combat()->canEscape($this->ship($quick), $this->ship($slow)));
    }

    // ------------------------------------------------------------------ roll 1: hit chance and spread

    public function testHitChanceFollowsBeamsAndEnginesWithinTheLimits(): void
    {
        $s = $this->settings();
        $c = $this->combat();
        $this->assertSame(0.95, $c->hitChance(5, 0, $s), '85 + 25 is over the top limit');
        $this->assertSame(0.85, $c->hitChance(0, 0, $s));
        $this->assertSame(0.9, $c->hitChance(2, 1, $s), '85 + 10 - 5');
        $this->assertSame(0.35, $c->hitChance(0, 10, $s), '85 - 50');
        $this->assertSame(0.1, $c->hitChance(0, 20, $s), 'under the bottom limit');
        $s = $this->settings(['hit_min_pct' => 40, 'hit_max_pct' => 60, 'hit_base_pct' => 50, 'hit_per_beam_pct' => 1, 'hit_per_engine_pct' => 2]);
        $this->assertSame(0.5, $c->hitChance(0, 0, $s));
        $this->assertSame(0.6, $c->hitChance(30, 0, $s));
        $this->assertSame(0.4, $c->hitChance(0, 30, $s));
    }

    public function testASureMissAndASureHit(): void
    {
        [$a, $d] = $this->pair();
        $miss = $this->settings(self::MISS + self::SURE_HIT);
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(3), $miss);
        $this->assertTrue($r['missed']);
        $this->assertSame(0, $r['defender_damage']);
        $this->assertSame(0, $r['attacker_damage'], 'the return fire misses too with these numbers');
        $this->assertSame('Attack missed!', $r['message']);
        $this->assertSame('hit', $r['rolls'][0]['roll']);
        $this->assertFalse($r['rolls'][0]['result']);
        $this->assertSame(0.0, $r['rolls'][0]['chance']);

        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(3), $this->settings(self::SURE_HIT));
        $this->assertFalse($r['missed']);
        $this->assertSame(281, $r['defender_damage'], 'a sure hit without spread is the fixed fight');
        $this->assertSame(344, $r['attacker_damage']);
        $this->assertSame('Attack successful! Target damaged.', $r['message']);

        // Through the service a miss is a failed attack that costs the turn and armour only from the return fire.
        $this->useChance(self::MISS + self::SURE_HIT, 11);
        $turns = (int)$this->ship($a)['turns'];
        $r = $this->attack($a, $d);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('missed', $r['data']['outcome']);
        $this->assertSame(0, $r['data']['damage']);
        $this->assertContains('attack missed', $r['text']);
        $this->assertSame(5000, (int)$this->ship($d)['armor_pts']);
        $this->assertSame($turns - 1, (int)$this->ship($a)['turns']);
        $this->assertTrue($r['data']['chance']['missed']);
        $this->assertSame('failure', $this->db()->fetchOne('SELECT result FROM attack_logs ORDER BY log_id DESC LIMIT 1')['result']);
    }

    public function testHitsAreSpreadAroundTheFixedDamage(): void
    {
        [$a, $d] = $this->pair();
        $none = $this->settings(self::SURE_HIT);
        $spread = $this->settings(['spread_pct' => 10] + self::SURE_HIT);
        $low = (int)round(506 * 0.9) - 225;
        $high = (int)round(506 * 1.1) - 225;
        $seen = [];
        for ($seed = 1; $seed <= 300; $seed++) {
            $this->assertSame(281, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $none)['defender_damage']);
            $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $spread);
            $this->assertTrue($r['defender_damage'] >= $low && $r['defender_damage'] <= $high, "spread damage {$r['defender_damage']} within $low..$high");
            $seen[] = $r['defender_damage'];
        }
        $this->assertTrue(min($seen) < 281 && max($seen) > 281, 'damage goes both ways');
        $this->assertGreaterThan(20, count(array_unique($seen)), 'and takes many values');
        $this->assertSame('spread', $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(1), $spread)['rolls'][1]['roll']);
        // With the hit roll off there is neither a miss nor a spread.
        $off = $this->settings(['hit_enabled' => false, 'lucky_enabled' => false, 'damage_enabled' => false, 'escape_enabled' => false]);
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(1), $off);
        $this->assertSame([], $r['rolls']);
        $this->assertSame(281, $r['defender_damage']);
    }

    public function testTheHitRateFollowsTheChance(): void
    {
        [$a, $d] = $this->pair();
        $s = $this->settings(['hit_base_pct' => 50, 'hit_min_pct' => 0, 'hit_max_pct' => 100, 'hit_per_beam_pct' => 0, 'hit_per_engine_pct' => 0] + self::SURE_HIT);
        $hits = 0;
        for ($seed = 1; $seed <= 600; $seed++) {
            $hits += $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $s)['missed'] ? 0 : 1;
        }
        $this->assertTrue($hits > 240 && $hits < 360, "about half hit ($hits of 600)");
    }

    // ------------------------------------------------------------------ roll 3: lucky hit

    public function testTheLuckyReturnHitDoesDoubleDamage(): void
    {
        [$a, $d] = $this->pair();
        $c = $this->combat();
        $lucky = $this->settings(['lucky_enabled' => true, 'lucky_chance_pct' => 100] + self::SURE_HIT);
        $r = $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(8), $lucky);
        $this->assertTrue($r['lucky']);
        $this->assertSame(1138 - 225, $r['attacker_damage'], 'the 569 of return fire doubled, then the shields');
        $this->assertSame(281, $r['defender_damage'], 'the attacker is not helped');
        $this->assertContains('Lucky hit!', implode(' ', $r['notes']));
        $this->assertSame('lucky', end($r['rolls'])['roll']);

        $never = $this->settings(['lucky_enabled' => true, 'lucky_chance_pct' => 0] + self::SURE_HIT);
        $r = $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(8), $never);
        $this->assertFalse($r['lucky']);
        $this->assertSame(344, $r['attacker_damage']);

        $switchedOff = $this->settings(['lucky_enabled' => false, 'lucky_chance_pct' => 100] + self::SURE_HIT);
        $this->assertSame(344, $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(8), $switchedOff)['attacker_damage']);
        $triple = $this->settings(['lucky_enabled' => true, 'lucky_chance_pct' => 100, 'lucky_multiplier' => 3.0] + self::SURE_HIT);
        $this->assertSame(1707 - 225, $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(8), $triple)['attacker_damage']);

        // A return shot that misses cannot be lucky.
        $s = $this->settings(['lucky_enabled' => true, 'lucky_chance_pct' => 100, 'hit_base_pct' => 0, 'hit_min_pct' => 0, 'hit_max_pct' => 0] + self::SURE_HIT);
        $r = $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(8), $s);
        $this->assertFalse($r['lucky']);
        $this->assertSame(0, $r['attacker_damage']);

        // About one in twenty at the default 5%.
        $five = $this->settings(['lucky_enabled' => true] + self::SURE_HIT);
        $n = 0;
        for ($seed = 1; $seed <= 1000; $seed++) {
            $n += $c->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $five)['lucky'] ? 1 : 0;
        }
        $this->assertTrue($n > 20 && $n < 90, "about 5% lucky ($n of 1000)");
    }

    // ------------------------------------------------------------------ roll 2: component damage

    public function testAHitCanKnockLevelsOffAComponentUntilItIsRepaired(): void
    {
        [$a, $d] = $this->pair();
        $this->useChance(['damage_enabled' => true, 'damage_chance_pct' => 100, 'damage_max_levels' => 1] + self::SURE_HIT, 21);
        $r = $this->attack($a, $d);
        $this->assertTrue($r['success'], $r['text']);
        $defender = $this->damageRows($d);
        $attacker = $this->damageRows($a);
        $this->assertCount(1, $defender);
        $this->assertCount(1, $attacker, 'the return fire hurt the attacker too');
        $component = array_key_first($defender);
        $this->assertTrue(in_array($component, Combat::FIGHT_COMPONENTS, true), "$component can be damaged in a fight");
        $this->assertSame(1, $defender[$component]);
        $this->assertSame($r['data']['chance']['damaged']['defender'], $defender);
        $this->assertSame($r['data']['chance']['damaged']['attacker'], $attacker);
        $this->assertContains('lost 1 level', $r['text']);

        // The damage works: the damaged component fights at its working level from then on.
        $ship = $this->ship($d);
        $this->assertSame((int)$ship[$component] - 1, $this->svc('componentDamage')->effective($ship, $component));

        // And it is repaired the way #140 repairs everything: at a starbase, for credits.
        $this->db()->execute('UPDATE ships SET sector = 1, credits = 10000000 WHERE ship_id = :id', ['id' => $d]);
        $fix = $this->svc('repairService')->repairComponent($this->ship($d), $component);
        $this->assertTrue($fix['success'], (string)($fix['error'] ?? ''));
        $this->assertSame([], $this->damageRows($d));
        // Or on the captain's own planet, slowly.
        $this->db()->execute('UPDATE ship_component_damage SET updated_at = now() - interval \'10 hours\' WHERE ship_id = :id', ['id' => $a]);
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner) VALUES (\'Home\', 6, :o)', ['o' => $a]);
        $this->svc('repairService')->planetTick(1);
        $this->assertSame([], $this->damageRows($a));
    }

    public function testComponentDamageNeedsADamagingHitOnAShipThatSurvives(): void
    {
        $sure = ['damage_enabled' => true, 'damage_chance_pct' => 100, 'damage_max_levels' => 1] + self::SURE_HIT;
        // A miss does nothing.
        [$a, $d] = $this->pair();
        $this->useChance(self::MISS + $sure, 1);
        $this->attack($a, $d);
        $this->assertSame([], $this->damageRows($d));
        $this->assertSame([], $this->damageRows($a));
        // A hit the shields absorb does nothing.
        [$a, $d] = $this->pair([], ['shields' => 30]);
        $this->useChance($sure, 1);
        $r = $this->attack($a, $d);
        $this->assertSame(0, $r['data']['damage']);
        $this->assertSame([], $this->damageRows($d));
        // A ship that is destroyed has nothing to repair: no rows are written for it.
        [$a, $d] = $this->pair(['beams' => 14, 'shields' => 3], ['armor' => 1, 'armor_pts' => 50, 'shields' => 0, 'beams' => 0]);
        $this->useChance($sure, 1);
        $r = $this->attack($a, $d);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text']);
        $this->assertSame([], $this->damageRows($d));
        // With the roll switched off (master on) nothing is damaged either.
        [$a, $d] = $this->pair();
        $this->useChance(['damage_enabled' => false] + $sure, 1);
        $this->attack($a, $d);
        $this->assertSame([], $this->damageRows($d));
    }

    public function testOnlyFightComponentsAreDamagedAndNeverBeyondTheirLevel(): void
    {
        $s = $this->settings(['damage_enabled' => true, 'damage_chance_pct' => 100, 'damage_max_levels' => 10] + self::SURE_HIT);
        [$a, $d] = $this->pair(['hull' => 20, 'power' => 20, 'computer' => 20, 'torp_launchers' => 20, 'cloak' => 1, 'sensors' => 2, 'engines' => 3], ['hull' => 20, 'cloak' => 0]);
        $seen = [];
        for ($seed = 1; $seed <= 150; $seed++) {
            $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $s);
            foreach (['attacker' => $this->ship($a), 'defender' => $this->ship($d)] as $side => $ship) {
                foreach ($r['damaged'][$side] as $component => $levels) {
                    $this->assertTrue(in_array($component, ['beams', 'shields', 'armor', 'engines', 'cloak', 'sensors'], true), "$component is a fight component");
                    $this->assertTrue($levels >= 1 && $levels <= (int)$ship[$component], "$component loses $levels of {$ship[$component]}");
                    $seen[$component] = true;
                }
            }
        }
        $this->assertTrue(count($seen) >= 4, 'it can be any of them: ' . implode(', ', array_keys($seen)));
        $this->assertTrue(!isset($seen['hull']) && !isset($seen['power']) && !isset($seen['computer']) && !isset($seen['torp_launchers']));
    }

    public function testDamagedComponentsFightAtTheirWorkingLevelsInTheNextFight(): void
    {
        [$a, $d] = $this->pair();
        $s = $this->settings(self::SURE_HIT);
        $this->assertSame(281, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(1), $s)['defender_damage']);
        $this->svc('componentDamage')->add($a, 'beams', 2);
        $this->assertSame(0, $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(1), $s)['defender_damage'], 'beams at level 2 do 225 before the shields: nothing after');
    }

    // ------------------------------------------------------------------ roll 4: escape chance

    public function testEscapeChanceUsesTheEnginesAndCloakFactors(): void
    {
        $s = $this->settings();
        $c = $this->combat();
        $att = ['engines' => 2, 'sensors' => 1, 'ship_type' => 'balanced', 'cloak' => 0];
        $def = fn(array $over): array => $over + ['engines' => 2, 'cloak' => 0, 'ship_type' => 'balanced', 'sensors' => 0];
        $this->assertSame(0.3, $c->escapeChance($att, $def([]), $s), 'no advantage: the base');
        $this->assertSame(0.6, $c->escapeChance($att, $def(['engines' => 5]), $s), 'engines 3 ahead: 30 + 30');
        $this->assertSame(0.8, $c->escapeChance($att, $def(['cloak' => 6]), $s), 'cloak 5 over the sensors: 30 + 50');
        $this->assertSame(0.7, $c->escapeChance($att, $def(['engines' => 5, 'cloak' => 5]), $s), 'the better of the two advantages counts (4 over the sensors), not both');
        $this->assertSame(0.05, $c->escapeChance(['engines' => 9, 'sensors' => 9, 'ship_type' => 'balanced', 'cloak' => 0], $def(['engines' => 1]), $s), 'bottom limit');
        $this->assertSame(0.95, $c->escapeChance($att, $def(['engines' => 30]), $s), 'top limit');
        // The ship type's speed bonus counts as in the fixed check: a Scout is 1.5 times faster.
        $this->assertSame(0.7, $c->escapeChance($att, $def(['engines' => 4, 'ship_type' => 'scout']), $s), '4 x 1.5 = 6 is 4 ahead of 2: 30 + 40');
    }

    public function testASureEscapeAndASureStay(): void
    {
        $sureEscape = ['escape_enabled' => true, 'escape_base_pct' => 100, 'escape_min_pct' => 100, 'escape_max_pct' => 100, 'escape_damage_pct' => 0];
        $sureStay = ['escape_enabled' => true, 'escape_base_pct' => 0, 'escape_min_pct' => 0, 'escape_max_pct' => 0, 'escape_per_level_pct' => 0];
        [$a, $d] = $this->pair();
        $this->useChance($sureEscape + self::SURE_HIT, 5);
        $turns = (int)$this->ship($a)['turns'];
        $r = $this->attack($a, $d);
        $this->assertSame('escaped', $r['data']['outcome'], $r['text']);
        $this->assertContains('Escape roll', $r['text']);
        $this->assertSame($turns - 1, (int)$this->ship($a)['turns'], 'the attack still costs its turn');
        $this->assertSame(5000, (int)$this->ship($d)['armor_pts']);
        $this->assertSame('escaped', $this->db()->fetchOne('SELECT result FROM attack_logs ORDER BY log_id DESC LIMIT 1')['result']);
        $this->assertSame([], $this->damageRows($d), 'a clean getaway costs nothing');

        // A ship the fixed check always lets go can be caught.
        [$a, $d] = $this->pair([], ['engines' => 12]);
        $fixed = $this->combat()->shipVsShip($this->ship($a), $this->ship($d));
        $this->assertTrue($fixed['escaped'], 'the fixed fight lets the faster ship go');
        $this->useChance($sureStay + self::SURE_HIT, 5);
        $r = $this->attack($a, $d);
        $this->assertTrue($r['data']['outcome'] !== 'escaped', 'a roll of 0% keeps it in the fight');
        $this->assertTrue((int)$this->ship($d)['armor_pts'] < 5000);
        // And a slow ship with no cloak can get away on the roll.
        [$a, $d] = $this->pair();
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(5), $this->settings($sureEscape + self::SURE_HIT));
        $this->assertTrue($r['escaped']);

        // With the escape roll switched off the fixed check decides, and no escape roll is made.
        [$a, $d] = $this->pair([], ['engines' => 12]);
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(5), $this->settings(['escape_enabled' => false, 'escape_base_pct' => 0, 'escape_min_pct' => 0, 'escape_max_pct' => 0]));
        $this->assertTrue($r['escaped']);
        $this->assertSame([], $r['rolls'], 'the fixed check is not a roll');
        [$a, $d] = $this->pair();
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(5), $this->settings(['escape_enabled' => false, 'escape_base_pct' => 100, 'escape_min_pct' => 100]));
        $this->assertFalse($r['escaped']);
    }

    public function testASuccessfulEscapeCanCostALevel(): void
    {
        $base = ['escape_enabled' => true, 'escape_base_pct' => 100, 'escape_min_pct' => 100, 'escape_max_pct' => 100] + self::SURE_HIT;
        [$a, $d] = $this->pair([], ['engines' => 4, 'shields' => 3, 'armor' => 6]);
        $this->useChance(['escape_damage_pct' => 100] + $base, 6);
        $r = $this->attack($a, $d);
        $this->assertSame('escaped', $r['data']['outcome']);
        $rows = $this->damageRows($d);
        $this->assertCount(1, $rows);
        $this->assertTrue(in_array(array_key_first($rows), ['engines', 'shields', 'armor'], true), 'only engines, shields or armour');
        $this->assertSame(1, reset($rows));
        $this->assertContains('getting away', $r['text']);
        $this->assertSame([], $this->damageRows($a), 'the one chased pays, not the chaser');

        [$a, $d] = $this->pair([], ['engines' => 4, 'shields' => 3, 'armor' => 6]);
        $this->useChance(['escape_damage_pct' => 0] + $base, 6);
        $this->attack($a, $d);
        $this->assertSame([], $this->damageRows($d));

        // Over many escapes it is about the setting, and always one of the three.
        $s = $this->settings(['escape_damage_pct' => 20] + $base);
        [$a, $d] = $this->pair([], ['engines' => 4, 'shields' => 3, 'armor' => 6]);
        $hurt = 0;
        $kinds = [];
        for ($seed = 1; $seed <= 500; $seed++) {
            $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng($seed), $s);
            $this->assertTrue($r['escaped']);
            if ($r['damaged']['defender']) {
                $hurt++;
                $kinds[array_key_first($r['damaged']['defender'])] = true;
            }
        }
        $this->assertTrue($hurt > 60 && $hurt < 140, "about 20% ($hurt of 500)");
        $this->assertSame(['armor', 'engines', 'shields'], $this->sortedKeys($kinds));
        // Nothing to lose, nothing lost.
        [$a, $d] = $this->pair([], ['engines' => 0, 'shields' => 0, 'armor' => 0, 'cloak' => 8]);
        $r = $this->combat()->shipVsShip($this->ship($a), $this->ship($d), new CombatRng(1), $this->settings(['escape_damage_pct' => 100] + $base));
        $this->assertTrue($r['escaped']);
        $this->assertSame([], $r['damaged']['defender']);
    }

    // ------------------------------------------------------------------ replays

    public function testAFightIsStoredAndReplaysRollForRoll(): void
    {
        // A warship, so the skill and ship type multiplier is part of what is replayed.
        [$a, $d] = $this->pair([], [], 'warship');
        $this->useChance(['damage_chance_pct' => 100, 'lucky_chance_pct' => 50, 'escape_base_pct' => 0, 'escape_min_pct' => 0, 'escape_max_pct' => 0], 4242);
        $r = $this->attack($a, $d);
        $this->assertTrue($r['success'], $r['text']);
        $chance = $r['data']['chance'];
        $this->assertSame(4242, $chance['seed']);
        $this->assertTrue($chance['log_id'] > 0);
        $log = $this->db()->fetchOne('SELECT seed, replay, result, damage_dealt FROM attack_logs WHERE log_id = :id', ['id' => $chance['log_id']]);
        $this->assertSame(4242, (int)$log['seed']);
        $stored = json_decode((string)$log['replay'], true);
        $this->assertSame(1, $stored['v']);
        $this->assertTrue((float)$stored['multipliers']['damage'] >= 1.5, 'the warship multiplier is stored');
        $this->assertTrue(!isset($stored['attacker']['email']) && !isset($stored['attacker']['password']), 'no account data is stored');

        // Snapshot everything a replay must not touch.
        $snapshot = fn(): array => [
            $this->db()->fetchAll('SELECT * FROM ships ORDER BY ship_id'),
            $this->db()->fetchAll('SELECT * FROM ship_component_damage ORDER BY ship_id, component'),
            $this->db()->fetchAll('SELECT log_id, result, damage_dealt FROM attack_logs ORDER BY log_id'),
            $this->db()->fetchAll('SELECT * FROM alignment_log ORDER BY 1'),
        ];
        $before = $snapshot();
        $replay = $this->svc('combatReplay')->replay((int)$chance['log_id']);
        $this->assertNotNull($replay);
        $this->assertTrue($replay['matches'], 'the replay gives the logged result');
        $this->assertSame($chance['rolls'], $replay['result']['rolls'], 'the same rolls');
        $this->assertSame($chance['notes'], $replay['result']['notes']);
        $this->assertSame($chance['damaged'], $replay['result']['damaged']);
        $this->assertSame($r['data']['damage'], (int)$replay['result']['defender_damage']);
        $this->assertSame($before, $snapshot(), 'a replay changes nothing in the game');
        $this->assertSame($replay['result']['rolls'], $this->svc('combatReplay')->replay((int)$chance['log_id'])['result']['rolls'], 'and gives the same every time');

        // The ships have changed since (armour lost, damage taken, an upgrade); the replay still uses the fight's own numbers.
        $this->db()->execute('UPDATE ships SET shields = 40, beams = 0 WHERE ship_id = :id', ['id' => $d]);
        $again = $this->svc('combatReplay')->replay((int)$chance['log_id']);
        $this->assertTrue($again['matches']);
        $this->assertSame($replay['result']['rolls'], $again['result']['rolls']);
    }

    public function testManyKindsOfFightAllReplayToTheSameResult(): void
    {
        $outcomes = [];
        $ids = [];
        $over = ['escape_base_pct' => 40, 'hit_base_pct' => 60, 'damage_chance_pct' => 60, 'lucky_chance_pct' => 30, 'escape_damage_pct' => 50];
        for ($seed = 100; $seed < 130; $seed++) {
            $strong = $seed % 3 === 0;
            [$a, $d] = $this->pair($strong ? ['beams' => 14, 'ship_fighters' => 300, 'torps' => 40] : [], $strong ? ['armor' => 1, 'armor_pts' => 400] : [], $seed % 2 ? 'warship' : 'scout');
            $this->useChance($over, $seed);
            $r = $this->attack($a, $d);
            $this->assertTrue($r['success'], $r['text']);
            $outcomes[$r['data']['outcome']] = true;
            $ids[] = [$seed, (int)$r['data']['chance']['log_id']];
        }
        $this->assertTrue(count($outcomes) >= 3, 'the fights end in several ways: ' . implode(', ', array_keys($outcomes)));
        foreach ($ids as [$seed, $logId]) {
            $replay = $this->svc('combatReplay')->replay($logId);
            $this->assertNotNull($replay, "fight $seed has a replay");
            $this->assertTrue($replay['matches'], "fight $seed (log $logId): {$replay['outcome']} against the log");
        }
    }

    public function testWithoutTheUpdateFightsStillWorkAndStoreNothing(): void
    {
        $this->db()->execute('ALTER TABLE attack_logs DROP COLUMN replay, DROP COLUMN seed');
        Database::forgetColumns();
        $this->assertFalse($this->svc('attackLogModel')->hasReplayColumns());
        $this->assertFalse($this->svc('combatReplay')->available());
        $this->assertSame([], $this->svc('combatReplay')->recent());
        [$a, $d] = $this->pair();
        $this->useChance(self::SURE_HIT, 9);
        $r = $this->attack($a, $d);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('damaged', $r['data']['outcome']);
        $this->assertSame(281, $r['data']['damage']);
        $this->assertSame(9, $r['data']['chance']['seed'], 'the fight still rolls and reports its seed');
        $this->assertNull($this->svc('combatReplay')->replay((int)$r['data']['chance']['log_id']));
        $this->assertNull($this->svc('attackLogModel')->replayOf(1));
    }

    public function testWithoutTheRepairsUpdateNoComponentIsDamaged(): void
    {
        $this->db()->execute('DROP TABLE ship_component_damage');
        Database::forgetColumns();
        [$a, $d] = $this->pair();
        $this->useChance(['damage_enabled' => true, 'damage_chance_pct' => 100] + self::SURE_HIT, 3);
        $r = $this->attack($a, $d);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertNotContains('lost', $r['text']);
        $this->assertSame([], $r['data']['chance']['damaged']['defender']);
    }

    // ------------------------------------------------------------------ the web and the API

    public function testTheApiReportsTheRollsOnlyWhenChanceIsOnAndTheAdminReplaysIt(): void
    {
        [$a, $d] = $this->pair();
        $off = $this->api('POST', "/api/v1/game/attack/ship/$d", $this->token($a));
        $this->assertSame(200, $off['status'], json_encode($off['json']));
        $this->assertSame('damaged', $off['json']['data']['outcome']);
        $this->assertTrue(!isset($off['json']['data']['chance']), 'no chance block while it is off');
        $this->assertSame(281, $off['json']['data']['damage']);

        foreach (['enabled' => 'true', 'hit_base_pct' => '100', 'hit_min_pct' => '100', 'hit_max_pct' => '100', 'spread_pct' => '0',
            'escape_enabled' => 'false', 'lucky_enabled' => 'false', 'damage_chance_pct' => '100', 'damage_max_levels' => '1'] as $k => $v) {
            $this->setSetting('combat_chance.' . $k, $v);
        }
        [$a, $d] = $this->pair();
        $on = $this->api('POST', "/api/v1/game/attack/ship/$d", $this->token($a));
        $this->assertSame(200, $on['status'], json_encode($on['json']));
        $chance = $on['json']['data']['chance'];
        $this->assertTrue($chance['seed'] >= 1);
        $this->assertSame(281, $on['json']['data']['damage']);
        $this->assertSame('hit', $chance['rolls'][0]['roll']);
        $this->assertTrue($chance['rolls'][0]['result']);
        $this->assertCount(1, $chance['damaged']['defender']);
        $this->assertTrue($chance['log_id'] > 0);
        $this->assertCount(1, $this->damageRows($d));

        // The admin sees it in the list and plays it again.
        $this->adminLogin();
        $list = $this->web('GET', '/admin/replays', [], true);
        $this->assertSame(200, $list['status']);
        $this->assertContains('/admin/replays/' . $chance['log_id'], $list['body']);
        $this->assertContains('Replay this fight', $list['body']);
        $page = $this->web('GET', '/admin/replays/' . $chance['log_id'], [], true);
        $this->assertSame(200, $page['status']);
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $page['body']);
        }
        $this->assertContains('same as the log', $page['body']);
        $this->assertContains('The rolls, in order', $page['body']);
        $this->assertContains('Seed', $page['body']);
        $this->assertContains((string)$chance['seed'], $page['body']);
        $this->assertCount(1, $this->damageRows($d), 'viewing it changed nothing');

        // A fight without a stored replay, and a missing one, go back to the list; the pages need the admin.
        $fixedLog = (int)$this->db()->fetchOne('SELECT MIN(log_id) AS id FROM attack_logs')['id'];
        $this->assertSame('/admin/replays', $this->web('GET', '/admin/replays/' . $fixedLog, [], true)['location']);
        $this->assertSame('/admin/replays', $this->web('GET', '/admin/replays/999999', [], true)['location']);
        $anon = $this->web('GET', '/admin/replays/' . $chance['log_id']);
        $this->assertTrue($anon['status'] === 302 && $anon['location'] !== null && $anon['location'] !== '/admin/replays/' . $chance['log_id'], 'sign-in needed');
        $this->assertNotContains('same as the log', $anon['body']);
        // The settings page has the group.
        $settings = $this->web('GET', '/admin/settings', [], true);
        $this->assertContains('Chance in combat', $settings['body']);
        $this->assertContains('combat_chance.enabled', $settings['body']);
    }
}
