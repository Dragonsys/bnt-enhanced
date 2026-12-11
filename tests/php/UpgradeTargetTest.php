<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\Upgrade;
use BNT\Services\UpgradeTarget;

/** The saved upgrade target and the credits still needed (GitHub issue #94). */
final class UpgradeTargetTest extends DbTestCase
{
    private function target(): UpgradeTarget
    {
        return $this->svc('upgradeTarget');
    }

    public function testTargetIsPricedLikeTheUpgradesPage(): void
    {
        $this->makeUniverse(6);
        $id = $this->makePlayer('Saver', ['sector' => 1, 'hull' => 10, 'credits' => 1000]);
        $r = $this->target()->set($this->ship($id), 'hull', 13);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $t = $this->target()->forShip($this->ship($id));
        $this->assertSame(['hull', 10, 13, 3], [$t['component'], $t['current'], $t['level'], $t['levels']]);

        // The same price as buying the three levels one after another, with the same discount and alignment prices.
        [$discount, $factor] = $this->svc('tradeService')->upgradePriceTerms($this->ship($id), true);
        $this->assertSame((int)Upgrade::upgradeLevelsCost(10, 3, self::$config, $discount, $factor), $t['cost']);
        $this->assertSame([1000, $t['cost'] - 1000, false], [$t['credits'], $t['needed'], $t['ready']]);
        $this->assertContains('Hull level 13 (3 more levels)', UpgradeTarget::describe($t));
        $this->assertContains('to go.', UpgradeTarget::describe($t));

        self::$db->execute('UPDATE ships SET credits = :c WHERE ship_id = :id', ['c' => $t['cost'], 'id' => $id]);
        $t = $this->target()->forShip($this->ship($id));
        $this->assertSame([0, true], [$t['needed'], $t['ready']]);
        $this->assertContains('You have enough', UpgradeTarget::describe($t));
    }

    public function testBadTargetsAreRefusedAndReachedOnesClear(): void
    {
        $this->makeUniverse(6);
        $id = $this->makePlayer('Saver', ['sector' => 1, 'hull' => 10, 'credits' => 100000000]);
        $this->assertSame('TARGET_REACHED', $this->target()->set($this->ship($id), 'hull', 10)['code']);
        $this->assertSame('INVALID_COMPONENT', $this->target()->set($this->ship($id), 'warp_core', 12)['code']);
        $this->assertSame('MAX_LEVEL', $this->target()->set($this->ship($id), 'hull', Upgrade::MAX_LEVEL + 1)['code']);
        $this->assertNull($this->target()->forShip($this->ship($id)));

        // Buying the levels reaches the target, which then clears itself.
        $this->assertTrue($this->target()->set($this->ship($id), 'hull', 12)['success']);
        $r = $this->svc('tradeService')->buyUpgrade($this->ship($id), 'hull', true, 2);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertNull($this->target()->forShip($this->ship($id)));
        $this->assertNull($this->ship($id)['upgrade_target_component'], 'the reached target is cleared');

        $this->assertTrue($this->target()->set($this->ship($id), 'engines', 5)['success']);
        $this->target()->clear($id);
        $this->assertNull($this->target()->forShip($this->ship($id)));
    }
}
