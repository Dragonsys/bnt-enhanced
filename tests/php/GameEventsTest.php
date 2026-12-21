<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\SchedulerTasks;
use BNT\Services\EventService;

/** Random local events and server-wide events (EventService) and the systems they change. */
class GameEventsTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$config['events'] = ['enabled' => true, 'random_chance_pct' => 25, 'global_chance_pct' => 4, 'global_hours' => [12, 48], 'random' => [], 'global' => []];
        $this->rewire();
    }

    private function rewire(): void
    {
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function ev(): EventService
    {
        return $this->svc('eventService');
    }

    private function planet(int $owner, array $over = []): int
    {
        $over += ['colonists' => 50000, 'energy' => 10000, 'sector_id' => 6];
        return (int)$this->db()->fetchOne(
            'INSERT INTO planets (planet_name, sector_id, owner, colonists, energy) VALUES (:n, :s, :o, :c, :e) RETURNING planet_id',
            ['n' => 'Hope', 's' => $over['sector_id'], 'o' => $owner, 'c' => $over['colonists'], 'e' => $over['energy']]
        )['planet_id'];
    }

    private function news(): array
    {
        return $this->db()->fetchAll("SELECT headline, newstext FROM news WHERE news_type = 'event' ORDER BY news_id");
    }

    public function testSpacePlagueKillsColonistsAndIsReported(): void
    {
        $owner = $this->makePlayer('Owner');
        $p = $this->planet($owner, ['colonists' => 100000]);
        $r = $this->ev()->triggerRandom('space_plague');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $pct = $r['event']['effects']['pct'];
        $this->assertTrue($pct >= 10 && $pct <= 25, "pct $pct");
        $left = (int)$this->db()->fetchOne('SELECT colonists FROM planets WHERE planet_id = :id', ['id' => $p])['colonists'];
        $this->assertSame(100000 - (int)floor(100000 * $pct / 100), $left);
        $this->assertSame($p, $r['event']['planet_id']);
        $this->assertSame($owner, $r['event']['ship_id']);
        $this->assertSame('local', $r['event']['scope']);
        $news = $this->news();
        $this->assertCount(1, $news);
        $this->assertContains('Space plague strikes Hope', $news[0]['headline']);
    }

    public function testPlasmaStormColonistBoomAndNoTargets(): void
    {
        $owner = $this->makePlayer('Owner');
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('plasma_storm')['code']);
        $this->assertSame('port_windfall', $this->ev()->triggerRandom(null)['event']['kind'], 'only ports to hit');
        $this->db()->execute("UPDATE universe SET port_type = 'none' WHERE port_type <> 'special'");
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom(null)['code'], 'an empty galaxy has nothing to hit');
        $this->assertSame('INVALID_EVENT', $this->ev()->triggerRandom('dragons')['code']);
        $p = $this->planet($owner, ['energy' => 10000, 'colonists' => 20000]);
        $r = $this->ev()->triggerRandom('plasma_storm');
        $this->assertTrue($r['success']);
        $energy = (int)$this->db()->fetchOne('SELECT energy FROM planets WHERE planet_id = :id', ['id' => $p])['energy'];
        $this->assertSame(10000 - (int)floor(10000 * $r['event']['effects']['pct'] / 100), $energy);
        $r = $this->ev()->triggerRandom('colonist_boom');
        $this->assertTrue($r['success']);
        $this->assertSame(20000 + $r['event']['effects']['change'], (int)$this->db()->fetchOne('SELECT colonists FROM planets WHERE planet_id = :id', ['id' => $p])['colonists']);
        $this->assertTrue($r['event']['effects']['change'] >= 1000);
    }

    public function testHarmfulEventsSpareProtectedPlayers(): void
    {
        $rookie = $this->makePlayer('Rookie', ['protection_state' => 'protected']);
        $this->planet($rookie, ['colonists' => 100000, 'energy' => 50000]);
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('space_plague')['code']);
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('plasma_storm')['code']);
        $this->assertTrue($this->ev()->triggerRandom('colonist_boom')['success'], 'good news is for everyone');
    }

    public function testMeteorSwarmDestroysPartOfTheDefences(): void
    {
        $a = $this->makePlayer('A');
        $b = $this->makePlayer('B');
        $this->db()->execute("INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:a, 7, 'F', 1000), (:b, 7, 'M', 1)", ['a' => $a, 'b' => $b]);
        $r = $this->ev()->triggerRandom('meteor_swarm');
        $this->assertTrue($r['success']);
        $pct = $r['event']['effects']['pct'];
        $this->assertSame(7, $r['event']['sector_id']);
        $this->assertSame((int)ceil(1000 * $pct / 100), $r['event']['effects']['fighters_lost']);
        $this->assertSame(1000 - (int)ceil(1000 * $pct / 100), (int)$this->db()->fetchOne("SELECT quantity FROM sector_defence WHERE defence_type = 'F'")['quantity']);
        $this->assertNull($this->db()->fetchOne("SELECT 1 AS x FROM sector_defence WHERE defence_type = 'M'"), 'an empty minefield is removed');
    }

    public function testPortWindfallFillsTheProduct(): void
    {
        $this->db()->execute("UPDATE universe SET port_type = 'none' WHERE port_type <> 'ore' AND sector_id > 1");
        $this->db()->execute("UPDATE universe SET port_ore = 10 WHERE port_type = 'ore'");
        $r = $this->ev()->triggerRandom('port_windfall');
        $this->assertTrue($r['success']);
        $c = $r['event']['effects']['commodity'];
        $stock = (int)$this->db()->fetchOne("SELECT port_$c AS s FROM universe WHERE sector_id = :s", ['s' => $r['event']['sector_id']])['s'];
        $this->assertSame('ore', $c);
        $this->assertSame(10, $r['event']['effects']['before']);
        $this->assertSame((int)self::$config['trading']['ore']['limit'], $stock);
    }

    public function testWeightZeroTurnsAKindOff(): void
    {
        $owner = $this->makePlayer('Owner');
        $this->planet($owner);
        self::$config['events']['random'] = ['space_plague' => ['weight' => 0], 'plasma_storm' => ['weight' => 0], 'colonist_boom' => ['weight' => 0],
            'meteor_swarm' => ['weight' => 0], 'port_windfall' => ['weight' => 0]];
        $this->rewire();
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom(null)['code']);
        self::$config['events']['random']['colonist_boom'] = ['weight' => 1];
        $this->rewire();
        $this->assertSame('colonist_boom', $this->ev()->triggerRandom(null)['event']['kind']);
    }

    public function testOneServerWideEventAtATimeWithNewsAtStartAndEnd(): void
    {
        $r = $this->ev()->startGlobal('trade_boom', 24, 'admin');
        $this->assertTrue($r['success']);
        $this->assertSame('global', $r['event']['scope']);
        $this->assertSame(['sell_bonus_pct' => 20], $r['event']['effects']);
        $this->assertContains('20% more', $r['event']['description']);
        $this->assertSame('admin', $r['event']['created_by']);
        $this->assertSame('EVENT_RUNNING', $this->ev()->startGlobal('turn_surge', 5)['code']);
        $this->assertSame('trade_boom', $this->ev()->active()['kind']);
        $this->assertSame(20.0, $this->ev()->modifier('sell_bonus_pct', 0.0));
        $this->assertSame(1.0, $this->ev()->modifier('turn_multiplier', 1.0));

        $this->assertTrue($this->ev()->endGlobal());
        $this->assertNull($this->ev()->active());
        $this->assertFalse($this->ev()->endGlobal(), 'nothing left to end');
        $this->assertSame(['Trade boom across the galaxy', 'Trade boom is over'], array_column($this->news(), 'headline'));
        $this->assertSame('INVALID_DURATION', $this->ev()->startGlobal('turn_surge', 999)['code']);
        $this->assertSame('INVALID_EVENT', $this->ev()->startGlobal('dragons')['code']);
        $r = $this->ev()->startGlobal(null);
        $this->assertTrue($r['success']);
        $hours = (strtotime($r['event']['ends_at']) - strtotime($r['event']['starts_at'])) / 3600;
        $this->assertTrue($hours >= 12 && $hours <= 48, "hours $hours");
    }

    public function testTheTickClosesExpiredEventsAndRollsNewOnes(): void
    {
        $this->ev()->startGlobal('harvest_season', 2);
        $this->db()->execute("UPDATE game_events SET ends_at = now() - interval '1 minute'");
        $this->ev()->forget();
        self::$config['events']['global_chance_pct'] = 100;
        self::$config['events']['random_chance_pct'] = 0;
        $this->rewire();
        $out = $this->ev()->tick();
        $this->assertContains('ended 1 server-wide', $out);
        $this->assertContains('started', $out);
        $this->assertNotNull($this->ev()->active());
        $this->assertSame('quiet hour', $this->ev()->tick(), 'one is already running and random events are off');
        self::$config['events']['enabled'] = false;
        $this->rewire();
        $this->assertSame('events disabled', $this->ev()->tick());
        $this->assertNull($this->ev()->active(), 'a switched-off game has no active effects');
        $this->assertSame(1.0, $this->ev()->modifier('turn_multiplier', 1.0));
    }

    public function testTradeBoomRaisesWhatPortsPay(): void
    {
        $sector = $this->db()->fetchOne("SELECT * FROM universe WHERE port_type = 'ore' LIMIT 1");
        $before = $this->svc('tradeService')->prices($sector);
        $this->ev()->startGlobal('trade_boom', 5);
        $after = $this->svc('tradeService')->prices($sector);
        foreach ($before as $c => $p) {
            if ($p['canBuy']) {
                $this->assertSame((int)($p['sell'] * 1.2), $after[$c]['sell'], "$c sell price");
            }
            $this->assertSame($p['buy'], $after[$c]['buy'], "$c buy price unchanged");
        }
    }

    public function testTurnSurgeAndHarvestSeasonChangeTheScheduler(): void
    {
        $p = $this->makePlayer('P', ['turns' => 0]);
        $tasks = new SchedulerTasks(self::$db, self::$config);
        $tasks->setEvents($this->ev());
        $tasks->generateTurns(1);
        $base = (int)$this->ship($p)['turns'];
        $this->assertTrue($base > 0);
        $this->ev()->startGlobal('turn_surge', 3);
        $this->db()->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $p]);
        $tasks->generateTurns(1);
        $this->assertSame((int)round($base * 1.5), (int)$this->ship($p)['turns']);

        $this->ev()->endGlobal();
        $planet = $this->planet($p, ['colonists' => 100000, 'energy' => 0]);
        $this->db()->execute('UPDATE planets SET prod_ore = 100, prod_organics = 0, prod_goods = 0, prod_energy = 0, prod_fighters = 0, prod_torp = 0, ore = 0 WHERE planet_id = :id', ['id' => $planet]);
        $tasks->planetProduction(1);
        $normal = (int)$this->db()->fetchOne('SELECT ore FROM planets WHERE planet_id = :id', ['id' => $planet])['ore'];
        $this->db()->execute('UPDATE planets SET ore = 0, colonists = 100000 WHERE planet_id = :id', ['id' => $planet]);
        $this->ev()->startGlobal('harvest_season', 3);
        $tasks->planetProduction(1);
        $this->assertSame((int)floor($normal * 1.5), (int)$this->db()->fetchOne('SELECT ore FROM planets WHERE planet_id = :id', ['id' => $planet])['ore']);
    }

    public function testAmnestyHalvesFines(): void
    {
        $me = $this->makePlayer('Rogue', ['sector' => 1, 'credits' => 1000000]);
        $this->svc('alignmentService')->apply($me, -400, 'bad');
        $full = $this->svc('alignmentService')->quoteFine($this->ship($me))['fine'];
        $this->ev()->startGlobal('federation_amnesty', 6);
        $this->assertSame((int)ceil($full / 2), $this->svc('alignmentService')->quoteFine($this->ship($me))['fine']);
        $r = $this->svc('alignmentService')->payFine($me);
        $this->assertTrue($r['success']);
        $this->assertSame((int)ceil($full / 2), $r['fine']);
        $this->assertSame(1000000 - (int)ceil($full / 2), (int)$this->ship($me)['credits']);
    }

    public function testRecentListsBothScopesNewestFirst(): void
    {
        $owner = $this->makePlayer('Owner');
        $this->planet($owner);
        $this->ev()->triggerRandom('colonist_boom');
        $this->ev()->startGlobal('turn_surge', 2);
        $recent = $this->ev()->recent();
        $this->assertCount(2, $recent);
        $this->assertSame(['turn_surge', 'colonist_boom'], array_column($recent, 'kind'));
        $this->assertSame('Turn surge', $recent[0]['label']);
        $cat = $this->ev()->catalogue();
        $this->assertSame(['trade_boom', 'turn_surge', 'harvest_season', 'federation_amnesty'], array_keys($cat['global']));
        $this->assertContains('1.5 times', $cat['global']['turn_surge']['about']);
    }

    // ---- Pirate raids (issue #156)

    private function richPlanet(int $owner, int $credits, array $over = []): int
    {
        $p = $this->planet($owner);
        $over += ['credits' => $credits, 'fighters' => 0, 'torps' => 0, 'base' => false];
        $this->db()->execute('UPDATE planets SET credits = :c, fighters = :f, torps = :t, base = :b WHERE planet_id = :id',
            ['c' => $over['credits'], 'f' => $over['fighters'], 't' => $over['torps'], 'b' => $over['base'] ? 'true' : 'false', 'id' => $p]);
        return $p;
    }

    private function credits(int $planet): int
    {
        return (int)$this->db()->fetchOne('SELECT credits FROM planets WHERE planet_id = :id', ['id' => $planet])['credits'];
    }

    public function testPirateRaidTakesPartOfARichPlanetAndTellsTheOwner(): void
    {
        $owner = $this->makePlayer('Owner');
        $p = $this->richPlanet($owner, 2000000000);
        $r = $this->ev()->triggerRandom('pirate_raid');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $e = $r['event'];
        $this->assertSame('pirate_raid', $e['kind']);
        $this->assertSame('Pirate raid', $e['label']);
        $pct = $e['effects']['pct'];
        $this->assertTrue($pct >= 1 && $pct <= 20, "pct $pct");
        $this->assertFalse($e['effects']['repelled']);
        $stolen = (int)(2000000000 * $pct / 100);
        $this->assertSame(-$stolen, $e['effects']['change']);
        $this->assertSame(2000000000 - $stolen, $this->credits($p));
        $this->assertSame($p, $e['planet_id']);
        $this->assertSame($owner, $e['ship_id']);
        $news = $this->news();
        $this->assertCount(1, $news);
        $this->assertContains('Pirates raid Hope', $news[0]['headline']);
        $msgs = $this->db()->fetchAll('SELECT subject, message FROM messages WHERE to_id = :o', ['o' => $owner]);
        $this->assertCount(1, $msgs);
        $this->assertContains('Pirate raid on Hope', $msgs[0]['subject']);
        $this->assertContains(number_format($stolen) . ' credits', $msgs[0]['message']);
    }

    public function testABaseHalvesWhatThePiratesTake(): void
    {
        $owner = $this->makePlayer('Owner');
        $p = $this->richPlanet($owner, 2000000000, ['base' => true]);
        $r = $this->ev()->triggerRandom('pirate_raid');
        $this->assertTrue($r['success']);
        $pct = $r['event']['effects']['pct'];
        $stolen = intdiv((int)(2000000000 * $pct / 100), 2);
        $this->assertSame(-$stolen, $r['event']['effects']['change']);
        $this->assertSame(2000000000 - $stolen, $this->credits($p));
        $this->assertContains('halved by the planet', $r['event']['description']);
    }

    public function testPiratesNeedARichPlanetAndTheThresholdIsASetting(): void
    {
        $owner = $this->makePlayer('Owner');
        $p = $this->richPlanet($owner, 999999999);
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('pirate_raid')['code'], 'just under 1,000,000,000');
        $this->assertSame(999999999, $this->credits($p));
        $this->assertSame(1000000000, $this->ev()->randomKind('pirate_raid')['min_credits']);

        \BNT\Services\GameSettings::set($this->db(), 'events.pirate_min_credits', 500000000);
        $this->rewire();
        $this->assertSame(500000000, $this->ev()->randomKind('pirate_raid')['min_credits']);
        $this->assertTrue($this->ev()->triggerRandom('pirate_raid')['success'], 'a lower threshold makes the planet a target');

        \BNT\Services\GameSettings::set($this->db(), 'events.pirate_min_credits', 5000000000);
        $this->rewire();
        $this->richPlanet($owner, 3000000000);
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('pirate_raid')['code'], 'a higher threshold spares it');

        $this->assertSame(['ok' => true, 'value' => 7000000000], \BNT\Services\GameSettings::validate('events.pirate_min_credits', '7,000,000,000'));
        $this->assertFalse(\BNT\Services\GameSettings::validate('events.pirate_min_credits', '0')['ok'], 'at least 1');
        \BNT\Services\GameSettings::reset($this->db(), 'events.pirate_min_credits');
    }

    public function testPirateRaidsIgnoreNewbieProtectionAndHitNpcs(): void
    {
        $rookie = $this->makePlayer('Rookie', ['protection_state' => 'protected']);
        $p = $this->richPlanet($rookie, 3000000000);
        $this->assertSame('NO_TARGET', $this->ev()->triggerRandom('space_plague')['code'], 'other harm still spares them');
        $r = $this->ev()->triggerRandom('pirate_raid');
        $this->assertTrue($r['success'], 'a protected player\'s rich planet can be raided');
        $this->assertTrue($this->credits($p) < 3000000000);

        $npc = $this->makePlayer('Trader', ['is_npc' => 'true']);
        $q = $this->richPlanet($npc, 3000000000);
        $this->db()->execute('UPDATE planets SET credits = 0 WHERE planet_id = :id', ['id' => $p]);
        $r = $this->ev()->triggerRandom('pirate_raid');
        $this->assertTrue($r['success'], 'NPC planets are targets too');
        $this->assertSame($q, $r['event']['planet_id']);
    }

    public function testStrongDefencesRepelThePiratesAtACostInFighters(): void
    {
        self::$config['events']['random'] = ['pirate_raid' => ['repel_scale' => 1000, 'repel_max' => 100]];
        $this->rewire();
        $owner = $this->makePlayer('Owner');
        $p = $this->richPlanet($owner, 2000000000, ['fighters' => 5000000, 'torps' => 1000000]);
        $r = $this->ev()->triggerRandom('pirate_raid');
        $this->assertTrue($r['success']);
        $e = $r['event'];
        $this->assertTrue($e['effects']['repelled']);
        $this->assertSame(2000000000, $this->credits($p), 'nothing is stolen');
        $lost = $e['effects']['fighters_lost'];
        $this->assertTrue($lost >= 50000 && $lost <= 500000, "fighters lost $lost (1-10%)");
        $this->assertSame(5000000 - $lost, (int)$this->db()->fetchOne('SELECT fighters FROM planets WHERE planet_id = :id', ['id' => $p])['fighters']);
        $this->assertContains('Pirates repelled at Hope', $this->news()[0]['headline']);
        $msg = $this->db()->fetchOne('SELECT subject FROM messages WHERE to_id = :o', ['o' => $owner]);
        $this->assertContains('Pirates repelled at Hope', $msg['subject']);
    }

    public function testRepelChanceGrowsWithDefencesAndIsCapped(): void
    {
        $def = $this->ev()->randomKind('pirate_raid');
        $this->assertSame(0, $this->ev()->repelChance($def, 0, 0));
        $this->assertSame(0, $this->ev()->repelChance($def, 9999, 0));
        $this->assertSame(1, $this->ev()->repelChance($def, 10000, 0));
        $this->assertSame(1, $this->ev()->repelChance($def, 0, 5000), 'a torpedo counts double');
        $this->assertSame(20, $this->ev()->repelChance($def, 100000, 50000));
        $this->assertSame(75, $this->ev()->repelChance($def, 900000000, 900000000), 'never more than 75%');
    }

    public function testPirateRaidAppearsInTheCatalogue(): void
    {
        $cat = $this->ev()->catalogue();
        $this->assertTrue(isset($cat['random']['pirate_raid']));
        $this->assertSame('Pirate raid', $cat['random']['pirate_raid']['label']);
        $this->assertSame(2, $cat['random']['pirate_raid']['weight']);
    }
}
