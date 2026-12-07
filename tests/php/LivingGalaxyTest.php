<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Living Galaxy: the universe modifier that switches the NPC factions per round, with a population and LLM setting. */
final class LivingGalaxyTest extends DbTestCase
{
    public function testSwitchIsCheckedStoredAndSetsTheNpcFramework(): void
    {
        $gen = $this->svc('universeGenerator');
        $npc = $this->svc('npcSettings');
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['living_galaxy' => 1, 'living_galaxy_population_percent' => 10])['code']);
        $this->assertSame('INVALID_MODIFIER', $gen->create(30, 5, 'random_web', ['living_galaxy' => 1, 'living_galaxy_population_percent' => 401])['code']);

        $r = $gen->create(30, 5, 'random_web', ['living_galaxy' => 1, 'living_galaxy_population_percent' => 200, 'living_galaxy_llm' => '1']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('modifiers: Living Galaxy (NPC population 200%, LLM on)', $r['message']);
        $this->assertSame(['living_galaxy' => ['population_percent' => 200, 'llm' => true]], $gen->status()['modifiers']);
        $this->assertTrue($npc->npcEnabled());
        $this->assertTrue($npc->llmEnabled());
        $this->assertTrue($gen->status()['npc_enabled']);

        // The population scales every faction: Merchant Guild is 10 per 1,000 sectors.
        $this->assertSame(20, $this->svc('npcService')->targetCount('guild', 1000));

        // Defaults: 100% and no LLM; the hidden "0" of an unticked LLM box switches it off.
        $this->assertTrue($gen->reset('keep_players', 30, 5, 'random_web', ['living_galaxy' => 1, 'living_galaxy_llm' => '0'])['success']);
        $this->assertSame(['living_galaxy' => ['population_percent' => 100, 'llm' => false]], $gen->status()['modifiers']);
        $this->assertFalse($npc->llmEnabled());
        $this->assertSame(10, $this->svc('npcService')->targetCount('guild', 1000));

        // Living Galaxy and Ironman together.
        $r = $gen->reset('keep_players', 30, 5, 'random_web', ['living_galaxy' => 1, 'ironman' => 1]);
        $this->assertContains('modifiers: Living Galaxy (NPC population 100%), Sudden Death / Ironman', $r['message']);
    }

    public function testRoundWithoutLivingGalaxyStandsTheNpcsDownAndTheNextOneBringsThemBack(): void
    {
        $gen = $this->svc('universeGenerator');
        $this->db()->execute('TRUNCATE universe, links, planets RESTART IDENTITY CASCADE');
        $this->assertTrue($gen->create(30, 5, 'random_web', ['living_galaxy' => 1])['success']);
        $guild = $this->svc('npcService')->spawn('guild')['ship_id'];
        $press = $this->svc('npcService')->spawn('press')['ship_id'];
        $player = $this->makePlayer('Human');

        $r = $gen->reset('keep_players', 30, 5);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertFalse($this->svc('npcSettings')->npcEnabled());
        $this->assertFalse($gen->status()['npc_enabled']);
        $this->assertTrue((bool)$this->ship($guild)['ship_destroyed'], 'faction NPCs stand down');
        $this->assertFalse((bool)$this->ship($press)['ship_destroyed'], 'the Galactic Courier stays');
        $this->assertFalse((bool)$this->ship($player)['ship_destroyed']);
        $this->assertSame('NPCs disabled', $this->svc('npcTasks')->population());

        // The next round with Living Galaxy brings the same NPCs back at the next population run.
        $this->assertTrue($gen->reset('keep_players', 30, 5, 'random_web', ['living_galaxy' => 1])['success']);
        $this->assertTrue($this->svc('npcSettings')->npcEnabled());
        $this->svc('npcTasks')->population();
        $this->assertFalse((bool)$this->ship($guild)['ship_destroyed'], 'respawned');
    }
}
