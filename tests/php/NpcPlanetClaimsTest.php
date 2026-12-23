<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Models\News;
use BNT\Services\GameRules;
use BNT\Services\GameSettings;
use BNT\Services\NewsFront;
use BNT\Services\NpcPlanetClaims;
use BNT\Services\NpcStartingPlanets;

/** Issue #218: NPC traders settle unowned planets and Xenobe raiders may take players' planets, up to a share cap. */
final class NpcPlanetClaimsTest extends DbTestCase
{
    private const KEYS = ['planet_claims_enabled', 'settle_chance_pct', 'settle_cooldown_hours', 'xenobe_raid_planets', 'planet_share_cap_pct'];

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $this->npcConfig(['settle_chance_pct' => 100, 'planet_share_cap_pct' => 50]);
    }

    public function tearDown(): void
    {
        $defaults = (require dirname(__DIR__, 2) . '/config/config.php')['npc'];
        foreach (self::KEYS as $key) {
            self::$config['npc'][$key] = $defaults[$key];
        }
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Change NPC settings and rebuild the services as the next request would. */
    private function npcConfig(array $values): void
    {
        self::$config['npc'] = $values + self::$config['npc'];
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function claims(): NpcPlanetClaims
    {
        return $this->svc('npcPlanetClaims');
    }

    private function planet(int $sector, ?int $owner = null, int $fighters = 0, string $name = ''): int
    {
        static $n = 0;
        $n++;
        return (int)self::$db->fetchOne(
            'INSERT INTO planets (planet_name, sector_id, owner, fighters) VALUES (:n, :s, :o, :f) RETURNING planet_id',
            ['n' => $name ?: "Rock $n", 's' => $sector, 'o' => $owner, 'f' => $fighters]
        )['planet_id'];
    }

    /** Unowned planets that only count towards the total, in sector 12. */
    private function fill(int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->planet(12);
        }
    }

    private function planetRow(int $id): array
    {
        return self::$db->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $id]);
    }

    private function tick(int $shipId): void
    {
        $profile = $this->svc('npcService')->profile($shipId);
        $profile['state'] = $profile['state'] ?: [];
        $this->svc('npcBrain')->tick($profile, ['deadline' => microtime(true) + 5, 'busy_sectors' => []]);
    }

    /** Put a ship back in a sector (a tick may have moved it on). */
    private function at(int $shipId, int $sector): void
    {
        self::$db->execute('UPDATE ships SET sector = :s WHERE ship_id = :id', ['s' => $sector, 'id' => $shipId]);
    }

    private function spawn(string $faction, int $sector): int
    {
        return (int)$this->svc('npcService')->spawn($faction, ['sector' => $sector])['ship_id'];
    }

    /** The faction's holder NPC, or null. */
    private function holder(string $faction): ?int
    {
        $row = self::$db->fetchOne("SELECT ship_id FROM npc_profiles WHERE faction = :f AND (state ->> 'planet_holder') = 'true'", ['f' => $faction]);
        return $row ? (int)$row['ship_id'] : null;
    }

    private function n(string $sql, array $p = []): int
    {
        return (int)self::$db->fetchOne($sql, $p)['c'];
    }

    // ------------------------------------------------------------------ the settings

    public function testTheSettingsAreInThePlanetsGroupWithTheirDefaultsAndRanges(): void
    {
        $defaults = require dirname(__DIR__, 2) . '/config/config.php';
        $expect = [
            'npc.planet_claims_enabled' => ['bool', null, null, true],
            'npc.settle_chance_pct' => ['int', 0, 100, 10],
            'npc.settle_cooldown_hours' => ['int', 0, 720, 12],
            'npc.xenobe_raid_planets' => ['bool', null, null, false],
            'npc.planet_share_cap_pct' => ['int', 0, 50, 15],
        ];
        foreach ($expect as $key => [$type, $min, $max, $default]) {
            $spec = GameSettings::specs()[$key] ?? null;
            $this->assertNotNull($spec, "$key is on Admin -> Settings");
            $this->assertSame([$type, 'Planets', $min, $max], [$spec['type'], $spec['group'], $spec['min'], $spec['max']], $key);
            $this->assertSame($default, GameSettings::get($defaults, $key), "$key default");
        }
        $this->assertSame(['ok' => true, 'value' => 20], GameSettings::validate('npc.planet_share_cap_pct', '20'));
        $this->assertFalse(GameSettings::validate('npc.planet_share_cap_pct', '51')['ok']);
        $this->assertFalse(GameSettings::validate('npc.planet_share_cap_pct', '-1')['ok']);
    }

    public function testASettingChangedOnTheAdminPageReachesTheClaims(): void
    {
        $this->assertTrue($this->claims()->enabled());
        GameSettings::set(self::$db, 'npc.planet_claims_enabled', false);
        GameSettings::set(self::$db, 'npc.planet_share_cap_pct', 7);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse($this->claims()->enabled());
        $this->assertSame(7, $this->claims()->capPct());
    }

    // ------------------------------------------------------------------ settling

    public function testGuildAndFreeCaptainTradersSettleAnUnownedPlanetForTheFactionHolder(): void
    {
        $this->fill(20);
        foreach (['guild', 'free'] as $faction) {
            $sector = $faction === 'guild' ? 6 : 7;
            $planet = $this->planet($sector, null, 0, "Haven $faction");
            $id = $this->spawn($faction, $sector);
            $before = (int)$this->ship($id)['turns'];
            $this->tick($id);

            $row = $this->planetRow($planet);
            $holder = $this->holder($faction);
            $this->assertNotNull($holder, "$faction has a holder now");
            $this->assertSame($holder, (int)$row['owner'], "the $faction planet belongs to the holder, not the trader");
            $this->assertTrue((int)$row['owner'] !== $id);
            $start = NpcStartingPlanets::PLANETS[$faction];
            $share = NpcPlanetClaims::SETTLED_SHARE;
            $this->assertSame(
                [(int)($start['colonists'] * $share), (int)($start['fighters'] * $share), (int)($start['torps'] * $share), (int)($start['credits'] * $share), false],
                [(int)$row['colonists'], (int)$row['fighters'], (int)$row['torps'], (int)$row['credits'], (bool)$row['base']],
                'a quarter of a starting planet, and no base'
            );
            $this->assertTrue((int)$row['fighters'] < $start['fighters']);
            $this->assertTrue((int)$this->ship($id)['turns'] <= $before - NpcPlanetClaims::SETTLE_TURNS, 'settling costs turns');
            $this->assertTrue(isset($this->svc('npcService')->profile($id)['state']['settle']['next_at']), 'the NPC rests before it settles again');
            $this->assertSame(1, $this->n("SELECT COUNT(*) AS c FROM ships WHERE ship_id = :h AND on_planet AND planet_id = :p", ['h' => $holder, 'p' => $planet]), 'the holder waits on its planet');
        }
    }

    public function testASettlerRestsBeforeItSettlesAgain(): void
    {
        $this->fill(20);
        $a = $this->planet(6);
        $b = $this->planet(6);
        $id = $this->spawn('guild', 6);
        $this->tick($id);
        $this->tick($id);
        $owned = $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL AND planet_id IN (:a, :b)', ['a' => $a, 'b' => $b]);
        $this->assertSame(1, $owned, 'one settlement, then the cooldown holds');
        // With no cooldown the second planet goes too.
        $this->npcConfig(['settle_cooldown_hours' => 0]);
        self::$db->execute("UPDATE npc_profiles SET state = state - 'settle' WHERE ship_id = :id", ['id' => $id]);
        $this->at($id, 6);
        $this->tick($id);
        $this->assertSame(2, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL AND planet_id IN (:a, :b)', ['a' => $a, 'b' => $b]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true' AND faction = 'guild'"), 'one holder for the faction');
    }

    public function testTheChanceDecidesAndZeroNeverSettles(): void
    {
        $this->fill(20);
        $this->npcConfig(['settle_chance_pct' => 0]);
        $planet = $this->planet(6);
        $id = $this->spawn('guild', 6);
        for ($i = 0; $i < 5; $i++) {
            $this->tick($id);
        }
        $this->assertNull($this->planetRow($planet)['owner']);
        $this->assertFalse($this->claims()->settleWanted('guild', []));
    }

    public function testNeverInFedSpaceOrSectorOneOrAStarbaseSector(): void
    {
        $this->fill(20);
        $fedPlanet = $this->planet(2, null, 0, 'Fed rock');   // sector 2 is FedSpace
        $id = $this->spawn('guild', 2);
        for ($i = 0; $i < 3; $i++) {
            $this->tick($id);
        }
        $this->assertNull($this->planetRow($fedPlanet)['owner'], 'FedSpace stays unclaimed');
        $this->assertNull($this->claims()->settle('guild', 2, [2]));
        $this->assertNull($this->claims()->settle('guild', 1, []), 'never sector 1');
        $star = $this->planet(7, null, 0, 'Star rock');
        $this->assertNull($this->claims()->settle('guild', 7, [7]), 'not in a starbase sector');
        $this->assertNull($this->planetRow($star)['owner']);
        $this->assertNotNull($this->claims()->settle('guild', 7, []), 'the same sector is fine when it is not off limits');
    }

    public function testThePoliceAndTheXenobeNeverSettle(): void
    {
        $this->fill(20);
        $planet = $this->planet(6);
        $police = $this->spawn('police', 6);
        $raider = $this->spawn('xenobe', 6);
        for ($i = 0; $i < 4; $i++) {
            $this->tick($police);
            $this->tick($raider);
        }
        $this->assertNull($this->planetRow($planet)['owner']);
        $this->assertFalse($this->claims()->settleWanted('police', []));
        $this->assertFalse($this->claims()->settleWanted('xenobe', []));
        $this->assertNull($this->claims()->settle('police', 6, []));
        $this->assertNull($this->holder('police'));
    }

    public function testOnlyUnownedNonDerelictPlanetsAreSettled(): void
    {
        $this->fill(20);
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $owned = $this->planet(6, $owner);
        $this->assertNull($this->claims()->settle('guild', 6, []), 'a player\'s planet is left alone');
        self::$db->execute('UPDATE planets SET owner = NULL, derelict = TRUE WHERE planet_id = :p', ['p' => $owned]);
        $this->assertNull($this->claims()->settle('guild', 6, []), 'a derelict planet is not settled');
        $this->assertNull($this->claims()->settle('guild', 8, []), 'no planet in the sector');
    }

    public function testThePlanetStaysWithTheHolderWhenTheSettlerDies(): void
    {
        $this->fill(20);
        $planet = $this->planet(6);
        $id = $this->spawn('free', 6);
        $this->tick($id);
        $holder = (int)$this->planetRow($planet)['owner'];
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame($holder, (int)$this->planetRow($planet)['owner']);
        $this->assertSame(1, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'retired') = 'true' AND (state ->> 'planet_holder') = 'true' AND ship_id = :h", ['h' => $holder]), 'the holder is retired, out of play');
    }

    public function testAnExistingHolderIsReused(): void
    {
        $this->fill(20);
        $first = $this->planet(6);
        $second = $this->planet(7);
        $this->assertNotNull($this->claims()->settle('guild', 6, []));
        $this->assertNotNull($this->claims()->settle('guild', 7, []));
        $this->assertSame((int)$this->planetRow($first)['owner'], (int)$this->planetRow($second)['owner']);
        $this->assertSame(1, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true'"));
    }

    // ------------------------------------------------------------------ the cap and the switch

    public function testTheShareCapStopsSettling(): void
    {
        $this->npcConfig(['planet_share_cap_pct' => 15]);
        $this->fill(17);                       // 21 planets once the four below exist: 15% is 3
        $sectors = [6, 7, 8, 9];
        foreach ($sectors as $s) {
            $this->planet($s);
        }
        $this->assertSame(21, $this->n('SELECT COUNT(*) AS c FROM planets'));
        $done = 0;
        foreach ($sectors as $s) {
            $done += $this->claims()->settle('guild', $s, []) === null ? 0 : 1;
        }
        $this->assertSame(3, $done, '15% of 21 planets is 3');
        $this->assertFalse($this->claims()->hasRoom('guild'));
        $this->assertTrue($this->claims()->hasRoom('free'), 'the cap is per faction');
    }

    public function testTheCapCountsTheFactionsOwnShipsToo(): void
    {
        $this->npcConfig(['planet_share_cap_pct' => 10]);
        $this->fill(18);
        $trader = $this->spawn('guild', 6);
        $this->planet(6, $trader);
        $this->planet(7);
        $this->assertSame(20, $this->n('SELECT COUNT(*) AS c FROM planets'));
        $this->assertTrue($this->claims()->hasRoom('guild'), '1 of 2 allowed');
        $this->planet(8, $trader);
        $this->assertFalse($this->claims()->hasRoom('guild'), 'two held by its own trader fill the cap');
        $this->assertNull($this->claims()->settle('guild', 7, []));
    }

    public function testACapOfZeroAndTheMasterSwitchStopEverything(): void
    {
        $this->fill(20);
        $planet = $this->planet(6);
        $id = $this->spawn('guild', 6);
        $this->npcConfig(['planet_share_cap_pct' => 0]);
        $this->tick($id);
        $this->assertNull($this->planetRow($planet)['owner'], 'cap 0: no claims');
        $this->npcConfig(['planet_share_cap_pct' => 50, 'planet_claims_enabled' => false]);
        $this->at($id, 6);
        $this->tick($id);
        $this->assertNull($this->planetRow($planet)['owner'], 'switched off');
        $this->assertFalse($this->claims()->settleWanted('guild', []));
        $this->npcConfig(['planet_claims_enabled' => true]);
        $this->at($id, 6);
        $this->tick($id);
        $this->assertNotNull($this->planetRow($planet)['owner'], 'back on');
    }

    // ------------------------------------------------------------------ the news line

    public function testASettlementGetsASystemNewsLineWithNoLocationOrDetails(): void
    {
        $this->fill(20);
        $this->planet(6, null, 0, 'Haven');
        $this->claims()->settle('guild', 6, []);
        $rows = self::$db->fetchAll("SELECT headline, newstext, source, news_type, status FROM news WHERE news_type = 'planet_settled'");
        $this->assertCount(1, $rows);
        $this->assertSame(['Planet settled', 'Guild Holdings settled Haven.', 'system', 'published'], [$rows[0]['headline'], $rows[0]['newstext'], $rows[0]['source'], $rows[0]['status']]);
        $news = new News(self::$db);
        $this->assertSame(['Planet settled'], array_column($news->recent(10, 'system'), 'headline'), 'a wire report');
        $this->assertSame(['Planet settled'], array_column($news->recent(10, null, 'events'), 'headline'), 'in the Events filter');
        $this->assertSame([], $news->recent(10, null, 'combat'));
        $this->assertSame('front', NewsFront::sectionOf('planet_settled'));
        $this->assertSame([], $news->recent(10, 'journalist'));
    }

    // ------------------------------------------------------------------ Xenobe raids

    /** A raider at sector 8, a player's planet there (the player sits in FedSpace, out of the raider's reach), and 20 other planets so the cap has room. */
    private function raidScene(int $planetFighters = 0): array
    {
        $this->fill(20);
        $player = $this->makePlayer('Colonel', ['sector' => 2]);
        $planet = $this->planet(8, $player, $planetFighters, 'Colonel Prime');
        $raider = $this->spawn('xenobe', 8);
        return [$player, $planet, $raider];
    }

    private function attacks(): int
    {
        return $this->n("SELECT COUNT(*) AS c FROM attack_logs WHERE attack_type = 'planet'");
    }

    public function testRaidsAreOffByDefault(): void
    {
        [$player, $planet, $raider] = $this->raidScene();
        $this->assertFalse($this->claims()->raidsAllowed('xenobe'));
        for ($i = 0; $i < 3; $i++) {
            $this->at($raider, 8);
            $this->tick($raider);
        }
        $this->assertSame(0, $this->attacks());
        $this->assertSame($player, (int)$this->planetRow($planet)['owner']);
    }

    public function testAllowedRaidersCaptureAPlayersPlanetThroughTheNormalAttackAndTheXenobeHolderKeepsIt(): void
    {
        $this->npcConfig(['xenobe_raid_planets' => true]);
        [$player, $planet, $raider] = $this->raidScene();
        $this->tick($raider);

        $this->assertSame(1, $this->attacks(), 'logged in attack_logs like a player capture');
        $log = self::$db->fetchOne("SELECT * FROM attack_logs WHERE attack_type = 'planet'");
        $this->assertSame([$raider, 'destroyed'], [(int)$log['attacker_id'], $log['result']]);
        $holder = $this->holder('xenobe');
        $this->assertNotNull($holder);
        $this->assertSame($holder, (int)$this->planetRow($planet)['owner'], 'the planet went to Xenobe Brood, not the raider');
        $this->assertTrue($holder !== $raider);
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner = :p', ['p' => $player]));

        (new News(self::$db))->publishCombatEvents();
        $news = self::$db->fetchAll("SELECT headline, newstext FROM news WHERE news_type = 'planet_capture'");
        $this->assertCount(1, $news, 'the automatic "Planet captured" news item');
        $this->assertSame('Planet captured', $news[0]['headline']);
        $this->assertContains('Colonel Prime', $news[0]['newstext']);

        // The raider then rests for its attack cooldown.
        $this->assertTrue(isset($this->svc('npcService')->profile($raider)['state']['raider']['cooldown_until']));
    }

    public function testARaiderWalksToAPlanetAndStrongPlanetsAreLeftAlone(): void
    {
        $this->npcConfig(['xenobe_raid_planets' => true]);
        $this->fill(20);
        $player = $this->makePlayer('Colonel', ['sector' => 2]);
        $strong = $this->planet(9, $player, 5000, 'Fortress');
        $raider = $this->spawn('xenobe', 9);
        $this->tick($raider);
        $this->assertSame(0, $this->attacks(), 'more fighters on the planet than the raider has');
        $this->assertSame($player, (int)$this->planetRow($strong)['owner']);

        $weak = $this->planet(6, $player, 0, 'Outpost');
        $this->at($raider, 9);
        $this->tick($raider);
        $this->assertSame(0, $this->attacks(), 'the hunt only started: it is on its way');
        $this->assertTrue((int)$this->ship($raider)['sector'] !== 9, 'it moved toward the weak planet');
        for ($i = 0; $i < 8 && !$this->attacks(); $i++) {
            self::$db->execute('UPDATE ships SET turns = 500 WHERE ship_id = :id', ['id' => $raider]);
            $this->tick($raider);
        }
        $this->assertSame(1, $this->attacks());
        $this->assertSame($this->holder('xenobe'), (int)$this->planetRow($weak)['owner']);
    }

    public function testRaidsStopAtTheCapAndWithTheMasterSwitch(): void
    {
        $this->npcConfig(['xenobe_raid_planets' => true, 'planet_share_cap_pct' => 0]);
        [, , $raider] = $this->raidScene();
        $this->assertFalse($this->claims()->raidsAllowed('xenobe'));
        $this->tick($raider);
        $this->assertSame(0, $this->attacks(), 'cap 0');
        $this->npcConfig(['planet_share_cap_pct' => 50, 'planet_claims_enabled' => false]);
        $this->at($raider, 8);
        $this->tick($raider);
        $this->assertSame(0, $this->attacks(), 'master switch off');
        $this->npcConfig(['planet_claims_enabled' => true]);
        $this->assertTrue($this->claims()->raidsAllowed('xenobe'));
        $this->assertFalse($this->claims()->raidsAllowed('guild'), 'only the Xenobe raid');
    }

    public function testRaidsStopOnceTheXenobeHoldTheirShare(): void
    {
        $this->npcConfig(['xenobe_raid_planets' => true, 'planet_share_cap_pct' => 10]);
        [, , $raider] = $this->raidScene();   // 21 planets: 10% is 2
        $this->planet(11, $raider);
        $this->assertTrue($this->claims()->hasRoom('xenobe'), '1 held of 2');
        $this->planet(11, $raider);
        $this->assertFalse($this->claims()->hasRoom('xenobe'));
        $this->tick($raider);
        $this->assertSame(0, $this->attacks());
    }

    public function testNoRaidsInAXenobeSwarmRoundAndSwarmRaidersHuntAsBefore(): void
    {
        $this->npcConfig(['xenobe_raid_planets' => true]);
        [$player, $planet, $raider] = $this->raidScene();
        GameRules::startRound(self::$db, 'xenobe_swarm', ['round_hours' => 336, 'hives' => 1, 'hive_fighters' => 1000, 'wave_minutes' => 60], 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse($this->claims()->raidsAllowed('xenobe'), 'a swarm round has its own raiders');
        $this->tick($raider);
        $this->assertSame(0, $this->attacks(), 'a Xenobe NPC that is not a swarm raider stays out');
        $this->at($raider, 8);

        // A swarm raider hunts, and the captured planet stays on the raider's ship, as before.
        self::$db->execute("UPDATE npc_profiles SET state = state || '{\"swarm\": true}'::jsonb WHERE ship_id = :id", ['id' => $raider]);
        $this->tick($raider);
        $this->assertSame(1, $this->attacks());
        $this->assertSame($raider, (int)$this->planetRow($planet)['owner'], 'swarm captures are not handed to the holder');
        $this->assertNull($this->holder('xenobe'));

        // Raids off or on makes no difference to it.
        $this->npcConfig(['xenobe_raid_planets' => false]);
        $this->at($raider, 8);
        $other = $this->planet(8, $player, 0, 'Second');
        self::$db->execute("UPDATE npc_profiles SET state = state - 'raider' WHERE ship_id = :id", ['id' => $raider]);
        $this->tick($raider);
        $this->assertSame($raider, (int)$this->planetRow($other)['owner']);
    }
}
