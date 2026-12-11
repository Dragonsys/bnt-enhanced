<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\ShipCapacity;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;
use BNT\Services\AlignmentRules;
use BNT\Services\UniverseModifiers;

/** Fixes from the security review before 3.0.0 (GitHub issue #125). */
final class SecurityReviewTest extends DbTestCase
{
    private const EMPTY_HOLDS = ['ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0];

    public function testSellingLevelsCannotLeaveMoreThanTheShipHolds(): void
    {
        $id = $this->makePlayer('Seller', ['hull' => 10, 'torp_launchers' => 10] + self::EMPTY_HOLDS);
        $this->db()->execute('UPDATE ships SET ship_ore = :ore, torps = :t WHERE ship_id = :id',
            ['ore' => ShipCapacity::holds(10, 'balanced'), 't' => ShipCapacity::torps(10), 'id' => $id]);
        $model = new Upgrade($this->db());

        $r = $model->downgradeComponent($id, 'hull', self::$config);
        $this->assertSame('LOAD_TOO_LARGE', $r['code'] ?? null, json_encode($r));
        $this->assertContains('cargo', $r['error']);
        $r = $model->downgradeComponent($id, 'torp_launchers', self::$config, 3);
        $this->assertSame('LOAD_TOO_LARGE', $r['code'] ?? null, json_encode($r));
        $this->assertContains('torpedoes', $r['error']);
        $this->assertSame([10, 10], [(int)$this->ship($id)['hull'], (int)$this->ship($id)['torp_launchers']], 'nothing sold');

        // Once the loads fit the lower levels, the sale goes through.
        $this->db()->execute('UPDATE ships SET ship_ore = 0, torps = 0 WHERE ship_id = :id', ['id' => $id]);
        $this->assertTrue($model->downgradeComponent($id, 'hull', self::$config)['success']);
        $this->assertTrue($model->downgradeComponent($id, 'torp_launchers', self::$config, 3)['success']);
        $this->assertSame([9, 7], [(int)$this->ship($id)['hull'], (int)$this->ship($id)['torp_launchers']]);
    }

    public function testARefitCannotKeepTorpedoesTheNewClassCannotHold(): void
    {
        $this->makeUniverse(6);
        $cap = ShipType::cap('merchant', 'torp_launchers', self::$config);
        $a = $this->makePlayer('Gunner', ['sector' => 1, 'credits' => 100000000, 'ship_type' => 'warship', 'torp_launchers' => $cap + 5,
            'hull' => 5] + self::EMPTY_HOLDS);
        $this->db()->execute('UPDATE ships SET torps = :t WHERE ship_id = :id', ['t' => ShipCapacity::torps($cap + 5), 'id' => $a]);
        $trade = $this->svc('tradeService');

        $blocked = $trade->refitOptions($this->ship($a))['options']['merchant']['blocked'];
        $this->assertTrue($blocked !== null && str_contains($blocked, 'torpedoes'), (string)$blocked);
        $r = $trade->refit($this->ship($a), 'merchant');
        $this->assertSame('LOAD_TOO_LARGE', $r['code'] ?? null, json_encode($r));
        $this->assertSame('warship', (string)$this->ship($a)['ship_type']);

        $this->db()->execute('UPDATE ships SET torps = :t WHERE ship_id = :id', ['t' => ShipCapacity::torps($cap), 'id' => $a]);
        $r = $trade->refit($this->ship($a), 'merchant');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame([$cap, ShipCapacity::torps($cap)], [(int)$this->ship($a)['torp_launchers'], (int)$this->ship($a)['torps']]);
    }

    public function testTheClassLimitTrimRemovesWhatTheLowerLevelsCannotHold(): void
    {
        $cap = ShipType::cap('balanced', 'torp_launchers', self::$config);
        $id = $this->makePlayer('Hoarder', ['torp_launchers' => $cap + 3] + self::EMPTY_HOLDS);
        $this->db()->execute('UPDATE ships SET torps = :t WHERE ship_id = :id', ['t' => ShipCapacity::torps($cap + 3), 'id' => $id]);

        $this->assertSame(1, $this->svc('shipClassCaps')->trimAll());
        $ship = $this->ship($id);
        $this->assertSame([$cap, ShipCapacity::torps($cap)], [(int)$ship['torp_launchers'], (int)$ship['torps']]);
        // The captain is told (when the game has a press reporter to send it).
        foreach ($this->db()->fetchAll('SELECT message FROM messages WHERE to_id = :id', ['id' => $id]) as $m) {
            $this->assertContains('cannot hold was removed', (string)$m['message']);
        }
    }

    public function testAShipIsDestroyedOnlyOnce(): void
    {
        $this->makeUniverse(8);
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['k' => UniverseModifiers::KEY, 'v' => json_encode(['wreck_fields' => ['percent' => 35, 'claim_minutes' => 30, 'hours' => 48]])]);
        $victim = $this->makePlayer('Target', ['hull' => 5, 'ship_ore' => 100]);
        $killer = $this->makePlayer('Shooter');
        $combat = $this->svc('combatModel');

        $this->assertTrue($combat->destroyShip($victim, $killer));
        $this->assertFalse($combat->destroyShip($victim, $killer), 'a second attack landing at once does not destroy it again');
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM salvage')['n'], 'one wreck, not two');
    }

    public function testTheParagonDiscountCannotMakeSellingLevelsPay(): void
    {
        $config = require dirname(__DIR__, 2) . '/config/config.php';
        $config['alignment']['starbase_paragon_discount_pct'] = 50;
        $factor = (new AlignmentRules($config))->starbasePriceFactor(1000);
        $this->assertSame(1.0 - AlignmentRules::MAX_PARAGON_DISCOUNT_PCT / 100, $factor);
        // The cheapest a level can be bought (40% engineering discount) still costs more than the half refund.
        $this->assertTrue(0.6 * $factor > 0.5);
    }
}
