<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\PlanetEditor;
use BNT\Services\PlanetIndependenceService;

/** Admin -> Planets -> Edit (issue #216). */
class PlanetEditorTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function editor(): PlanetEditor
    {
        return new PlanetEditor($this->db(), self::$config);
    }

    private function makePlanet(string $name = 'Test World', int $sector = 5, ?int $owner = null, array $over = []): int
    {
        $over += ['planet_name' => $name, 'sector_id' => $sector, 'owner' => $owner];
        $cols = array_keys($over);
        $this->db()->execute('INSERT INTO planets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_map(static fn($c) => ":$c", $cols)) . ')', $over);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function planet(int $id): array
    {
        return $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $id]);
    }

    /** The whole form, as the page posts it, with some values replaced. */
    private function form(int $id, array $over = []): array
    {
        $p = $this->planet($id);
        $form = ['planet_name' => $p['planet_name'], 'owner' => $p['owner'] === null ? '' : (string)$p['owner'], 'sector' => (string)$p['sector_id'],
            'colonists' => (string)$p['colonists'], 'fighters' => (string)$p['fighters'], 'torps' => (string)$p['torps'],
            'base_present' => '1', 'defeated_present' => '1'];
        foreach (array_keys(PlanetEditor::STORES) as $c) {
            $form[$c] = (string)$p[$c];
        }
        foreach (array_keys(PlanetEditor::PRODUCTION) as $c) {
            $form[$c] = rtrim(rtrim(number_format((float)$p[$c], 2, '.', ''), '0'), '.');
        }
        if (!empty($p['base'])) {
            $form['base'] = '1';
        }
        if (!empty($p['defeated'])) {
            $form['defeated'] = '1';
        }
        return $over + $form;
    }

    public function testChangesEveryFieldTogether(): void
    {
        $owner = $this->makePlayer('Colonel Owner', ['sector' => 3]);
        $id = $this->makePlanet('Old Name', 5, null);
        $r = $this->editor()->apply($id, [
            'csrf_token' => 'x', 'planet_name' => '  New Name  ', 'owner' => (string)$owner, 'sector' => '8', 'colonists' => '123456789012',
            'fighters' => '2147483647', 'torps' => '77', 'base_present' => '1', 'base' => '1', 'defeated_present' => '1',
            'ore' => '10', 'organics' => '20', 'goods' => '30', 'energy' => '40', 'credits' => '9000000000',
            'prod_ore' => '10', 'prod_organics' => '15', 'prod_goods' => '20', 'prod_energy' => '25', 'prod_fighters' => '20', 'prod_torp' => '10',
        ]);
        $this->assertTrue($r['success'], json_encode($r));
        $p = $this->planet($id);
        $this->assertSame(['New Name', $owner, 8, 123456789012, 2147483647, 77, true, false], [$p['planet_name'], (int)$p['owner'], (int)$p['sector_id'],
            (int)$p['colonists'], (int)$p['fighters'], (int)$p['torps'], (bool)$p['base'], (bool)$p['defeated']]);
        $this->assertSame([10, 20, 30, 40, 9000000000], [(int)$p['ore'], (int)$p['organics'], (int)$p['goods'], (int)$p['energy'], (int)$p['credits']]);
        $this->assertSame([10.0, 15.0, 20.0, 25.0, 20.0, 10.0], [(float)$p['prod_ore'], (float)$p['prod_organics'], (float)$p['prod_goods'],
            (float)$p['prod_energy'], (float)$p['prod_fighters'], (float)$p['prod_torp']]);
        $this->assertTrue(isset($r['changed']['planet_name'], $r['changed']['owner'], $r['changed']['prod_ore']));

        // The same form again changes nothing; an unticked checkbox (only its _present marker sent) clears the flag.
        $this->assertSame([], $this->editor()->apply($id, $this->form($id))['changed']);
        $r = $this->editor()->apply($id, $this->form($id, ['base' => '1']) + ['base_present' => '1']);
        $this->assertTrue($r['success']);
        $this->assertTrue((bool)$this->planet($id)['base']);
        unset($r);
        $form = $this->form($id);
        unset($form['base']);
        $this->assertTrue($this->editor()->apply($id, $form)['success']);
        $this->assertFalse((bool)$this->planet($id)['base']);
    }

    public function testFieldsMissingFromTheInputKeepTheirValue(): void
    {
        $id = $this->makePlanet('Partial', 5, null, ['colonists' => 40, 'ore' => 7]);
        $r = $this->editor()->apply($id, ['colonists' => '41']);
        $this->assertTrue($r['success'], json_encode($r));
        $p = $this->planet($id);
        $this->assertSame(['Partial', 41, 7, 5], [$p['planet_name'], (int)$p['colonists'], (int)$p['ore'], (int)$p['sector_id']]);
        $this->assertSame(['Planet not found'], $this->editor()->apply(999999, ['colonists' => '1'])['errors']);
    }

    public function testEachBadValueIsRefusedAndNothingIsSaved(): void
    {
        $id = $this->makePlanet('Stays Put', 5, null, ['colonists' => 40]);
        $cases = [
            'blank name' => [['planet_name' => '   '], 'Name: must be 1 to 100 characters'],
            'long name' => [['planet_name' => str_repeat('n', 101)], 'Name: must be 1 to 100 characters'],
            'array name' => [['planet_name' => ['x']], 'Name: enter text'],
            'text colonists' => [['colonists' => 'many'], 'Colonists: enter a whole number'],
            'decimal colonists' => [['colonists' => '1.5'], 'Colonists: enter a whole number'],
            'negative colonists' => [['colonists' => '-1'], 'Colonists: must be between 0 and'],
            'blank fighters' => [['fighters' => ''], 'Fighters: enter a whole number'],
            'fighters over INTEGER' => [['fighters' => '2147483648'], 'Fighters: must be between 0 and 2,147,483,647'],
            'torps over INTEGER' => [['torps' => '2147483648'], 'Torpedoes: must be between 0 and 2,147,483,647'],
            'negative ore' => [['ore' => '-5'], 'Ore: must be between 0 and'],
            'credits over BIGINT' => [['credits' => '9223372036854775808'], 'Credits: enter a whole number'],
            'text goods' => [['goods' => 'x'], 'Goods: enter a whole number'],
            'sector 1' => [['sector' => '1'], 'Sector: planets cannot be placed in sector 1'],
            'sector 0' => [['sector' => '0'], 'Sector: must be between 1 and'],
            'missing sector' => [['sector' => '9999'], 'Sector: there is no sector 9999'],
            'unknown owner' => [['owner' => '999999'], 'Owner: there is no ship 999999'],
            'text owner' => [['owner' => 'Admiral'], 'Owner: enter a whole number'],
            'negative production' => [['prod_ore' => '-1'], 'Ore production: enter a number from 0 to 100'],
            'production over 100' => [['prod_ore' => '100.01'], 'Ore production: enter a number from 0 to 100'],
            'three decimals' => [['prod_ore' => '20.123'], 'Ore production: enter a number from 0 to 100 with at most two decimals'],
            'text production' => [['prod_goods' => 'lots'], 'Goods production: enter a number'],
        ];
        foreach ($cases as $label => [$over, $expect]) {
            $before = $this->planet($id);
            $r = $this->editor()->apply($id, $over + ['planet_name' => 'Typed Name', 'torps' => '3']);
            $this->assertFalse($r['success'], $label);
            $this->assertContains($expect, implode(' | ', $r['errors']), $label);
            $this->assertSame([], $r['changed'], $label);
            $this->assertSame($before, $this->planet($id), "$label saves nothing");
        }
        // Several problems are all listed.
        $r = $this->editor()->apply($id, ['colonists' => 'x', 'sector' => '9999', 'ore' => '-1']);
        $this->assertCount(3, $r['errors']);
    }

    public function testProductionMustAddUpToExactlyOneHundred(): void
    {
        $id = $this->makePlanet('Producer', 5);
        $before = $this->planet($id);
        $r = $this->editor()->apply($id, ['prod_ore' => '30', 'prod_organics' => '20', 'prod_goods' => '20', 'prod_energy' => '20', 'prod_fighters' => '10', 'prod_torp' => '10']);
        $this->assertFalse($r['success']);
        $this->assertContains('Production: the six shares add up to 110%', implode(' ', $r['errors']));
        $r = $this->editor()->apply($id, ['prod_ore' => '19.99']);   // the other five keep their values, so the total is 99.99
        $this->assertFalse($r['success']);
        $this->assertContains('add up to 99.99%', implode(' ', $r['errors']));
        $this->assertSame($before, $this->planet($id));

        // Whole numbers, and decimals that are exact in single precision, are stored as they are.
        $r = $this->editor()->apply($id, ['prod_ore' => '100', 'prod_organics' => '0', 'prod_goods' => '0', 'prod_energy' => '0', 'prod_fighters' => '0', 'prod_torp' => '0']);
        $this->assertTrue($r['success'], json_encode($r));
        $r = $this->editor()->apply($id, ['prod_ore' => '12.5', 'prod_organics' => '12.5', 'prod_goods' => '25', 'prod_energy' => '25', 'prod_fighters' => '12.25', 'prod_torp' => '12.75']);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(12.75, (float)$this->planet($id)['prod_torp']);
        // Decimals that add up to 100 on paper but not in the database's REAL arithmetic are refused with a reason, never a database error.
        $before = $this->planet($id);
        $r = $this->editor()->apply($id, ['prod_ore' => '6.30', 'prod_organics' => '0.01', 'prod_goods' => '0.01', 'prod_energy' => '0.01', 'prod_fighters' => '0.01', 'prod_torp' => '93.66']);
        $this->assertFalse($r['success']);
        $this->assertContains('do not add up to exactly 100 once stored', implode(' ', $r['errors']));
        $this->assertSame($before, $this->planet($id));
        $odd = ['prod_ore' => '33.33', 'prod_organics' => '33.33', 'prod_goods' => '33.34', 'prod_energy' => '0', 'prod_fighters' => '0', 'prod_torp' => '0'];
        foreach ([$odd, ['prod_ore' => '0.1', 'prod_organics' => '0.2', 'prod_goods' => '0.3', 'prod_energy' => '0.4', 'prod_fighters' => '49', 'prod_torp' => '50'],
                  ['prod_ore' => '16.67', 'prod_organics' => '16.67', 'prod_goods' => '16.67', 'prod_energy' => '16.67', 'prod_fighters' => '16.66', 'prod_torp' => '16.66']] as $values) {
            $r = $this->editor()->apply($id, $values);
            $this->assertTrue($r['success'] || str_contains(implode(' ', $r['errors']), 'once stored'), json_encode($r));
            if ($r['success']) {
                $sum = (float)$this->db()->fetchOne('SELECT (prod_ore + prod_organics + prod_goods + prod_energy + prod_fighters + prod_torp) AS s FROM planets WHERE planet_id = :i', ['i' => $id])['s'];
                $this->assertSame(100.0, $sum);
            }
        }
    }

    public function testUnknownFieldsAreReported(): void
    {
        $id = $this->makePlanet('Odd Post', 5, null, ['colonists' => 5]);
        $r = $this->editor()->apply($id, ['colonists' => '6', 'corp' => '3', 'derelict' => '1']);
        $this->assertFalse($r['success']);
        $this->assertContains('"corp" is not one the planet editor saves', implode(' ', $r['errors']));
        $this->assertContains('"derelict" is not one', implode(' ', $r['errors']));
        $this->assertSame(5, (int)$this->planet($id)['colonists']);
        $this->assertTrue($this->editor()->apply($id, ['csrf_token' => 'x', 'colonists' => '6'])['success']);
    }

    public function testANewOwnerTakesThePlanetLikeACapture(): void
    {
        $old = $this->makePlayer('Old Owner', ['sector' => 3]);
        $new = $this->makePlayer('New Owner', ['sector' => 3]);
        $id = $this->makePlanet('Contested', 5, $old, ['corp' => 4, 'defeated' => true, 'derelict' => true]);
        $r = $this->editor()->apply($id, $this->form($id, ['owner' => (string)$new]));
        $this->assertTrue($r['success'], json_encode($r));
        $p = $this->planet($id);
        $this->assertSame([$new, 0, false, false], [(int)$p['owner'], (int)$p['corp'], (bool)$p['defeated'], (bool)$p['derelict']]);
        $this->assertSame([[$old, $new], [4, 0]], [$r['changed']['owner'], $r['changed']['corp']]);
        $this->assertTrue(isset($r['changed']['defeated'], $r['changed']['derelict']));

        // The owner it already has: nothing is reset.
        $this->db()->execute('UPDATE planets SET corp = 9, defeated = TRUE WHERE planet_id = :i', ['i' => $id]);
        $r = $this->editor()->apply($id, $this->form($id, ['colonists' => '5']));
        $this->assertTrue($r['success']);
        $p = $this->planet($id);
        $this->assertSame([9, true], [(int)$p['corp'], (bool)$p['defeated']]);

        // Defeated changed in the same save as the owner: the admin's choice stands (the team share and derelict still reset).
        $this->db()->execute('UPDATE planets SET defeated = FALSE WHERE planet_id = :i', ['i' => $id]);
        $form = $this->form($id, ['owner' => (string)$old, 'defeated' => '1']);
        $this->assertTrue($this->editor()->apply($id, $form)['success']);
        $p = $this->planet($id);
        $this->assertSame([$old, 0, true], [(int)$p['owner'], (int)$p['corp'], (bool)$p['defeated']]);
    }

    public function testNobodyAndNpcOwners(): void
    {
        $player = $this->makePlayer('Landlord', ['sector' => 3]);
        $npc = $this->makePlayer('Pirate Baron', ['sector' => 3, 'is_npc' => true]);
        $id = $this->makePlanet('Rock', 5, $player, ['corp' => 2]);

        $this->assertTrue($this->editor()->apply($id, ['owner' => ''])['success']);
        $p = $this->planet($id);
        $this->assertSame([null, 0], [$p['owner'], (int)$p['corp']]);
        $this->assertSame([], $this->editor()->apply($id, ['owner' => ''])['changed'], 'nobody again changes nothing');

        $r = $this->editor()->apply($id, ['owner' => (string)$npc]);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame($npc, (int)$this->planet($id)['owner']);

        // The list offers players and NPCs by name, with the kind marked.
        $owners = $this->editor()->owners($npc);
        $this->assertSame(['Landlord', 'Pirate Baron'], array_column($owners, 'character_name'));
        $this->assertSame([false, true], array_column($owners, 'is_npc'));
    }

    /** Issue #217: the faction planet holders head the owner list, labelled with their faction; other NPCs show theirs. */
    public function testFactionHoldersComeFirstAndNpcsShowTheirFaction(): void
    {
        $player = $this->makePlayer('Aardvark', ['sector' => 3]);
        $raider = $this->makePlayer('Zed Raider', ['sector' => 3, 'is_npc' => true]);
        $loose = $this->makePlayer('Bare NPC', ['sector' => 3, 'is_npc' => true]);
        $holder = $this->makePlayer('Guild Holdings', ['sector' => 3, 'is_npc' => true]);
        $fed = $this->makePlayer("Federation Holdings", ['sector' => 3, 'is_npc' => true]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype) VALUES (:id, 'xenobe', 'raider')", ['id' => $raider]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype, state) VALUES (:id, 'guild', 'trader', '{\"retired\": true, \"planet_holder\": true}'::jsonb)", ['id' => $holder]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype, state) VALUES (:id, 'police', 'patrol', '{\"retired\": true, \"planet_holder\": true}'::jsonb)", ['id' => $fed]);

        $owners = $this->editor()->owners(null);
        $this->assertSame(['Federation Holdings', 'Guild Holdings', 'Aardvark', 'Bare NPC', 'Zed Raider'], array_column($owners, 'character_name'), 'holders first, then the rest by name');
        $this->assertSame([true, true, false, false, false], array_column($owners, 'holder'));
        $labels = array_map([PlanetEditor::class, 'ownerLabel'], $owners);
        $this->assertSame(['Federation Holdings (Federation Police)', 'Guild Holdings (Merchant Guild)', 'Aardvark', 'Bare NPC (NPC)', 'Zed Raider (NPC, Xenobe Raiders)'], $labels);

        // Without the config the faction code stands in for its label; a destroyed owner is still marked.
        $plain = (new PlanetEditor($this->db()))->owners(null);
        $this->assertSame('Guild Holdings (guild)', PlanetEditor::ownerLabel($plain[1]));
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :i', ['i' => $raider]);
        $gone = array_values(array_filter($this->editor()->owners($raider), static fn(array $o): bool => $o['ship_id'] === $raider));
        $this->assertSame('Zed Raider (NPC, Xenobe Raiders) (destroyed)', PlanetEditor::ownerLabel($gone[0]));

        // Giving a planet to a holder works like any other owner.
        $id = $this->makePlanet('Rock', 5, $player);
        $this->assertTrue($this->editor()->apply($id, ['owner' => (string)$holder])['success']);
        $this->assertSame($holder, (int)$this->planet($id)['owner']);
    }

    public function testADestroyedShipCannotBecomeTheOwnerButAnExistingDestroyedOwnerStays(): void
    {
        $gone = $this->makePlayer('Wreck', ['sector' => 3]);
        $other = $this->makePlayer('Survivor', ['sector' => 3]);
        $id = $this->makePlanet('Ruins', 5, $other);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :i', ['i' => $gone]);

        $r = $this->editor()->apply($id, ['owner' => (string)$gone]);
        $this->assertFalse($r['success']);
        $this->assertContains("Owner: ship $gone has been destroyed", implode(' ', $r['errors']));
        $this->assertSame($other, (int)$this->planet($id)['owner']);
        $this->assertSame(['Survivor'], array_column($this->editor()->owners($other), 'character_name'), 'a destroyed ship is not offered');

        // A planet whose owner has since been destroyed can still be edited, and shows that owner.
        $this->db()->execute('UPDATE planets SET owner = :o WHERE planet_id = :i', ['o' => $gone, 'i' => $id]);
        $this->assertTrue(in_array('Wreck', array_column($this->editor()->owners($gone), 'character_name'), true));
        $r = $this->editor()->apply($id, $this->form($id, ['colonists' => '77']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([$gone, 77], [(int)$this->planet($id)['owner'], (int)$this->planet($id)['colonists']]);
    }

    public function testASectorMustExistAndNotBeSectorOne(): void
    {
        $id = $this->makePlanet('Mover', 5);
        $r = $this->editor()->apply($id, ['sector' => '1']);
        $this->assertFalse($r['success']);
        $this->assertContains('planets cannot be placed in sector 1', implode(' ', $r['errors']));
        $r = $this->editor()->apply($id, ['sector' => '13']);
        $this->assertContains('there is no sector 13', implode(' ', $r['errors']));
        $this->assertSame(5, (int)$this->planet($id)['sector_id']);
        $this->assertTrue($this->editor()->apply($id, ['sector' => '12'])['success']);
        $this->assertSame(12, (int)$this->planet($id)['sector_id']);
    }

    public function testANameLikeOneStaysText(): void
    {
        $id = $this->makePlanet('Named', 5);
        $this->assertTrue($this->editor()->apply($id, ['planet_name' => '1'])['success']);
        $this->assertSame('1', $this->planet($id)['planet_name']);
        $this->assertTrue($this->editor()->apply($id, ['planet_name' => '0'])['success']);
        $this->assertSame('0', $this->planet($id)['planet_name']);
    }

    public function testReadOnlyDetailsFollowTheColumnsTheDatabaseHas(): void
    {
        $id = $this->makePlanet('Details', 5, null, ['corp' => 0]);
        $planet = $this->editor()->find($id);
        $rows = $this->editor()->readOnly($planet);
        foreach (['Team sharing it', 'Derelict', 'Xenobe hive', 'Wonder tier', 'Faction side', 'Faction role', 'Created'] as $label) {
            $this->assertTrue(isset($rows[$label]), $label);
        }
        $this->assertSame('None', $rows['Team sharing it']);
    }

    /** The unrest checkbox (issue #149): saves on and off, is a change only when it changes, and clears the warnings when unticked. */
    public function testTheUnrestCheckboxSavesAndCountsAsAChangeOnlyWhenItChanges(): void
    {
        $owner = $this->makePlayer('Baron', ['sector' => 3]);
        $id = $this->makePlanet('Restless', 5, $owner);
        $this->assertTrue((bool)$this->planet($id)['unrest_enabled'], 'on by default');
        $this->assertTrue(isset($this->editor()->find($id)['unrest_enabled']), 'the editor sees the column');

        // Same state: no change.
        $r = $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([], $r['changed']);

        // The form without the unrest fields leaves it alone.
        $this->assertSame([], $this->editor()->apply($id, $this->form($id))['changed']);
        $this->assertTrue((bool)$this->planet($id)['unrest_enabled']);

        // Unticked: off, and the warnings and the roll are forgotten.
        $this->db()->execute("UPDATE planets SET neglect_warned = 2, neglect_rolled_at = now() WHERE planet_id = :i", ['i' => $id]);
        $r = $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['unrest_enabled'], array_keys($r['changed']));
        $p = $this->planet($id);
        $this->assertFalse((bool)$p['unrest_enabled']);
        $this->assertSame([0, null], [(int)$p['neglect_warned'], $p['neglect_rolled_at']]);

        // Unticked again: still no change.
        $this->assertSame([], $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1']))['changed']);

        // Ticked: on again, and the planet counts as tended: the clock and the warnings start fresh.
        $this->db()->execute("UPDATE planets SET neglect_warned = 1, neglect_rolled_at = now(), last_tended_at = now() - interval '400 days' WHERE planet_id = :i", ['i' => $id]);
        $r = $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1']));
        $this->assertSame(['unrest_enabled'], array_keys($r['changed']));
        $p = $this->db()->fetchOne('SELECT unrest_enabled, neglect_warned, neglect_rolled_at, EXTRACT(EPOCH FROM now() - last_tended_at) AS age FROM planets WHERE planet_id = :i', ['i' => $id]);
        $this->assertTrue((bool)$p['unrest_enabled']);
        $this->assertSame([0, null], [(int)$p['neglect_warned'], $p['neglect_rolled_at']]);
        $this->assertTrue((float)$p['age'] < 120, 'last_tended_at was reset');

        // Saving it still ticked, or changing something else, does not tend the planet.
        $this->db()->execute("UPDATE planets SET last_tended_at = now() - interval '400 days' WHERE planet_id = :i", ['i' => $id]);
        $this->assertSame([], $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1']))['changed']);
        $age = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM now() - last_tended_at) AS a FROM planets WHERE planet_id = :i', ['i' => $id])['a'];
        $this->assertTrue($age > 86400 * 300, 'an unchanged box does not tend');

        // Changing something else with the box ticked changes only that.
        $r = $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1', 'colonists' => '77']));
        $this->assertSame(['colonists'], array_keys($r['changed']));
    }

    private function ageDays(int $id): float
    {
        return (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM now() - last_tended_at) / 86400 AS d FROM planets WHERE planet_id = :i', ['i' => $id])['d'];
    }

    /** The "Restless now" box (issue #149): ticking moves the planet to its earliest day and warns the owner, unticking calms it. */
    public function testRestlessNowSetsThePlanetAtItsEarliestDayAndUntickingCalmsIt(): void
    {
        $owner = $this->makePlayer('Baron', ['sector' => 3]);
        $plain = $this->makePlanet('Plain', 5, $owner);
        $based = $this->makePlanet('Based', 6, $owner, ['base' => true]);
        $svc = new PlanetIndependenceService($this->db(), self::$config, $this->svc('pressService'));
        $editor = new PlanetEditor($this->db(), self::$config, $svc);
        $mail = fn(): array => array_column($this->db()->fetchAll('SELECT subject FROM messages WHERE to_id = :i ORDER BY message_id', ['i' => $owner]), 'subject');

        $info = $editor->restless($editor->find($plain));
        $this->assertSame([true, null, false, 14], [$info['shown'], $info['blocker'], $info['checked'], $info['days']]);
        $this->assertSame([30, false], [$editor->restless($editor->find($based))['days'], $editor->restless($editor->find($based))['checked']]);

        // Unticked and not at the mark: no change.
        $this->assertSame([], $editor->apply($plain, $this->form($plain, ['restless_now_present' => '1']))['changed']);
        $this->assertSame([], $mail());

        // Ticked: the clock jumps to the earliest day, the first warning is not sent late, the last one goes at once.
        $r = $editor->apply($plain, $this->form($plain, ['restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['restless_now'], array_keys($r['changed']));
        $p = $this->planet($plain);
        $this->assertTrue(abs($this->ageDays($plain) - 14) < 0.01, 'at the 14-day mark');
        $this->assertSame([2, null], [(int)$p['neglect_warned'], $p['neglect_rolled_at']]);
        $this->assertSame(['Plain is restless'], $mail());
        $this->assertTrue($editor->restless($editor->find($plain))['checked'], 'shows ticked once at the mark');
        $r = $editor->apply($based, $this->form($based, ['restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertSame(['restless_now'], array_keys($r['changed']));
        $this->assertTrue(abs($this->ageDays($based) - 30) < 0.01, 'a planet with a base goes to 30 days');
        $this->assertSame(['Plain is restless', 'Based is restless'], $mail());

        // Saved again as it is: no change, no second message.
        $this->assertSame([], $editor->apply($plain, $this->form($plain, ['restless_now_present' => '1', 'restless_now' => '1']))['changed']);
        $this->assertCount(2, $mail());

        // The next task run rolls both: at 0% they stay, and they roll once a day.
        $svc->setRoller(static fn(): bool => false);
        $r = $svc->process();
        $this->assertSame([2, 0], [$r['rolled'], $r['independent']]);
        $this->assertSame([$owner, $owner], [(int)$this->planet($plain)['owner'], (int)$this->planet($based)['owner']]);
        $this->assertCount(2, $mail(), 'no daily message');
        // A third planet made restless rolls at 100% and breaks away at the next run; the first two have rolled today.
        $third = $this->makePlanet('Third', 7, $owner);
        $editor->apply($third, $this->form($third, ['restless_now_present' => '1', 'restless_now' => '1']));
        $svc->setRoller(static fn(): bool => true);
        $r = $svc->process();
        $this->assertSame([1, 1], [$r['rolled'], $r['independent']]);
        $this->assertNull($this->planet($third)['owner']);
        $this->assertSame($owner, (int)$this->planet($plain)['owner']);

        // Unticked: calmed, as if the owner had just tended it.
        $r = $editor->apply($plain, $this->form($plain, ['restless_now_present' => '1']));
        $this->assertSame(['restless_now'], array_keys($r['changed']));
        $p = $this->planet($plain);
        $this->assertTrue($this->ageDays($plain) < 0.01);
        $this->assertSame([0, null], [(int)$p['neglect_warned'], $p['neglect_rolled_at']]);
        $this->assertFalse($editor->restless($editor->find($plain))['checked']);
        $this->assertSame([], $editor->apply($plain, $this->form($plain, ['restless_now_present' => '1']))['changed'], 'unticked again: no change');

        // Without the box in the form, nothing happens.
        $before = $this->ageDays($based);
        $this->assertSame(['colonists'], array_keys($editor->apply($based, $this->form($based, ['colonists' => '3']))['changed']));
        $this->assertTrue(abs($this->ageDays($based) - $before) < 0.01);
    }

    public function testRestlessNowIsRefusedWhereUnrestCannotApplyAndNothingIsSaved(): void
    {
        $player = $this->makePlayer('Baron', ['sector' => 3]);
        $npc = $this->makePlayer('Pirate', ['sector' => 4, 'is_npc' => true]);
        $cases = [
            'an NPC planet' => [$this->makePlanet('Den', 5, $npc), 'an NPC owns it'],
            'a faction capital' => [$this->makePlanet('Capital', 5, $player, ['faction_side' => 'rebels', 'faction_role' => 'capital']), 'faction capital or relay'],
            'a planet with unrest off' => [$this->makePlanet('Calm', 5, $player, ['unrest_enabled' => false]), 'unrest is switched off for this planet'],
            'an unowned planet' => [$this->makePlanet('Empty', 5, null), 'nobody owns it'],
        ];
        $editor = new PlanetEditor($this->db(), self::$config);
        foreach ($cases as $label => [$id, $reason]) {
            $info = $editor->restless($editor->find($id));
            $this->assertTrue($info['shown'] && !$info['checked'], "$label: the box is shown, unticked");
            $this->assertContains($reason, (string)$info['blocker'], "$label: the box says why");
            $before = $this->ageDays($id);
            $r = $editor->apply($id, $this->form($id, ['restless_now_present' => '1', 'restless_now' => '1', 'colonists' => '999']));
            $this->assertFalse($r['success'], $label);
            $this->assertContains('Restless now', implode(' ', $r['errors']), $label);
            $this->assertContains($reason, implode(' ', $r['errors']), $label);
            $this->assertSame([], $r['changed'], $label);
            $this->assertSame(0, (int)$this->planet($id)['colonists'], "$label: nothing else was saved");
            $this->assertTrue(abs($this->ageDays($id) - $before) < 0.01, "$label: the clock did not move");
            // Not ticked: nothing to do, nothing refused.
            $this->assertTrue($editor->apply($id, $this->form($id, ['restless_now_present' => '1']))['success'], "$label unticked");
        }

        // Unticking Unrest and ticking Restless now in the same save is refused; ticking both on is fine.
        $id = $this->makePlanet('Both', 6, $player);
        $r = $editor->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertFalse($r['success']);
        $this->assertContains('while Unrest is unticked', implode(' ', $r['errors']));
        $this->assertTrue((bool)$this->planet($id)['unrest_enabled']);
        $this->assertTrue($this->ageDays($id) < 0.01);
        $this->db()->execute('UPDATE planets SET unrest_enabled = FALSE WHERE planet_id = :i', ['i' => $id]);
        $r = $editor->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'unrest_enabled' => '1', 'restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['restless_now', 'unrest_enabled'], array_values(array_intersect(['restless_now', 'unrest_enabled'], array_keys($r['changed']))));
        $this->assertTrue((bool)$this->planet($id)['unrest_enabled']);
        $this->assertTrue(abs($this->ageDays($id) - 14) < 0.01, 'switched on and made restless in one save');

        // A planet at the mark, Unrest unticked and the restless box left as shown: the box is not a change.
        $r = $editor->apply($id, $this->form($id, ['unrest_enabled_present' => '1', 'restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['unrest_enabled'], array_keys($r['changed']));

        // The game-wide switch off: refused too.
        $other = $this->makePlanet('Other', 6, $player);
        $off = self::$config;
        $off['planet_independence']['enabled'] = false;
        $r = (new PlanetEditor($this->db(), $off))->apply($other, $this->form($other, ['restless_now_present' => '1', 'restless_now' => '1']));
        $this->assertFalse($r['success']);
        $this->assertContains('whole game', implode(' ', $r['errors']));
    }

    /** Without the column (the update add_planet_independence not applied, or only partly) the box is not shown and the field is refused as unknown. */
    public function testWithoutTheUnrestColumnTheEditorWorksAndTheFieldIsUnknown(): void
    {
        $id = $this->makePlanet('Plain', 5);
        $this->db()->execute('ALTER TABLE planets DROP COLUMN unrest_enabled');
        Database::forgetColumns();
        try {
            $this->assertFalse(array_key_exists('unrest_enabled', $this->editor()->find($id)), 'nothing for the view to show');
            $this->assertTrue($this->editor()->apply($id, $this->form($id, ['colonists' => '5']))['success']);
            $r = $this->editor()->apply($id, $this->form($id, ['unrest_enabled_present' => '1']));
            $this->assertFalse($r['success']);
            $this->assertContains('unrest_enabled_present', implode(' ', $r['errors']));
        } finally {
            $this->db()->execute('ALTER TABLE planets ADD COLUMN IF NOT EXISTS unrest_enabled BOOLEAN NOT NULL DEFAULT TRUE');
            Database::forgetColumns();
        }
    }

    /** A database that has not had the update that adds derelict yet: the editor works, leaving that column alone. */
    public function testAMissingColumnIsTolerated(): void
    {
        $old = $this->makePlayer('Old Hand', ['sector' => 3]);
        $new = $this->makePlayer('New Hand', ['sector' => 3]);
        $id = $this->makePlanet('Plain', 5, $old, ['corp' => 3, 'defeated' => true]);
        $this->db()->execute('ALTER TABLE planets DROP COLUMN derelict');
        Database::forgetColumns();
        try {
            $rows = $this->editor()->readOnly($this->editor()->find($id));
            $this->assertFalse(isset($rows['Derelict']));
            $this->assertTrue(isset($rows['Xenobe hive']));
            $r = $this->editor()->apply($id, $this->form($id, ['owner' => (string)$new]));
            $this->assertTrue($r['success'], json_encode($r));
            $p = $this->planet($id);
            $this->assertSame([$new, 0, false], [(int)$p['owner'], (int)$p['corp'], (bool)$p['defeated']]);
            $this->assertFalse(isset($r['changed']['derelict']));
            $this->db()->execute('ALTER TABLE planets DROP COLUMN faction_role');
            Database::forgetColumns();
            $this->assertFalse(isset($this->editor()->readOnly($this->editor()->find($id))['Faction role']));
            $this->assertTrue($this->editor()->apply($id, ['colonists' => '9'])['success']);
        } finally {
            $this->db()->execute('ALTER TABLE planets ADD COLUMN IF NOT EXISTS derelict BOOLEAN NOT NULL DEFAULT FALSE');
            $this->db()->execute('ALTER TABLE planets ADD COLUMN IF NOT EXISTS faction_role VARCHAR(10)');
            Database::forgetColumns();
        }
    }
}
