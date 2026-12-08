<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipType;
use BNT\Services\CombatService;

/**
 * Regression tests for the gameplay rules the docs refresh found broken: ship-kill check, planet base on a held
 * attack, ship-type warp jump costs, the Leadership skill and skill points for a kill.
 * (The web planet transfer's cargo space is covered in WebSmokeTest.)
 */
class ShipTypeAndSkillRulesTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    /** A plain ship with nothing that would let it escape, cloak or shoot back hard. */
    private function plain(array $extra = []): array
    {
        return $extra + ['engines' => 0, 'cloak' => 0, 'sensors' => 0, 'shields' => 0, 'beams' => 0, 'torps' => 0,
            'ship_fighters' => 0, 'dev_emerwarp' => 0, 'turns' => 100];
    }

    // ------------------------------------------------------------ bug 1: kill check after the damage multiplier

    public function testScaledDamageKillsOnlyWhenItUsesUpTheRemainingArmourPoints(): void
    {
        // Warship x1.5: beams 5 = 759, less 100 for shields level 0 = 659, scaled to 988.
        $a = $this->makePlayer('Warship', $this->plain(['sector' => 6, 'ship_type' => 'warship', 'beams' => 5]));
        $tough = $this->makePlayer('Tough', $this->plain(['sector' => 6, 'armor' => 10, 'armor_pts' => 5000]));
        $r = $this->svc('combatService')->attackShip($this->ship($a), $tough);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertSame('damaged', $r['data']['outcome'], 'old rule compared 988 with the armour level (10) and killed it');
        $this->assertSame(988, $r['data']['damage']);
        $this->assertFalse((bool)$this->ship($tough)['ship_destroyed']);
        $this->assertSame(5000 - 988, (int)$this->ship($tough)['armor_pts']);

        $weak = $this->makePlayer('Weak', $this->plain(['sector' => 6, 'armor' => 10, 'armor_pts' => 900]));
        $r = $this->svc('combatService')->attackShip($this->ship($a), $weak);
        $this->assertSame('destroyed', $r['data']['outcome'], '988 scaled damage uses up 900 armour points');
        $this->assertTrue((bool)$this->ship($weak)['ship_destroyed']);
    }

    public function testDestroysShipMatchesTheUnscaledRule(): void
    {
        $combat = $this->svc('combatModel');
        $this->assertFalse($combat->destroysShip(['armor' => 0, 'armor_pts' => 500], 0));
        $this->assertTrue($combat->destroysShip(['armor' => 0, 'armor_pts' => 500], 101), 'past the level-0 cap of 100');
        $this->assertFalse($combat->destroysShip(['armor' => 10, 'armor_pts' => 500], 499));
        $this->assertTrue($combat->destroysShip(['armor' => 10, 'armor_pts' => 500], 500));
    }

    // ------------------------------------------------------------ bug 2: base kept when the defences hold

    private function basePlanet(int $owner): int
    {
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner, fighters, torps, base) VALUES ('Bastion', 6, :o, 0, 0, TRUE)",
            ['o' => $owner]);
        return (int)$this->db()->fetchOne("SELECT planet_id FROM planets WHERE planet_name = 'Bastion'")['planet_id'];
    }

    public function testPlanetKeepsItsBaseWhenTheDefencesHold(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $planet = $this->basePlanet($owner);
        $raider = $this->makePlayer('Raider', $this->plain(['sector' => 6, 'ship_fighters' => 10]));
        $r = $this->svc('combatService')->attackPlanet($this->ship($raider), $planet);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertContains('defenses hold', $r['text']);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT base FROM planets WHERE planet_id = :p', ['p' => $planet])['base'],
            'a held attack must not remove the base');
    }

    public function testDefeatedPlanetLosesItsBase(): void
    {
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $planet = $this->basePlanet($owner);
        // beams 12 = 12975 damage, more than the base's 10000 defence
        $raider = $this->makePlayer('Raider', $this->plain(['sector' => 6, 'ship_fighters' => 10, 'beams' => 12, 'armor_pts' => 5000]));
        $r = $this->svc('combatService')->attackPlanet($this->ship($raider), $planet);
        $this->assertContains('base destroyed', $r['text']);
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT base FROM planets WHERE planet_id = :p', ['p' => $planet])['base']);
    }

    public function testDamageMultiplierDecidesPlanetFightsAndIsLogged(): void
    {
        // beams 11 = 8650 + 10 fighters x 2 = 8670: short of a base's 10000 defence, but a Warship's x1.5 makes 13005.
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $planet = $this->basePlanet($owner);
        $loadout = ['sector' => 6, 'ship_fighters' => 10, 'beams' => 11, 'armor_pts' => 5000];
        $damageLogged = fn(int $id) => (int)$this->db()->fetchOne(
            "SELECT damage_dealt FROM attack_logs WHERE attacker_id = :a AND attack_type = 'planet' ORDER BY log_id DESC LIMIT 1",
            ['a' => $id])['damage_dealt'];

        $balanced = $this->makePlayer('Balanced', $this->plain($loadout));
        $r = $this->svc('combatService')->attackPlanet($this->ship($balanced), $planet);
        $this->assertContains('defenses hold', $r['text']);
        $this->assertSame(8670, $r['data']['damage']);
        $this->assertSame(8670, $damageLogged($balanced), 'planet attacks used to log 0 damage');

        $warship = $this->makePlayer('Warship', $this->plain($loadout + ['ship_type' => 'warship']));
        $r = $this->svc('combatService')->attackPlanet($this->ship($warship), $planet);
        $this->assertContains('base destroyed', $r['text'], 'the Warship multiplier used to be ignored against planets');
        $this->assertSame(13005, $r['data']['damage']);
        $this->assertSame(13005, $damageLogged($warship));
        $this->assertFalse((bool)$this->db()->fetchOne('SELECT base FROM planets WHERE planet_id = :p', ['p' => $planet])['base']);
    }

    // ------------------------------------------------------------ bug 3: ship-type warp jump costs

    public function testJumpChargeCarriesFractionsOver(): void
    {
        $this->assertSame(['turns' => 1, 'credit' => 50], ShipType::jumpCharge('scout', 1));
        $this->assertSame(['turns' => 0, 'credit' => 0], ShipType::jumpCharge('scout', 1, 50));
        $this->assertSame(1, ShipType::jumpTurns('balanced', 1));
        $this->assertSame(['turns' => 2, 'credit' => 80], ShipType::jumpCharge('merchant', 1));
        $this->assertSame(['turns' => 2, 'credit' => 50], ShipType::jumpCharge('warship', 1));

        // Over many jumps each type pays its multiplier.
        foreach (['scout' => 5, 'merchant' => 12, 'warship' => 15, 'balanced' => 10] as $type => $turnsFor10) {
            $credit = 0;
            $paid = 0;
            for ($i = 0; $i < 10; $i++) {
                $c = ShipType::jumpCharge($type, 1, $credit);
                $paid += $c['turns'];
                $credit = $c['credit'];
                $this->assertTrue($credit >= 0 && $credit < 100, "$type credit stays a part of a turn");
            }
            $this->assertSame($turnsFor10, $paid, "$type pays $turnsFor10 turns for 10 jumps one at a time");
            $this->assertSame($turnsFor10, ShipType::jumpTurns($type, 10), "$type pays $turnsFor10 turns for 10 jumps at once");
        }
    }

    public function testWarpMovesChargeTheShipTypeTurnCost(): void
    {
        $expect = ['scout' => 2, 'merchant' => 5, 'warship' => 6, 'balanced' => 4]; // 4 jumps from sector 5 to 9
        foreach ($expect as $type => $turns) {
            $id = $this->makePlayer(ucfirst($type), ['sector' => 5, 'turns' => 100, 'ship_type' => $type]);
            $plot = $this->svc('navigationService')->plot($this->ship($id), 9);
            $this->assertSame($turns, $plot['turns_needed'], "$type plot");
            $r = $this->svc('navigationService')->travel($this->ship($id), 9);
            $this->assertTrue($r['arrived'], $r['message'] ?? '');
            $this->assertSame(100 - $turns, (int)$this->ship($id)['turns'], "$type turns after 4 jumps");
            $this->assertSame($turns, (int)$r['turns_used']);
        }

        // A scout's half-paid turn lets it make its next jump with no turns left.
        $scout = $this->makePlayer('Last Gasp', ['sector' => 5, 'turns' => 1, 'ship_type' => 'scout']);
        $this->assertTrue($this->svc('movementService')->move($this->ship($scout), 6)['success']);
        $this->assertSame(0, (int)$this->ship($scout)['turns']);
        $this->assertSame(50, (int)$this->ship($scout)['turn_credit']);
        $this->assertTrue($this->svc('movementService')->move($this->ship($scout), 7)['success'], 'paid for by the credit');
        $this->assertSame(0, (int)$this->ship($scout)['turn_credit']);
        $this->assertSame('INSUFFICIENT_TURNS', $this->svc('movementService')->move($this->ship($scout), 8)['code']);

        // A warship with 1 turn cannot make a 1.5-turn jump.
        $warship = $this->makePlayer('Heavy', ['sector' => 5, 'turns' => 1, 'ship_type' => 'warship']);
        $this->assertSame('INSUFFICIENT_TURNS', $this->svc('movementService')->move($this->ship($warship), 6)['code']);
    }

    // ------------------------------------------------------------ bug 4: Leadership

    private function team(int $founder, array $members): void
    {
        $this->db()->execute("INSERT INTO teams (id, team_name, creator) VALUES (1, 'Guild', :c)", ['c' => $founder]);
        foreach ([$founder, ...$members] as $id) {
            $this->db()->execute('UPDATE ships SET team = 1 WHERE ship_id = :id', ['id' => $id]);
        }
    }

    public function testLeadershipImprovesPortPricesForTeammatesInTheSameSector(): void
    {
        $leader = $this->makePlayer('Leader', ['sector' => 5, 'skill_leadership' => 40, 'skill_trading' => 0]); // 10%
        $trader = $this->makePlayer('Trader', ['sector' => 5, 'skill_trading' => 20]);                         // 10%
        $loner = $this->makePlayer('Loner', ['sector' => 5, 'skill_trading' => 20]);
        $this->team($leader, [$trader]);
        $trade = $this->svc('tradeService');

        $this->assertSame(10.0, $trade->bonusFor($this->ship($loner)), 'no team, own trading skill only');
        $this->assertSame(20.0, $trade->bonusFor($this->ship($trader)), 'own 10% + leader\'s 10%');
        $this->assertSame(0.0, $trade->bonusFor($this->ship($leader)), 'a leader does not boost itself');

        $this->db()->execute('UPDATE ships SET sector = 6 WHERE ship_id = :id', ['id' => $leader]);
        $this->assertSame(10.0, $trade->bonusFor($this->ship($trader)), 'leader in another sector');

        $this->db()->execute('UPDATE ships SET sector = 5, skill_leadership = 100 WHERE ship_id = :id', ['id' => $leader]);
        $this->db()->execute('UPDATE ships SET skill_trading = 100 WHERE ship_id = :id', ['id' => $trader]);
        $this->assertSame(50.0, $trade->bonusFor($this->ship($trader)), 'trading 50% + leadership 25% is capped at 50%');

        // The bonus reaches a real trade: at sector 5's goods port the teammate pays less than the loner.
        $this->db()->execute('UPDATE ships SET skill_trading = 0, credits = 100000, ship_goods = 0, ship_ore = 0, ship_organics = 0,
            ship_energy = 0, ship_colonists = 0 WHERE ship_id IN (:a, :b)', ['a' => $trader, 'b' => $loner]);
        $spent = function (int $id) use ($trade): int {
            $before = (int)$this->ship($id)['credits'];
            $trade->trade($id, 'goods', 'buy', 10);
            return $before - (int)$this->ship($id)['credits'];
        };
        $alone = $spent($loner);
        $withTeam = $spent($trader);
        $this->assertTrue($alone > 0, 'the loner bought goods');
        $this->assertTrue($withTeam < $alone, "cheaper with a leader alongside ($withTeam vs $alone)");
    }

    // ------------------------------------------------------------ bug 6: skill points for a kill

    public function testDestroyingAShipAwardsThreeSkillPoints(): void
    {
        $a = $this->makePlayer('Ace', $this->strong(['sector' => 6, 'skill_points' => 0]));
        $b = $this->makePlayer('Target', ['sector' => 6]);
        $r = $this->svc('combatService')->attackShip($this->ship($a), $b);
        $this->assertSame('destroyed', $r['data']['outcome'], $r['text']);
        $this->assertSame(CombatService::KILL_SKILL_POINTS, (int)$this->ship($a)['skill_points']);
        $this->assertSame(3, CombatService::KILL_SKILL_POINTS);
    }
}
