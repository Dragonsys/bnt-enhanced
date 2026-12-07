<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\ContrabandService;

/** Smuggling: the universe modifier that switches contraband trading per round (config contraband.enabled is off here). */
final class SmugglingTest extends DbTestCase
{
    private function buyAtABlackMarket(int $shipId): array
    {
        $market = (int)$this->db()->fetchOne('SELECT sector_id FROM universe WHERE is_blackmarket = TRUE ORDER BY sector_id LIMIT 1')['sector_id'];
        $this->db()->execute('UPDATE universe SET port_contraband = 100 WHERE sector_id = :s', ['s' => $market]);
        $this->db()->execute('UPDATE ships SET sector = :s, credits = 1000000, ship_ore = 0, ship_organics = 0, ship_goods = 0,
            ship_energy = 0, ship_colonists = 0 WHERE ship_id = :id', ['s' => $market, 'id' => $shipId]);
        return $this->svc('tradeService')->trade($shipId, 'contraband', 'buy', 2);
    }

    public function testSwitchOpensAndClosesTheBlackMarketsPerRound(): void
    {
        $gen = $this->svc('universeGenerator');
        $cb = $this->svc('contrabandService');
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertFalse($cb->enabled(), 'config contraband.enabled is off in the tests');

        $r = $gen->create(60, 5, 'random_web', ['smuggling' => 1]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('modifiers: Smuggling', $r['message']);
        $this->assertSame(['smuggling' => []], $gen->status()['modifiers']);
        $this->assertTrue($gen->status()['smuggling_enabled']);
        $this->assertTrue($cb->enabled());
        $id = $this->makePlayer('Runner');
        $buy = $this->buyAtABlackMarket($id);
        $this->assertTrue($buy['success'], $buy['error'] ?? '');
        $this->assertSame(2, (int)$this->ship($id)['ship_contraband']);

        // A round without Smuggling closes the markets; contraband already held stays in the hold.
        $this->assertTrue($gen->reset('keep_players', 60, 5)['success']);
        $this->assertFalse($cb->enabled());
        $this->assertFalse($gen->status()['smuggling_enabled']);
        $this->assertSame('CONTRABAND_DISABLED', $this->buyAtABlackMarket($id)['code']);
        $this->assertSame(2, (int)$this->ship($id)['ship_contraband']);

        // Another instance (the next page load) reads the same switch from the database.
        $this->assertTrue($gen->reset('keep_players', 60, 5, 'random_web', ['smuggling' => 1, 'living_galaxy' => 1, 'ironman' => 1])['success']);
        $fresh = new ContrabandService($this->db(), $this->svc('alignmentService'), $this->svc('sectorRules'), self::$config);
        $this->assertTrue($fresh->enabled());
        $this->assertSame('Living Galaxy (NPC population 100%), Smuggling, Sudden Death / Ironman (start over after 24 hours; rogue defences 24 hours; salvage 35%)',
            \BNT\Services\UniverseModifiers::describe($gen->status()['modifiers']));
    }

    public function testUniverseFromBeforeTheModifierFollowsTheConfig(): void
    {
        $this->makeUniverse(8);   // no round switch stored
        $off = new ContrabandService($this->db(), $this->svc('alignmentService'), $this->svc('sectorRules'), self::$config);
        $this->assertFalse($off->enabled());
        $on = new ContrabandService($this->db(), $this->svc('alignmentService'), $this->svc('sectorRules'),
            ['contraband' => ['enabled' => true] + self::$config['contraband']] + self::$config);
        $this->assertTrue($on->enabled());
        $on->setRoundSwitch(false);
        $this->assertFalse($on->enabled(), 'a stored round switch wins over the config');
        $this->assertSame('false', $this->db()->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => ContrabandService::ROUND_KEY])['value']);
    }
}
