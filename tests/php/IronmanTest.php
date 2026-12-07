<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipType;
use BNT\Services\UniverseGenerator;

/** Sudden Death / Ironman: the modifier switch, no escape pods, elimination, restarting, derelict planets, rogue defences and salvage. */
final class IronmanTest extends DbTestCase
{
    private function ironmanOn(string $penalty = 'cooldown_reset', int $hours = 24, int $rogueHours = 24): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => $penalty, 'cooldown_hours' => $hours, 'rogue_defence_hours' => $rogueHours]])]);
    }

    private function defence(int $owner, int $sector, string $type, int $qty): int
    {
        $this->db()->execute('INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:o, :s, :t, :q)',
            ['o' => $owner, 's' => $sector, 't' => $type, 'q' => $qty]);
        return (int)$this->db()->fetchOne('SELECT MAX(defence_id) AS id FROM sector_defence')['id'];
    }

    private function planet(string $name, int $owner, int $fighters = 50): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, fighters, ore) VALUES (:n, 6, :o, :f, 400)',
            ['n' => $name, 'o' => $owner, 'f' => $fighters]);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    public function testModifierIsCheckedStoredAndCarriedThroughResets(): void
    {
        $gen = $this->svc('universeGenerator');
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['ironman' => 1, 'ironman_death_penalty' => 'exile'])['code']);
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['ironman' => 1, 'ironman_cooldown_hours' => -1])['code']);
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['ironman' => 1, 'ironman_rogue_defence_hours' => 721])['code']);
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['ironman' => 1, 'ironman_salvage_percent' => 101])['code']);
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['ironman' => 1, 'ironman_salvage_hours' => 0])['code']);

        $r = $gen->create(30, 5, 'random_web', ['ironman' => '1']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('modifiers: Sudden Death / Ironman (start over after 24 hours; rogue defences 24 hours; salvage 35%)', $r['message']);
        $this->assertSame(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24,
            'salvage_percent' => 35, 'salvage_claim_minutes' => 30, 'salvage_hours' => 48]], $gen->status()['modifiers']);
        $this->assertTrue($this->svc('ironmanService')->enabled());

        // A new round with Ironman strips escape pods and emergency warps; players knocked out last round may start over.
        $kept = $this->makePlayer('Kept', ['dev_escapepod' => true, 'dev_emerwarp' => 2]);
        $out = $this->makePlayer('Out', ['ship_destroyed' => true]);
        $this->db()->execute('UPDATE ships SET eliminated_at = now(), respawn_at = NULL WHERE ship_id = :id', ['id' => $out]);
        $r = $gen->reset('keep_players', 30, 5, 'random_web', ['ironman' => 1, 'ironman_death_penalty' => 'permadeath_spectator',
            'ironman_rogue_defence_hours' => 0, 'ironman_salvage_percent' => 0]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('(Standard, Random Web (standard map); modifiers: Sudden Death / Ironman (permadeath; rogue defences until destroyed; salvage off)) was created', $r['message']);
        $this->assertFalse((bool)$this->ship($kept)['dev_escapepod']);
        $this->assertSame(0, (int)$this->ship($kept)['dev_emerwarp']);
        $this->assertTrue($this->svc('ironmanService')->state($out)['ready'], 'a new round lets them start over');

        // Reset without modifiers switches Ironman off.
        $this->assertTrue($gen->reset('keep_players', 30, 5)['success']);
        $this->assertSame([], $gen->status()['modifiers']);
        $this->assertFalse($this->svc('ironmanService')->enabled());
    }

    public function testNoEscapePodsOrEmergencyWarpDrives(): void
    {
        $this->makeUniverse(8);
        $devices = $this->svc('deviceService');
        $id = $this->makePlayer('Buyer', ['sector' => 1, 'credits' => 10000000]);
        $this->assertNull($devices->unavailable('escape_pod'));
        $this->ironmanOn();
        $cat = $devices->catalogue($this->ship($id));
        foreach (['escape_pod' => 'Escape Pods', 'emergency_warp' => 'Emergency Warp Drives'] as $key => $name) {
            $this->assertFalse($cat[$key]['can_buy'], "$key not sold");
            $this->assertContains("$name are not allowed in Sudden Death / Ironman", (string)$cat[$key]['unavailable']);
            $this->assertSame('DEVICE_UNAVAILABLE', $devices->purchase($this->ship($id), $key)['code']);
        }
        $this->assertTrue($cat['fuel_scoop']['can_buy'], 'other devices still sold');
    }

    public function testDestroyedPlayerIsEliminatedAndCanStartOverAfterTheCooldown(): void
    {
        $this->makeUniverse(8);
        $this->ironmanOn('cooldown_reset', 24);
        $iron = $this->svc('ironmanService');
        $id = $this->makePlayer('Victim', ['credits' => 9000000, 'hull' => 12, 'ship_ore' => 300, 'skill_combat' => 20, 'dev_lssd' => true]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 5000000 WHERE ship_id = :id', ['id' => $id]);
        $home = $this->planet('Home', $id);
        $this->assertNull($iron->state($id));

        $this->svc('combatModel')->destroyShip($id);
        $ship = $this->ship($id);
        $this->assertNotNull($ship['eliminated_at']);
        $state = $iron->state($id);
        $this->assertSame('cooldown_reset', $state['penalty']);
        $this->assertFalse($state['ready']);
        $hours = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM respawn_at - eliminated_at) / 3600 AS h FROM ships WHERE ship_id = :id', ['id' => $id])['h'];
        $this->assertSame(24.0, round($hours, 2));

        // The planet is derelict: no owner, defences and goods left in place.
        $p = $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :p', ['p' => $home]);
        $this->assertNull($p['owner']);
        $this->assertTrue((bool)$p['derelict']);
        $this->assertSame(50, (int)$p['fighters']);
        $this->assertSame(400, (int)$p['ore']);

        $this->assertSame('COOLDOWN', $iron->restart($id)['code']);
        $this->db()->execute("UPDATE ships SET respawn_at = now() - interval '1 minute' WHERE ship_id = :id", ['id' => $id]);
        $this->assertTrue($iron->state($id)['ready']);
        $r = $iron->restart($id);
        $this->assertTrue($r['success'], $r['error'] ?? '');

        $fresh = $this->ship($id);
        $bonus = ShipType::getStartingBonuses('balanced');
        $this->assertSame((int)($bonus['credits'] ?? self::$config['game']['start_credits']), (int)$fresh['credits']);
        $this->assertFalse((bool)$fresh['ship_destroyed']);
        $this->assertNull($fresh['eliminated_at']);
        $this->assertSame(1, (int)$fresh['sector']);
        $this->assertSame(0, (int)$fresh['hull']);
        $this->assertSame(0, (int)$fresh['skill_combat']);
        $this->assertFalse((bool)$fresh['dev_lssd']);
        $this->assertSame('Victim', $fresh['character_name']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance']);
        $this->assertNull($this->db()->fetchOne('SELECT owner FROM planets WHERE planet_id = :p', ['p' => $home])['owner'], 'no claim on the old planet');
        $this->assertSame('NOT_ELIMINATED', $iron->restart($id)['code']);
    }

    public function testPermadeathAndNpcsAndIronmanOff(): void
    {
        $this->makeUniverse(8);
        $iron = $this->svc('ironmanService');

        // Off: nothing changes (the usual escape pod rules apply).
        $plain = $this->makePlayer('Plain');
        $kept = $this->planet('Kept', $plain);
        $this->svc('combatModel')->destroyShip($plain);
        $this->assertNull($this->ship($plain)['eliminated_at']);
        $this->assertSame($plain, (int)$this->db()->fetchOne('SELECT owner FROM planets WHERE planet_id = :p', ['p' => $kept])['owner']);

        $this->ironmanOn('permadeath_spectator');
        $id = $this->makePlayer('Doomed');
        $this->svc('combatModel')->destroyShip($id);
        $this->assertNull($this->ship($id)['respawn_at']);
        $this->assertSame('permadeath_spectator', $iron->state($id)['penalty']);
        $this->assertSame('PERMADEATH', $iron->restart($id)['code']);

        // NPCs are never eliminated (they respawn as usual), but their planets turn derelict too.
        $npc = $this->makePlayer('Raider', ['is_npc' => true]);
        $outpost = $this->planet('Outpost', $npc);
        $this->svc('combatModel')->destroyShip($npc);
        $this->assertNull($this->ship($npc)['eliminated_at']);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT derelict FROM planets WHERE planet_id = :p', ['p' => $outpost])['derelict']);
    }

    public function testDerelictPlanetIsFairGameAndCapturingEndsDerelict(): void
    {
        $this->makeUniverse(8);
        $this->ironmanOn();
        $gone = $this->makePlayer('Gone');
        $p = $this->planet('Ruin', $gone, 0);
        $this->svc('combatModel')->destroyShip($gone);

        // A protected newcomer may fight a derelict planet without giving up protection.
        $rookie = $this->makePlayer('Rookie', ['sector' => 6, 'protection_state' => 'protected', 'ship_fighters' => 500, 'turns' => 100]);
        $r = $this->svc('combatService')->attackPlanet($this->ship($rookie), $p);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame('protected', $this->ship($rookie)['protection_state']);
        $planet = $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :p', ['p' => $p]);
        $this->assertSame($rookie, (int)$planet['owner'], 'no fighters left: captured');
        $this->assertFalse((bool)$planet['derelict']);
    }

    public function testKnockedOutPlayersDefencesGoRogueAndAttackEveryone(): void
    {
        $this->makeUniverse(8);
        $this->ironmanOn('cooldown_reset', 0);
        $combat = $this->svc('combatModel');
        $owner = $this->makePlayer('Owner', ['team' => 5]);
        $mate = $this->makePlayer('Mate', ['team' => 5, 'sector' => 3, 'hull' => 10]);
        $fighters = $this->defence($owner, 3, 'F', 500);
        $mines = $this->defence($owner, 3, 'M', 10);
        $npc = $this->makePlayer('Raider', ['is_npc' => true]);
        $npcFighters = $this->defence($npc, 4, 'F', 100);

        // While the owner plays, their team-mate passes safely; the sector is not hostile to the team.
        $this->assertFalse($combat->checkSectorFighters($this->ship($mate), 3)['attacked']);
        $this->assertFalse($this->svc('protectionService')->hostileDefencesIn(3, $this->ship($mate)));

        $combat->destroyShip($owner);
        $combat->destroyShip($npc);
        $this->assertNotNull($this->db()->fetchOne('SELECT rogue_since FROM sector_defence WHERE defence_id = :d', ['d' => $fighters])['rogue_since']);
        $this->assertNotNull($this->db()->fetchOne('SELECT rogue_since FROM sector_defence WHERE defence_id = :d', ['d' => $mines])['rogue_since']);
        $this->assertNull($this->db()->fetchOne('SELECT rogue_since FROM sector_defence WHERE defence_id = :d', ['d' => $npcFighters])['rogue_since'], 'NPC defences stay theirs');

        // Rogue: they attack the old team-mate, and credit no owner.
        $hit = $combat->checkSectorFighters($this->ship($mate), 3);
        $this->assertTrue($hit['attacked']);
        $this->assertNull($hit['owner_id']);
        $this->assertTrue($this->svc('protectionService')->hostileDefencesIn(3, $this->ship($mate)));
        $mineHit = null;
        for ($i = 0; $i < 50 && !($mineHit['hit'] ?? false); $i++) {
            $mineHit = $combat->checkMines($mate, 3, 10);   // 10 mines: 80% hit chance per try
        }
        $this->assertTrue($mineHit['hit'], 'rogue mines hit the old team-mate');

        // The owner's own new ship is a stranger to them too, and cannot recall or reinforce them.
        $this->assertTrue($this->svc('ironmanService')->restart($owner)['success']);
        $this->db()->execute("UPDATE ships SET sector = 3, protection_state = 'none', ship_fighters = 200, turns = 100 WHERE ship_id = :id", ['id' => $owner]);
        $this->assertTrue($combat->checkSectorFighters($this->ship($owner), 3)['attacked']);
        $r = $this->svc('combatService')->deployDefence($this->ship($owner), 'F', 200, true);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $rows = $this->db()->fetchAll("SELECT defence_id, rogue_since FROM sector_defence WHERE ship_id = :o AND defence_type = 'F'", ['o' => $owner]);
        $live = array_values(array_filter($rows, fn($row) => $row['rogue_since'] === null));
        $this->assertTrue(count($live) <= 1 && !in_array($fighters, array_column($live, 'defence_id')), 'new fighters are a row of their own');
        $left = (int)($this->db()->fetchOne('SELECT quantity FROM sector_defence WHERE defence_id = :d', ['d' => $fighters])['quantity'] ?? 0);
        $this->assertTrue($left < 500, 'the new fighters fought the rogue ones');

        // Cleared after rogue_defence_hours by the scheduler; 0 hours keeps them.
        $this->db()->execute("UPDATE sector_defence SET rogue_since = now() - interval '25 hours' WHERE rogue_since IS NOT NULL");
        $this->ironmanOn('cooldown_reset', 0, 0);
        $this->assertSame(0, $this->svc('ironmanService')->clearRogueDefences());
        $this->ironmanOn('cooldown_reset', 0, 24);
        $tasks = new \BNT\Core\SchedulerTasks($this->db(), self::$config);
        $tasks->setIronman($this->svc('ironmanService'));
        $this->assertContains('rogue defences', $tasks->degradeFighters());
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM sector_defence WHERE rogue_since IS NOT NULL')['n']);
        $this->assertNotNull($this->db()->fetchOne('SELECT 1 AS x FROM sector_defence WHERE defence_id = :d', ['d' => $npcFighters]));
    }

    public function testDestroyedShipsLeaveSalvageForTheKillerFirstThenAnyone(): void
    {
        $this->makeUniverse(8);
        $salvage = $this->svc('salvageService');
        $combat = $this->svc('combatModel');

        // Ironman off: no salvage.
        $plain = $this->makePlayer('Plain', ['credits' => 1000000]);
        $combat->destroyShip($plain, null);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM salvage')['n']);

        $this->ironmanOn();
        $victim = $this->makePlayer('Wreck', ['credits' => 1000000, 'ship_ore' => 1000, 'ship_goods' => 20, 'ship_contraband' => 10,
            'hull' => 2, 'engines' => 1, 'dev_lssd' => true]);
        $killer = $this->makePlayer('Killer', ['turns' => 10]);
        $bystander = $this->makePlayer('Bystander', ['turns' => 10, 'hull' => 5]);
        $elsewhere = $this->makePlayer('Elsewhere', ['sector' => 6, 'turns' => 10]);
        $tech = $salvage->techValue($this->ship($victim));
        $this->assertSame(1000 + 1500 + 1000 + 10000000, $tech, 'upgrade levels at base cost plus the detector');

        $combat->destroyShip($victim, $killer);
        $wreck = $salvage->inSector(5, $bystander);
        $this->assertCount(1, $wreck);
        $w = $wreck[0];
        $this->assertSame(350000 + (int)floor($tech * 0.35), (int)$w['credits']);
        $this->assertSame(350, (int)$w['ore']);
        $this->assertSame(7, (int)$w['goods']);
        $this->assertSame(3, (int)$w['contraband']);
        $this->assertSame($killer, (int)$w['claim_ship_id']);
        $this->assertFalse($w['can_claim'], 'the killer has the first claim');
        $this->assertSame('Killer', $w['claim_name']);
        $this->assertSame(650000, (int)$this->ship($victim)['credits'], 'the dropped share leaves the wreck');
        $this->assertSame(650, (int)$this->ship($victim)['ship_ore']);
        $id = (int)$w['salvage_id'];

        $this->assertSame('SALVAGE_CLAIMED', $salvage->claim($this->ship($bystander), $id)['code']);
        $this->assertSame('WRONG_SECTOR', $salvage->claim($this->ship($elsewhere), $id)['code']);
        $this->assertSame('SALVAGE_NOT_FOUND', $salvage->claim($this->ship($killer), 999)['code']);

        // The killer scoops what fits: all the credits, cargo up to the free holds; the rest stays.
        $this->db()->execute('UPDATE ships SET ship_ore = 0, ship_organics = 0, ship_goods = 0, ship_energy = 0, ship_colonists = 0 WHERE ship_id = :id', ['id' => $killer]);
        $holds = \BNT\Services\TradeService::holds(0, 'balanced');
        $this->db()->execute('UPDATE ships SET ship_ore = :o WHERE ship_id = :id', ['o' => $holds - 100, 'id' => $killer]);
        $before = $this->ship($killer);
        $r = $salvage->claim($before, $id);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue($r['left']);
        $this->assertContains('from the wreck of Wreck', $r['message']);
        $after = $this->ship($killer);
        $this->assertSame((int)$before['credits'] + (int)$w['credits'], (int)$after['credits']);
        $this->assertSame((int)$before['ship_ore'] + 100, (int)$after['ship_ore'], 'only 100 free holds');
        $this->assertSame((int)$before['turns'] - 1, (int)$after['turns']);
        $left = $this->db()->fetchOne('SELECT * FROM salvage WHERE salvage_id = :id', ['id' => $id]);
        $this->assertSame(0, (int)$left['credits']);
        $this->assertSame(250, (int)$left['ore']);

        // After the first claim runs out, anyone in the sector may scoop the rest; an empty wreck is gone.
        $this->db()->execute("UPDATE salvage SET claim_until = now() - interval '1 minute'");
        $this->assertTrue($salvage->inSector(5, $bystander)[0]['can_claim']);
        $this->assertTrue($salvage->claim($this->ship($bystander), $id)['success']);
        $this->assertNull($this->db()->fetchOne('SELECT 1 AS x FROM salvage WHERE salvage_id = :id', ['id' => $id]));

        // A wreck nobody made (defences, NPCs) is open to anyone at once, and it expires.
        $npc = $this->makePlayer('Raider', ['is_npc' => true, 'credits' => 5000]);
        $combat->destroyShip($npc);
        $open = $salvage->inSector(5, $bystander);
        $this->assertCount(1, $open);
        $this->assertTrue($open[0]['can_claim']);
        $this->assertNull($open[0]['claim_ship_id']);
        $this->db()->execute("UPDATE salvage SET expires_at = now() - interval '1 minute'");
        $this->assertSame([], $salvage->inSector(5, $bystander));
        $tasks = new \BNT\Core\SchedulerTasks($this->db(), self::$config);
        $tasks->setSalvage($salvage);
        $this->assertContains('cleared 1 expired salvage', $tasks->degradeFighters());

        // Ship combat names the winner as killer.
        $a = $this->makePlayer('Hunter', ['sector' => 6, 'turns' => 10, 'beams' => 30, 'torp_launchers' => 30, 'torps' => 5000, 'ship_fighters' => 5000]);
        $b = $this->makePlayer('Prey', ['sector' => 6, 'armor_pts' => 1, 'ship_fighters' => 0, 'credits' => 10000]);
        for ($i = 0; $i < 10 && !$this->ship($b)['ship_destroyed']; $i++) {
            $this->svc('combatService')->attackShip($this->ship($a), $b);
        }
        $this->assertTrue((bool)$this->ship($b)['ship_destroyed']);
        $this->assertSame($a, (int)$salvage->inSector(6, $a)[0]['claim_ship_id']);
    }
}
