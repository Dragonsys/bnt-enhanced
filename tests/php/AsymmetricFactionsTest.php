<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Models\Team;
use BNT\Services\AsymmetricFactions;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;

/** Asymmetric Factions: the two locked sides, their Capitals and relays, side assignment and the win. */
final class AsymmetricFactionsTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start an Asymmetric Factions round with its sides placed, and rebuild the services as the next request would. */
    private function factionsRound(int $relays = 3, int $fighters = 1000): int
    {
        $settings = ['round_hours' => 720, 'relays' => $relays, 'capital_fighters' => $fighters * 5, 'relay_fighters' => $fighters];
        $id = GameRules::startRound(self::$db, 'asymmetric_factions', $settings, 'random_web', []);
        self::$svc = Services::create(self::$config, self::$db);
        $this->factions()->seed($id, $settings);
        return $id;
    }

    private function factions(): AsymmetricFactions
    {
        return self::$svc['asymmetricFactions'];
    }

    private function win(): WinConditions
    {
        return self::$svc['winConditions'];
    }

    private function round(): array
    {
        return self::$db->fetchOne('SELECT * FROM rounds ORDER BY round_id DESC LIMIT 1');
    }

    private function planets(string $side, string $role): array
    {
        return self::$db->fetchAll('SELECT * FROM planets WHERE faction_side = :s AND faction_role = :r ORDER BY planet_id', ['s' => $side, 'r' => $role]);
    }

    public function testFactionsIsAvailableWithItsSettings(): void
    {
        $this->assertTrue(GameRules::modes()['asymmetric_factions']['available']);
        $this->assertSame(array_merge(GameRules::COMMON, ['relays', 'capital_fighters', 'relay_fighters']), GameRules::settingsFor('asymmetric_factions'));
        $s = GameRules::normalise('asymmetric_factions', [], self::$config)['settings'];
        $this->assertSame([720, 3, 50000, 10000], [$s['round_hours'], $s['relays'], $s['capital_fighters'], $s['relay_fighters']]);
        $this->assertSame('INVALID_ROUND_SETTING', GameRules::normalise('asymmetric_factions', ['relays' => '0'], self::$config)['code']);
    }

    public function testSidesAreSeededAndPlayersDealtOut(): void
    {
        $this->makeUniverse(12);
        $ada = $this->makePlayer('Ada', ['credits' => 5000000]);
        $bo = $this->makePlayer('Bo');
        $old = self::$svc['shipModel']->find($ada);
        $id = $this->factionsRound();
        $round = $this->round();
        $this->assertTrue((int)$round['empire_team'] > 0 && (int)$round['rebel_team'] > 0);
        $this->assertSame(['The Empire', 'The Rebellion'], array_column(self::$db->fetchAll(
            'SELECT team_name FROM teams WHERE id IN (:e, :r) ORDER BY id', ['e' => $round['empire_team'], 'r' => $round['rebel_team']]), 'team_name'));

        // The Empire in the core nearest sector 1 (sector 2 is FedSpace), the Rebellion far out on the rim.
        $this->assertSame([3], array_map('intval', array_column($this->planets('empire', 'capital'), 'sector_id')));
        $this->assertSame([4, 5, 6], array_map('intval', array_column($this->planets('empire', 'relay'), 'sector_id')));
        $this->assertSame([12], array_map('intval', array_column($this->planets('rebels', 'capital'), 'sector_id')));
        $rebelRelays = array_map('intval', array_column($this->planets('rebels', 'relay'), 'sector_id'));
        $this->assertSame(3, count($rebelRelays));
        foreach ($rebelRelays as $sector) {
            $this->assertTrue($sector >= 8 && $sector <= 11, "rebel relay in the outer half (sector $sector)");
        }
        $this->assertSame([5000, 1000], [(int)$this->planets('rebels', 'capital')[0]['fighters'], (int)$this->planets('rebels', 'relay')[0]['fighters']]);

        // Each side's command NPC owns its planets, founds its team and waits on its Capital.
        $command = self::$db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $this->planets('empire', 'capital')[0]['owner']]);
        $this->assertSame(['Imperial Command', true, (int)$round['empire_team']], [$command['character_name'], (bool)$command['is_npc'], (int)$command['team']]);
        $this->assertTrue((bool)$command['on_planet']);
        $this->assertSame((int)$command['ship_id'], (int)self::$db->fetchOne('SELECT creator FROM teams WHERE id = :t', ['t' => $round['empire_team']])['creator']);

        // Players are dealt out strongest first, the Rebellion first on a tie; each gets the side's ship and start.
        $a = self::$svc['shipModel']->find($ada);
        $b = self::$svc['shipModel']->find($bo);
        $this->assertSame([(int)$round['rebel_team'], 12], [(int)$a['team'], (int)$a['sector']]);
        $this->assertSame([(int)$round['empire_team'], 1], [(int)$b['team'], (int)$b['sector']]);
        $this->assertSame([(int)$old['engines'] + 2, (int)$old['cloak'] + 2, (int)$old['hull']], [(int)$a['engines'], (int)$a['cloak'], (int)$a['hull']]);
        $this->assertSame((int)$old['hull'] + 2, (int)$b['hull']);
        $this->assertSame($id, (int)$round['round_id']);
    }

    public function testNewCaptainsJoinTheSmallerSideAndTeamsAreLocked(): void
    {
        $this->makeUniverse(12);
        $this->makePlayer('Ada');
        $this->factionsRound();
        $round = $this->round();
        $cy = $this->makePlayer('Cy');
        $this->assertSame('empire', $this->factions()->assign($cy), 'Ada flies for the Rebellion: Cy joins the Empire');
        $dee = $this->makePlayer('Dee');
        $this->assertSame('rebels', $this->factions()->assign($dee));
        $this->assertSame((int)$round['rebel_team'], (int)self::$svc['shipModel']->find($dee)['team']);

        $teams = new Team(self::$db);
        $teams->setFactions($this->factions());
        $this->assertTrue($teams->locked());
        $this->assertNull($teams->create($cy, 'Breakaways'));
        $this->assertFalse($teams->addMember($dee, (int)$round['empire_team']));
        $this->assertSame((int)$round['rebel_team'], (int)self::$svc['shipModel']->find($dee)['team']);

        // Outside the mode nothing is locked and nobody is assigned.
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        $this->assertFalse($teams->locked());
        $this->assertNull($this->factions()->assign($dee));
    }

    public function testACapitalIsShieldedWhileItsSideHoldsARelay(): void
    {
        $this->makeUniverse(12);
        $this->makePlayer('Ada');
        $bo = $this->makePlayer('Bo');
        $this->factionsRound(2);
        $round = $this->round();
        self::$db->execute('UPDATE ships SET sector = 12, turns = 500 WHERE ship_id = :b', ['b' => $bo]);
        $this->assertSame((int)$round['empire_team'], (int)$this->ship($bo)['team']);
        $capital = (int)$this->planets('rebels', 'capital')[0]['planet_id'];
        $combat = $this->svc('combatService');
        $r = $combat->attackPlanet($this->ship($bo), $capital);
        $this->assertSame('CAPITAL_SHIELDED', $r['code']);
        $this->assertContains('The Rebellion holds 2 relays', $r['text']);

        // The Empire's Capital is shielded from the Rebels too, and its own side cannot attack it at all.
        $ada = (int)self::$db->fetchOne("SELECT ship_id FROM ships WHERE character_name = 'Ada'")['ship_id'];
        $empireCapital = (int)$this->planets('empire', 'capital')[0]['planet_id'];
        self::$db->execute('UPDATE ships SET sector = 3, turns = 500 WHERE ship_id = :a', ['a' => $ada]);
        $this->assertSame('CAPITAL_SHIELDED', $combat->attackPlanet($this->ship($ada), $empireCapital)['code']);
        self::$db->execute('UPDATE ships SET sector = 3 WHERE ship_id = :b', ['b' => $bo]);
        $this->assertSame('TEAM_MEMBER', $combat->attackPlanet($this->ship($bo), $empireCapital)['code']);
        self::$db->execute('UPDATE ships SET sector = 12 WHERE ship_id = :b', ['b' => $bo]);

        // With every relay taken, the Capital is open.
        self::$db->execute("UPDATE planets SET owner = :b WHERE faction_side = 'rebels' AND faction_role = 'relay'", ['b' => $bo]);
        $this->assertNull($this->factions()->shielded($this->planets('rebels', 'capital')[0]));
        $this->assertTrue(($combat->attackPlanet($this->ship($bo), $capital)['code'] ?? null) !== 'CAPITAL_SHIELDED');
        $summary = self::$svc['gameRules']->summary()['factions'];
        $this->assertSame([false, true], [$summary['rebels']['shielded'], $summary['empire']['shielded']]);
    }

    public function testTakingTheEnemyCapitalWins(): void
    {
        $this->makeUniverse(12);
        $this->makePlayer('Ada');
        $bo = $this->makePlayer('Bo');
        $this->factionsRound();
        $this->assertContains('The Empire holds 3 of 3 relays', $this->win()->check());

        // A third party holding a Capital does not end the round; the enemy side does.
        $npc = $this->makePlayer('Pirate', ['is_npc' => true]);
        self::$db->execute("UPDATE planets SET owner = :n WHERE faction_side = 'rebels' AND faction_role = 'capital'", ['n' => $npc]);
        $this->assertContains('Round running', $this->win()->check());
        self::$db->execute("UPDATE planets SET owner = :b WHERE faction_side = 'rebels' AND faction_role = 'capital'", ['b' => $bo]);
        $this->assertSame('Round over: The Empire took the Rebel Capital', $this->win()->check());
        $winner = json_decode($this->round()['winner'], true);
        $this->assertSame(['The Empire', 'capital', ['Bo']], [$winner['name'], $winner['reason'], $winner['members']]);
        $this->assertSame('The Empire', $this->win()->hallOfFame()[0]['winner']['name']);
    }

    public function testTheHigherScoringSideWinsOnTime(): void
    {
        $this->makeUniverse(12);
        $this->makePlayer('Ada', ['credits' => 50000000]);
        $this->makePlayer('Bo');
        $this->factionsRound();
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertSame('Round over: time ran out, The Rebellion wins', $this->win()->check());
        $this->assertSame('time', json_decode($this->round()['winner'], true)['reason']);
    }
}
