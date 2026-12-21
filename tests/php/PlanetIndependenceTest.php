<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Models\News;
use BNT\Models\Planet;
use BNT\Services\GameSettings;
use BNT\Services\Migrator;
use BNT\Services\NewsFront;
use BNT\Services\PlanetEditor;
use BNT\Services\PlanetIndependenceService;

/**
 * Issue #149: a planet nobody tends breaks away (14 days without a base, 30 with one), after two warnings. Tending is
 * anything the owner does with it. The planet turns independent: no owner, derelict, 75-100 percent of its defences.
 */
class PlanetIndependenceTest extends DbTestCase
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
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_indep_graph_' . self::$dbName . '.json',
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
        @unlink(sys_get_temp_dir() . '/bnt_indep_graph_' . self::$dbName . '.json');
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
        $this->restoreColumns();
    }

    // ------------------------------------------------------------ helpers

    /** The service with the roll always succeeding (tests of the daily roll bring their own). */
    private function service(array $settings = []): PlanetIndependenceService
    {
        $config = self::$config;
        $config['planet_independence'] = $settings + $config['planet_independence'];
        $service = new PlanetIndependenceService($this->db(), $config, $this->svc('pressService'));
        $service->setRoller(static fn(): bool => true);
        return $service;
    }

    /** A planet with known defences, last tended $daysAgo days ago (fractions allowed). */
    private function planet(?int $owner, float $daysAgo, array $over = []): int
    {
        $over += ['planet_name' => 'Colony', 'sector_id' => 7, 'owner' => $owner, 'fighters' => 1000, 'torps' => 100, 'colonists' => 500, 'base' => false];
        $cols = array_keys($over);
        $this->db()->execute('INSERT INTO planets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn($c) => ":$c", $cols)) . ')', $over);
        $id = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $this->tendedAgo($id, $daysAgo);
        return $id;
    }

    private function tendedAgo(int $planetId, float $days): void
    {
        $this->db()->execute("UPDATE planets SET last_tended_at = now() - make_interval(secs => :s) WHERE planet_id = :id", ['s' => (float)($days * 86400), 'id' => $planetId]);
    }

    private function row(int $planetId): array
    {
        return $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $planetId]);
    }

    private function independent(int $planetId): bool
    {
        $r = $this->row($planetId);
        return $r['owner'] === null && !empty($r['independent_since']) && !empty($r['derelict']);
    }

    /** True when the planet's clock has just restarted. */
    private function justTended(int $planetId): bool
    {
        $r = $this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM now() - last_tended_at) AS age, neglect_warned, neglect_rolled_at FROM planets WHERE planet_id = :id', ['id' => $planetId]);
        return (float)$r['age'] < 120 && (int)$r['neglect_warned'] === 0 && $r['neglect_rolled_at'] === null;
    }

    /** @return list<array> the owner's Courier messages, oldest first */
    private function mail(int $shipId): array
    {
        return $this->db()->fetchAll('SELECT subject, message FROM messages WHERE to_id = :id ORDER BY message_id', ['id' => $shipId]);
    }

    private function restoreColumns(): void
    {
        $sql = (string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_planet_independence.sql');
        $this->db()->getConnection()->exec($sql);
        Database::forgetColumns();
    }

    private function dropColumns(): void
    {
        $this->db()->execute('ALTER TABLE planets DROP COLUMN IF EXISTS last_tended_at, DROP COLUMN IF EXISTS neglect_warned, DROP COLUMN IF EXISTS neglect_rolled_at, DROP COLUMN IF EXISTS independent_since, DROP COLUMN IF EXISTS unrest_enabled');
        Database::forgetColumns();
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
        file_put_contents(self::$jar, '');   // a new session each time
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

    /** A planet that is 20 days old in tending, and the clock for it must restart after $action. */
    private function assertTends(string $label, callable $action, array $planet = []): void
    {
        $owner = $this->makePlayer("Owner $label", ['sector' => 7, 'turns' => 50]);
        $id = $this->planet($owner, 10, $planet + ['planet_name' => $label]);
        $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $id]);
        $this->assertFalse($this->justTended($id), "$label: not tended before");
        $action($owner, $id);
        $this->assertTrue($this->justTended($id), "$label: tending restarts the clock and forgets the warning");
    }

    // ------------------------------------------------------------ the rule

    public function testAPlanetWithoutABaseBreaksAwayAfterFourteenDaysAndOneWithABaseAfterThirty(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $young = $this->planet($o, 13.0, ['planet_name' => 'Young']);
        $old = $this->planet($o, 14.5, ['planet_name' => 'Old']);
        $basedYoung = $this->planet($o, 29.0, ['planet_name' => 'BasedYoung', 'base' => true]);
        $basedOld = $this->planet($o, 31.0, ['planet_name' => 'BasedOld', 'base' => true]);

        $r = $this->service()->process();
        $this->assertSame(2, $r['independent']);
        $this->assertTrue($this->independent($old), 'no base: gone after 14 days');
        $this->assertTrue($this->independent($basedOld), 'with a base: gone after 30 days');
        $this->assertFalse($this->independent($young));
        $this->assertFalse($this->independent($basedYoung));
        $this->assertSame($o, (int)$this->row($young)['owner']);
        $this->assertSame($o, (int)$this->row($basedYoung)['owner']);

        $g = $this->row($basedOld);
        $this->assertNull($g['owner']);
        $this->assertSame(0, (int)$g['corp']);
        $this->assertTrue((bool)$g['derelict'], 'derelict, so its fighters must be beaten first');
        $this->assertFalse((bool)$g['defeated']);
        $this->assertTrue((bool)$g['base'], 'the base stays');
        $this->assertNotNull($g['independent_since']);
        $this->assertSame(0, (int)$g['neglect_warned']);
    }

    public function testTheTaskStringSaysWhatItDid(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $this->planet($o, 20);
        $this->assertContains('broke away 1', $this->service()->tick());
        $this->assertContains('broke away 0', $this->service()->tick(), 'a planet breaks away once');
    }

    public function testTheDefencesAreKeptBetweenSeventyFiveAndOneHundredPercent(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $ids = [];
        for ($i = 0; $i < 25; $i++) {
            $ids[] = $this->planet($o, 15, ['planet_name' => "P$i", 'fighters' => 10000, 'torps' => 1000]);
        }
        $this->service()->process();
        $seen = [];
        foreach ($ids as $id) {
            $r = $this->row($id);
            $this->assertTrue((int)$r['fighters'] >= 7500 && (int)$r['fighters'] <= 10000, 'fighters ' . $r['fighters']);
            $this->assertTrue((int)$r['torps'] >= 750 && (int)$r['torps'] <= 1000, 'torps ' . $r['torps']);
            $this->assertTrue((int)$r['fighters'] === 10 * (int)$r['torps'], 'one share for both');
            $seen[(int)$r['fighters']] = true;
        }
        $this->assertTrue(count($seen) > 3, 'each planet gets its own share');
    }

    public function testTheOwnerGetsAMessageAndTheNewsReportsIt(): void
    {
        $o = $this->makePlayer('Captain Vex', ['sector' => 7]);
        $id = $this->planet($o, 16, ['planet_name' => 'Haven']);
        $this->service()->process();
        $this->assertTrue($this->independent($id));
        $mail = $this->mail($o);
        $this->assertCount(1, $mail, 'one message, no earlier warning was due');
        $this->assertContains('Haven has broken away', $mail[0]['subject']);
        $this->assertContains('sector 7', $mail[0]['message']);
        $this->assertContains('16 days', $mail[0]['message']);
        $this->assertContains('unrest', $mail[0]['message']);
        $news = $this->db()->fetchAll("SELECT headline, newstext FROM news WHERE news_type = 'planet_independence'");
        $this->assertCount(1, $news);
        $this->assertSame('Colony of Haven breaks away', $news[0]['headline']);
        $this->assertContains('Captain Vex', $news[0]['newstext']);
        $this->assertContains('independence', $news[0]['newstext']);
    }

    public function testTheNewsTypeHasAPlace(): void
    {
        $this->assertSame('front', NewsFront::sectionOf('planet_independence'));
        $o = $this->makePlayer('Captain Vex', ['sector' => 7]);
        $this->planet($o, 16, ['planet_name' => 'Haven']);
        $this->service()->process();
        $events = (new News($this->db()))->recent(10, null, 'events');
        $this->assertSame(['Colony of Haven breaks away'], array_column($events, 'headline'));
    }

    // ------------------------------------------------------------ warnings

    public function testWarningsComeFiveDaysAndOneDayBeforeEachOnce(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 8.0, ['planet_name' => 'Haven']);   // 6 days left
        $r = $this->service()->process();
        $this->assertSame([0, 0], [$r['warned'], $r['last_warned']], 'six days left: too early');
        $this->assertCount(0, $this->mail($o));

        $this->tendedAgo($id, 9.5);   // 4.5 days left
        $r = $this->service()->process();
        $this->assertSame([1, 0], [$r['warned'], $r['last_warned']]);
        $this->assertSame(1, (int)$this->row($id)['neglect_warned']);
        $first = $this->mail($o);
        $this->assertCount(1, $first);
        $this->assertContains('Unrest is growing on Haven', $first[0]['subject']);
        $this->assertContains('sector 7', $first[0]['message']);
        $this->assertContains('unrest is growing', $first[0]['message']);
        $this->assertContains('may declare independence', $first[0]['message']);
        $this->assertNotContains('will declare', $first[0]['message'], 'no promise of a date');
        $earliest = [date('Y-m-d', time() + (int)(4.5 * 86400)), date('Y-m-d', time() + (int)(4.5 * 86400) + 7200), date('Y-m-d', time() + (int)(4.5 * 86400) - 7200)];
        $this->assertTrue(str_contains($first[0]['message'], $earliest[0]) || str_contains($first[0]['message'], $earliest[1]) || str_contains($first[0]['message'], $earliest[2]), 'it names the earliest day');
        $this->assertContains('land on it', $first[0]['message']);
        $this->assertContains('Manage', $first[0]['message']);

        $this->service()->process();
        $this->assertCount(1, $this->mail($o), 'the first warning is sent once');

        $this->tendedAgo($id, 13.5);   // half a day left
        $r = $this->service()->process();
        $this->assertSame([0, 1], [$r['warned'], $r['last_warned']]);
        $this->assertSame(2, (int)$this->row($id)['neglect_warned']);
        $mail = $this->mail($o);
        $this->assertCount(2, $mail);
        $this->assertContains('Haven is restless', $mail[1]['subject']);
        $this->assertContains('may break away from you on any day', $mail[1]['message']);

        $this->service()->process();
        $this->assertCount(2, $this->mail($o), 'the last warning is sent once');

        $this->tendedAgo($id, 14.2);
        $this->service()->process();
        $this->assertTrue($this->independent($id));
        $this->assertCount(3, $this->mail($o), 'and a third message when it breaks away');
        $this->assertContains('has broken away', $this->mail($o)[2]['subject']);
    }

    public function testWithLittleTimeLeftOnlyTheLastWarningIsSent(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 13.5, ['planet_name' => 'Haven']);
        $r = $this->service()->process();
        $this->assertSame([0, 1], [$r['warned'], $r['last_warned']]);
        $this->assertCount(1, $this->mail($o));
        $this->assertSame(2, (int)$this->row($id)['neglect_warned']);
    }

    public function testTendingForgetsTheWarningsAndTheyCanComeAgain(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 13.5, ['planet_name' => 'Haven']);
        $this->service()->process();
        $this->assertSame(2, (int)$this->row($id)['neglect_warned']);
        PlanetIndependenceService::tend($this->db(), $id);
        $this->assertTrue($this->justTended($id));
        $this->service()->process();
        $this->assertFalse($this->independent($id));
        $this->assertCount(1, $this->mail($o), 'nothing new while it is tended');
        $this->tendedAgo($id, 13.5);
        $this->service()->process();
        $this->assertCount(2, $this->mail($o), 'a new neglect gets its warnings again');
    }

    public function testTheWarningWindowIsASetting(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 10.5, ['planet_name' => 'Haven']);   // 3.5 days left
        $r = $this->service(['warning_days' => 3])->process();
        $this->assertSame([0, 0], [$r['warned'], $r['last_warned']], 'outside a 3-day window');
        $this->tendedAgo($id, 11.5);   // 2.5 days left
        $r = $this->service(['warning_days' => 3])->process();
        $this->assertSame([1, 0], [$r['warned'], $r['last_warned']]);

        $id2 = $this->planet($o, 12.5, ['planet_name' => 'Rest']);   // 1.5 days left
        $r = $this->service(['warning_days' => 1])->process();
        $this->assertSame([0, 0], [$r['warned'], $r['last_warned']], 'a window of one day leaves only the last warning, one day before');
        $this->tendedAgo($id2, 13.2);
        $r = $this->service(['warning_days' => 1])->process();
        $this->assertSame([0, 1], [$r['warned'], $r['last_warned']]);
    }

    public function testTheDaysAreSettings(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $a = $this->planet($o, 8, ['planet_name' => 'A']);
        $b = $this->planet($o, 8, ['planet_name' => 'B', 'base' => true]);
        $this->service(['days_without_base' => 7, 'days_with_base' => 9])->process();
        $this->assertTrue($this->independent($a));
        $this->assertFalse($this->independent($b));
        $this->service(['days_without_base' => 7, 'days_with_base' => 8])->process();
        $this->assertTrue($this->independent($b));
    }

    public function testTheOffSwitchStopsEverything(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 40);
        $this->assertSame('planet independence disabled', $this->service(['enabled' => false])->tick());
        $this->assertSame($o, (int)$this->row($id)['owner']);
        $this->assertCount(0, $this->mail($o));
    }


    // ------------------------------------------------------------ the daily roll

    public function testNothingBreaksBeforeTheEarliestDayEvenWithARollThatAlwaysSucceeds(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $plain = $this->planet($o, 13.9, ['planet_name' => 'Plain']);
        $based = $this->planet($o, 29.9, ['planet_name' => 'Based', 'base' => true]);
        $calls = 0;
        $s = $this->service();
        $s->setRoller(function () use (&$calls): bool { $calls++; return true; });
        $r = $s->process();
        $this->assertSame([0, 0], [$r['rolled'], $r['independent']]);
        $this->assertSame(0, $calls, 'no roll before the earliest day');
        $this->assertSame($o, (int)$this->row($plain)['owner']);
        $this->assertSame($o, (int)$this->row($based)['owner']);
        $this->assertNull($this->row($plain)['neglect_rolled_at']);
    }

    public function testAPlanetRollsOncePerDayHoweverOftenTheTaskRuns(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 15, ['planet_name' => 'Haven']);
        $chances = [];
        $s = $this->service();
        $s->setRoller(function (int $chance) use (&$chances): bool { $chances[] = $chance; return false; });
        $this->assertSame(1, $s->process()['rolled'], 'the first task run after the earliest day rolls');
        $this->assertNotNull($this->row($id)['neglect_rolled_at']);
        $this->assertSame(0, $s->process()['rolled'], 'a second run in the same day does not');
        $this->assertSame(0, $s->process()['rolled']);
        $this->db()->execute("UPDATE planets SET neglect_rolled_at = now() - interval '23 hours' WHERE planet_id = :id", ['id' => $id]);
        $this->assertSame(0, $s->process()['rolled'], '23 hours is not a day');
        $this->db()->execute("UPDATE planets SET neglect_rolled_at = now() - interval '25 hours' WHERE planet_id = :id", ['id' => $id]);
        $this->assertSame(1, $s->process()['rolled'], 'the next day it rolls again');
        $this->assertSame([20, 20], $chances);
        $this->assertSame($o, (int)$this->row($id)['owner'], 'failed rolls keep the planet');
        $this->assertCount(0, $this->mail($o), 'no message for a roll, and no warning once past the earliest day');
    }

    public function testTheChanceIsASettingAndOneHundredPercentBreaksOnTheFirstDay(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 14.2, ['planet_name' => 'Haven']);
        $seen = [];
        $s = $this->service(['daily_chance_pct' => 35]);
        $s->setRoller(function (int $chance) use (&$seen): bool { $seen[] = $chance; return false; });
        $s->process();
        $this->assertSame([35], $seen, 'the roller is given the setting');
        $this->assertSame(20, $this->service()->dailyChance(), 'default');
        $this->assertSame(100, $this->service(['daily_chance_pct' => 500])->dailyChance(), 'kept within 1-100');
        $this->assertSame(1, $this->service(['daily_chance_pct' => 0])->dailyChance());

        $this->db()->execute('UPDATE planets SET neglect_rolled_at = NULL WHERE planet_id = :id', ['id' => $id]);
        $real = new PlanetIndependenceService($this->db(), ['planet_independence' => ['daily_chance_pct' => 100] + self::$config['planet_independence']], $this->svc('pressService'));
        $r = $real->process();
        $this->assertSame(1, $r['independent'], 'with the real dice, 100 percent always breaks');
        $this->assertTrue($this->independent($id));
    }

    public function testTheRealDiceAreRolledAtTheSettingsChance(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $ids[] = $this->planet($o, 20, ['planet_name' => "P$i"]);
        }
        $real = new PlanetIndependenceService($this->db(), self::$config, $this->svc('pressService'));   // the default 20 percent
        $r = $real->process();
        $this->assertSame(60, $r['rolled']);
        $this->assertTrue($r['independent'] > 0 && $r['independent'] < 60, 'some, not all, of 60 planets at 20 percent: ' . $r['independent']);
    }

    public function testTendingStartsTheRollsOverAndTheWarningsComeAgain(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20, ['planet_name' => 'Haven']);
        $s = $this->service();
        $s->setRoller(fn(): bool => false);
        $s->process();
        $this->assertNotNull($this->row($id)['neglect_rolled_at']);
        PlanetIndependenceService::tend($this->db(), $id);
        $this->assertNull($this->row($id)['neglect_rolled_at'], 'tending clears the roll state');
        $this->assertTrue($this->justTended($id));
        $this->assertSame(0, $s->process()['rolled'], 'just tended: nothing to roll for');
        $this->tendedAgo($id, 13.5);
        $r = $s->process();
        $this->assertSame([0, 1, 0], [$r['warned'], $r['last_warned'], $r['rolled']]);
        $this->tendedAgo($id, 14.5);
        $this->assertSame(1, $s->process()['rolled'], 'a new neglect rolls from its own earliest day');
    }

    public function testAParkedShipClearsTheRollState(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20, ['planet_name' => 'Home']);
        $this->db()->execute('UPDATE planets SET neglect_rolled_at = now() - interval \'2 hours\' WHERE planet_id = :id', ['id' => $id]);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :s', ['p' => $id, 's' => $o]);
        $this->service()->process();
        $this->assertTrue($this->justTended($id));
    }

    // ------------------------------------------------------------ who is spared

    public function testNpcPlanetsAndFactionCapitalsNeverBreakAway(): void
    {
        $npc = $this->makePlayer('Pirate', ['is_npc' => true, 'sector' => 9]);
        $player = $this->makePlayer('Baron', ['sector' => 7]);
        $npcPlanet = $this->planet($npc, 400, ['planet_name' => 'Pirate Den', 'base' => true]);
        $capital = $this->planet($player, 400, ['planet_name' => 'Capital', 'faction_side' => 'rebels', 'faction_role' => 'capital']);
        $relay = $this->planet($player, 400, ['planet_name' => 'Relay', 'faction_side' => 'rebels', 'faction_role' => 'relay']);
        $ordinary = $this->planet($player, 400, ['planet_name' => 'Ordinary']);
        $r = $this->service()->process();
        $this->assertSame(1, $r['independent']);
        $this->assertSame($npc, (int)$this->row($npcPlanet)['owner']);
        $this->assertSame($player, (int)$this->row($capital)['owner']);
        $this->assertSame($player, (int)$this->row($relay)['owner']);
        $this->assertTrue($this->independent($ordinary));
        $this->assertCount(0, $this->mail($npc), 'no warnings for NPCs');
    }

    private function unrest(int $planetId, bool $on): void
    {
        $this->db()->execute('UPDATE planets SET unrest_enabled = ' . ($on ? 'TRUE' : 'FALSE') . ' WHERE planet_id = :id', ['id' => $planetId]);
    }

    public function testAPlanetWithUnrestSwitchedOffNeverWarnsRollsOrBreaksAway(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $this->assertSame(true, (bool)$this->row($this->planet($o, 1))['unrest_enabled'], 'enabled by default');
        $calm = $this->planet($o, 400, ['planet_name' => 'Calm']);
        $calmBased = $this->planet($o, 400, ['planet_name' => 'Calm Base', 'base' => true]);
        $warnTime = $this->planet($o, 13, ['planet_name' => 'Nearly']);
        $this->unrest($calm, false);
        $this->unrest($calmBased, false);
        $this->unrest($warnTime, false);
        $rolls = 0;
        $s = $this->service();
        $s->setRoller(function () use (&$rolls): bool { $rolls++; return true; });
        for ($i = 0; $i < 3; $i++) {
            $r = $s->process();
            $this->assertSame([0, 0, 0, 0], [$r['warned'], $r['last_warned'], $r['rolled'], $r['independent']]);
        }
        $this->assertSame(0, $rolls, 'a planet with unrest off never rolls');
        foreach ([$calm, $calmBased, $warnTime] as $id) {
            $row = $this->row($id);
            $this->assertSame([$o, 0, null], [(int)$row['owner'], (int)$row['neglect_warned'], $row['neglect_rolled_at']]);
            $this->assertNull($row['independent_since']);
        }
        $this->assertCount(0, $this->mail($o), 'no warnings');
        // Switched on again in the admin editor, a planet is tended: its clock starts fresh, so nothing rolls or warns now.
        $editor = new PlanetEditor($this->db(), self::$config);
        foreach ([$calm, $warnTime] as $id) {
            $r = $editor->apply($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1']);
            $this->assertSame(['unrest_enabled'], array_keys($r['changed']));
            $this->assertTrue($this->justTended($id), 'switching unrest on tends the planet');
        }
        $rolls = 0;
        $s->setRoller(function () use (&$rolls): bool { $rolls++; return true; });
        $r = $s->process();
        $this->assertSame([0, 0, 0, 0], [$r['warned'], $r['last_warned'], $r['rolled'], $r['independent']]);
        $this->assertSame(0, $rolls);
        $this->assertSame($o, (int)$this->row($calm)['owner']);
        $this->assertSame($o, (int)$this->row($calmBased)['owner'], 'the planet still switched off stays');
        $this->assertCount(0, $this->mail($o));
        // Neglected again past the new threshold, the planet breaks away as usual; switched-off ones still do not.
        $this->tendedAgo($calm, 20);
        $this->tendedAgo($warnTime, 13);
        $r = $this->service()->process();
        $this->assertSame([0, 1, 1], [$r['warned'], $r['last_warned'], $r['independent']]);
        $this->assertTrue($this->independent($calm));
        $this->assertSame(2, (int)$this->row($warnTime)['neglect_warned'], 'the planet with a day left gets its last warning');
        $this->assertSame($o, (int)$this->row($calmBased)['owner']);
    }

    public function testTheUnrestBlockerNamesWhyAPlanetCannotGrowRestless(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 1);
        $s = $this->service();
        $this->assertNull($s->unrestBlocker($id));
        $this->assertSame([14, 30], [$s->markDays(false), $s->markDays(true)]);
        $this->assertContains('whole game', (string)$this->service(['enabled' => false])->unrestBlocker($id));
        $this->assertContains('this planet', (string)$s->unrestBlocker($id, false));
        $this->assertFalse($s->isPastMark($id));
        $this->tendedAgo($id, 14.01);
        $this->assertTrue($s->isPastMark($id));
        $based = $this->planet($o, 20, ['base' => true]);
        $this->assertFalse($s->isPastMark($based), '20 days is not yet the mark with a base');
        $this->dropColumns();
        $this->assertContains('not applied', (string)$s->unrestBlocker($id));
    }

    public function testAMissingUnrestColumnCountsAsEnabled(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20);
        $this->db()->execute('ALTER TABLE planets DROP COLUMN unrest_enabled');
        Database::forgetColumns();
        $this->assertTrue($this->service()->available(), 'the other columns are enough');
        $r = $this->service()->process();
        $this->assertSame(1, $r['independent']);
        $this->assertTrue($this->independent($id));
    }

    public function testTheManagePageHidesTheNoteWhenUnrestIsOff(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 1);
        $this->login($o);
        $this->assertContains('may declare independence', $this->web('GET', "/planet/manage/$id")['body']);
        $this->unrest($id, false);
        $r = $this->web('GET', "/planet/manage/$id");
        $this->assertSame(200, $r['status']);
        $this->assertFalse(str_contains($r['body'], 'may declare independence'), 'no note when unrest is off');
        $this->unrest($id, true);
        $this->assertContains('may declare independence', $this->web('GET', "/planet/manage/$id")['body']);
    }

    public function testNewbieProtectionDoesNotSpareAPlanet(): void
    {
        $o = $this->makePlayer('Rookie', ['sector' => 7, 'protection_state' => 'protected']);
        $id = $this->planet($o, 20);
        $this->service()->process();
        $this->assertTrue($this->independent($id));
    }

    public function testAShipParkedOnThePlanetKeepsItTended(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 40, ['planet_name' => 'Home']);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :s', ['p' => $id, 's' => $o]);
        $this->service()->process();
        $this->assertFalse($this->independent($id));
        $this->assertTrue($this->justTended($id));
        // An owner ship that sits on another planet does not help this one.
        $other = $this->planet($o, 40, ['planet_name' => 'Away']);
        $this->service()->process();
        $this->assertTrue($this->independent($other));
        $this->assertFalse($this->independent($id));
        // After leaving, the clock runs from the last time it was parked.
        $this->db()->execute('UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :s', ['s' => $o]);
        $this->service()->process();
        $this->assertFalse($this->independent($id));
    }

    // ------------------------------------------------------------ tending actions

    public function testLandingOnYourOwnPlanetTendsItOnTheWebAndInTheApi(): void
    {
        $this->assertTends('WebLand', function (int $owner, int $id): void {
            $this->login($owner);
            $r = $this->web('POST', "/land/$id");
            $this->assertSame("/planet/$id", $r['location']);
        });
        $this->assertTends('ApiLand', function (int $owner, int $id): void {
            $tok = $this->svc('apiAuth')->generateToken($owner, 'test')['token'];
            $this->assertSame(200, $this->api('POST', "/api/v1/game/land/$id", $tok)['status']);
        });
    }

    public function testOpeningTheManagePageTendsIt(): void
    {
        $this->assertTends('Managed', function (int $owner, int $id): void {
            $this->login($owner);
            $r = $this->web('GET', "/planet/manage/$id");
            $this->assertSame(200, $r['status']);
            $this->assertContains('may declare independence', $r['body']);
        });
        // Someone else's request for the page changes nothing.
        $o = $this->makePlayer('Owner', ['sector' => 7]);
        $id = $this->planet($o, 10);
        $this->login($this->makePlayer('Snoop', ['sector' => 7]));
        $this->web('GET', "/planet/manage/$id");
        $this->assertFalse($this->justTended($id));
    }

    public function testMovingCargoAndChangingProductionTendIt(): void
    {
        $this->assertTends('Cargo', function (int $owner, int $id): void {
            $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p, ship_ore = 50 WHERE ship_id = :s', ['p' => $id, 's' => $owner]);
            $this->login($owner);
            $this->web('POST', "/planet/transfer/$id", ['csrf_token' => $this->csrf("/planet/manage/$id"), 'resource_type' => 'ore', 'amount' => '10', 'direction' => 'to_planet']);
            $this->tendedAgo($id, 10);   // the manage page above already tended it; measure the transfer on its own
            $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $id]);
            $this->assertFalse($this->justTended($id));
            $r = $this->web('POST', "/planet/transfer/$id", ['csrf_token' => $this->csrf("/planet/manage/$id"), 'resource_type' => 'ore', 'amount' => '10', 'direction' => 'to_planet']);
            $this->assertSame("/planet/manage/$id", $r['location']);
            $this->tendedAgo($id, 10);
            $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $id]);
            $this->assertFalse($this->justTended($id));
            // The service itself (also behind the API).
            $res = $this->svc('planetTransferService')->transfer($this->ship($owner), $id, 'ore', 5, 'to_planet');
            $this->assertTrue($res['success'], $res['error'] ?? '');
        });
        $this->assertTends('Production', function (int $owner, int $id): void {
            $this->login($owner);
            $token = $this->csrf("/planet/manage/$id");
            $this->tendedAgo($id, 10);
            $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $id]);
            $r = $this->web('POST', "/planet/production/$id", ['csrf_token' => $token, 'prod_ore' => '30', 'prod_organics' => '20', 'prod_goods' => '20',
                'prod_energy' => '10', 'prod_fighters' => '10', 'prod_torp' => '10']);
            $this->assertSame("/planet/manage/$id", $r['location']);
        });
    }

    public function testFailedTransfersDoNotTend(): void
    {
        $o = $this->makePlayer('Owner', ['sector' => 7, 'ship_ore' => 0]);
        $id = $this->planet($o, 10);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :s', ['p' => $id, 's' => $o]);
        $r = $this->svc('planetTransferService')->transfer($this->ship($o), $id, 'ore', 5, 'to_planet');
        $this->assertFalse($r['success']);
        $this->assertFalse($this->justTended($id));
    }

    public function testMovingCreditsBetweenPlanetsTendsBoth(): void
    {
        $o = $this->makePlayer('Banker', ['sector' => 7, 'turns' => 100]);
        $a = $this->planet($o, 10, ['planet_name' => 'A', 'base' => true, 'credits' => 100000]);
        $b = $this->planet($o, 10, ['planet_name' => 'B', 'base' => true, 'credits' => 0]);
        $c = $this->planet($o, 10, ['planet_name' => 'C', 'base' => true, 'credits' => 50000]);
        $r = $this->svc('planetCreditTransfer')->move($o, $a, $b, 1000);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($this->justTended($a));
        $this->assertTrue($this->justTended($b));
        $this->assertFalse($this->justTended($c));
        $r = $this->svc('planetCreditTransfer')->sweep($o, $b);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($this->justTended($c), 'a planet swept into another is tended too');
    }

    public function testSharingAndBuildingABaseTendIt(): void
    {
        $this->assertTends('Shared', function (int $owner, int $id): void {
            $team = (int)$this->db()->fetchOne("INSERT INTO teams (team_name, creator) VALUES ('Crew', :c) RETURNING id", ['c' => $owner])['id'];
            $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = :s', ['t' => $team, 's' => $owner]);
            $r = $this->svc('planetModel')->setShared($id, $owner, true);
            $this->assertTrue($r['success'], $r['error'] ?? '');
        });
        $this->assertTends('Built', function (int $owner, int $id): void {
            $this->login($owner);
            $token = $this->csrf("/planet/manage/$id");
            $this->tendedAgo($id, 10);
            $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $id]);
            $r = $this->web('POST', "/planet/base/$id", ['csrf_token' => $token]);
            $this->assertSame("/planet/manage/$id", $r['location']);
        }, ['credits' => 50_000_000, 'ore' => 50000, 'organics' => 50000, 'goods' => 50000]);
    }

    public function testATradeRunFromYourOwnPlanetTendsIt(): void
    {
        $id = $this->makePlayer('Trader', ['sector' => 8, 'turns' => 200, 'credits' => 1_000_000, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0]);
        $planetId = $this->planet($id, 10, ['planet_name' => 'Depot', 'sector_id' => 8, 'ore' => 50, 'organics' => 20, 'energy' => 10, 'goods' => 30]);
        $this->db()->execute('UPDATE planets SET neglect_warned = 1 WHERE planet_id = :id', ['id' => $planetId]);
        $routes = $this->svc('tradeRouteService');
        $routeId = $routes->create($this->ship($id), 0, 5, '', $planetId)['route_id'];
        $this->assertFalse($this->justTended($planetId));
        $r = $routes->run($id, $routeId, 1);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($this->justTended($planetId), 'loading at your own planet tends it');
    }

    public function testClaimingAPlanetTendsItAndEndsIndependence(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20, ['planet_name' => 'Haven']);
        $this->service()->process();
        $this->assertTrue($this->independent($id));

        // By capture
        $raider = $this->makePlayer('Raider', ['sector' => 7]);
        $this->svc('planetModel')->capture($id, $raider);
        $r = $this->row($id);
        $this->assertSame($raider, (int)$r['owner']);
        $this->assertFalse((bool)$r['derelict']);
        $this->assertNull($r['independent_since']);
        $this->assertTrue($this->justTended($id));

        // By colonising once the fighters are gone
        $this->service()->process();
        $this->tendedAgo($id, 20);
        $this->service()->process();
        $this->assertTrue($this->independent($id), 'it can break away again');
        $this->db()->execute('UPDATE planets SET fighters = 0 WHERE planet_id = :id', ['id' => $id]);
        $settler = $this->makePlayer('Settler', ['sector' => 7, 'ship_colonists' => 500]);
        $this->login($settler);
        $this->web('POST', "/planet/colonize/$id", ['csrf_token' => $this->csrf("/planet/$id")]);
        $r = $this->row($id);
        $this->assertSame($settler, (int)$r['owner']);
        $this->assertNull($r['independent_since']);
        $this->assertFalse((bool)$r['derelict']);
        $this->assertTrue($this->justTended($id));

        // By the admin changing the owner
        $this->tendedAgo($id, 20);
        $this->service()->process();
        $this->assertTrue($this->independent($id));
        $res = (new PlanetEditor($this->db(), self::$config))->apply($id, ['owner' => (string)$o]);
        $this->assertTrue($res['success'], implode(' ', $res['errors']));
        $r = $this->row($id);
        $this->assertSame($o, (int)$r['owner']);
        $this->assertNull($r['independent_since']);
        $this->assertTrue($this->justTended($id));
    }

    // ------------------------------------------------------------ the pages

    public function testIndependentPlanetsAreLabelledAsSuch(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $indep = $this->planet($o, 20, ['planet_name' => 'Breakaway']);
        $this->service()->process();
        $ironman = $this->planet(null, 0, ['planet_name' => 'Wreckage', 'derelict' => true]);
        $viewer = $this->makePlayer('Viewer', ['sector' => 7]);
        $this->login($viewer);
        $page = $this->web('GET', "/planet/$indep");
        $this->assertSame(200, $page['status']);
        $this->assertContains('Independent: it broke away from its owner; defeat its fighters to claim it', $page['body']);
        $this->assertNotContains('knocked out of the game', $page['body']);
        $page = $this->web('GET', "/planet/$ironman");
        $this->assertContains('Derelict: its owner was knocked out of the game', $page['body']);
        $this->assertNotContains('Independent: it broke away', $page['body']);
        $main = $this->web('GET', '/main');
        $this->assertContains('Independent', $main['body']);
        $this->assertContains('Derelict', $main['body']);
        // Landing is refused while the fighters stand.
        $r = $this->web('POST', "/land/$indep");
        $this->assertSame('/main', $r['location']);
        $this->assertSame(0, (int)$this->ship($viewer)['on_planet']);
    }

    public function testTheAdminEditorShowsWhenItBrokeAway(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20);
        $editor = new PlanetEditor($this->db(), self::$config);
        $this->assertFalse(isset($editor->readOnly($this->row($id))['Independent since']));
        $this->service()->process();
        $this->assertTrue(isset($editor->readOnly($this->row($id))['Independent since']));
    }

    // ------------------------------------------------------------ settings, task and migration

    public function testTheSettingsAreOnTheAdminPage(): void
    {
        $specs = GameSettings::specs();
        $this->assertSame('bool', $specs['planet_independence.enabled']['type']);
        foreach (['planet_independence.days_without_base' => [1, 365, 14], 'planet_independence.days_with_base' => [1, 365, 30], 'planet_independence.warning_days' => [1, 30, 5], 'planet_independence.daily_chance_pct' => [1, 100, 20]] as $key => [$min, $max, $default]) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame([$min, $max], [$specs[$key]['min'], $specs[$key]['max']], $key);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default");
        }
        $this->assertTrue(GameSettings::get(self::$config, 'planet_independence.enabled'));
        $this->assertSame('Planets', $specs['planet_independence.enabled']['group']);
    }

    public function testTheTaskIsScheduledHourlyAndRunsCleanly(): void
    {
        $migration = (string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/add_planet_independence.sql');
        $this->assertContains("('planet_independence', 60,", $migration);
        $this->assertTrue(in_array('add_planet_independence', Migrator::ORDER, true));
        $this->assertContains('planets.independent_since', (string)file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql'), 'a fresh install gets it from schema.sql');
        $scheduler = GameSchedule::build($this->db(), self::$config, self::$svc);
        $tasks = $scheduler->getStatus();
        $this->assertSame('60 minutes', $tasks['planet_independence']['interval'] ?? null);
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $id = $this->planet($o, 20);
        $this->svc('planetIndependence')->setRoller(static fn(): bool => true);
        $r = $scheduler->forceRun('planet_independence');
        $this->svc('planetIndependence')->setRoller(null);
        $this->assertSame('success', $r['status'], $r['error'] ?? '');
        $this->assertTrue($this->independent($id));
    }

    public function testNothingBreaksWhenTheDatabaseUpdateIsNotApplied(): void
    {
        $o = $this->makePlayer('Baron', ['sector' => 7]);
        $this->dropColumns();
        $this->assertFalse($this->service()->available());
        $this->assertContains('not applied', $this->service()->tick());
        PlanetIndependenceService::tend($this->db(), 1, 2, 3);   // a no-op, no error
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Old', 7, :o)", ['o' => $o]);
        $id = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $this->svc('planetModel')->tend($id);
        $this->svc('planetModel')->capture($id, $o);
        $scheduler = GameSchedule::build($this->db(), self::$config, self::$svc);
        $r = $scheduler->forceRun('planet_independence');
        $this->assertSame('success', $r['status'], $r['error'] ?? '');
        // The pages and the editor still work.
        $this->login($o);
        $this->assertSame(200, $this->web('GET', "/planet/manage/$id")['status']);
        $r = $this->web('POST', "/land/$id");
        $this->assertSame("/planet/$id", $r['location']);
        $this->assertSame(200, $this->web('GET', "/planet/$id")['status']);
        $this->assertSame([], array_filter(array_keys((new PlanetEditor($this->db(), self::$config))->readOnly($this->row($id))), static fn($k) => $k === 'Independent since'));
        $this->restoreColumns();
        $this->assertTrue($this->service()->available());
    }
}
