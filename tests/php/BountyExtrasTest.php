<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * Bounty board, anonymous bounties and bounty expiry (BountyService::board / place(..., anonymous) / expireDue).
 */
class BountyExtrasTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function bounty(): \BNT\Services\BountyService
    {
        return $this->svc('bountyService');
    }

    private function bank(int $id, ?int $set = null): int
    {
        if ($set !== null) {
            $this->db()->execute('UPDATE ibank_accounts SET balance = :b WHERE ship_id = :id', ['b' => $set, 'id' => $id]);
        }
        return (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance'];
    }

    private function age(int $bountyId, int $days): void
    {
        $this->db()->execute("UPDATE bounties SET expires_at = now() - make_interval(days => :d) WHERE id = :id", ['d' => $days, 'id' => $bountyId]);
    }

    public function testPlayerBountiesExpireAfterTheConfiguredDays(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $this->bank($placer, 100000);
        $r = $this->bounty()->place($placer, $target, 20000);
        $this->assertTrue($r['success']);
        $this->assertNotNull($r['expires_at']);
        $days = (strtotime($r['expires_at']) - time()) / 86400;
        $this->assertTrue($days > 29.9 && $days <= 30.0, "30 days, got $days");
        $this->assertSame(0, $r['fee']);
        $this->assertFalse($r['anonymous']);
    }

    public function testExpiredBountiesCannotBeClaimedAndRefundHalfToTheIgb(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $killer = $this->makePlayer('Hunter', ['credits' => 0]);
        $this->bank($placer, 100000);
        $this->bounty()->place($placer, $target, 30000);
        $this->bounty()->place($placer, $target, 10000);
        $this->assertSame(60000, $this->bank($placer));
        $ids = array_map(fn($r) => (int)$r['id'], $this->db()->fetchAll('SELECT id FROM bounties ORDER BY id'));
        $this->age($ids[0], 1);

        // Past its expiry but not yet swept: already invisible and unclaimable.
        $this->assertSame(10000, $this->bounty()->openTotal($target));
        $this->assertCount(1, $this->bounty()->openOn($target));
        $this->assertSame('expired', $this->bounty()->placedBy($placer)[1]['state']);

        $sweep = $this->bounty()->expireDue();
        $this->assertSame(['expired' => 1, 'refunded' => 15000], $sweep);
        $this->assertSame(75000, $this->bank($placer), '50% back to the IGB');
        $this->assertSame(['expired' => 0, 'refunded' => 0], $this->bounty()->expireDue(), 'refunded once only');
        $mine = $this->bounty()->placedBy($placer);
        $this->assertSame('expired', $mine[1]['state']);
        $this->assertSame(15000, $mine[1]['refunded']);
        $this->assertSame('open', $mine[0]['state']);

        $this->assertSame(10000, $this->bounty()->claim($killer, $target), 'only the live bounty pays');
        $this->assertSame(10000, (int)$this->ship($killer)['credits']);
        $this->assertSame('claimed', $this->bounty()->placedBy($placer)[0]['state']);
        $this->assertSame('Hunter', $this->bounty()->placedBy($placer)[0]['claimed_by_name']);
        // A claimed bounty never expires or refunds.
        $this->age($ids[1], 1);
        $this->assertSame(['expired' => 0, 'refunded' => 0], $this->bounty()->expireDue());
    }

    public function testFederationBountiesNeverExpireAndNoLifetimeMeansForever(): void
    {
        $target = $this->makePlayer('Target');
        $this->svc('alignmentService')->apply($target, -2000, 'bad');
        $fed = $this->db()->fetchOne('SELECT expires_at FROM bounties WHERE placed_by IS NULL AND target_id = :t', ['t' => $target]);
        $this->assertNull($fed['expires_at']);
        $this->assertSame(0, $this->bounty()->expireDue()['expired']);

        self::$config['alignment']['player_bounty_days'] = 0;
        self::$config['alignment']['player_bounty_expiry_refund_pct'] = 0;
        $svc = \BNT\Core\Services::create(self::$config, self::$db)['bountyService'];
        $placer = $this->makePlayer('Placer');
        $this->bank($placer, 50000);
        $r = $svc->place($placer, $target, 10000);
        $this->assertTrue($r['success']);
        $this->assertNull($r['expires_at']);
        $this->assertSame(0, $svc->refundPct());
    }

    public function testAnonymousBountiesCostAFeeAndHideThePlacer(): void
    {
        $placer = $this->makePlayer('Secret');
        $open = $this->makePlayer('Openly');
        $target = $this->makePlayer('Target');
        $this->bank($placer, 21999);
        $r = $this->bounty()->place($placer, $target, 20000, true);
        $this->assertFalse($r['success'], '20,000 + 10% fee is more than the balance');
        $this->assertContains('22,000', $r['error']);
        $this->bank($placer, 22000);
        $r = $this->bounty()->place($placer, $target, 20000, true);
        $this->assertTrue($r['success']);
        $this->assertSame(2000, $r['fee']);
        $this->assertTrue($r['anonymous']);
        $this->assertSame(0, $this->bank($placer));
        $this->assertSame(20000, $this->bounty()->openTotal($target), 'the fee is not part of the bounty');

        $this->bank($open, 50000);
        $this->bounty()->place($open, $target, 15000);
        $on = $this->bounty()->openOn($target);
        $this->assertCount(2, $on);
        $this->assertTrue($on[0]['anonymous']);
        $this->assertNull($on[0]['placed_by']);
        $this->assertNull($on[0]['placed_by_name']);
        $this->assertSame('Openly', $on[1]['placed_by_name']);
        $this->assertSame('player', $on[1]['source']);

        $board = $this->bounty()->board();
        $this->assertCount(1, $board);
        $this->assertSame(['Openly'], $board[0]['placers']);
        $this->assertSame(1, $board[0]['anonymous']);
        $this->assertNotContains('Secret', json_encode($board));
        $this->assertNotContains('Secret', json_encode($on));
        // The placer still sees their own bounty.
        $this->assertTrue($this->bounty()->placedBy($placer)[0]['anonymous']);
        $this->assertSame('Target', $this->bounty()->placedBy($placer)[0]['target_name']);
    }

    public function testBoardGroupsByTargetAndSortsByTotal(): void
    {
        $placer = $this->makePlayer('Placer');
        $small = $this->makePlayer('Small');
        $big = $this->makePlayer('Big');
        $gone = $this->makePlayer('Gone');
        $this->bank($placer, 1000000);
        $this->bounty()->place($placer, $small, 10000);
        $this->bounty()->place($placer, $big, 50000);
        $this->bounty()->place($placer, $big, 20000);
        $this->bounty()->place($placer, $gone, 90000);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $gone]);
        $this->svc('alignmentService')->apply($small, -2000, 'bad');   // + 20,000 Federation bounty

        $board = $this->bounty()->board();
        $this->assertSame(['Big', 'Small'], array_column($board, 'character_name'), 'destroyed ships are not listed');
        $this->assertSame(70000, $board[0]['total']);
        $this->assertSame(2, $board[0]['count']);
        $this->assertSame(['Placer'], $board[0]['placers'], 'each placer once');
        $this->assertSame(30000, $board[1]['total']);
        $this->assertSame(20000, $board[1]['federation']);
        $this->assertSame(10000, $board[1]['player']);
        $this->assertSame('Pirate', $board[1]['tier']);
        $this->assertNotNull($board[0]['expires_at']);
    }

    public function testTheDailyTaskSweepsExpiredBounties(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $this->bank($placer, 40000);
        $this->bounty()->place($placer, $target, 40000);
        $this->age((int)$this->db()->fetchOne('SELECT id FROM bounties')['id'], 2);
        $out = $this->svc('npcTasks')->alignmentDrift();
        $this->assertContains('bounties expired 1 (refunded 20000 cr)', $out);
        $this->assertSame(20000, $this->bank($placer));
    }
}
