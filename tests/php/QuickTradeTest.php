<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\QuickTradeService;
use BNT\Services\TradeService;

/** "Sell all and refill" at a port (GitHub issue #90). Sector 3 is an ore port: it sells ore and buys the other three. */
class QuickTradeTest extends DbTestCase
{
    private function qt(): QuickTradeService
    {
        return $this->svc('quickTradeService');
    }

    private function trader(array $over = []): int
    {
        $this->makeUniverse(8);
        return $this->makePlayer('Hauler', $over + ['sector' => 3, 'hull' => 5, 'credits' => 1000000,
            'ship_ore' => 0, 'ship_organics' => 100, 'ship_goods' => 50, 'ship_energy' => 200, 'ship_colonists' => 0]);
    }

    public function testThePlanSellsWhatThePortBuysKeepsEnergyAndFillsTheHolds(): void
    {
        $a = $this->trader();
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship));
        $this->assertTrue($plan['success']);
        $this->assertSame([['organics', 100], ['goods', 50]], array_map(fn($s) => [$s['commodity'], $s['amount']], $plan['sell']));
        $holds = TradeService::holds(5, 'balanced');
        $this->assertSame('ore', $plan['buy']['commodity']);
        $this->assertSame($holds - 200, $plan['buy']['amount'], 'every hold except the kept energy');
        $this->assertSame('holds', $plan['buy_limited_by']);
        $this->assertSame($plan['earned'] - $plan['spent'], $plan['profit']);

        $r = $this->qt()->execute($a, QuickTradeService::defaultKeep($ship), null, $plan['signature']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('Sold 100 organics and 50 goods', $r['message']);
        $after = $this->ship($a);
        $this->assertSame([$holds - 200, 0, 0, 200], [(int)$after['ship_ore'], (int)$after['ship_organics'], (int)$after['ship_goods'], (int)$after['ship_energy']]);
        $this->assertSame(1000000 + $plan['profit'], (int)$after['credits']);
        $this->assertSame(150000 - ($holds - 200), (int)$this->db()->fetchOne('SELECT port_ore FROM universe WHERE sector_id = 3')['port_ore']);
    }

    public function testKeepAmountsAndSellingEnergy(): void
    {
        $a = $this->trader();
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::keepFrom($ship, ['organics' => 40, 'energy' => '0', 'goods' => -5]));
        $this->assertSame([['organics', 60], ['goods', 50], ['energy', 200]], array_map(fn($s) => [$s['commodity'], $s['amount']], $plan['sell']));
        $this->assertSame(TradeService::holds(5, 'balanced') - 40, $plan['buy']['amount']);
    }

    public function testTheBuyIsLimitedByCreditsAndStock(): void
    {
        $a = $this->trader(['credits' => 0, 'ship_organics' => 0, 'ship_goods' => 0]);
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship));
        $this->assertTrue($plan['nothing_to_do'], 'nothing to sell and no credits to buy with');
        $this->assertSame('credits', $plan['buy_limited_by']);
        $this->assertSame('NOTHING_TO_TRADE', $this->qt()->execute($a, QuickTradeService::defaultKeep($ship))['code']);

        $this->db()->execute('UPDATE ships SET credits = 1000 WHERE ship_id = :id', ['id' => $a]);
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship));
        $this->assertSame('credits', $plan['buy_limited_by']);
        $this->assertTrue($plan['buy']['credits'] <= 1000 && $plan['buy']['amount'] > 0);
        $this->assertTrue($this->qt()->execute($a, QuickTradeService::defaultKeep($ship))['success']);
        $this->assertTrue((int)$this->ship($a)['credits'] >= 0);

        $this->db()->execute('UPDATE universe SET port_ore = 7 WHERE sector_id = 3');
        $this->db()->execute('UPDATE ships SET credits = 1000000, ship_ore = 0 WHERE ship_id = :id', ['id' => $a]);
        $plan = $this->qt()->plan($this->ship($a), QuickTradeService::defaultKeep($this->ship($a)));
        $this->assertSame([7, 'stock'], [$plan['buy']['amount'], $plan['buy_limited_by']]);
    }

    public function testAChangedPlanIsRefusedAndNothingTrades(): void
    {
        $a = $this->trader();
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship));
        // Someone sells organics here meanwhile: the price moves, so the preview no longer holds.
        $this->db()->execute('UPDATE universe SET port_organics = 10 WHERE sector_id = 3');
        $r = $this->qt()->execute($a, QuickTradeService::defaultKeep($ship), null, $plan['signature']);
        $this->assertSame('PLAN_CHANGED', $r['code']);
        $after = $this->ship($a);
        $this->assertSame([0, 100, 50, 1000000], [(int)$after['ship_ore'], (int)$after['ship_organics'], (int)$after['ship_goods'], (int)$after['credits']]);
    }

    public function testNoPortAndSuperPortChoice(): void
    {
        $a = $this->trader(['sector' => 2]);
        $this->assertSame('NO_PORT', $this->qt()->plan($this->ship($a), QuickTradeService::defaultKeep($this->ship($a)))['code']);

        $this->db()->execute("UPDATE universe SET port_type = 'super' WHERE sector_id = 2");
        $ship = $this->ship($a);
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship));
        $this->assertSame(['ore', 'organics', 'goods', 'energy'], $plan['buy_choices']);
        $this->assertSame([[], null], [$plan['sell'], $plan['buy']], 'a Super-Port buys nothing, and nothing is picked to buy');
        $plan = $this->qt()->plan($ship, QuickTradeService::defaultKeep($ship), 'goods');
        $this->assertSame('goods', $plan['buy']['commodity']);
        $this->assertTrue($this->qt()->execute($a, QuickTradeService::defaultKeep($ship), 'goods')['success']);
        $this->assertSame(50 + $plan['buy']['amount'], (int)$this->ship($a)['ship_goods']);
    }
}
