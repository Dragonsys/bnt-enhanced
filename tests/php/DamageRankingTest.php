<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\Services;
use BNT\Models\Ranking;
use BNT\Services\DamageRanking;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\SelfDestructService;

/**
 * Issue #319: the damage ranking. Ships keep round counters (ships destroyed, fighters destroyed, planet damage, planets
 * taken) that fights update; the damage score is a weighted sum the admin can tune and switch off. The rankings page, a
 * captain's profile and the API show it, a new universe clears the counters, self-destruct and the Ironman restart keep
 * them, and a server without the database update plays on without it.
 */
final class DamageRankingTest extends DbTestCase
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
            self::$port = self::startServer($root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    private static function startServer(string $root, string $name = 'main'): int
    {
        return HttpServers::start($root . '/public', $root . '/public/router.php', [
            'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
            'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
            'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_damage_rank_graph_' . $name . '_' . self::$dbName . '.json',
            'display_errors' => '1', 'UPDATE_CHECK' => 'false',
        ], $root);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$port) {
            HttpServers::stop(self::$port);
        }
        foreach (glob(sys_get_temp_dir() . '/bnt_damage_rank_graph_*_' . self::$dbName . '.json') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        Database::forgetColumns();
        $this->db()->execute("DELETE FROM npc_settings WHERE key LIKE 'rankings.%' OR key = 'universe.modifiers'");
        self::$config['npc']['show_in_rankings'] = false;
        self::$svc = Services::create(self::$config, self::$db);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
        foreach (DamageRanking::COLUMNS as $column) {
            $this->db()->execute("ALTER TABLE ships ADD COLUMN IF NOT EXISTS $column BIGINT NOT NULL DEFAULT 0");
        }
        Database::forgetColumns();
    }

    // ------------------------------------------------------------ helpers

    /** @return array{ships: int, fighters: int, planet_damage: int, taken: int} */
    private function counters(int $id): array
    {
        $row = $this->db()->fetchOne(
            'SELECT round_ships_destroyed AS s, round_fighters_destroyed AS f, round_planet_damage AS d, round_planets_taken AS t FROM ships WHERE ship_id = :id',
            ['id' => $id]
        );
        return ['ships' => (int)$row['s'], 'fighters' => (int)$row['f'], 'planet_damage' => (int)$row['d'], 'taken' => (int)$row['t']];
    }

    private function setCounters(int $id, int $ships, int $fighters, int $planetDamage, int $taken): void
    {
        $this->db()->execute(
            'UPDATE ships SET round_ships_destroyed = :a, round_fighters_destroyed = :b, round_planet_damage = :c, round_planets_taken = :d WHERE ship_id = :id',
            ['a' => $ships, 'b' => $fighters, 'c' => $planetDamage, 'd' => $taken, 'id' => $id]
        );
    }

    private function attack(int $attackerId, int $targetId): array
    {
        return $this->svc('combatService')->attackShip($this->ship($attackerId), $targetId);
    }

    private function planet(int $owner, int $fighters, string $name = 'Target', array $over = []): int
    {
        $over += ['planet_name' => $name, 'sector_id' => 6, 'owner' => $owner, 'fighters' => $fighters, 'torps' => 0, 'base' => false];
        $cols = array_keys($over);
        $this->db()->execute('INSERT INTO planets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn($c) => ":$c", $cols)) . ')', $over);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function attackPlanet(int $shipId, int $planetId): array
    {
        return $this->svc('combatService')->attackPlanet($this->ship($shipId), $planetId);
    }

    private function dropColumns(): void
    {
        foreach (DamageRanking::COLUMNS as $column) {
            $this->db()->execute("ALTER TABLE ships DROP COLUMN IF EXISTS $column");
        }
        Database::forgetColumns();
    }

    private function rewire(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    // ------------------------------------------------------------ ship combat

    public function testAKillCountsTheShipAndBothSidesFighters(): void
    {
        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6, 'ship_fighters' => 80]);
        $attackerFightersBefore = (int)$this->ship($a)['ship_fighters'];
        $r = $this->attack($a, $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('destroyed', $r['data']['outcome']);

        $mine = $this->counters($a);
        $theirs = $this->counters($b);
        $this->assertSame(1, $mine['ships'], 'one ship destroyed');
        $this->assertSame(0, $theirs['ships'], 'the victim destroyed nothing');
        $this->assertSame(80, $mine['fighters'], 'the 80 fighters the victim carried were all destroyed');
        $lost = $attackerFightersBefore - (int)$this->ship($a)['ship_fighters'];
        $this->assertSame($lost, $theirs['fighters'], 'the victim is credited with the fighters it shot down');
        $this->assertSame(0, $mine['planet_damage'] + $mine['taken']);
    }

    public function testAFightThatDestroysNothingStillCountsFighters(): void
    {
        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 6, 'ship_fighters' => 300]));
        $b = $this->makePlayer('Tank', ['sector' => 6, 'ship_fighters' => 50, 'armor' => 30, 'armor_pts' => 900000000]);
        $beforeA = (int)$this->ship($a)['ship_fighters'];
        $beforeB = (int)$this->ship($b)['ship_fighters'];
        $r = $this->attack($a, $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertTrue(!in_array($r['data']['outcome'], ['destroyed', 'escaped'], true), 'nobody was destroyed: ' . $r['text']);
        $this->assertSame(0, $this->counters($a)['ships']);
        $this->assertSame($beforeB - (int)$this->ship($b)['ship_fighters'], $this->counters($a)['fighters']);
        $this->assertSame($beforeA - (int)$this->ship($a)['ship_fighters'], $this->counters($b)['fighters']);
        $this->assertSame(0, $this->counters($b)['ships']);
    }

    public function testTheDefenderIsCreditedWhenItDestroysTheAttacker(): void
    {
        $weak = $this->makePlayer('Weak', ['sector' => 6, 'armor_pts' => 1, 'turns' => 100]);
        $guard = $this->makePlayer('Guard', $this->strong(['sector' => 6]));
        $r = $this->attack($weak, $guard);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertTrue((bool)$this->ship($weak)['ship_destroyed'], 'the attacker was destroyed');
        $this->assertSame(1, $this->counters($guard)['ships'], 'the defender is credited with the kill');
        $this->assertSame(0, $this->counters($weak)['ships']);
    }

    public function testAnNpcKillerGetsCounters(): void
    {
        $npc = $this->makePlayer('Raider', $this->strong(['sector' => 6, 'is_npc' => true]));
        $b = $this->makePlayer('Prey', ['sector' => 6]);
        $r = $this->attack($npc, $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame(1, $this->counters($npc)['ships']);
        $this->assertGreaterThan(0, $this->counters($npc)['fighters']);
    }

    public function testAnEscapeCountsNothing(): void
    {
        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Dodger', ['sector' => 6, 'dev_emerwarp' => 1]);
        $r = $this->attack($a, $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('escaped', $r['data']['outcome']);
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($a)));
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($b)));
    }

    public function testARefusedAttackCountsNothing(): void
    {
        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 6]));
        $far = $this->makePlayer('Far', ['sector' => 9]);
        $this->assertFalse($this->attack($a, $far)['success']);
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($a)));
    }

    // ------------------------------------------------------------ planets

    public function testACapturingAttackCountsPlanetFightersAndThePlanet(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $a = $this->makePlayer('Captor', $this->strong(['sector' => 6]));
        $p = $this->planet($owner, 100);
        $r = $this->attackPlanet($a, $p);
        $this->assertTrue($r['data']['captured'], $r['text']);
        $c = $this->counters($a);
        $this->assertSame(100, $c['planet_damage'], 'all 100 planet fighters');
        $this->assertSame(1, $c['taken']);
        $this->assertSame(0, $c['ships'] + $c['fighters'], 'planet fighters are not ship fighters');
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($owner)));
    }

    public function testARepelledAttackCountsOnlyTheFightersItDestroyed(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $a = $this->makePlayer('Raider', ['sector' => 6, 'ship_fighters' => 100, 'armor_pts' => 5000, 'turns' => 100]);
        $p = $this->planet($owner, 1000);
        $r = $this->attackPlanet($a, $p);
        $this->assertFalse($r['data']['captured']);
        $this->assertSame(30, $this->counters($a)['planet_damage'], '30 percent of the 100 attacking fighters');
        $this->assertSame(0, $this->counters($a)['taken']);
        $this->assertSame(970, (int)$this->db()->fetchOne('SELECT fighters FROM planets WHERE planet_id = :p', ['p' => $p])['fighters']);
    }

    public function testThePlanetOwnerIsCreditedWhenItsPlanetDestroysTheAttacker(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $a = $this->makePlayer('Doomed', ['sector' => 6, 'ship_fighters' => 100, 'armor_pts' => 1, 'turns' => 100]);
        $p = $this->planet($owner, 1000, 'Fortress', ['base' => true]);   // a base fires 500, past the level 0 shields
        $this->attackPlanet($a, $p);
        $this->assertTrue((bool)$this->ship($a)['ship_destroyed']);
        $this->assertSame(1, $this->counters($owner)['ships'], 'the planet destroyed a ship for its owner');
        $this->assertSame(0, $this->counters($a)['ships']);
    }

    public function testABombingRunCountsThePlanetFightersItDestroyed(): void
    {
        self::$config['combat'] = ['sofa_enabled' => true, 'sofa_turn_cost' => 1, 'sofa_planet_beams' => 100, 'sofa_base_beams' => 500];
        $this->rewire();
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $bomber = $this->makePlayer('Bomber', ['sector' => 6, 'ship_fighters' => 600, 'turns' => 50]);
        $p = $this->planet($owner, 1000, 'Target', ['energy' => 1000]);
        $r = $this->svc('combatService')->bombPlanet($this->ship($bomber), $p, 400);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame(300, $r['data']['planet_fighters_destroyed']);
        $this->assertSame(300, $this->counters($bomber)['planet_damage']);
        $this->assertSame(0, $this->counters($bomber)['taken'], 'a bombing run never captures');
    }

    // ------------------------------------------------------------ defences, self and rogue kills

    public function testSectorDefencesCreditTheirOwnerNotTheVictim(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 7, 'ship_fighters' => 2000]);
        $this->svc('combatService')->deployDefence($this->ship($owner), 'F', 1500);
        $victim = $this->makePlayer('Victim', ['sector' => 6, 'turns' => 100]);
        $r = $this->svc('movementService')->move($this->ship($victim), 7);
        $this->assertTrue($r['destroyed'], 'sector fighters destroyed the ship');
        $this->assertSame(1, $this->counters($owner)['ships']);
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($victim)), 'the ship that was destroyed counts nothing');
    }

    public function testNoCreditForYourOwnShipOrForDefencesThatAnswerToNoOne(): void
    {
        $id = $this->makePlayer('Lonely', ['sector' => 6]);
        $combat = $this->svc('combatModel');
        $this->assertTrue($combat->destroyShip($id, $id), 'a ship destroyed by itself');
        $this->assertSame(0, $this->counters($id)['ships']);

        $other = $this->makePlayer('Other', ['sector' => 6]);
        $this->assertTrue($combat->destroyShip($other, null), 'rogue defences have no killer');
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($other)));

        $killer = $this->makePlayer('Killer', ['sector' => 6]);
        $third = $this->makePlayer('Third', ['sector' => 6]);
        $this->assertTrue($combat->destroyShip($third, $killer));
        $this->assertFalse($combat->destroyShip($third, $killer), 'a ship that was already destroyed pays nothing');
        $this->assertSame(1, $this->counters($killer)['ships'], 'counted once');
    }

    // ------------------------------------------------------------ score and weights

    public function testTheScoreUsesTheDefaultWeights(): void
    {
        $dr = $this->svc('damageRanking');
        $this->assertSame(['weight_ship' => 100, 'weight_fighter' => 1, 'weight_planet_damage' => 1, 'weight_planet_taken' => 50], $dr->weights());
        $this->assertSame(2 * 100 + 300 + 40 + 3 * 50, $dr->score(['ships_destroyed' => 2, 'fighters_destroyed' => 300, 'planet_damage' => 40, 'planets_taken' => 3]));
        $this->assertSame(0, $dr->score([]));
        $id = $this->makePlayer('Scorer');
        $this->setCounters($id, 2, 300, 40, 3);
        $this->assertSame(['ships_destroyed' => 2, 'fighters_destroyed' => 300, 'planet_damage' => 40, 'planets_taken' => 3, 'score' => 690], $dr->of($id));
    }

    public function testTheAdminCanChangeTheWeights(): void
    {
        GameSettings::set($this->db(), 'rankings.damage.weight_ship', 7);
        GameSettings::set($this->db(), 'rankings.damage.weight_planet_taken', 1000);
        GameSettings::set($this->db(), 'rankings.damage.weight_fighter', 0);
        $this->rewire();
        $dr = $this->svc('damageRanking');
        $this->assertSame(['weight_ship' => 7, 'weight_fighter' => 0, 'weight_planet_damage' => 1, 'weight_planet_taken' => 1000], $dr->weights());
        $this->assertSame(2 * 7 + 0 + 40 + 3 * 1000, $dr->score(['ships_destroyed' => 2, 'fighters_destroyed' => 300, 'planet_damage' => 40, 'planets_taken' => 3]));
        // The same sum in SQL, which the rankings page sorts by.
        $id = $this->makePlayer('Scorer');
        $this->setCounters($id, 2, 300, 40, 3);
        $sql = $dr->scoreSql('s');
        $this->assertSame(2 * 7 + 40 + 3000, (int)$this->db()->fetchOne("SELECT $sql AS total FROM ships s WHERE s.ship_id = :id", ['id' => $id])['total']);
    }

    public function testTheSettingsAreOnAdminSettingsWithTheirDefaults(): void
    {
        $specs = GameSettings::specs();
        $keys = ['rankings.damage.enabled', 'rankings.damage.weight_ship', 'rankings.damage.weight_fighter',
            'rankings.damage.weight_planet_damage', 'rankings.damage.weight_planet_taken'];
        foreach ($keys as $key) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Rankings', $specs[$key]['group']);
        }
        $this->assertTrue(GameSettings::get(self::$config, 'rankings.damage.enabled'));
        $this->assertSame(100, GameSettings::get(self::$config, 'rankings.damage.weight_ship'));
        $this->assertSame(1, GameSettings::get(self::$config, 'rankings.damage.weight_fighter'));
        $this->assertSame(1, GameSettings::get(self::$config, 'rankings.damage.weight_planet_damage'));
        $this->assertSame(50, GameSettings::get(self::$config, 'rankings.damage.weight_planet_taken'));
        $this->assertFalse(GameSettings::validate('rankings.damage.weight_ship', '-5')['ok'], 'no negative weights');
        $this->assertFalse(GameSettings::validate('rankings.damage.weight_ship', '1.5')['ok'], 'whole numbers only');
        $this->assertSame(['ok' => true, 'value' => 250], GameSettings::validate('rankings.damage.weight_ship', '250'));
        $this->assertSame(['ok' => true, 'value' => false], GameSettings::validate('rankings.damage.enabled', '0'));
        // A change reaches the config under its nested name, and resetting removes it.
        GameSettings::set($this->db(), 'rankings.damage.weight_ship', 250);
        $config = GameSettings::apply($this->db(), self::$config);
        $this->assertSame(250, $config['rankings']['damage']['weight_ship']);
        $this->assertSame(1, $config['rankings']['damage']['weight_fighter'], 'the others keep their defaults');
        GameSettings::reset($this->db(), 'rankings.damage.weight_ship');
        $this->assertSame(100, GameSettings::apply($this->db(), self::$config)['rankings']['damage']['weight_ship']);
    }

    // ------------------------------------------------------------ the rankings

    public function testTheRankingsSortByDamageScoreThenScore(): void
    {
        $low = $this->makePlayer('Low', ['score' => 9000]);
        $high = $this->makePlayer('High', ['score' => 10]);
        $tieA = $this->makePlayer('TieA', ['score' => 500]);
        $tieB = $this->makePlayer('TieB', ['score' => 800]);
        $this->setCounters($low, 1, 0, 0, 0);       // 100
        $this->setCounters($high, 0, 0, 0, 5);      // 250
        $this->setCounters($tieA, 0, 40, 10, 0);    // 50
        $this->setCounters($tieB, 0, 50, 0, 0);     // 50
        $dr = $this->svc('damageRanking');
        $model = new Ranking($this->db());

        $rows = $model->getRankings('damage', 100, false, $dr);
        $this->assertSame(['High', 'Low', 'TieB', 'TieA'], array_column($rows, 'character_name'), 'by damage score, a tie by score');
        $this->assertSame([250, 100, 50, 50], array_map('intval', array_column($rows, 'damage_score')));
        $this->assertSame(5, (int)$rows[0]['round_planets_taken']);

        $byScore = $model->getRankings('score', 100, false, $dr);
        $this->assertSame(['Low', 'TieB', 'TieA', 'High'], array_column($byScore, 'character_name'), 'the score ranking is untouched');
        $this->assertSame(['Low', 'TieB', 'TieA', 'High'], array_column($model->getRankings('damage', 100, false), 'character_name'), 'no service: damage reads as score');
        $this->assertSame(2, count($model->getRankings('damage', 2, false, $dr)), 'the limit applies');
    }

    public function testNpcsAreRankedOnlyWhereTheGameShowsThem(): void
    {
        $bot = $this->makePlayer('Bot', ['is_npc' => true]);
        $human = $this->makePlayer('Human');
        $this->setCounters($bot, 9, 0, 0, 0);
        $this->setCounters($human, 1, 0, 0, 0);
        $model = new Ranking($this->db());
        $this->assertSame(['Human'], array_column($model->getRankings('damage', 100, false, $this->svc('damageRanking')), 'character_name'));
        $this->assertSame(['Bot', 'Human'], array_column($model->getRankings('damage', 100, true, $this->svc('damageRanking')), 'character_name'));
    }

    // ------------------------------------------------------------ the pages and the API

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

    private function login(int $shipId): void
    {
        file_put_contents(self::$jar, '');
        $page = $this->web('GET', '/');
        preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
        $this->assertTrue(isset($m[1]), 'csrf token on the front page');
        $r = $this->web('POST', '/login', ['csrf_token' => $m[1], 'email' => $this->ship($shipId)['email'], 'password' => 'password123']);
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

    private function api(string $path, ?string $token = null): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json'] + ($token !== null ? [1 => 'Authorization: Bearer ' . $token] : [])]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    /** @return array{0: int, 1: int} the two captains the page tests use: Ace (a fighter) and Peace (never fought) */
    private function twoCaptains(): array
    {
        $ace = $this->makePlayer('Ace', ['score' => 100]);
        $peace = $this->makePlayer('Peace', ['score' => 5000]);
        $this->setCounters($ace, 3, 120, 45, 2);   // 300 + 120 + 45 + 100 = 565
        return [$ace, $peace];
    }

    public function testTheRankingsPageHasADamageTab(): void
    {
        [$ace, $peace] = $this->twoCaptains();
        $score = $this->web('GET', '/ranking');
        $this->assertPage($score, 'score ranking', ['/ranking?sort=damage', '>Damage<', 'Efficiency'], ['Damage score']);
        $this->assertTrue(strpos($score['body'], 'Peace') < strpos($score['body'], 'Ace'), 'the score ranking puts the higher score first');

        $page = $this->web('GET', '/ranking?sort=damage');
        $this->assertPage($page, 'damage ranking', ['Damage score', 'Planet damage', 'Planets taken', '>565<', '>120<', '>45<', 'Ace', 'Peace', 'every ship you destroy']);
        $this->assertTrue(strpos($page['body'], 'Ace') < strpos($page['body'], 'Peace'), 'the damage ranking puts the fighter first');
        $this->assertNotContains('Efficiency', $page['body'], 'the damage tab shows its own columns');
        $this->assertPage($this->web('GET', '/ranking?sort=damage&x[]=1'), 'extra query junk');
        $this->assertPage($this->web('GET', '/ranking?sort[]=damage'), 'an array sort reads as score', [], ['Damage score']);
    }

    public function testTheDisabledSwitchHidesTheRankingEverywhere(): void
    {
        [$ace, $peace] = $this->twoCaptains();
        GameSettings::set($this->db(), 'rankings.damage.enabled', false);
        $this->rewire();
        $this->assertFalse($this->svc('damageRanking')->enabled());
        $this->assertSame(null, $this->svc('damageRanking')->of($ace));

        $this->assertPage($this->web('GET', '/ranking'), 'ranking', ['Efficiency'], ['sort=damage']);
        $this->assertPage($this->web('GET', '/ranking?sort=damage'), 'damage sort is read as score', ['Efficiency'], ['Damage score', 'sort=damage']);
        $this->login($peace);
        $this->assertPage($this->web('GET', '/player/' . $ace), 'profile', ['Turns Used'], ['Damage Score', 'Ships destroyed']);

        $token = $this->token($peace);
        $list = $this->api('/api/v1/game/rankings?sort=damage', $token)['json']['data'];
        $this->assertFalse($list['damage_enabled']);
        $this->assertSame('score', $list['sort']);
        $this->assertNull($list['players'][0]['damage']);
        $this->assertNull($this->api('/api/v1/game/player/' . $ace, $token)['json']['data']['player']['damage']);
        $this->assertNull($this->api('/api/v1/game/status', $token)['json']['data']['damage']);
        // The counters keep counting while the ranking is hidden.
        $this->assertSame(3, $this->counters($ace)['ships']);
        $this->svc('damageRanking')->fightersDestroyed($ace, 5);
        $this->assertSame(125, $this->counters($ace)['fighters']);
    }

    public function testTheProfileShowsTheDamageScoreAndCounters(): void
    {
        [$ace, $peace] = $this->twoCaptains();
        $this->login($peace);
        $profile = $this->web('GET', '/player/' . $ace);
        $this->assertPage($profile, 'profile', ['Damage Score', 'Ships destroyed', 'Fighters destroyed', 'Planet damage', 'Planets taken']);
        $this->assertSame(1, preg_match('/Damage Score<\/th>\s*<td[^>]*>\s*565\s*<\/td>/', $profile['body']), 'the damage score is 565');
        $this->assertPage($this->web('GET', '/player/' . $peace), 'own profile', ['Damage Score']);
    }

    public function testTheApiCarriesTheDamageField(): void
    {
        [$ace, $peace] = $this->twoCaptains();
        $this->assertSame(401, $this->api('/api/v1/game/rankings')['status'], 'a token is needed');
        $this->assertSame(401, $this->api('/api/v1/game/player/' . $ace, 'bad-token')['status']);
        $token = $this->token($peace);
        $expected = ['ships_destroyed' => 3, 'fighters_destroyed' => 120, 'planet_damage' => 45, 'planets_taken' => 2, 'score' => 565];

        $r = $this->api('/api/v1/game/rankings?sort=damage', $token);
        $this->assertSame(200, $r['status']);
        $d = $r['json']['data'];
        $this->assertSame('damage', $d['sort']);
        $this->assertTrue($d['damage_enabled']);
        $this->assertSame(['Ace', 'Peace'], array_column($d['players'], 'character_name'));
        $this->assertSame([1, 2], array_column($d['players'], 'rank'));
        $this->assertSame($expected, $d['players'][0]['damage']);
        $this->assertSame(['ships_destroyed' => 0, 'fighters_destroyed' => 0, 'planet_damage' => 0, 'planets_taken' => 0, 'score' => 0], $d['players'][1]['damage']);

        $byScore = $this->api('/api/v1/game/rankings', $token)['json']['data'];
        $this->assertSame('score', $byScore['sort']);
        $this->assertSame(['Peace', 'Ace'], array_column($byScore['players'], 'character_name'));
        $this->assertSame($expected, $byScore['players'][1]['damage'], 'every entry carries its damage, whatever the sort');
        $this->assertSame(1, count($this->api('/api/v1/game/rankings?limit=1', $token)['json']['data']['players']));
        $this->assertSame('score', $this->api('/api/v1/game/rankings?sort=nonsense', $token)['json']['data']['sort']);

        $p = $this->api('/api/v1/game/player/' . $ace, $token)['json']['data']['player'];
        $this->assertSame('Ace', $p['character_name']);
        $this->assertSame($expected, $p['damage']);
        $this->assertSame(404, $this->api('/api/v1/game/player/99999', $token)['status']);
        $this->assertSame($expected, $this->api('/api/v1/game/status', $this->token($ace))['json']['data']['damage'], 'your own totals are in /game/status');
    }

    // ------------------------------------------------------------ the round, self-destruct, Ironman

    public function testANewUniverseClearsTheCountersButAWipeKeepsNothing(): void
    {
        $a = $this->makePlayer('Veteran');
        $this->setCounters($a, 4, 400, 40, 1);
        $r = $this->svc('universeGenerator')->reset('keep_players', 30, 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([0, 0, 0, 0], array_values($this->counters($a)), 'a new round starts every total over');
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT 1 AS x FROM ships WHERE ship_id = :id', ['id' => $a]), 'the ship itself stays');

        $this->setCounters($a, 4, 400, 40, 1);
        $this->assertTrue($this->svc('universeGenerator')->reset('wipe_all', 30, 5)['success']);
        $this->assertNull($this->db()->fetchOne("SELECT 1 AS x FROM ships WHERE character_name = 'Veteran'"), 'a wipe deletes the ship and its totals with it');
    }

    public function testSelfDestructKeepsTheCounters(): void
    {
        $id = $this->makePlayer('Kestrel', ['sector' => 9, 'ship_fighters' => 3000, 'credits' => 12, 'score' => 777]);
        $this->setCounters($id, 6, 250, 80, 2);
        $service = new SelfDestructService($this->db(), self::$config, $this->svc('shipModel'), $this->svc('bountyService'),
            $this->svc('planetIndependence'), $this->svc('componentDamage'), $this->svc('universeModifiers'));
        $r = $service->scuttle($id, 'Kestrel');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $start = $this->svc('shipModel')->startOverFields('balanced', self::$config['game']);
        $this->assertSame((int)$start['ship_fighters'], (int)$this->ship($id)['ship_fighters'], 'the ship really started over');
        $this->assertSame(['ships' => 6, 'fighters' => 250, 'planet_damage' => 80, 'taken' => 2], $this->counters($id), 'a record of what the captain did');
        $this->assertSame([], array_intersect(array_values(DamageRanking::COLUMNS), array_keys($this->svc('shipModel')->startOverFields('balanced', self::$config['game']))),
            'the start-over fields leave the counters alone');
    }

    public function testTheIronmanRestartKeepsTheCounters(): void
    {
        $id = $this->makePlayer('Phoenix', ['ship_destroyed' => true]);
        $this->setCounters($id, 2, 90, 10, 1);
        $this->db()->execute('UPDATE ships SET eliminated_at = now() - interval \'2 hours\', respawn_at = now() - interval \'1 hour\' WHERE ship_id = :id', ['id' => $id]);
        $r = $this->svc('ironmanService')->restart($id);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertFalse((bool)$this->ship($id)['ship_destroyed']);
        $this->assertSame(['ships' => 2, 'fighters' => 90, 'planet_damage' => 10, 'taken' => 1], $this->counters($id));
    }

    public function testAnEscapePodOrRebuildRestartKeepsTheCounters(): void
    {
        $id = $this->makePlayer('Survivor', ['ship_destroyed' => true, 'dev_escapepod' => true]);
        $this->setCounters($id, 1, 5, 6, 7);
        $r = $this->svc('shipModel')->restartAfterDestruction($this->ship($id), self::$config);
        $this->assertSame('pod', $r['outcome']);
        $this->assertSame(['ships' => 1, 'fighters' => 5, 'planet_damage' => 6, 'taken' => 7], $this->counters($id));
    }

    // ------------------------------------------------------------ the update is not applied yet

    public function testWithoutTheColumnsFightsStillWorkAndNothingIsCounted(): void
    {
        $this->dropColumns();
        $dr = $this->svc('damageRanking');
        $this->assertFalse($dr->available());
        $this->assertFalse($dr->enabled(), 'the ranking is hidden until the update is applied');
        $this->assertNull($dr->of(1));
        $dr->fightersDestroyed(1, 5);   // does nothing, and does not fail
        $dr->planetTaken(1);
        $dr->shipDestroyed(1, 2);
        $this->assertSame('', $dr->selectSql('s'));
        DamageRanking::clear($this->db());   // a reset on an old database

        $a = $this->makePlayer('Attacker', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6]);
        $r = $this->attack($a, $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('destroyed', $r['data']['outcome'], 'the fight itself is unchanged');
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $c = $this->makePlayer('Captor', $this->strong(['sector' => 6]));
        $this->assertTrue($this->attackPlanet($c, $this->planet($owner, 50))['data']['captured']);

        $rows = (new Ranking($this->db()))->getRankings('damage', 100, false, $dr);
        $this->assertTrue(count($rows) >= 1);
        $this->assertTrue(!array_key_exists('damage_score', $rows[0]), 'no damage columns before the update');
        $this->assertSame($this->db()->fetchAll('SELECT character_name FROM ships ORDER BY score DESC, character_name ASC')[0]['character_name'], $rows[0]['character_name'], 'destroyed ships are ranked too');
    }

    public function testWithoutTheColumnsThePagesAndTheApiHideTheRanking(): void
    {
        $root = dirname(__DIR__, 2);
        $this->dropColumns();
        // A server started now has not remembered the columns; the shared one has.
        $port = self::startServer($root, 'nocols');
        $saved = self::$port;
        self::$port = $port;
        try {
            $peace = $this->makePlayer('Peace', ['score' => 5000]);
            $this->makePlayer('Ace', ['score' => 100]);
            $this->assertPage($this->web('GET', '/ranking'), 'ranking', ['Efficiency'], ['sort=damage']);
            $this->assertPage($this->web('GET', '/ranking?sort=damage'), 'damage sort', ['Efficiency'], ['Damage score']);
            $this->login($peace);
            $this->assertPage($this->web('GET', '/player/' . $peace), 'profile', ['Turns Used'], ['Damage Score']);
            $token = $this->token($peace);
            $d = $this->api('/api/v1/game/rankings?sort=damage', $token)['json']['data'];
            $this->assertFalse($d['damage_enabled']);
            $this->assertNull($d['players'][0]['damage']);
            $this->assertNull($this->api('/api/v1/game/status', $token)['json']['data']['damage']);
        } finally {
            self::$port = $saved;
            HttpServers::stop($port);
        }
    }

    // ------------------------------------------------------------ the database update

    public function testTheMigrationIsRegisteredLast(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertSame('add_damage_ranking', Migrator::ORDER[array_search('add_ship_docked', Migrator::ORDER, true) - 1], 'it comes right before the newest update');
        $this->assertTrue(is_file($root . '/database/migrations/add_damage_ranking.sql'));
        $sql = (string)file_get_contents($root . '/database/migrations/add_damage_ranking.sql');
        foreach (DamageRanking::COLUMNS as $column) {
            $this->assertContains("ADD COLUMN IF NOT EXISTS $column", $sql, "$column is added safely");
        }
        $this->assertSame(['add_damage_ranking'], array_values(array_intersect(['add_damage_ranking'], array_keys((new Migrator($this->db()))->files()))));
        // Applying it again changes nothing and fails nowhere.
        $this->db()->getConnection()->exec($sql);
        $this->db()->getConnection()->exec($sql);
        $this->assertTrue((new DamageRanking($this->db(), self::$config))->available());
    }
}
