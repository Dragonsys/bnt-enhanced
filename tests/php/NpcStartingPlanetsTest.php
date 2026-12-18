<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameArtwork;
use BNT\Core\Services;
use BNT\Services\GameSettings;
use BNT\Services\NpcStartingPlanets;

/** Issue #217: a share of the planets made with a universe goes to the NPC factions, each held by one holder NPC. */
final class NpcStartingPlanetsTest extends DbTestCase
{
    private const FACTIONS = ['police', 'guild', 'xenobe', 'free'];

    public function tearDown(): void
    {
        $this->pct(10);
    }

    /** Set the share and rebuild the services as the next request would. */
    private function pct(int $pct): void
    {
        self::$config['universe']['npc_planet_pct'] = $pct;
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function gen(): \BNT\Services\UniverseGenerator
    {
        return $this->svc('universeGenerator');
    }

    private function n(string $sql, array $p = []): int
    {
        return (int)self::$db->fetchOne($sql, $p)['c'];
    }

    /** @return array<string, array> faction => planets held by that faction's holder */
    private function held(): array
    {
        $out = [];
        foreach (self::$db->fetchAll(
            "SELECT p.*, n.faction, u.zone_id, u.port_type FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner JOIN universe u ON u.sector_id = p.sector_id
             WHERE (n.state ->> 'planet_holder') = 'true' ORDER BY p.planet_id"
        ) as $row) {
            $out[$row['faction']][] = $row;
        }
        return $out;
    }

    /** Warps from sector 1. @return array<int, int> */
    private function distances(): array
    {
        $next = [];
        foreach (self::$db->fetchAll('SELECT link_start, link_dest FROM links') as $l) {
            $next[(int)$l['link_start']][] = (int)$l['link_dest'];
        }
        $dist = [1 => 0];
        $queue = [1];
        while ($queue) {
            $at = array_shift($queue);
            foreach ($next[$at] ?? [] as $to) {
                if (!isset($dist[$to])) {
                    $dist[$to] = $dist[$at] + 1;
                    $queue[] = $to;
                }
            }
        }
        return $dist;
    }

    private function average(array $planets, array $dist): float
    {
        return array_sum(array_map(fn($p) => $dist[(int)$p['sector_id']] ?? 0, $planets)) / max(1, count($planets));
    }

    // ------------------------------------------------------------------ the setting and the split

    public function testTheSettingIsInThePlanetsGroupWithItsRangeAndDefault(): void
    {
        $spec = GameSettings::specs()['universe.npc_planet_pct'] ?? null;
        $this->assertNotNull($spec);
        $this->assertSame(['int', 'Planets', 0, 50], [$spec['type'], $spec['group'], $spec['min'], $spec['max']]);
        $this->assertSame('Share of planets given to NPCs at universe creation, %', $spec['label']);
        $defaults = require dirname(__DIR__, 2) . '/config/config.php';
        $this->assertSame(10, GameSettings::get($defaults, 'universe.npc_planet_pct'));
        $this->assertSame(['ok' => true, 'value' => 25], GameSettings::validate('universe.npc_planet_pct', '25'));
        $this->assertFalse(GameSettings::validate('universe.npc_planet_pct', '51')['ok']);
        $this->assertFalse(GameSettings::validate('universe.npc_planet_pct', '-1')['ok']);
    }

    public function testTheSplitFollowsTheWeightsWithLargestRemainderRounding(): void
    {
        $w = ['police' => 4, 'guild' => 10, 'xenobe' => 3, 'free' => 4];
        $this->assertSame(['police' => 4, 'guild' => 9, 'xenobe' => 3, 'free' => 4], NpcStartingPlanets::split(20, $w), '200 planets at 10%');
        $this->assertSame(['police' => 0, 'guild' => 0, 'xenobe' => 0, 'free' => 0], NpcStartingPlanets::split(0, $w));
        $one = NpcStartingPlanets::split(1, $w);
        $this->assertSame([1, 1], [$one['guild'], array_sum($one)], 'one planet goes to the biggest share');
        for ($total = 0; $total <= 300; $total++) {
            $split = NpcStartingPlanets::split($total, $w);
            $this->assertSame($total, array_sum($split), "$total planets are all given out");
            if ($total >= 4) {
                $this->assertSame(0, count(array_filter($split, fn($n) => $n < 1)), "at least one each from $total planets");
            }
        }
        $this->assertSame([1, 1, 1, 1], array_values(NpcStartingPlanets::split(4, $w)), 'four planets, four factions');
        $this->assertSame(['guild' => 10], NpcStartingPlanets::split(10, ['police' => 0, 'guild' => 5]), 'a faction with weight 0 gets none');
        // 3 planets: no faction is guaranteed one, the largest remainders win.
        $three = NpcStartingPlanets::split(3, $w);
        $this->assertSame(3, array_sum($three));
        $this->assertSame(1, $three['guild']);
    }

    public function testOnlyFactionsWithAWeightAndAProfileCanHoldPlanets(): void
    {
        $service = $this->svc('npcStartingPlanets');
        $this->assertSame(['police' => 4.0, 'guild' => 10.0, 'xenobe' => 3.0, 'free' => 4.0], $service->weights(), 'the Galactic Courier (count 0) is left out');
        $this->assertSame(10, $service->percent());
    }

    // ------------------------------------------------------------------ creation

    public function testCreationGivesTenPercentToTheFactionsAndKeepsThePlanetCount(): void
    {
        $r = $this->gen()->create(200, 200);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(200, $this->n('SELECT COUNT(*) AS c FROM planets'), 'the planet count stays as asked');
        $this->assertSame(180, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NULL'));
        $this->assertSame(['police' => 4, 'guild' => 9, 'xenobe' => 3, 'free' => 4], $r['npc_planets']);
        $this->assertContains('NPC factions hold 20 planets (Fed 4, Guild 9, Xenobe 3, Free 4)', $r['message']);
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE sector_id = 1'), 'never sector 1');

        $held = $this->held();
        foreach ($r['npc_planets'] as $faction => $count) {
            $this->assertCount($count, $held[$faction], "$faction planets");
        }
        // One holder per faction, out of play and docked on a planet it holds.
        $holders = self::$db->fetchAll(
            "SELECT n.faction, n.state, s.turns, s.ship_destroyed, s.on_planet, s.planet_id, s.character_name FROM npc_profiles n JOIN ships s ON s.ship_id = n.ship_id
             WHERE (n.state ->> 'planet_holder') = 'true' ORDER BY n.faction"
        );
        $this->assertSame(['free', 'guild', 'police', 'xenobe'], array_column($holders, 'faction'));
        foreach ($holders as $h) {
            $state = json_decode($h['state'], true);
            $this->assertTrue($state['retired'] === true && $state['planet_holder'] === true, 'retired and flagged');
            $this->assertSame(0, (int)$h['turns']);
            $this->assertFalse((bool)$h['ship_destroyed']);
            $this->assertTrue((bool)$h['on_planet'], 'docked');
            $owner = self::$db->fetchOne('SELECT owner FROM planets WHERE planet_id = :p', ['p' => $h['planet_id']]);
            $this->assertNotNull($owner['owner']);
        }
        $names = array_column($holders, 'character_name', 'faction');
        $this->assertSame('[Fed] Federation Holdings', $names['police']);
        $this->assertSame('[Guild] Guild Holdings', $names['guild']);
        $this->assertSame('[Xenobe] Xenobe Brood', $names['xenobe']);
        $this->assertSame("[Free] Free Captains' Holdings", $names['free']);

        // Values per faction; production shares still add up (the database checks it too).
        foreach (NpcStartingPlanets::PLANETS as $faction => $v) {
            foreach ($held[$faction] as $p) {
                $this->assertSame([$v['colonists'], $v['fighters'], $v['torps'], $v['base'], $v['credits']],
                    [(int)$p['colonists'], (int)$p['fighters'], (int)$p['torps'], (bool)$p['base'], (int)$p['credits']], "$faction planet values");
                $this->assertTrue((int)$p['ore'] > 0 && (int)$p['organics'] > 0, 'commodities stay as generated');
                $this->assertSame(100.0, round($p['prod_ore'] + $p['prod_organics'] + $p['prod_goods'] + $p['prod_energy'] + $p['prod_fighters'] + $p['prod_torp'], 4));
            }
        }
    }

    public function testEachFactionsPlanetsSitWhereTheyFit(): void
    {
        for ($try = 0; $try < 3; $try++) {   // random maps: check a few
            $this->gen()->reset('wipe_all', 300, 400);   // 40 planets: Fed 8, Guild 19, Xenobe 6, Free 7
            $held = $this->held();
            $dist = $this->distances();
            $fedSectors = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 2 AND sector_id <> 1');
            $inFed = count(array_filter($held['police'], fn($p) => (int)$p['zone_id'] === 2));
            $this->assertSame(min(count($held['police']), $fedSectors), $inFed, 'Federation planets fill FedSpace first');
            $warSectors = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 4');
            $this->assertSame(min(count($held['xenobe']), $warSectors), count(array_filter($held['xenobe'], fn($p) => (int)$p['zone_id'] === 4)), 'Xenobe planets fill the War Zone first');
            $freeSectors = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 3');
            $this->assertSame(min(count($held['free']), $freeSectors), count(array_filter($held['free'], fn($p) => (int)$p['zone_id'] === 3)), 'Free captains fill the Free Trade Zone first');
            foreach ($held['guild'] as $p) {
                $this->assertTrue($p['port_type'] !== 'none' && (int)$p['zone_id'] !== 2, 'Guild planets are at ports outside FedSpace');
            }
            $this->assertTrue($this->average($held['xenobe'], $dist) > $this->average($held['police'], $dist), 'Xenobe planets are farther out than the Federation ones');
            foreach ($held as $planets) {
                foreach ($planets as $p) {
                    $this->assertTrue((int)$p['sector_id'] > 1);
                }
            }
            // Spread out: no sector holds two while a faction has fewer planets than fitting sectors.
            $guildSectors = array_column($held['guild'], 'sector_id');
            $this->assertSame(count($guildSectors), count(array_unique($guildSectors)), 'Guild planets in different sectors');
        }
    }

    public function testZeroOffAndTheLargestShareAndSmallUniverses(): void
    {
        $this->pct(0);
        $r = $this->gen()->create(200, 200);
        $this->assertTrue($r['success']);
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'), '0 = off');
        $this->assertSame(0, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true'"), 'no holders either');
        $this->assertSame([], $r['npc_planets']);
        $this->assertNotContains('NPC factions', $r['message']);

        $this->pct(50);
        $r = $this->gen()->reset('wipe_all', 10, 40);   // few sectors, many planets: they share sectors but never sector 1
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(40, $this->n('SELECT COUNT(*) AS c FROM planets'));
        $this->assertSame(20, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));
        $this->assertCount(4, $r['npc_planets']);
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE sector_id = 1'));

        $this->pct(10);
        $r = $this->gen()->reset('wipe_all', 10, 3);   // 0.3 planets: nothing to give
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));
        $r = $this->gen()->reset('wipe_all', 10, 5);   // 0.5 rounds up to one
        $this->assertSame(1, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));
        $this->assertSame(['guild' => 1], $r['npc_planets']);
        $r = $this->gen()->reset('wipe_all', 10, 0);   // no planets at all
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([], $r['npc_planets']);
    }

    public function testTheMessageNamesTheShareOnCreateAndReset(): void
    {
        $r = $this->gen()->reset('wipe_all', 100, 100);
        $this->assertContains('NPC factions hold 10 planets (', $r['message']);
        $this->assertSame($r['npc_planets_text'], substr($r['message'], -strlen($r['npc_planets_text'])));
        $r = $this->gen()->reset('keep_players', 100, 100);
        $this->assertContains('all ships are in sector 1; NPC factions hold 10 planets', $r['message']);
    }

    // ------------------------------------------------------------------ holders

    public function testHoldersAreNotCountedByPopulationAndNeverMove(): void
    {
        $this->assertTrue($this->gen()->create(200, 200, 'random_web', ['living_galaxy' => 1])['success']);
        self::$svc = Services::create(self::$config, self::$db);
        $before = self::$db->fetchAll("SELECT ship_id, sector, turns, planet_id FROM ships WHERE ship_id IN (SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true') ORDER BY ship_id");
        $this->assertCount(4, $before);

        $this->svc('npcTasks')->population();
        $npcs = $this->svc('npcService');
        foreach (self::FACTIONS as $faction) {
            $this->assertSame($npcs->targetCount($faction, 200), $this->n(
                "SELECT COUNT(*) AS c FROM npc_profiles WHERE faction = :f AND (state ->> 'retired') IS NULL AND (state ->> 'temporary') IS NULL", ['f' => $faction]),
                "$faction population ignores its holder");
        }
        self::$db->execute('UPDATE ships SET turns = 1000 WHERE is_npc = TRUE');
        self::$db->execute("UPDATE ships SET turns = 0 WHERE ship_id IN (SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true')");
        $this->svc('npcTasks')->scriptedTick();
        $after = self::$db->fetchAll("SELECT ship_id, sector, turns, planet_id FROM ships WHERE ship_id IN (SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true') ORDER BY ship_id");
        $this->assertSame($before, $after, 'the holders do not move or act');
        $this->assertSame(0, $this->n("SELECT COUNT(*) AS c FROM ships s JOIN npc_profiles n ON n.ship_id = s.ship_id WHERE (n.state ->> 'planet_holder') = 'true' AND s.ship_destroyed"));

        // A holder that were destroyed would not respawn either.
        $id = (int)$before[0]['ship_id'];
        self::$db->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
        $this->svc('npcTasks')->population();
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM npc_profiles WHERE ship_id = :id AND respawn_at IS NOT NULL', ['id' => $id]));
        $this->assertTrue((bool)$this->ship($id)['ship_destroyed']);
    }

    public function testHoldersAndPlanetsSurviveARoundWithoutLivingGalaxy(): void
    {
        $r = $this->gen()->create(100, 100);   // no Living Galaxy: faction NPCs are put away, the holders are not
        $this->assertTrue($r['success']);
        $this->assertFalse($this->svc('npcSettings')->npcEnabled());
        $ids = array_column(self::$db->fetchAll("SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true' ORDER BY ship_id"), 'ship_id');
        $this->assertCount(4, $ids);
        foreach ($ids as $id) {
            $this->assertFalse((bool)$this->ship((int)$id)['ship_destroyed']);
        }
        $this->assertSame(10, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));

        // A later reset keeps the players and reuses the holders instead of adding new ones.
        $this->makeHuman();
        $this->assertTrue($this->gen()->reset('keep_players', 100, 100)['success']);
        $again = array_column(self::$db->fetchAll("SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true' ORDER BY ship_id"), 'ship_id');
        $this->assertSame($ids, $again, 'the same four holders');
        foreach ($again as $id) {
            $s = $this->ship((int)$id);
            $this->assertFalse((bool)$s['ship_destroyed']);
            $this->assertTrue((bool)$s['on_planet']);
            $this->assertSame((int)$id, (int)self::$db->fetchOne('SELECT owner FROM planets WHERE planet_id = :p', ['p' => $s['planet_id']])['owner']);
        }
        $this->assertSame(10, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));

        // Turning the share off leaves the old holders idle and nothing owned.
        $this->pct(0);
        $this->assertTrue($this->gen()->reset('keep_players', 100, 100)['success']);
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL'));

        // A full wipe deletes the holders with every other account; new ones follow.
        $this->pct(10);
        $this->assertTrue($this->gen()->reset('wipe_all', 100, 100)['success']);
        $this->assertCount(4, self::$db->fetchAll("SELECT 1 FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true'"));
    }

    private function makeHuman(): int
    {
        return $this->makePlayer('Old Timer', ['sector' => 1]);
    }

    public function testPolicePlayersAndIronmanLeaveTheHoldersAlone(): void
    {
        $this->assertTrue($this->gen()->create(200, 200, 'random_web', ['living_galaxy' => 1, 'ironman' => 1])['success']);
        self::$svc = Services::create(self::$config, self::$db);
        $holder = (int)self::$db->fetchOne("SELECT n.ship_id FROM npc_profiles n WHERE n.faction = 'xenobe' AND (n.state ->> 'planet_holder') = 'true'")['ship_id'];
        $planets = $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner = :o', ['o' => $holder]);
        $this->assertTrue($planets > 0);

        // The pirate holder is not a Wanted target for the Federation police.
        $cop = $this->svc('npcService')->spawn('police', ['sector' => 3]);
        $result = $this->svc('policeService')->dispatch();
        $this->assertSame(0, $result['wanted'], 'a retired pirate is not hunted');
        $state = $this->svc('npcService')->profile($cop['ship_id'])['state'];
        $this->assertNull($state['police']['target'] ?? null);

        // Docked, it cannot be attacked; and even if it were destroyed, Ironman would not strip its planets.
        $this->assertTrue((bool)$this->ship($holder)['on_planet']);
        $pilot = $this->makePlayer('Raider', $this->strong(['sector' => (int)$this->ship($holder)['sector'], 'turns' => 100]));
        $hit = $this->svc('combatService')->attackShip($this->ship($pilot), $holder);
        $this->assertFalse((bool)$hit['success']);
        $this->assertFalse((bool)$this->ship($holder)['ship_destroyed']);
        $this->svc('ironmanService')->shipDestroyed($holder, $pilot);
        $this->assertSame($planets, $this->n('SELECT COUNT(*) AS c FROM planets WHERE owner = :o AND NOT derelict', ['o' => $holder]), 'Ironman keeps the holder\'s planets');
    }

    // ------------------------------------------------------------------ game modes, pictures, capture

    public function testXenobeSwarmKeepsItsHivesAndGetsTheShareOnTop(): void
    {
        $r = $this->gen()->create(200, 100, 'random_web', [], ['mode' => 'xenobe_swarm', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $mind = (int)self::$db->fetchOne('SELECT swarm_mind FROM rounds ORDER BY round_id DESC LIMIT 1')['swarm_mind'];
        $this->assertSame(5, $this->n('SELECT COUNT(*) AS c FROM planets WHERE is_hive AND owner = :m AND fighters = 20000', ['m' => $mind]), 'hives untouched');
        $this->assertSame(105, $this->n('SELECT COUNT(*) AS c FROM planets'), 'hives come on top of the planets asked for');
        $this->assertSame(10, array_sum(array_map('count', $this->held())), 'the share is taken from the 100 planets, not the hives');
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE is_hive AND owner <> :m', ['m' => $mind]));
        $this->assertSame(1, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'hive_mind') = 'true'"));
        $this->assertSame(0, $this->n("SELECT COUNT(*) AS c FROM npc_profiles WHERE (state ->> 'hive_mind') = 'true' AND (state ->> 'planet_holder') = 'true'"), 'the Hive Mind is not a holder');

        // The Xenobe holder's planets sit in hive sectors, one per hive while there are hives to go round.
        $hiveSectors = array_map('intval', array_column(self::$db->fetchAll('SELECT sector_id FROM planets WHERE is_hive'), 'sector_id'));
        $xenobe = $this->held()['xenobe'];
        $this->assertTrue(count($xenobe) > 0);
        foreach ($xenobe as $p) {
            $this->assertTrue(in_array((int)$p['sector_id'], $hiveSectors, true), 'a Xenobe planet in a hive sector');
        }
        $sectors = array_column($xenobe, 'sector_id');
        $this->assertSame(count($sectors), count(array_unique($sectors)), 'one per hive sector');
    }

    public function testMoreXenobePlanetsThanHivesShareTheHiveSectorsInTurn(): void
    {
        $this->pct(50);
        $r = $this->gen()->create(200, 200, 'random_web', [], ['mode' => 'xenobe_swarm', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $hiveSectors = array_map('intval', array_column(self::$db->fetchAll('SELECT sector_id FROM planets WHERE is_hive'), 'sector_id'));
        $xenobe = $this->held()['xenobe'];
        $this->assertTrue(count($xenobe) > count($hiveSectors), 'more Xenobe planets than hives');
        $per = array_fill_keys($hiveSectors, 0);
        foreach ($xenobe as $p) {
            $this->assertTrue(isset($per[(int)$p['sector_id']]), 'in a hive sector');
            $per[(int)$p['sector_id']]++;
        }
        $this->assertTrue(max($per) - min($per) <= 1, 'dealt out in turn: ' . json_encode($per));
        // The other factions place as usual.
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner WHERE n.faction = :f AND p.is_hive', ['f' => 'police']));
    }

    public function testRoundsWithoutHivesPlaceTheXenobeAsUsual(): void
    {
        $r = $this->gen()->create(300, 400, 'random_web', [], ['mode' => 'xenobe_last_stand', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM planets WHERE is_hive'));
        $xenobe = $this->held()['xenobe'];
        $war = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 4');
        $this->assertSame(min(count($xenobe), $war), count(array_filter($xenobe, fn($p) => (int)$p['zone_id'] === 4)), 'War Zone first');
    }

    public function testAsymmetricFactionsKeepTheirCapitalsAndRelays(): void
    {
        $r = $this->gen()->create(200, 100, 'random_web', [], ['mode' => 'asymmetric_factions', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $roles = $this->n('SELECT COUNT(*) AS c FROM planets WHERE faction_role IS NOT NULL');
        $this->assertTrue($roles >= 4, 'capitals and relays exist');
        $this->assertSame(100 + $roles, $this->n('SELECT COUNT(*) AS c FROM planets'));
        $this->assertSame(0, $this->n("SELECT COUNT(*) AS c FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner WHERE p.faction_role IS NOT NULL AND (n.state ->> 'planet_holder') = 'true'"));
        $this->assertSame(2, $this->n("SELECT COUNT(DISTINCT p.owner) AS c FROM planets p WHERE p.faction_role IS NOT NULL"), 'the two command NPCs own them');
        $this->assertSame(10, array_sum(array_map('count', $this->held())));

        // Capitals and relays get no special treatment: Federation and Xenobe planets place by their usual rules.
        $held = $this->held();
        $fedSectors = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 2 AND sector_id <> 1');
        $this->assertSame(min(count($held['police']), $fedSectors), count(array_filter($held['police'], fn($p) => (int)$p['zone_id'] === 2)));
        $war = $this->n('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 4');
        $this->assertSame(min(count($held['xenobe']), $war), count(array_filter($held['xenobe'], fn($p) => (int)$p['zone_id'] === 4)));
    }

    public function testEachFactionsPlanetShowsItsOwnPicture(): void
    {
        $this->assertTrue($this->gen()->create(200, 200)['success']);
        $files = ['police' => 'planet-federation', 'xenobe' => 'planet-pirate', 'guild' => 'planet-npc', 'free' => 'planet-npc'];
        $model = $this->svc('planetModel');
        foreach ($this->held() as $faction => $planets) {
            $row = $planets[0];
            $this->assertSame($faction, $model->ownerFaction($row));
            $inSector = array_values(array_filter($model->getPlanetsInSector((int)$row['sector_id']), fn($p) => (int)$p['planet_id'] === (int)$row['planet_id']));
            $this->assertSame($faction, $inSector[0]['owner_faction']);
            $this->assertContains('/assets/art/' . $files[$faction] . '.webp', GameArtwork::planetPicture($faction)['src']);
        }
    }

    public function testAPlayerCanAttackAndCaptureANpcPlanet(): void
    {
        $this->gen()->create(100, 100);
        $planet = self::$db->fetchOne("SELECT p.* FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner WHERE n.faction = 'free' ORDER BY p.planet_id LIMIT 1");
        $holder = (int)$planet['owner'];
        self::$db->execute('UPDATE planets SET fighters = 10, torps = 0, base = FALSE WHERE planet_id = :p', ['p' => $planet['planet_id']]);
        // Not in FedSpace, and no sector defences: a plain planet attack.
        self::$db->execute('UPDATE universe SET zone_id = 1 WHERE sector_id = :s', ['s' => $planet['sector_id']]);
        self::$svc['sectorRules']->forget();
        $pilot = $this->makePlayer('Captain', $this->strong(['sector' => (int)$planet['sector_id'], 'turns' => 100, 'ship_fighters' => 50000, 'armor_pts' => 50000]));
        $result = $this->svc('combatService')->attackPlanet($this->ship($pilot), (int)$planet['planet_id']);
        $this->assertTrue((bool)($result['data']['captured'] ?? false), json_encode($result));
        $this->assertSame($pilot, (int)self::$db->fetchOne('SELECT owner FROM planets WHERE planet_id = :p', ['p' => $planet['planet_id']])['owner']);
        $this->assertSame('player', $this->svc('planetModel')->ownerFaction(self::$db->fetchOne('SELECT * FROM planets WHERE planet_id = :p', ['p' => $planet['planet_id']])));
        $this->assertTrue($holder > 0 && !(bool)$this->ship($holder)['ship_destroyed'], 'the holder lives on without that planet');
    }

    public function testRetiredNpcsNeverCarryAWantedMarkOrAFederationBounty(): void
    {
        $r = $this->gen()->create(200, 100, 'random_web', [], ['mode' => 'xenobe_swarm', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        self::$svc = Services::create(self::$config, self::$db);
        $holder = (int)self::$db->fetchOne("SELECT ship_id FROM npc_profiles WHERE faction = 'xenobe' AND (state ->> 'planet_holder') = 'true'")['ship_id'];
        $hive = (int)self::$db->fetchOne("SELECT ship_id FROM npc_profiles WHERE (state ->> 'hive_mind') = 'true'")['ship_id'];
        $raider = (int)$this->svc('npcService')->spawn('xenobe', ['sector' => 5])['ship_id'];
        foreach ([$holder, $hive, $raider] as $id) {
            self::$db->execute('UPDATE ships SET alignment = -3000 WHERE ship_id = :id', ['id' => $id]);
        }
        $open = fn(int $id) => $this->n('SELECT COUNT(*) AS c FROM bounties WHERE target_id = :t AND placed_by IS NULL AND claimed_by IS NULL', ['t' => $id]);
        $al = $this->svc('alignmentService');

        // An older game already has the holder and the Hive Mind Wanted, with an open Federation bounty.
        foreach ([$holder, $hive] as $id) {
            self::$db->execute("UPDATE ships SET wanted_until = now() + interval '5 days' WHERE ship_id = :id", ['id' => $id]);
            $this->svc('bountyService')->setFederationBounty($id, -3000);
            $this->assertSame(1, $open($id));
        }
        // The setters refuse too.
        $al->setWanted($holder, 'test');
        $al->setWanted($hive, 'test');

        $r = $al->dailyDrift();
        $this->assertSame(2, $r['cleared'], 'the sweep cleared the two retired NPCs');
        foreach ([$holder, $hive] as $id) {
            $this->assertNull($this->ship($id)['wanted_until'], 'a retired NPC is not Wanted');
            $this->assertSame(0, $open($id), 'and has no Federation bounty');
        }
        // A second sweep leaves them alone; the ordinary raider is Wanted with a claimable bounty.
        $this->assertSame(0, $al->dailyDrift()['cleared']);
        $this->assertTrue(strtotime($this->ship($raider)['wanted_until']) > time());
        $this->assertSame(1, $open($raider));
        $this->assertSame(0, $this->n("SELECT COUNT(*) AS c FROM bounties b JOIN npc_profiles p ON p.ship_id = b.target_id WHERE (p.state ->> 'retired') IS NOT NULL"));
        $board = array_column($this->svc('bountyService')->board(), 'target_id');
        $this->assertTrue(in_array($raider, $board, true), 'the raider is on the bounty board');
        $this->assertFalse(in_array($holder, $board, true), 'the holder is not');
        $this->assertFalse(in_array($hive, $board, true), 'nor is the Hive Mind');
    }

    public function testPlayersCannotPlaceABountyOnARetiredNpc(): void
    {
        $this->gen()->create(100, 100);
        $holder = (int)self::$db->fetchOne("SELECT ship_id FROM npc_profiles WHERE (state ->> 'planet_holder') = 'true' LIMIT 1")['ship_id'];
        $placer = $this->makePlayer('Patron');
        self::$db->execute('INSERT INTO ibank_accounts (ship_id, balance) VALUES (:id, 1000000) ON CONFLICT (ship_id) DO UPDATE SET balance = 1000000', ['id' => $placer]);
        $r = $this->svc('bountyService')->place($placer, $holder, 50000);
        $this->assertFalse($r['success']);
        $this->assertSame("That captain can't be reached", $r['error']);
        $this->assertSame(1000000, (int)self::$db->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $placer])['balance'], 'nothing was charged');
        $this->assertSame(0, $this->n('SELECT COUNT(*) AS c FROM bounties WHERE target_id = :t', ['t' => $holder]));
        // An ordinary captain still takes one.
        $target = $this->makePlayer('Mark');
        $this->assertTrue($this->svc('bountyService')->place($placer, $target, 50000)['success']);
    }
}
