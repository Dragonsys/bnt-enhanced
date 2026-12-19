<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\Team;
use BNT\Services\TeamTreasuryService;

/** Team treasury (TeamTreasuryService): deposits, founder and member withdrawals, the log and disband payouts. */
class TeamTreasuryTest extends DbTestCase
{
    private Team $teams;
    private int $founder;
    private int $member;
    private int $teamId;

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(8);
        self::$config['teams'] = ['treasury_enabled' => true, 'treasury_minimum' => 1];
        // These tests are about the treasury itself; the limits on deposits (issue #265) are in BankTransferLimitsTest.
        self::$config['ibank'] = ['transfer_min_turns' => 0, 'transfer_max_pct' => 0.0, 'transfer_wait_minutes' => 0, 'transfer_receiver_wait_minutes' => 0] + (self::$config['ibank'] ?? []);
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $this->teams = new Team($this->db());
        $this->teams->setTreasury($this->tr());
        $this->founder = $this->makePlayer('Founder', ['credits' => 100_000]);
        $this->member = $this->makePlayer('Member', ['credits' => 50_000]);
        $this->teamId = (int)$this->teams->create($this->founder, 'Star Guild', 'Traders');
        $this->assertTrue($this->teams->addMember($this->member, $this->teamId));
    }

    private function tr(): TeamTreasuryService
    {
        return $this->svc('teamTreasuryService');
    }

    private function credits(int $id): int
    {
        return (int)$this->ship($id)['credits'];
    }

    public function testDepositMovesShipCreditsIntoTheTreasury(): void
    {
        $r = $this->tr()->deposit($this->member, 20_000);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(20_000, $r['data']['treasury']);
        $this->assertSame(30_000, $this->credits($this->member));
        $this->assertSame(20_000, $this->tr()->balance($this->teamId));
        $this->assertSame('INSUFFICIENT_CREDITS', $this->tr()->deposit($this->member, 30_001)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->tr()->deposit($this->member, 0)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->tr()->deposit($this->member, -5)['code']);
        $loner = $this->makePlayer('Loner', ['credits' => 10_000]);
        $this->assertSame('NOT_IN_TEAM', $this->tr()->deposit($loner, 100)['code']);
        $this->assertSame(10_000, $this->credits($loner));
        $stats = $this->teams->getStatistics($this->teamId);
        $this->assertSame(20_000, $stats['treasury']);
    }

    public function testFounderWithdrawsFreelyMembersOnlyUpToTheDailyLimit(): void
    {
        $this->tr()->deposit($this->founder, 60_000);
        $this->assertSame('WITHDRAW_LIMIT', $this->tr()->withdraw($this->member, 100)['code'], 'founder only by default');
        $this->assertSame(0, $this->tr()->allowance($this->teamId, $this->member));
        $this->assertSame(60_000, $this->tr()->allowance($this->teamId, $this->founder));

        $this->assertSame('FORBIDDEN', $this->tr()->setMemberLimit($this->member, 1_000_000)['code'], 'members cannot set the limit');
        $this->assertTrue($this->tr()->setMemberLimit($this->founder, 15_000)['success']);
        $this->assertTrue($this->tr()->withdraw($this->member, 10_000)['success']);
        $this->assertSame(5_000, $this->tr()->allowance($this->teamId, $this->member));
        $r = $this->tr()->withdraw($this->member, 6_000);
        $this->assertSame('WITHDRAW_LIMIT', $r['code']);
        $this->assertContains('5,000', $r['error']);
        $this->assertTrue($this->tr()->withdraw($this->member, 5_000)['success']);
        $this->assertSame(65_000, $this->credits($this->member));

        $this->assertSame('INSUFFICIENT_FUNDS', $this->tr()->withdraw($this->founder, 45_001)['code']);
        $this->assertTrue($this->tr()->withdraw($this->founder, 45_000)['success']);
        $this->assertSame(0, $this->tr()->balance($this->teamId));
        $this->assertSame(85_000, $this->credits($this->founder));

        // Yesterday's withdrawals no longer count against the limit.
        $this->db()->execute("UPDATE team_treasury_log SET created_at = now() - interval '1 day' WHERE action = 'withdraw'");
        $this->tr()->deposit($this->founder, 20_000);
        $this->assertSame(15_000, $this->tr()->allowance($this->teamId, $this->member));
    }

    public function testHistoryAndTotals(): void
    {
        $this->tr()->deposit($this->member, 7_000);
        $this->tr()->deposit($this->founder, 3_000);
        $this->tr()->withdraw($this->founder, 1_000);
        $log = $this->tr()->history($this->teamId);
        $this->assertSame(['withdraw', 'deposit', 'deposit'], array_column($log, 'action'));
        $this->assertSame([9_000, 10_000, 7_000], array_column($log, 'balance_after'));
        $this->assertSame('Founder', $log[0]['character_name']);
        $totals = $this->tr()->totals($this->teamId);
        $this->assertSame(['deposited' => 7_000, 'withdrawn' => 0], $totals[$this->member]);
        $this->assertSame(['deposited' => 3_000, 'withdrawn' => 1_000], $totals[$this->founder]);
    }

    public function testDisbandPaysTheTreasuryToTheFounder(): void
    {
        $this->tr()->deposit($this->member, 40_000);
        $this->assertTrue($this->teams->delete($this->teamId));
        $this->assertSame(140_000, $this->credits($this->founder));
        $this->assertSame(0, (int)$this->ship($this->member)['team']);
        $last = $this->db()->fetchOne("SELECT action, amount FROM team_treasury_log WHERE team_id = :t ORDER BY id DESC LIMIT 1", ['t' => $this->teamId]);
        $this->assertSame('disband_payout', $last['action']);
        $this->assertSame(40_000, (int)$last['amount']);
        $this->assertSame('NOT_IN_TEAM', $this->tr()->deposit($this->member, 100)['code']);
    }

    public function testSwitchAndMinimumAmount(): void
    {
        $this->tr()->deposit($this->member, 1_000);
        self::$config['teams']['treasury_enabled'] = false;
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $this->assertSame('TREASURY_DISABLED', $this->tr()->deposit($this->member, 100)['code']);
        $this->assertSame('TREASURY_DISABLED', $this->tr()->withdraw($this->founder, 100)['code']);
        $this->assertSame(1_000, $this->tr()->balance($this->teamId), 'nothing moved');
        self::$config['teams']['treasury_enabled'] = true;
        self::$config['teams']['treasury_minimum'] = 500;
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $this->assertSame('INVALID_AMOUNT', $this->tr()->deposit($this->member, 499)['code']);
    }

    public function testTeamModelRepairs(): void
    {
        $team = $this->teams->find($this->teamId);
        $this->assertSame($this->teamId, (int)$team['team_id']);
        $this->assertSame('Founder', $team['founder_name']);
        $this->assertSame($this->founder, (int)$team['founder_id']);
        $this->assertTrue($this->teams->update($this->teamId, ['description' => 'Public', 'team_desc' => 'Members only']));
        $team = $this->teams->find($this->teamId);
        $this->assertSame('Public', $team['description']);
        $this->assertSame('Members only', $team['notes']);
        $guest = $this->makePlayer('Guest');
        $this->assertTrue($this->teams->createInvitation($this->teamId, $this->founder, $guest));
        $inv = $this->teams->getInvitationsForPlayer($guest);
        $this->assertSame('Star Guild', $inv[0]['team_name']);
        $this->assertTrue($this->teams->postMessage($this->teamId, $this->member, 'Hello'));
        $this->assertSame('Hello', $this->teams->getMessages($this->teamId)[0]['message']);
    }
}
