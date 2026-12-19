<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\IBank;
use BNT\Models\Team;
use BNT\Services\GameSettings;
use BNT\Services\TeamTreasuryService;
use BNT\Services\TransferLimits;

/**
 * Issue #265: limits against mule accounts on bank transfers and team treasury deposits (TransferLimits).
 * The web and API refusals are in IBankTest and ApiIntegrationTest.
 */
class BankTransferLimitsTest extends DbTestCase
{
    private const OFF = ['transfer_min_turns' => 0, 'transfer_max_pct' => 0.0, 'transfer_wait_minutes' => 0, 'transfer_receiver_wait_minutes' => 0];

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(8);
    }

    /** A bank (and the treasury) running with every limit off except the ones given. */
    private function bank(array $limits = []): IBank
    {
        self::$config['ibank'] = $limits + self::OFF + (self::$config['ibank'] ?? []);
        $bank = new IBank($this->db());
        $bank->setTransferLimits(new TransferLimits($this->db(), self::$config));
        return $bank;
    }

    private function treasury(): TeamTreasuryService
    {
        return new TeamTreasuryService($this->db(), self::$config);
    }

    /** A player with the given turns used, bank balance and no credits on the ship, so net worth is easy to work out. */
    private function sender(string $name, int $turnsUsed, int $balance, int $score = 0): int
    {
        $id = $this->makePlayer($name, ['turns_used' => $turnsUsed, 'credits' => 0, 'score' => $score]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = :b, loan = 0 WHERE ship_id = :id', ['b' => $balance, 'id' => $id]);
        return $id;
    }

    private function balance(int $id): int
    {
        return (int)$this->db()->fetchOne('SELECT balance FROM ibank_accounts WHERE ship_id = :id', ['id' => $id])['balance'];
    }

    /** Pretend the sender's last transfers (bank and treasury) happened $minutes ago. */
    private function age(int $minutes): void
    {
        $this->db()->execute("UPDATE igb_transfers SET transfer_time = transfer_time - make_interval(mins => :m)", ['m' => $minutes]);
        $this->db()->execute("UPDATE team_treasury_log SET created_at = created_at - make_interval(mins => :m)", ['m' => $minutes]);
    }

    public function testDefaultsAreOnAndMild(): void
    {
        $s = IBank::settings(self::$config);
        $this->assertSame(100, $s['transfer_min_turns']);
        $this->assertSame(0.5, $s['transfer_max_pct']);
        $this->assertSame(5, $s['transfer_wait_minutes']);
        $this->assertSame(30, $s['transfer_receiver_wait_minutes']);
        $this->assertTrue((new TransferLimits($this->db(), self::$config))->active());
        $this->assertFalse((new TransferLimits($this->db(), ['ibank' => self::OFF]))->active());
        foreach (['transfer_min_turns', 'transfer_max_pct', 'transfer_wait_minutes', 'transfer_receiver_wait_minutes'] as $key) {
            $this->assertTrue(isset(GameSettings::GROUPS['Bank']["ibank.$key"]), "ibank.$key is on Admin -> Settings");
        }
    }

    public function testMinimumTurnsPlayed(): void
    {
        $bank = $this->bank(['transfer_min_turns' => 100]);
        $mule = $this->sender('Mule', 99, 10000);
        $main = $this->sender('Main', 500, 0);
        $r = $bank->transfer($mule, $main, 1000, 0.0);
        $this->assertFalse($r['success']);
        $this->assertSame('TRANSFER_MIN_TURNS', $r['code']);
        $this->assertContains('at least 100 turns', $r['error'], 'the refusal says why');
        $this->assertContains('you have used 99', $r['error']);
        $this->assertSame([10000, 0], [$this->balance($mule), $this->balance($main)], 'nothing moved');

        $this->db()->execute('UPDATE ships SET turns_used = 100 WHERE ship_id = :id', ['id' => $mule]);
        $this->assertTrue($bank->transfer($mule, $main, 1000, 0.0)['success'], 'exactly the minimum is enough');
        $this->assertSame(1000, $this->balance($main));
        $this->assertTrue($bank->transfer($main, $mule, 10, 0.0)['success'], 'the receiver needs no turns, only the sender does');
    }

    public function testCapAsShareOfNetWorth(): void
    {
        $bank = $this->bank(['transfer_max_pct' => 0.5]);
        // Score 100 is a net worth of 10,000, plus 40,000 in the bank: 50,000, so 25,000 is the most.
        $mule = $this->sender('Mule', 1000, 40000, 100);
        $main = $this->sender('Main', 1000, 0);
        $r = $bank->transfer($mule, $main, 25001, 0.0);
        $this->assertFalse($r['success']);
        $this->assertSame('TRANSFER_TOO_LARGE', $r['code']);
        $this->assertContains('at most 50% of your net worth', $r['error']);
        $this->assertContains('25,000 credits', $r['error']);
        $this->assertSame(40000, $this->balance($mule));
        $this->assertTrue($bank->transfer($mule, $main, 25000, 0.0)['success'], 'the cap itself is allowed');

        // A loan counts against net worth, and a stale score never counts for less than the credits on the ship.
        $this->db()->execute('UPDATE ibank_accounts SET balance = 40000, loan = 20000 WHERE ship_id = :id', ['id' => $mule]);   // 10,000 + 40,000 - 20,000
        $this->assertFalse($bank->transfer($mule, $main, 15001, 0.0)['success']);
        $this->assertTrue($bank->transfer($mule, $main, 15000, 0.0)['success']);
        $this->db()->execute('UPDATE ships SET score = 0, credits = 100000 WHERE ship_id = :id', ['id' => $main]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 1000000 WHERE ship_id = :id', ['id' => $main]);
        $r = $bank->transfer($main, $mule, 550001, 0.0);   // (100,000 + 1,000,000) / 2 = 550,000
        $this->assertSame('TRANSFER_TOO_LARGE', $r['code'] ?? '');
        $this->assertTrue($bank->transfer($main, $mule, 550000, 0.0)['success']);
    }

    public function testWaitBetweenTransfersFromTheSameSender(): void
    {
        $bank = $this->bank(['transfer_wait_minutes' => 5]);
        $a = $this->sender('Sender', 1000, 100000);
        $b = $this->sender('Receiver One', 1000, 0);
        $c = $this->sender('Receiver Two', 1000, 0);
        $this->assertTrue($bank->transfer($a, $b, 100, 0.0)['success']);
        $r = $bank->transfer($a, $c, 100, 0.0);   // another receiver does not help
        $this->assertFalse($r['success']);
        $this->assertSame('TRANSFER_WAIT', $r['code']);
        $this->assertContains('wait 5 more minutes', $r['error']);
        $this->assertSame(0, $this->balance($c));
        $this->age(3);
        $this->assertContains('wait 2 more minutes', $bank->transfer($a, $c, 100, 0.0)['error']);
        $this->age(3);
        $this->assertTrue($bank->transfer($a, $c, 100, 0.0)['success'], 'allowed again after the wait');
        $this->assertSame(100, $this->balance($c));
    }

    public function testWaitBetweenTransfersToTheSameReceiver(): void
    {
        $bank = $this->bank(['transfer_receiver_wait_minutes' => 30]);
        $a = $this->sender('Sender', 1000, 100000);
        $b = $this->sender('Main One', 1000, 0);
        $c = $this->sender('Main Two', 1000, 0);
        $this->assertTrue($bank->transfer($a, $b, 100, 0.0)['success']);
        $this->assertTrue($bank->transfer($a, $c, 100, 0.0)['success'], 'a different receiver is fine');
        $r = $bank->transfer($a, $b, 100, 0.0);
        $this->assertFalse($r['success']);
        $this->assertSame('TRANSFER_WAIT_RECEIVER', $r['code']);
        $this->assertContains('Main One', $r['error'], 'the refusal names the receiver');
        $this->age(29);
        $this->assertFalse($bank->transfer($a, $b, 100, 0.0)['success']);
        $this->age(2);
        $this->assertTrue($bank->transfer($a, $b, 100, 0.0)['success']);
        $this->assertSame(200, $this->balance($b));
    }

    public function testZeroSwitchesEveryLimitOff(): void
    {
        $bank = $this->bank();   // all four at 0
        $mule = $this->sender('Mule', 0, 1000000, 0);
        $main = $this->sender('Main', 0, 0);
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($bank->transfer($mule, $main, 300000, 0.0)['success'], "transfer $i with no turns, no cap and no wait");
        }
        $this->assertSame(900000, $this->balance($main));
    }

    public function testMovingCreditsBetweenYourOwnPlanetsIsNotATransfer(): void
    {
        $bank = $this->bank(['transfer_wait_minutes' => 5, 'transfer_receiver_wait_minutes' => 30]);
        $a = $this->sender('Sender', 1000, 100000);
        $b = $this->sender('Receiver', 1000, 0);
        // A planet credit move is a row with the ship at both ends (PlanetCreditTransfer).
        $this->db()->execute('INSERT INTO igb_transfers (from_ship, to_ship, amount) VALUES (:a, :a2, 5000)', ['a' => $a, 'a2' => $a]);
        $this->assertTrue($bank->transfer($a, $b, 100, 0.0)['success']);
    }

    public function testTreasuryDepositsMeetTheSameLimits(): void
    {
        $this->bank();
        $teams = new Team($this->db());
        $main = $this->sender('Main', 0, 0);   // the founder has played no turns: withdrawals are not checked
        $mule = $this->makePlayer('Mule', ['turns_used' => 50, 'credits' => 20000]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 0, loan = 0 WHERE ship_id = :id', ['id' => $mule]);
        $teamId = (int)$teams->create($main, 'Mule Farm', 'x');
        $this->assertTrue($teams->addMember($mule, $teamId));

        // Minimum turns.
        self::$config['ibank']['transfer_min_turns'] = 100;
        $r = $this->treasury()->deposit($mule, 1000);
        $this->assertFalse($r['success']);
        $this->assertSame('TRANSFER_MIN_TURNS', $r['code']);
        $this->assertContains('pay into the team treasury', $r['error']);
        $this->assertSame([20000, 0], [(int)$this->ship($mule)['credits'], $this->treasury()->balance($teamId)], 'nothing moved');
        self::$config['ibank']['transfer_min_turns'] = 0;

        // Share of net worth: 20,000 on the ship, nothing in the bank, so 10,000 at a time.
        self::$config['ibank']['transfer_max_pct'] = 0.5;
        $r = $this->treasury()->deposit($mule, 10001);
        $this->assertSame('TRANSFER_TOO_LARGE', $r['code'] ?? '');
        $this->assertContains('deposit may be at most 50%', $r['error'] ?? '');
        $this->assertSame(0, $this->treasury()->balance($teamId));
        self::$config['ibank']['transfer_max_pct'] = 0.0;

        // Waits: any transfer, and the same team.
        self::$config['ibank']['transfer_wait_minutes'] = 5;
        $this->assertTrue($this->treasury()->deposit($mule, 1000)['success']);
        $r = $this->treasury()->deposit($mule, 1000);
        $this->assertSame('TRANSFER_WAIT', $r['code'] ?? '');
        self::$config['ibank']['transfer_wait_minutes'] = 0;
        self::$config['ibank']['transfer_receiver_wait_minutes'] = 30;
        $r = $this->treasury()->deposit($mule, 1000);
        $this->assertSame('TRANSFER_WAIT_RECEIVER', $r['code'] ?? '');
        $this->assertContains('team treasury', $r['error'] ?? '');
        $this->age(31);
        $this->assertTrue($this->treasury()->deposit($mule, 1000)['success']);
        $this->assertSame(2000, $this->treasury()->balance($teamId));

        // The founder takes it out with no turns played and no wait: only deposits are limited.
        $this->assertTrue($this->treasury()->withdraw($main, 1500)['success']);
        $this->assertTrue($this->treasury()->withdraw($main, 500)['success']);
        $this->assertSame(2000, (int)$this->ship($main)['credits']);
    }

    public function testBankTransfersAndTreasuryDepositsCountTogetherForTheWait(): void
    {
        $bank = $this->bank(['transfer_wait_minutes' => 5]);
        $teams = new Team($this->db());
        $boss = $this->sender('Boss', 1000, 0);
        $mule = $this->makePlayer('Mule', ['turns_used' => 1000, 'credits' => 5000]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 5000, loan = 0 WHERE ship_id = :id', ['id' => $mule]);
        $teamId = (int)$teams->create($boss, 'Pool', 'x');
        $teams->addMember($mule, $teamId);

        $this->assertTrue($this->treasury()->deposit($mule, 100)['success']);
        $this->assertSame('TRANSFER_WAIT', $bank->transfer($mule, $boss, 100, 0.0)['code'] ?? '', 'a deposit counts as a transfer');
        $this->age(6);
        $this->assertTrue($bank->transfer($mule, $boss, 100, 0.0)['success']);
        $this->assertSame('TRANSFER_WAIT', $this->treasury()->deposit($mule, 100)['code'] ?? '', 'and a transfer counts as a deposit');
        $this->age(6);
        $this->assertTrue($this->treasury()->deposit($mule, 100)['success']);
    }

    public function testTreasuryCapUsesTheBankBalanceToo(): void
    {
        $this->bank();
        self::$config['ibank']['transfer_max_pct'] = 0.5;
        $teams = new Team($this->db());
        $boss = $this->sender('Boss', 1000, 0);
        $rich = $this->makePlayer('Rich', ['turns_used' => 1000, 'credits' => 25000, 'score' => 0]);
        $this->db()->execute('UPDATE ibank_accounts SET balance = 0, loan = 0 WHERE ship_id = :id', ['id' => $rich]);
        $teamId = (int)$teams->create($boss, 'Pool', 'x');
        $teams->addMember($rich, $teamId);
        $this->assertSame('TRANSFER_TOO_LARGE', $this->treasury()->deposit($rich, 25000)['code'] ?? '', 'net worth 25,000, so 12,500 at most');
        $this->db()->execute('UPDATE ibank_accounts SET balance = 30000 WHERE ship_id = :id', ['id' => $rich]);   // net worth 55,000, most 27,500
        $this->assertTrue($this->treasury()->deposit($rich, 25000)['success']);
    }
}
