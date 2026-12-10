<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\Upgrade;

/** Buying and selling several upgrade levels in one order (Upgrades page and API). */
class UpgradeTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $this->db()->execute('UPDATE universe SET is_starbase = TRUE WHERE sector_id = 1');
    }

    private function buy(int $id, int $levels, string $component = 'hull'): array
    {
        return $this->svc('tradeService')->buyUpgrade($this->ship($id), $component, true, $levels);
    }

    public function testSeveralLevelsCostWhatBuyingThemOneByOneCosts(): void
    {
        // Level prices from 0 with the default 1,000 base and 1.5 factor: 1,000, 1,500, 2,250.
        $this->assertSame(4750.0, Upgrade::upgradeLevelsCost(0, 3, self::$config));
        $one = $this->makePlayer('OneByOne', ['sector' => 1, 'credits' => 100000]);
        $bulk = $this->makePlayer('Bulk', ['sector' => 1, 'credits' => 100000]);
        foreach ([1, 1, 1] as $n) {
            $this->assertTrue($this->buy($one, $n)['success']);
        }
        $r = $this->buy($bulk, 3);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(['old_level' => 0, 'new_level' => 3, 'levels' => 3, 'cost' => 4750],
            array_intersect_key($r['result'], ['old_level' => 1, 'new_level' => 1, 'levels' => 1, 'cost' => 1]));
        $this->assertSame((int)$this->ship($one)['credits'], (int)$this->ship($bulk)['credits'], 'same total either way');
        $this->assertSame(3, (int)$this->ship($bulk)['hull']);
    }

    public function testDiscountAndAlignmentPricesApplyToEveryLevel(): void
    {
        $id = $this->makePlayer('Engineer', ['sector' => 1, 'credits' => 100000, 'skill_engineering' => 25]);
        $this->db()->execute('UPDATE ships SET alignment = 2000 WHERE ship_id = :id', ['id' => $id]);
        [$discount, $factor] = $this->svc('tradeService')->upgradePriceTerms($this->ship($id));
        $this->assertSame(10.0, $discount, '0.4% per engineering level');
        $this->assertSame(0.95, $factor, 'Paragon discount at a starbase');
        $expected = 0;
        foreach ([1000, 1500, 2250] as $base) {
            $expected += max(1, (int)ceil(max(1, (int)($base * 0.9)) * 0.95));
        }
        $this->assertSame($expected, $this->buy($id, 3)['result']['cost']);
        $info = (new Upgrade($this->db()))->getUpgradeInfo($this->ship($id), self::$config, $discount, $factor);
        $this->assertSame((int)Upgrade::levelPrice(3, self::$config, $discount, $factor), $info['hull']['upgrade_cost'],
            'the page shows the price the purchase charges');
    }

    public function testAnOrderIsAllOrNothing(): void
    {
        $id = $this->makePlayer('Short', ['sector' => 1, 'credits' => 3000]);
        $r = $this->buy($id, 3);
        $this->assertFalse($r['success']);
        $this->assertSame('Insufficient credits for 3 levels (4,750 credits); you can afford 2', $r['error']);
        $this->assertSame(2, $r['details']['affordable_levels']);
        $this->assertSame([0, 3000], [(int)$this->ship($id)['hull'], (int)$this->ship($id)['credits']], 'nothing bought');
        $this->assertSame(2, (new Upgrade($this->db()))->getUpgradeInfo($this->ship($id), self::$config)['hull']['affordable_levels']);
        foreach ([0, -1, Upgrade::MAX_LEVELS_PER_ORDER + 1] as $bad) {
            $this->assertFalse($this->buy($id, $bad)['success'], "$bad levels is refused");
        }
        $this->assertSame(3000, (int)$this->ship($id)['credits']);
    }

    public function testSkillPointsForEveryFifthLevelCrossed(): void
    {
        $id = $this->makePlayer('Climber', ['sector' => 1, 'credits' => 10_000_000, 'hull' => 3]);
        $this->assertTrue($this->buy($id, 9)['success'], 'level 3 to 12 passes 5 and 10');
        $this->assertSame(2, (int)$this->ship($id)['skill_points']);
        $this->assertTrue($this->buy($id, 2)['success'], '12 to 14: none');
        $this->assertSame(2, (int)$this->ship($id)['skill_points']);
    }

    public function testAComponentStopsAtTheMaximumLevel(): void
    {
        $top = Upgrade::MAX_LEVEL;
        $id = $this->makePlayer('Maxing', ['sector' => 1, 'credits' => 9_000_000_000_000_000, 'hull' => $top - 2, 'ship_type' => 'merchant']);
        $r = $this->buy($id, 3);
        $this->assertSame(['MAX_LEVEL', 'Hull can only go up 2 more levels (maximum 50 for a Merchant)'], [$r['code'], $r['error']]);
        $info = (new Upgrade($this->db()))->getUpgradeInfo($this->ship($id), self::$config)['hull'];
        $this->assertSame([false, 2], [$info['maxed'], $info['affordable_levels']], 'rich, but only 2 levels left');

        $this->assertTrue($this->buy($id, 2)['success']);
        $this->assertSame($top, (int)$this->ship($id)['hull']);
        $info = (new Upgrade($this->db()))->getUpgradeInfo($this->ship($id), self::$config)['hull'];
        $this->assertSame([true, false, 0], [$info['maxed'], $info['can_afford'], $info['affordable_levels']]);
        $this->assertSame('Hull is already at the maximum level for a Merchant (50)', $this->buy($id, 1)['error']);
    }

    public function testSellingSeveralLevelsRefundsHalfOfEach(): void
    {
        $id = $this->makePlayer('Seller', ['sector' => 1, 'credits' => 0, 'engines' => 3]);
        $model = new Upgrade($this->db());
        $tooMany = $model->downgradeComponent($id, 'engines', self::$config, 4);
        $this->assertSame('Only 3 levels to sell', $tooMany['error']);
        $r = $model->downgradeComponent($id, 'engines', self::$config, 2);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(1125 + 750, $r['refund'], 'half of the 2,250 and 1,500 those levels cost');
        $this->assertSame([1, 1875], [(int)$this->ship($id)['engines'], (int)$this->ship($id)['credits']]);
        $this->assertFalse($model->downgradeComponent($id, 'engines', self::$config, 0)['success']);
    }
}
