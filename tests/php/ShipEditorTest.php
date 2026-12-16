<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipCapacity;
use BNT\Services\ShipEditor;

/** Admin -> Players -> Edit -> Ship. */
class ShipEditorTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function editor(): ShipEditor
    {
        return new ShipEditor($this->db(), self::$config);
    }

    public function testChangesLevelsCargoWeaponsAndDevicesTogether(): void
    {
        $id = $this->makePlayer('Refit', ['sector' => 1, 'hull' => 0, 'computer' => 0]);
        $r = $this->editor()->apply($id, [
            'ship_name' => 'Long Haul', 'ship_type' => 'merchant', 'hull' => '6', 'computer' => '4', 'power' => '2',
            'ship_ore' => '500', 'ship_energy' => '1000', 'ship_fighters' => '500', 'dev_warpedit' => '3',
            'dev_fuelscoop_present' => '1', 'dev_fuelscoop' => '1',
        ]);
        $this->assertTrue($r['success'], json_encode($r));
        $ship = $this->ship($id);
        $this->assertSame(['Long Haul', 'merchant', 6, 4, 2, 500, 1000, 500, 3, true],
            [$ship['ship_name'], $ship['ship_type'], (int)$ship['hull'], (int)$ship['computer'], (int)$ship['power'], (int)$ship['ship_ore'],
             (int)$ship['ship_energy'], (int)$ship['ship_fighters'], (int)$ship['dev_warpedit'], (bool)$ship['dev_fuelscoop']]);
        $this->assertTrue(isset($r['changed']['hull']));

        // The same values again change nothing; an unticked checkbox (only its _present marker sent) turns a device off.
        $this->assertSame([], $this->editor()->apply($id, ['hull' => '6', 'ship_name' => 'Long Haul'])['changed']);
        $this->assertTrue($this->editor()->apply($id, ['dev_fuelscoop_present' => '1'])['success']);
        $this->assertFalse((bool)$this->ship($id)['dev_fuelscoop']);
    }

    public function testLoadsMustFitTheShipAtItsNewLevels(): void
    {
        $id = $this->makePlayer('Overload', ['sector' => 1, 'hull' => 5, 'computer' => 5, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0, 'ship_fighters' => 0]);
        $holds0 = ShipCapacity::holds(0, 'balanced');

        // Lowering the hull while adding cargo that only fits the old hull: refused, and nothing is saved.
        $r = $this->editor()->apply($id, ['hull' => '0', 'ship_ore' => (string)($holds0 + 1), 'ship_name' => 'Never saved']);
        $this->assertFalse($r['success']);
        $this->assertContains('Cargo:', implode(' ', $r['errors']));
        $this->assertSame(5, (int)$this->ship($id)['hull']);
        $this->assertTrue($this->ship($id)['ship_name'] !== 'Never saved');

        $r = $this->editor()->apply($id, ['computer' => '1', 'ship_fighters' => (string)(ShipCapacity::fighters(1) + 1)]);
        $this->assertFalse($r['success']);
        $this->assertContains('Fighters:', implode(' ', $r['errors']));

        $r = $this->editor()->apply($id, ['power' => '0', 'ship_energy' => (string)(ShipCapacity::energy(0) + 1)]);
        $this->assertContains('Energy:', implode(' ', $r['errors']));

        // Exactly full is fine.
        $r = $this->editor()->apply($id, ['hull' => '0', 'ship_ore' => (string)$holds0]);
        $this->assertTrue($r['success'], json_encode($r));
    }

    public function testRefusesBadValues(): void
    {
        $id = $this->makePlayer('Bad Input', ['sector' => 1]);
        $r = $this->editor()->apply($id, ['hull' => '51', 'beams' => '-1', 'ship_ore' => '1.5', 'ship_type' => 'battleship',
            'sector' => '9999', 'dev_genesis' => '11', 'ship_name' => str_repeat('x', 51)]);
        $this->assertFalse($r['success']);
        $text = implode(' | ', $r['errors']);
        foreach (['Hull level', 'Beam Weapons level', 'Ore: enter a whole number', 'Ship type', 'there is no sector 9999', 'Genesis Torpedo', 'Ship name'] as $part) {
            $this->assertContains($part, $text);
        }
        $this->assertSame(['Player not found'], $this->editor()->apply(999999, ['hull' => '1'])['errors']);
    }

    public function testAMaxedShipShowsTheLimitTheDatabaseHolds(): void
    {
        // At level 50 a ship could hold far more than an INTEGER column stores; the hint and the check both use that limit.
        // No class reaches 50 on all three, so this test lifts the Balanced caps (ship_types.caps, issue #84).
        $saved = self::$config;
        self::$config['ship_types']['caps']['balanced'] = ['computer' => 50, 'torp_launchers' => 50, 'armor' => 50];
        $id = $this->makePlayer('Maxed', ['sector' => 1]);
        $this->assertTrue($this->editor()->apply($id, ['computer' => '50', 'torp_launchers' => '50', 'armor' => '50'])['success']);
        $limits = $this->editor()->hints($this->ship($id))['limits'];
        $this->assertSame([2147483647, 2147483647, 2147483647], [$limits['fighters'], $limits['torps'], $limits['armor_pts']]);
        $r = $this->editor()->apply($id, ['ship_fighters' => '2147483647', 'torps' => '2147483647', 'armor_pts' => '2147483647']);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(2147483647, (int)$this->ship($id)['torps']);
        self::$config = $saved;
    }

    /** Issue #215: a posted field the editor does not save, or a value that is not text or a number, is reported, never dropped. */
    public function testUnknownFieldsAndWrongKindsOfValueAreReported(): void
    {
        $id = $this->makePlayer('Odd Post', ['sector' => 1, 'hull' => 2]);
        $r = $this->editor()->apply($id, ['csrf_token' => 'x', 'hull' => '3', 'cloak_colour' => 'red']);
        $this->assertFalse($r['success']);
        $this->assertContains('is not one the ship editor saves', implode(' ', $r['errors']));
        $this->assertSame(2, (int)$this->ship($id)['hull']);

        $r = $this->editor()->apply($id, ['hull' => ['3'], 'ship_name' => ['a'], 'ship_type' => ['balanced']]);
        $this->assertFalse($r['success']);
        $errors = implode(' ', $r['errors']);
        $this->assertContains('Hull level: enter a whole number', $errors);
        $this->assertContains('Ship name: enter text', $errors);
        $this->assertContains('Ship type: choose one of', $errors);

        // The form's own fields, the CSRF token and the device markers are all known.
        $this->assertTrue($this->editor()->apply($id, ['csrf_token' => 'x', 'ship_name' => 'Fine', 'dev_lssd_present' => '1', 'dev_lssd' => '1'])['success']);
    }

    public function testMovingTheShipTakesItOffItsPlanet(): void
    {
        $id = $this->makePlayer('Lander', ['sector' => 3, 'on_planet' => true, 'planet_id' => 7]);
        $r = $this->editor()->apply($id, ['sector' => '8']);
        $this->assertTrue($r['success'], json_encode($r));
        $ship = $this->ship($id);
        $this->assertSame([8, false, 0], [(int)$ship['sector'], (bool)$ship['on_planet'], (int)$ship['planet_id']]);
    }
}
