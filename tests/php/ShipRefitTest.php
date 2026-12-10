<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\TradeService;

/** Ship refit at starbases (GitHub issue #75): change ship type for a fee, with cargo, credit and cooldown checks. */
class ShipRefitTest extends DbTestCase
{
    private function trade(): TradeService
    {
        return $this->svc('tradeService');
    }

    private function refit(int $id, string $type): array
    {
        return $this->trade()->refit($this->ship($id), $type);
    }

    public function testOptionsListTheOtherTypesWithTheirHoldsAndPrice(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Trader', ['sector' => 1, 'hull' => 10, 'engines' => 5, 'credits' => 10000000]);
        $o = $this->trade()->refitOptions($this->ship($a));
        $this->assertSame('balanced', $o['current']);
        $this->assertSame(['scout', 'merchant', 'warship', 'phantom', 'seeker'], array_keys($o['options']));
        $level = \BNT\Models\Upgrade::calculateShipLevel($this->ship($a));
        $this->assertSame(100000 + 10000 * $level, $o['cost'], 'base price plus the price per total ship level');
        $this->assertSame(TradeService::holds(10, 'merchant'), $o['options']['merchant']['holds']);
        $this->assertSame(2 * $o['current_holds'], $o['options']['merchant']['holds'], 'a Merchant carries twice as much');
        $this->assertTrue($o['at_starbase']);
        $this->assertNull($o['options']['merchant']['blocked']);
    }

    public function testARefitChangesTheTypeChargesTheFeeAndStartsTheWait(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Trader', ['sector' => 1, 'hull' => 5, 'credits' => 1000000]);
        $cost = $this->trade()->refitCost($this->ship($a));
        $r = $this->refit($a, 'merchant');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('refitted as a Merchant', $r['message']);
        $ship = $this->ship($a);
        $this->assertSame('merchant', $ship['ship_type']);
        $this->assertSame(1000000 - $cost, (int)$ship['credits']);
        $this->assertTrue($ship['refit_at'] !== null);

        // The next one waits (24 hours by default).
        $r = $this->refit($a, 'warship');
        $this->assertSame('REFIT_COOLDOWN', $r['code']);
        $this->assertSame('merchant', $this->ship($a)['ship_type']);
        $this->assertTrue($this->trade()->refitOptions($this->ship($a))['ready_at'] !== null);
        $this->db()->execute("UPDATE ships SET refit_at = now() - interval '25 hours' WHERE ship_id = :id", ['id' => $a]);
        $this->assertTrue($this->refit($a, 'warship')['success'], 'allowed again after the wait');
    }

    public function testRefusals(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Trader', ['sector' => 1, 'hull' => 5, 'credits' => 1000000, 'ship_type' => 'merchant']);
        $this->assertSame('INVALID_SHIP_TYPE', $this->refit($a, 'battlestar')['code']);
        $this->assertSame('SAME_SHIP_TYPE', $this->refit($a, 'merchant')['code']);

        // Cargo that would not fit the new holds.
        $holds = TradeService::holds(5, 'merchant');
        $this->db()->execute('UPDATE ships SET ship_ore = :n, ship_organics = 0, ship_goods = 0, ship_energy = 0, ship_colonists = 0 WHERE ship_id = :id',
            ['n' => $holds, 'id' => $a]);
        $r = $this->refit($a, 'scout');
        $this->assertSame('CARGO_TOO_LARGE', $r['code']);
        $this->assertContains('does not fit a Scout', $r['error']);
        $this->assertSame('CARGO_TOO_LARGE', $this->refit($a, 'balanced')['code'], 'half the holds of a Merchant');
        $this->db()->execute('UPDATE ships SET ship_ore = 0 WHERE ship_id = :id', ['id' => $a]);

        // Not enough credits.
        $this->db()->execute('UPDATE ships SET credits = 5 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('INSUFFICIENT_CREDITS', $this->refit($a, 'scout')['code']);
        $this->db()->execute('UPDATE ships SET credits = 1000000 WHERE ship_id = :id', ['id' => $a]);

        // Only at a starbase.
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('NOT_STARBASE', $this->refit($a, 'scout')['code']);
        $this->assertSame('Ships are refitted at a starbase', $this->trade()->refitOptions($this->ship($a))['options']['scout']['blocked']);
        $this->assertSame('merchant', $this->ship($a)['ship_type'], 'nothing changed');
        $this->assertSame(1000000, (int)$this->ship($a)['credits']);
    }

    public function testAStaleShipRowCannotRefitTwice(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Trader', ['sector' => 1, 'hull' => 5, 'credits' => 1000000]);
        $stale = $this->ship($a);
        $this->assertTrue($this->trade()->refit($stale, 'merchant')['success']);
        // A second click with the same (old) ship row: the guarded update refuses it.
        $this->assertSame('REFIT_CHANGED', $this->trade()->refit($stale, 'warship')['code']);
        $this->assertSame('merchant', $this->ship($a)['ship_type']);
    }

    public function testNoWaitWhenTheCooldownIsZero(): void
    {
        $this->makeUniverse(6);
        $old = self::$config['starbase']['refit_cooldown_hours'] ?? null;
        self::$config['starbase']['refit_cooldown_hours'] = 0;
        try {
            self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
            $a = $this->makePlayer('Trader', ['sector' => 1, 'hull' => 5, 'credits' => 1000000]);
            $this->assertTrue($this->refit($a, 'merchant')['success']);
            $this->assertTrue($this->refit($a, 'scout')['success'], 'refit again at once');
        } finally {
            if ($old === null) {
                unset(self::$config['starbase']['refit_cooldown_hours']);
            } else {
                self::$config['starbase']['refit_cooldown_hours'] = $old;
            }
            self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        }
    }
}
