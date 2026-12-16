<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\PlanetCreditTransfer;

/** Moving credits between your own planets through the bank: move, sweep, fee, turns, base rule and daily cap (issue #157). */
class PlanetCreditTransferTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    /** The service with some ibank settings changed. */
    private function pct(array $ibank = []): PlanetCreditTransfer
    {
        $config = self::$config;
        $config['ibank'] = $ibank + ($config['ibank'] ?? []);
        return new PlanetCreditTransfer($this->db(), $config);
    }

    private function planet(int $owner, string $name, int $credits, bool $base = true, int $sector = 5): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, credits, base) VALUES (:n, :s, :o, :c, :b)',
            ['n' => $name, 's' => $sector, 'o' => $owner, 'c' => $credits, 'b' => $base ? 'true' : 'false']);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function credits(int $planetId): int
    {
        return (int)$this->db()->fetchOne('SELECT credits FROM planets WHERE planet_id = :id', ['id' => $planetId])['credits'];
    }

    private function turns(int $shipId): int
    {
        return (int)$this->ship($shipId)['turns'];
    }

    private function total(): int
    {
        return (int)$this->db()->fetchOne('SELECT COALESCE(SUM(credits), 0) AS s FROM planets')['s'];
    }

    public function testFeeIsRoundedUpInWholeCreditsAndNeverMakesCredits(): void
    {
        $this->assertSame(0, PlanetCreditTransfer::fee(1000, 0.0));
        $this->assertSame(50, PlanetCreditTransfer::fee(1000, 0.05));
        $this->assertSame(3, PlanetCreditTransfer::fee(60, 0.05), '60 * 5% is exactly 3, not 4');
        $this->assertSame(1, PlanetCreditTransfer::fee(1, 0.05), 'a fraction of a credit rounds up');
        $this->assertSame(2, PlanetCreditTransfer::fee(21, 0.05));
        $this->assertSame(21, PlanetCreditTransfer::fee(21, 1.0));
        $this->assertSame(0, PlanetCreditTransfer::fee(0, 0.05));
        $this->assertSame(5_000_000_000_000_000, PlanetCreditTransfer::fee(100_000_000_000_000_000, 0.05), 'no overflow');
        for ($a = 1; $a <= 400; $a++) {
            $fee = PlanetCreditTransfer::fee($a, 0.05);
            $this->assertTrue($fee >= $a * 0.05 - 1e-9 && $fee < $a * 0.05 + 1, "fee of $a is $fee");
            $this->assertTrue($a - $fee <= $a, 'the target never receives more than was taken');
        }
    }

    public function testSweepTurnsAreCeilOfPlanetsOverTen(): void
    {
        $this->assertSame(0, PlanetCreditTransfer::sweepTurns(0, 1));
        $this->assertSame(1, PlanetCreditTransfer::sweepTurns(1, 1));
        $this->assertSame(1, PlanetCreditTransfer::sweepTurns(10, 1));
        $this->assertSame(2, PlanetCreditTransfer::sweepTurns(11, 1));
        $this->assertSame(3, PlanetCreditTransfer::sweepTurns(25, 1));
        $this->assertSame(6, PlanetCreditTransfer::sweepTurns(25, 2));
        $this->assertSame(0, PlanetCreditTransfer::sweepTurns(25, 0));
    }

    public function testSettingsHaveDefaults(): void
    {
        $s = (new PlanetCreditTransfer($this->db(), []))->settings();
        $this->assertSame([0.05, 1, 1, 0], [$s['fee'], $s['move_turns'], $s['sweep_turns'], $s['daily_cap']]);
        $s = $this->pct(['planet_fee' => 0.1, 'planet_move_turns' => 3, 'planet_sweep_turns' => 2, 'planet_daily_cap' => 9000])->settings();
        $this->assertSame([0.1, 3, 2, 9000], [$s['fee'], $s['move_turns'], $s['sweep_turns'], $s['daily_cap']]);
    }

    public function testMoveTakesTheFeeOutOfTheAmountAndCostsATurn(): void
    {
        $me = $this->makePlayer('Banker', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 10_000);
        $b = $this->planet($me, 'Beta', 500);
        $r = $this->pct()->move($me, $a, $b, 2_000);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([2_000, 100, 1_900, 1], [$r['data']['amount'], $r['data']['fee'], $r['data']['received'], $r['data']['turns_used']]);
        $this->assertSame(8_000, $this->credits($a));
        $this->assertSame(2_400, $this->credits($b));
        $this->assertSame(99, $this->turns($me));
        $this->assertSame(1, (int)$this->ship($me)['turns_used']);
        $this->assertContains('Moved 2,000 credits from Alpha to Beta', $r['message']);
        $log = $this->db()->fetchOne('SELECT log_type, log_data FROM logs WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame(PlanetCreditTransfer::LOG_TYPE, (int)$log['log_type']);
        $this->assertSame('planet_credit_move', json_decode($log['log_data'], true)['action']);
    }

    public function testMoveRoundingNeverCreatesCredits(): void
    {
        $me = $this->makePlayer('Rounder', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 1_000);
        $b = $this->planet($me, 'Beta', 0);
        $r = $this->pct()->move($me, $a, $b, 21);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([2, 19], [$r['data']['fee'], $r['data']['received']], '21 * 5% = 1.05, rounded up to 2');
        $this->assertSame(1_000 - 2, $this->total(), 'only the fee leaves the planets');
        // A single credit cannot cover its own fee: refused, nothing taken, no turn spent.
        $before = $this->turns($me);
        $r = $this->pct()->move($me, $a, $b, 1);
        $this->assertSame('INVALID_AMOUNT', $r['code']);
        $this->assertSame([979, 19, $before], [$this->credits($a), $this->credits($b), $this->turns($me)]);
    }

    public function testBothPlanetsNeedABase(): void
    {
        $me = $this->makePlayer('Baseless', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 5_000);
        $plain = $this->planet($me, 'Plain', 5_000, false);
        $b = $this->planet($me, 'Beta', 0);
        $r = $this->pct()->move($me, $a, $plain, 100);
        $this->assertSame('NO_BASE', $r['code']);
        $this->assertContains('Plain has no base', $r['error']);
        $this->assertSame('NO_BASE', $this->pct()->move($me, $plain, $b, 100)['code']);
        $this->assertSame([5_000, 5_000, 0, 100], [$this->credits($a), $this->credits($plain), $this->credits($b), $this->turns($me)]);
        $this->assertTrue($this->pct()->move($me, $a, $b, 100)['success']);
    }

    public function testNotYourPlanetNoSuchPlanetAndSamePlanet(): void
    {
        $me = $this->makePlayer('Owner', ['turns' => 100]);
        $other = $this->makePlayer('Rival', ['turns' => 100]);
        $mine = $this->planet($me, 'Mine', 5_000);
        $mine2 = $this->planet($me, 'Mine Two', 0);
        $theirs = $this->planet($other, 'Theirs', 5_000);
        $this->assertSame('NOT_OWNER', $this->pct()->move($me, $theirs, $mine, 100)['code']);
        $this->assertSame('NOT_OWNER', $this->pct()->move($me, $mine, $theirs, 100)['code']);
        $this->assertSame('PLANET_NOT_FOUND', $this->pct()->move($me, $mine, 99999, 100)['code']);
        $this->assertSame('SAME_PLANET', $this->pct()->move($me, $mine, $mine, 100)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->pct()->move($me, $mine, $mine2, 0)['code']);
        $this->assertSame('INVALID_AMOUNT', $this->pct()->move($me, $mine, $mine2, -5)['code']);
        // A planet shared with your team is not yours, and an unowned (derelict) planet belongs to nobody.
        $this->db()->execute('UPDATE planets SET corp = 1 WHERE planet_id = :id', ['id' => $theirs]);
        $this->assertSame('NOT_OWNER', $this->pct()->move($me, $theirs, $mine, 100)['code']);
        $this->db()->execute('UPDATE planets SET owner = NULL WHERE planet_id = :id', ['id' => $theirs]);
        $this->assertSame('NOT_OWNER', $this->pct()->move($me, $theirs, $mine, 100)['code']);
        $this->assertSame([5_000, 0, 5_000, 100, 100], [$this->credits($mine), $this->credits($mine2), $this->credits($theirs), $this->turns($me), $this->turns($other)]);
    }

    public function testInsufficientCreditsAndTurns(): void
    {
        $me = $this->makePlayer('Poor', ['turns' => 0]);
        $a = $this->planet($me, 'Alpha', 1_000);
        $b = $this->planet($me, 'Beta', 0);
        $r = $this->pct()->move($me, $a, $b, 1_001);
        $this->assertSame('INSUFFICIENT_CREDITS', $r['code']);
        $this->assertContains('1,000', $r['error']);
        $r = $this->pct()->move($me, $a, $b, 1_000);
        $this->assertSame('INSUFFICIENT_TURNS', $r['code']);
        $this->assertSame([1_000, 0, 0], [$this->credits($a), $this->credits($b), $this->turns($me)]);
        $this->db()->execute('UPDATE ships SET turns = 2 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame('INSUFFICIENT_TURNS', $this->pct(['planet_move_turns' => 3])->move($me, $a, $b, 100)['code']);
        $this->assertTrue($this->pct(['planet_move_turns' => 2])->move($me, $a, $b, 100)['success']);
        $this->assertSame(0, $this->turns($me));
        // A free move (0 turns) works with no turns left.
        $this->assertTrue($this->pct(['planet_move_turns' => 0])->move($me, $a, $b, 100)['success']);
    }

    public function testDestroyedShipCannotMove(): void
    {
        $me = $this->makePlayer('Wreck', ['turns' => 10]);
        $a = $this->planet($me, 'Alpha', 1_000);
        $b = $this->planet($me, 'Beta', 0);
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame('SHIP_DESTROYED', $this->pct()->move($me, $a, $b, 100)['code']);
        $this->assertSame('SHIP_DESTROYED', $this->pct()->sweep($me, $b)['code']);
        $this->assertSame([1_000, 0], [$this->credits($a), $this->credits($b)]);
    }

    public function testSweepGathersEveryBasePlanetAndSaysWhatItSkipped(): void
    {
        $me = $this->makePlayer('Sweeper', ['turns' => 100]);
        $target = $this->planet($me, 'Vault', 100);
        $p1 = $this->planet($me, 'One', 10_000);
        $p2 = $this->planet($me, 'Two', 2_000);
        $plain = $this->planet($me, 'Plain', 50_000, false);
        $empty = $this->planet($me, 'Empty', 0);
        $r = $this->pct()->sweep($me, $target);
        $this->assertTrue($r['success'], json_encode($r));
        // Fees are 500 and 100 (5% of each planet), so 11,400 arrive on top of the 100 already there.
        $this->assertSame([12_000, 600, 11_400, 2, 1], [$r['data']['amount'], $r['data']['fee'], $r['data']['received'], $r['data']['planets_swept'], $r['data']['turns_used']]);
        $this->assertSame(['no_base' => 1, 'below_minimum' => 1, 'too_small' => 0, 'daily_cap' => 0], $r['data']['skipped']);
        $this->assertContains('1 planet without a base', $r['message']);
        $this->assertContains('1 planet with too few credits', $r['message']);
        $this->assertSame([11_500, 0, 0, 50_000, 0], [$this->credits($target), $this->credits($p1), $this->credits($p2), $this->credits($plain), $this->credits($empty)]);
        $this->assertSame(99, $this->turns($me));
        $log = $this->db()->fetchOne('SELECT log_data FROM logs WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame('planet_credit_sweep', json_decode($log['log_data'], true)['action']);
    }

    public function testSweepMinimumAndMaximum(): void
    {
        $me = $this->makePlayer('Filter', ['turns' => 100]);
        $target = $this->planet($me, 'Vault', 0);
        $rich = $this->planet($me, 'Rich', 10_000);
        $mid = $this->planet($me, 'Mid', 3_000);
        $poor = $this->planet($me, 'Poor', 400);
        // Only planets holding at least 1,000, and at most 2,000 from each.
        $r = $this->pct()->sweep($me, $target, 1_000, 2_000);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([4_000, 200, 3_800, 2], [$r['data']['amount'], $r['data']['fee'], $r['data']['received'], $r['data']['planets_swept']]);
        $this->assertSame(1, $r['data']['skipped']['below_minimum']);
        $this->assertSame([3_800, 8_000, 1_000, 400], [$this->credits($target), $this->credits($rich), $this->credits($mid), $this->credits($poor)]);
        // A maximum below the minimum makes no sense.
        $this->assertSame('INVALID_AMOUNT', $this->pct()->sweep($me, $target, 500, 100)['code']);
        // Empty or 0 values mean no filter / no limit.
        $r = $this->pct()->sweep($me, $target, null, 0);
        $this->assertTrue($r['success']);
        $this->assertSame([8_000 + 1_000 + 400, 3], [$r['data']['amount'], $r['data']['planets_swept']]);
        $this->assertSame(3, $r['data']['planets_swept']);
    }

    public function testSweepTurnCostIsCeilOfPlanetsOverTen(): void
    {
        $me = $this->makePlayer('Fleet', ['turns' => 100]);
        $target = $this->planet($me, 'Vault', 0);
        for ($i = 1; $i <= 11; $i++) {
            $this->planet($me, "Colony $i", 1_000);
        }
        $r = $this->pct()->sweep($me, $target);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([11, 2], [$r['data']['planets_swept'], $r['data']['turns_used']]);
        $this->assertSame(98, $this->turns($me));
        $this->assertSame(11 * 950, $this->credits($target));
        // Two turns per ten planets doubles it; one turn short refuses the whole sweep.
        for ($i = 1; $i <= 11; $i++) {
            $this->db()->execute('UPDATE planets SET credits = 1000 WHERE planet_name = :n', ['n' => "Colony $i"]);
        }
        $this->db()->execute('UPDATE ships SET turns = 3 WHERE ship_id = :id', ['id' => $me]);
        $before = $this->total();
        $r = $this->pct(['planet_sweep_turns' => 2])->sweep($me, $target);
        $this->assertSame('INSUFFICIENT_TURNS', $r['code']);
        $this->assertSame([$before, 3], [$this->total(), $this->turns($me)]);
    }

    public function testSweepRefusals(): void
    {
        $me = $this->makePlayer('Refused', ['turns' => 100]);
        $other = $this->makePlayer('Stranger', ['turns' => 100]);
        $target = $this->planet($me, 'Vault', 0);
        $plainTarget = $this->planet($me, 'Plain Vault', 0, false);
        $theirs = $this->planet($other, 'Theirs', 9_000);
        $this->planet($me, 'Plain Source', 9_000, false);
        $this->assertSame('NOT_OWNER', $this->pct()->sweep($me, $theirs)['code']);
        $this->assertSame('PLANET_NOT_FOUND', $this->pct()->sweep($me, 99999)['code']);
        $this->assertSame('NO_BASE', $this->pct()->sweep($me, $plainTarget)['code']);
        $r = $this->pct()->sweep($me, $target);
        $this->assertSame('NOTHING_TO_SWEEP', $r['code']);
        $this->assertContains('2 planets without a base', $r['error']);
        $this->assertSame(100, $this->turns($me), 'no turns for a sweep that takes nothing');
        // A planet whose take would be eaten by the fee is left alone.
        $tiny = $this->planet($me, 'Tiny', 1);
        $r = $this->pct()->sweep($me, $target);
        $this->assertSame('NOTHING_TO_SWEEP', $r['code']);
        $this->assertSame(1, $this->credits($tiny));
    }

    public function testDailyCapRefusesAMoveThatWouldPassItAndCountsEveryMove(): void
    {
        $me = $this->makePlayer('Capped', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 100_000);
        $b = $this->planet($me, 'Beta', 0);
        $svc = $this->pct(['planet_daily_cap' => 5_000]);
        $this->assertSame(0, $svc->movedToday($me));
        $this->assertTrue($svc->move($me, $a, $b, 3_000)['success']);
        $this->assertSame(3_000, $svc->movedToday($me), 'the gross amount counts, not what arrived');
        $this->assertSame(2_000, $svc->overview($me)['remaining_today']);
        $r = $svc->move($me, $a, $b, 2_001);
        $this->assertSame('DAILY_CAP', $r['code']);
        $this->assertContains('2,000 left today', $r['error']);
        $this->assertSame(97_000, $this->credits($a));
        $this->assertSame(99, $this->turns($me), 'a refused move costs no turn');
        $r = $svc->move($me, $a, $b, 2_000);
        $this->assertTrue($r['success']);
        $this->assertSame(0, $r['data']['remaining_today']);
        $this->assertSame('DAILY_CAP', $svc->move($me, $b, $a, 100)['code']);
        // Yesterday's moves do not count.
        $this->db()->execute("UPDATE igb_transfers SET transfer_time = now() - interval '2 days'");
        $this->assertSame(0, $svc->movedToday($me));
        $this->assertTrue($svc->move($me, $a, $b, 5_000)['success']);
        // Another ship has its own allowance.
        $you = $this->makePlayer('Neighbour', ['turns' => 100]);
        $this->assertSame(0, $svc->movedToday($you));
    }

    public function testDailyCapZeroMeansNoLimit(): void
    {
        $me = $this->makePlayer('Free', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 1_000_000_000);
        $b = $this->planet($me, 'Beta', 0);
        $svc = $this->pct(['planet_daily_cap' => 0]);
        $this->assertTrue($svc->move($me, $a, $b, 900_000_000)['success']);
        $this->assertNull($svc->overview($me)['remaining_today']);
        $this->assertSame(0, $svc->overview($me)['daily_cap']);
    }

    public function testSweepTakesOnlyWhatIsLeftOfTheCapRichestFirst(): void
    {
        $me = $this->makePlayer('Limited', ['turns' => 100]);
        $target = $this->planet($me, 'Vault', 0);
        $big = $this->planet($me, 'Big', 8_000);
        $small = $this->planet($me, 'Small', 5_000);
        $least = $this->planet($me, 'Least', 3_000);
        $svc = $this->pct(['planet_daily_cap' => 10_000]);
        $r = $svc->sweep($me, $target);
        $this->assertTrue($r['success'], json_encode($r));
        // 8,000 from Big, the 2,000 left of the cap from Small, nothing from Least.
        $this->assertSame([10_000, 500, 9_500, 2], [$r['data']['amount'], $r['data']['fee'], $r['data']['received'], $r['data']['planets_swept']]);
        $this->assertSame(1, $r['data']['skipped']['daily_cap']);
        $this->assertSame(0, $r['data']['remaining_today']);
        $this->assertContains('left out by the daily cap', $r['message']);
        $this->assertSame([9_500, 0, 3_000, 3_000], [$this->credits($target), $this->credits($big), $this->credits($small), $this->credits($least)]);
        // The cap is used up: the next sweep is refused with the cap's own code.
        $r = $svc->sweep($me, $target);
        $this->assertSame('DAILY_CAP', $r['code']);
        $this->assertSame(99, $this->turns($me), 'only the first sweep cost a turn');
    }

    public function testOverviewListsPlanetsCostsAndTurns(): void
    {
        $me = $this->makePlayer('Viewer', ['turns' => 42]);
        $this->planet($me, 'Zulu', 10);
        $this->planet($me, 'Alpha', 20, false, 7);
        $this->planet($this->makePlayer('Else'), 'Not Mine', 30);
        $o = $this->pct(['planet_fee' => 0.1, 'planet_move_turns' => 2, 'planet_sweep_turns' => 3, 'planet_daily_cap' => 500])->overview($me);
        $this->assertSame(['Alpha', 'Zulu'], array_column($o['planets'], 'name'));
        $this->assertSame([false, true], array_column($o['planets'], 'base'));
        $this->assertSame([7, 5], array_column($o['planets'], 'sector'));
        $this->assertSame([10.0, 2, 3, 500, 0, 500, 42], [$o['fee_pct'], $o['move_turns'], $o['sweep_turns_per_10'], $o['daily_cap'], $o['moved_today'], $o['remaining_today'], $o['turns']]);
    }

    public function testCreditsAreConservedExceptForFees(): void
    {
        $me = $this->makePlayer('Auditor', ['turns' => 1000]);
        $ids = [];
        foreach ([123_457, 99_999, 7, 1_000_003, 55_555] as $i => $c) {
            $ids[] = $this->planet($me, "P$i", $c);
        }
        $svc = $this->pct();
        $sum = $this->total();
        $fees = 0;
        mt_srand(157);
        for ($i = 0; $i < 60; $i++) {
            $from = $ids[mt_rand(0, 4)];
            $to = $ids[mt_rand(0, 4)];
            if ($from === $to) {
                continue;
            }
            $amount = mt_rand(1, max(1, (int)($this->credits($from) / 2)));
            $r = $svc->move($me, $from, $to, $amount);
            if ($r['success']) {
                $fees += $r['data']['fee'];
                $this->assertSame($amount, $r['data']['fee'] + $r['data']['received']);
            }
            $this->assertSame($sum - $fees, $this->total(), "after move $i");
        }
        $r = $svc->sweep($me, $ids[0]);
        if ($r['success']) {
            $fees += $r['data']['fee'];
        }
        $this->assertSame($sum - $fees, $this->total());
        foreach ($ids as $id) {
            $this->assertTrue($this->credits($id) >= 0);
        }
    }

    public function testAMoveWaitsForALockedPlanetAndCannotOverdrawIt(): void
    {
        $me = $this->makePlayer('Racer', ['turns' => 100]);
        $a = $this->planet($me, 'Alpha', 1_000);
        $b = $this->planet($me, 'Beta', 0);
        // Another client holds Alpha's row and spends 900 of it; the move re-reads the planet after the lock is released.
        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->query("SELECT credits FROM planets WHERE planet_id = $a FOR UPDATE");
        $other->exec("UPDATE planets SET credits = credits - 900 WHERE planet_id = $a");
        $this->db()->getConnection()->exec("SET lock_timeout = '300ms'");
        $blocked = false;
        try {
            $this->pct()->move($me, $a, $b, 500);
        } catch (\Throwable $e) {
            $blocked = true;   // it queued behind the lock instead of reading a stale balance
            if ($this->db()->getConnection()->inTransaction()) {
                $this->db()->getConnection()->rollBack();
            }
        }
        $this->db()->getConnection()->exec('SET lock_timeout = 0');
        $this->assertTrue($blocked, 'the move waits for the row lock');
        $other->commit();
        $r = $this->pct()->move($me, $a, $b, 500);
        $this->assertSame('INSUFFICIENT_CREDITS', $r['code'], 'only 100 credits are left on Alpha');
        $this->assertSame([100, 0], [$this->credits($a), $this->credits($b)]);
    }
}
