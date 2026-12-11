<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\RuleNotices;

/** The round's rules shown where they matter (GitHub issue #95). */
class RuleNoticesTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    /** Start a round and rebuild the services as the next request would. */
    private function round(string $mode, array $settings = [], array $modifiers = []): RuleNotices
    {
        GameRules::startRound(self::$db, $mode, $settings + ['round_hours' => 720], 'random_web', $modifiers);
        self::$svc = Services::create(self::$config, self::$db);
        return $this->svc('ruleNotices');
    }

    private function keys(array $rules): array
    {
        return array_column($rules, 'key');
    }

    public function testPagesAreFoundFromTheRequestPath(): void
    {
        $this->assertSame('main', RuleNotices::pageFor('/main?sector=4'));
        $this->assertSame('combat', RuleNotices::pageFor('/combat'));
        $this->assertSame('planet', RuleNotices::pageFor('/planet/12'));
        $this->assertSame('planet', RuleNotices::pageFor('/planet/manage/12'));
        $this->assertSame(null, RuleNotices::pageFor('/planets'));
        $this->assertSame(null, RuleNotices::pageFor('/messages'));
    }

    public function testAStandardRoundHasNoRules(): void
    {
        $n = $this->round('standard');
        $this->assertSame([], $n->all());
        $this->assertSame([], $n->forPage('combat', ['sector' => 3]));
    }

    public function testEachModeAndModifierAddsItsRuleToItsPages(): void
    {
        $n = $this->round('cold_war', ['ceasefire_percent' => 50, 'upgrade_cost_percent' => 200], [
            'ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'salvage_percent' => 35, 'salvage_claim_minutes' => 30],
            'scarcity' => ['quota_min' => 1000, 'quota_max' => 2000, 'restock_percent' => 40],
            'fuel_starved' => ['energy_per_jump' => 15, 'drift_multiplier' => 4],
        ]);
        $rules = array_column($n->all(), null, 'key');
        $this->assertSame(['no_pvp', 'ironman_ranking', 'ironman', 'salvage', 'upgrade_prices', 'fuel_starved', 'scarcity'], array_keys($rules));
        $this->assertContains('uses 15 energy', $rules['fuel_starved']['text']);
        $this->assertContains('takes 4 times as many turns', $rules['fuel_starved']['text']);
        $this->assertContains('ceasefire holds for another', $rules['no_pvp']['text']);
        $this->assertContains('starts over after 1 day', $rules['ironman']['text']);
        $this->assertContains('35% of its cargo', $rules['salvage']['text']);
        $this->assertSame('Ship upgrades cost 200% of the normal price this round.', $rules['upgrade_prices']['text']);
        $this->assertContains('restock at 40%', $rules['scarcity']['text']);

        $this->assertSame(['no_pvp', 'ironman', 'salvage'], $this->keys($n->forPage('combat', ['sector' => 3])));
        $this->assertSame(['ironman', 'fuel_starved'], $this->keys($n->forPage('devices', ['sector' => 3])));
        $this->assertSame(['ironman_ranking'], $this->keys($n->forPage('traderoutes', ['sector' => 3])));
        $this->assertSame(['upgrade_prices'], $this->keys($n->forPage('upgrades', ['sector' => 3])));
        $this->assertSame(['fuel_starved', 'scarcity'], $this->keys($n->forPage('port', ['sector' => 3])));
        $this->assertSame(['fuel_starved'], $this->keys($n->forPage('main', ['sector' => 3])));

        $n = $this->round('pirate_bounty_target', [], ['ironman' => ['death_penalty' => 'permadeath_spectator', 'salvage_percent' => 0]]);
        $rules = array_column($n->all(), null, 'key');
        $this->assertSame(['ironman_ranking', 'ironman', 'infamy_trade', 'infamy_piracy'], array_keys($rules));
        $this->assertContains('is out for the rest of the round', $rules['ironman']['text']);
        $this->assertContains('raises the price on your head', $rules['infamy_piracy']['text']);

        $this->assertSame(['no_pvp'], $this->keys($this->round('xenobe_last_stand')->all()));
        $this->assertSame(['factions'], $this->keys($this->round('asymmetric_factions')->all()));

        // An ended round shows nothing.
        self::$db->execute("UPDATE rounds SET state = 'ended'");
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertSame([], $this->svc('ruleNotices')->all());
    }

    public function testCitadelControlWarnsInTheContestedSector(): void
    {
        $this->makeUniverse(6);
        $n = $this->round('citadel_control');
        $this->assertSame(['citadel'], $this->keys($n->all()));
        $this->assertSame(['citadel'], $this->keys($n->forPage('combat', ['sector' => 4])));
        $this->assertSame(['citadel_here'], $this->keys($n->forPage('main', ['sector' => 1])));
        $this->assertSame([], $n->forPage('main', ['sector' => 4]));
    }

    public function testSmugglersSeeTheScanRiskOfTheSectorsAhead(): void
    {
        $this->makeUniverse(6);
        $this->round('standard');
        $this->svc('contrabandService')->setRoundSwitch(true);
        self::$svc = Services::create(self::$config, self::$db);
        $n = $this->svc('ruleNotices');
        $this->assertSame(['smuggling'], $this->keys($n->all()));
        $this->assertSame(['smuggling'], $this->keys($n->forPage('devices', ['sector' => 3])));

        // Sector 3 links to 2 (Federation space) and 4 (not scanned).
        $me = $this->makePlayer('Runner', ['sector' => 3, 'ship_contraband' => 25, 'dev_shieldedholds' => 1]);
        $notes = $n->forPage('main', $this->ship($me));
        $this->assertSame(['smuggling_risk'], $this->keys($notes));
        $this->assertContains('You carry 15 ', $notes[0]['text'], '10 units hidden in the shielded hold');
        $this->assertContains('Scanned sectors linked from here: 2 (Federation space, 60%)', $notes[0]['text']);

        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $me]);
        $this->assertContains('No sector linked from here is scanned', $n->forPage('main', $this->ship($me))[0]['text']);
        // Everything hidden: no warning.
        $this->db()->execute('UPDATE ships SET ship_contraband = 10 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame([], $n->forPage('main', $this->ship($me)));
    }
}
