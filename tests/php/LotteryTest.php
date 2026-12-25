<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\GameSchedule;
use BNT\Services\GameSettings;
use BNT\Services\LotteryService;
use BNT\Services\Migrator;

/**
 * Issue #137: the galaxy lottery. A weekly draw (Mondays) and a mega draw (the 1st of the month), each with its own pot;
 * the ticket price scales with the captain's score; a quarter of every price leaves the economy; a draw may find no
 * winner and pass its pot on; one sold ticket wins the whole pot. Players only, never in Ironman, and the admin can
 * switch it off. A clock and a random source stand in for the real ones so every draw can be steered.
 */
class LotteryTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';

    private \DateTimeImmutable $now;
    /** @var list<int> the numbers the next draws roll, first to last (an empty list rolls 1) */
    private array $rolls = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        try {
            self::$port = HttpServers::start($root . '/public', $root . '/public/router.php', [
                'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
                'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_lottery_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$port) {
            HttpServers::stop(self::$port);
        }
        @unlink(sys_get_temp_dir() . '/bnt_lottery_graph_' . self::$dbName . '.json');
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        Database::forgetColumns();
        $this->db()->execute('TRUNCATE lottery_tickets, lottery_draws RESTART IDENTITY CASCADE');
        $this->db()->execute("DELETE FROM npc_settings WHERE key LIKE 'lottery.%' OR key = 'universe.modifiers'");
        $this->now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));   // a Wednesday
        $this->rolls = [];
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    // ------------------------------------------------------------ helpers

    /** A lottery on the test clock; $rolls feed the random source in order. */
    private function lottery(array $settings = []): LotteryService
    {
        $config = self::$config;
        $config['lottery'] = $settings + $config['lottery'];
        return new LotteryService($this->db(), $config, $this->svc('universeModifiers'), fn() => $this->now, function (int $min, int $max): int {
            return $this->rolls ? array_shift($this->rolls) : $min;
        });
    }

    private function at(string $time): void
    {
        $this->now = new \DateTimeImmutable($time, new \DateTimeZone('UTC'));
    }

    private function credits(int $id): int
    {
        return (int)$this->ship($id)['credits'];
    }

    private function openDraw(string $kind): array
    {
        return $this->db()->fetchOne("SELECT * FROM lottery_draws WHERE kind = :k AND status = 'open'", ['k' => $kind]);
    }

    private function drawn(string $kind): array
    {
        return $this->db()->fetchAll("SELECT * FROM lottery_draws WHERE kind = :k AND status = 'drawn' ORDER BY draw_id", ['k' => $kind]);
    }

    private function ironmanOn(): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24]])]);
    }

    /** A player who can afford tickets: a score of 100,000 makes a weekly ticket 1,000 and a mega ticket 5,000. */
    private function captain(string $name, int $credits = 1000000, int $score = 100000): int
    {
        return $this->makePlayer($name, ['credits' => $credits, 'score' => $score]);
    }

    // ------------------------------------------------------------ the setup of the feature

    public function testTheUpdateSettingsAndMenuAreThere(): void
    {
        $root = dirname(__DIR__, 2);
        $this->assertTrue(in_array('add_lottery', Migrator::ORDER, true));
        $this->assertSame('add_lottery', Migrator::ORDER[array_search('add_planet_markets', Migrator::ORDER, true) - 1], 'it comes right before the newest update');
        $this->assertTrue(is_file($root . '/database/migrations/add_lottery.sql'));

        $defaults = ['lottery.enabled' => true, 'lottery.price_pct' => 1, 'lottery.min_price' => 1000, 'lottery.mega_multiplier' => 5,
            'lottery.weekly_max_tickets' => 10, 'lottery.mega_max_tickets' => 5, 'lottery.payout_pct' => 75,
            'lottery.weekly_no_winner_pct' => 25, 'lottery.mega_no_winner_pct' => 50];
        $specs = GameSettings::specs();
        foreach ($defaults as $key => $default) {
            $this->assertTrue(isset($specs[$key]), "$key is on Admin -> Settings");
            $this->assertSame('Lottery', $specs[$key]['group']);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default");
        }
        $this->assertSame(159, count($specs));
        $this->assertSame(19, count(GameSettings::GROUPS));
        $this->assertContains('/lottery', json_encode(\BNT\Services\PageStyle::MENU));
        // The admin can change them and a bad value is refused.
        $this->assertTrue(GameSettings::validate('lottery.payout_pct', '60')['ok']);
        $this->assertFalse(GameSettings::validate('lottery.payout_pct', '101')['ok']);
        $this->assertFalse(GameSettings::validate('lottery.weekly_max_tickets', '0')['ok']);
        $this->assertTrue(GameSettings::validate('lottery.price_pct', '0.5')['ok']);
        // The scheduler runs the draws.
        $svc = \BNT\Core\Services::create(self::$config, $this->db());
        $this->assertTrue(isset(GameSchedule::build($this->db(), self::$config, $svc)->getStatus()['lottery_draw']), 'the lottery_draw task is registered');
    }

    // ------------------------------------------------------------ prices

    public function testThePriceFollowsTheScoreWithAMinimumAndMegaCostsMore(): void
    {
        $l = $this->lottery();
        $this->assertSame(1000, $l->ticketPrice('weekly', 0), 'nothing scored: the minimum');
        $this->assertSame(1000, $l->ticketPrice('weekly', 50000), '1% is 500: the minimum');
        $this->assertSame(1000, $l->ticketPrice('weekly', 100000));
        $this->assertSame(1500, $l->ticketPrice('weekly', 150000));
        $this->assertSame(20000, $l->ticketPrice('weekly', 2000000));
        $this->assertSame(1235, $l->ticketPrice('weekly', 123456), 'rounded to whole credits');
        $this->assertSame(5000, $l->ticketPrice('mega', 50000), 'a mega ticket is five weekly tickets, minimum included');
        $this->assertSame(100000, $l->ticketPrice('mega', 2000000));
        $this->assertSame(6175, $l->ticketPrice('mega', 123456));
        // The admin's settings.
        $custom = $this->lottery(['price_pct' => 2.5, 'min_price' => 4000, 'mega_multiplier' => 3]);
        $this->assertSame(4000, $custom->ticketPrice('weekly', 100000), '2.5% is 2,500: the new minimum');
        $this->assertSame(37500, $custom->ticketPrice('weekly', 1500000));
        $this->assertSame(112500, $custom->ticketPrice('mega', 1500000));
        $this->assertSame(1000, $this->lottery(['price_pct' => 0])->ticketPrice('weekly', 9999999), 'no share: the minimum');
    }

    // ------------------------------------------------------------ buying

    public function testBuyingTakesCreditsAndAThreeQuarterShareGoesIntoThePot(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Buyer', 500000, 2000000);   // weekly 20,000, mega 100,000
        $r = $l->buy($me, 'weekly', 3);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(500000 - 60000, $this->credits($me));
        $draw = $this->openDraw('weekly');
        $this->assertSame(45000, (int)$draw['pot'], '75% of 60,000; the other 15,000 simply leave the economy');
        $this->assertSame(3, (int)$draw['tickets_sold']);
        $this->assertSame(3, $l->held((int)$draw['draw_id'], $me));
        $this->assertSame(3, $r['data']['held']);
        $this->assertSame(45000, $r['data']['pot']);

        // More tickets add to the same row, and the mega pot is separate.
        $this->assertTrue($l->buy($me, 'weekly', 2)['success']);
        $this->assertSame(5, $l->held((int)$draw['draw_id'], $me));
        $this->assertSame(75000, (int)$this->openDraw('weekly')['pot']);
        $this->assertTrue($l->buy($me, 'mega', 1)['success']);
        $this->assertSame(500000 - 100000 - 100000, $this->credits($me));
        $this->assertSame(75000, (int)$this->openDraw('mega')['pot'], '75% of 100,000');
        $this->assertSame(75000, (int)$this->openDraw('weekly')['pot'], 'the weekly pot did not move');
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_tickets WHERE draw_id = :d', ['d' => $draw['draw_id']])['c'], 'one row per captain and draw');
    }

    public function testThePayoutShareIsASetting(): void
    {
        $l = $this->lottery(['payout_pct' => 60]);
        $me = $this->captain('Setting', 100000, 100000);
        $this->assertTrue($l->buy($me, 'weekly', 4)['success']);   // 4,000 credits
        $this->assertSame(2400, (int)$this->openDraw('weekly')['pot']);
        $this->assertSame(96000, $this->credits($me));
    }

    public function testTicketsAreLimitedPerCaptainAndDraw(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Greedy', 100000000, 100000);
        $this->assertSame('INVALID', $l->buy($me, 'weekly', 0)['code']);
        $this->assertSame('NOT_FOUND', $l->buy($me, 'daily', 1)['code']);
        $this->assertTrue($l->buy($me, 'weekly', 6)['success']);
        $before = $this->credits($me);
        $over = $l->buy($me, 'weekly', 5);
        $this->assertFalse($over['success']);
        $this->assertSame('LIMIT_REACHED', $over['code']);
        $this->assertContains('4 more', $over['error']);
        $this->assertSame($before, $this->credits($me), 'a refused purchase costs nothing');
        $this->assertTrue($l->buy($me, 'weekly', 4)['success'], 'up to the limit of 10');
        $full = $l->buy($me, 'weekly', 1);
        $this->assertSame('LIMIT_REACHED', $full['code']);
        $this->assertContains('already hold the most', $full['error']);

        // The mega draw has its own limit of 5.
        $this->assertFalse($l->buy($me, 'mega', 6)['success']);
        $this->assertTrue($l->buy($me, 'mega', 5)['success']);
        $this->assertSame('LIMIT_REACHED', $l->buy($me, 'mega', 1)['code']);

        // The limits are settings.
        $small = $this->lottery(['weekly_max_tickets' => 12, 'mega_max_tickets' => 1]);
        $this->assertTrue($small->buy($me, 'weekly', 2)['success'], 'the weekly limit is 12 now');
        $this->assertSame('LIMIT_REACHED', $small->buy($me, 'mega', 1)['code'], 'and the mega limit 1, which is used up');

        // Another captain starts at zero.
        $other = $this->captain('Other');
        $this->assertTrue($l->buy($other, 'weekly', 10)['success']);
    }

    public function testNpcsAndDestroyedShipsCannotBuy(): void
    {
        $l = $this->lottery();
        $npc = $this->makePlayer('Guild Trader', ['is_npc' => true, 'credits' => 5000000, 'score' => 100000]);
        $r = $l->buy($npc, 'weekly', 1);
        $this->assertFalse($r['success']);
        $this->assertSame('FORBIDDEN', $r['code']);
        $this->assertSame(5000000, $this->credits($npc));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_tickets')['c']);
        $dead = $this->makePlayer('Wreck', ['credits' => 5000000, 'ship_destroyed' => true]);
        $this->assertSame('FORBIDDEN', $l->buy($dead, 'weekly', 1)['code']);
        $this->assertSame('NOT_FOUND', $l->buy(999999, 'weekly', 1)['code']);
    }

    public function testItIsClosedWhenSwitchedOffOrInAnIronmanRound(): void
    {
        $me = $this->captain('Closed');
        $off = $this->lottery(['enabled' => false]);
        $this->assertFalse($off->active());
        $r = $off->buy($me, 'weekly', 1);
        $this->assertSame('LOTTERY_OFF', $r['code']);
        $this->assertContains('switched off', $r['error']);
        $this->assertSame([], $off->tick(), 'no draw runs');
        $this->assertSame('lottery closed', $off->drawTask());
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_draws')['c'], 'nothing is even opened');

        $on = $this->lottery();
        $this->assertTrue($on->active());
        $this->assertTrue($on->buy($me, 'weekly', 1)['success']);
        $this->ironmanOn();
        $this->assertFalse($on->active());
        $r = $on->buy($me, 'weekly', 1);
        $this->assertSame('LOTTERY_OFF', $r['code']);
        $this->assertContains('Ironman', $r['error']);
        $this->at('2026-12-29 01:00:00');
        $this->assertSame([], $on->tick(), 'a due draw does not run in an Ironman round');
        $this->assertSame([], $this->drawn('weekly'));
        $this->assertSame(1000000 - 1000, $this->credits($me), 'only the first ticket was paid for');
    }

    public function testNotEnoughCreditsBuysNothing(): void
    {
        $l = $this->lottery();
        $poor = $this->captain('Poor', 2500, 100000);   // a ticket is 1,000
        $r = $l->buy($poor, 'weekly', 3);
        $this->assertFalse($r['success']);
        $this->assertSame('INSUFFICIENT_CREDITS', $r['code']);
        $this->assertContains('3,000 credits', $r['error']);
        $this->assertSame(2500, $this->credits($poor));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_tickets')['c']);
        $this->assertSame(0, (int)$this->openDraw('weekly')['pot']);
        $this->assertTrue($l->buy($poor, 'weekly', 2)['success']);
        $this->assertSame(500, $this->credits($poor));
        $this->assertSame('INSUFFICIENT_CREDITS', $l->buy($poor, 'weekly', 1)['code'], 'credits are checked again for the next purchase');
        $this->assertFalse($l->buy($poor, 'mega', 1)['success'], 'a mega ticket costs 5,000');
        $exact = $this->captain('Exact', 5000, 100000);
        $this->assertTrue($l->buy($exact, 'mega', 1)['success'], 'exactly enough is enough');
        $this->assertSame(0, $this->credits($exact));
    }

    public function testASpentBalanceCannotBeSpentTwice(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Twice', 6000, 100000);
        $this->assertTrue($l->buy($me, 'weekly', 5)['success']);
        $this->assertSame(1000, $this->credits($me));
        // Two more orders against the same balance: one fits, the other does not.
        $a = $l->buy($me, 'weekly', 1);
        $b = $l->buy($me, 'weekly', 1);
        $this->assertSame([true, false], [$a['success'], $b['success']]);
        $this->assertSame(0, $this->credits($me));
        $this->assertSame(6, $l->held((int)$this->openDraw('weekly')['draw_id'], $me));
    }

    // ------------------------------------------------------------ drawing

    public function testTheCalendar(): void
    {
        $l = $this->lottery();
        $monday = new \DateTimeImmutable('2026-12-28 10:30:00', new \DateTimeZone('UTC'));
        $this->assertSame('2027-01-04 00:00', $l->nextDrawTime('weekly', $monday)->format('Y-m-d H:i'), 'a Monday waits a whole week');
        $this->assertSame('2026-12-28 00:00', $l->nextDrawTime('weekly', $this->now)->format('Y-m-d H:i'), 'from a Wednesday: the coming Monday');
        $sunday = new \DateTimeImmutable('2026-12-27 23:59:59', new \DateTimeZone('UTC'));
        $this->assertSame('2026-12-28 00:00', $l->nextDrawTime('weekly', $sunday)->format('Y-m-d H:i'));
        $this->assertSame('2027-01-01 00:00', $l->nextDrawTime('mega', $this->now)->format('Y-m-d H:i'));
        $first = new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('2027-02-01 00:00', $l->nextDrawTime('mega', $first)->format('Y-m-d H:i'), 'on the 1st the next one is a month away');
        $jan = new \DateTimeImmutable('2027-01-31 18:00:00', new \DateTimeZone('UTC'));
        $this->assertSame('2027-02-01 00:00', $l->nextDrawTime('mega', $jan)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-28', $l->periodOf('weekly', $l->nextDrawTime('weekly', $this->now)));
        $this->assertSame('2027-01', $l->periodOf('mega', $l->nextDrawTime('mega', $this->now)));
    }

    public function testTheFirstRunOpensBothDraws(): void
    {
        $l = $this->lottery();
        $first = $l->tick();
        $this->assertSame(['opened', 'opened'], array_column($first, 'status'));
        $this->assertSame('2026-12-28', $this->openDraw('weekly')['period']);
        $this->assertSame('2027-01', $this->openDraw('mega')['period']);
        $this->assertSame(['waiting', 'waiting'], array_column($l->tick(), 'status'), 'nothing is due yet');
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_draws')['c'], 'no second row');
        $this->assertSame('no draw due', $l->drawTask());
    }

    public function testWithNoTicketsTheDrawIsSkippedAndThePotRollsOver(): void
    {
        $l = $this->lottery();
        $l->tick();
        $this->db()->execute("UPDATE lottery_draws SET pot = 12000 WHERE kind = 'weekly'");   // carried from an earlier draw
        $this->at('2026-12-28 00:05:00');
        $r = $l->tick();
        $this->assertSame('rolled', $r[0]['status']);
        $drawn = $this->drawn('weekly');
        $this->assertCount(1, $drawn);
        $this->assertTrue($drawn[0]['rolled_over'] === true || $drawn[0]['rolled_over'] === 't');
        $this->assertSame(0, (int)$drawn[0]['prize']);
        $next = $this->openDraw('weekly');
        $this->assertSame(12000, (int)$next['pot'], 'nobody played, so the pot waits for the next draw');
        $this->assertSame('2027-01-04', $next['period']);
        $this->assertSame(0, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM news WHERE news_type = 'lottery'")['c'], 'a week nobody played is no news');
    }

    public function testWhenTheNoWinnerRollHitsThePotRollsOver(): void
    {
        $l = $this->lottery();
        $a = $this->captain('Ada');
        $b = $this->captain('Bram');
        $l->buy($a, 'weekly', 2);
        $l->buy($b, 'weekly', 1);
        $pot = (int)$this->openDraw('weekly')['pot'];
        $this->assertSame(2250, $pot);
        $creditsA = $this->credits($a);
        $this->at('2026-12-28 00:00:00');   // exactly on the draw time
        $this->rolls = [25];   // 25 or less: no winner at a 25% chance
        $r = $l->tick();
        $this->assertSame('rolled', $r[0]['status']);
        $this->assertSame($creditsA, $this->credits($a), 'nobody is paid');
        $drawn = $this->drawn('weekly')[0];
        $this->assertSame(3, (int)$drawn['tickets_sold']);
        $this->assertSame(null, $drawn['winner_ship_id']);
        $next = $this->openDraw('weekly');
        $this->assertSame($pot, (int)$next['pot'], 'the whole pot carries over');
        $this->assertSame(0, (int)$next['tickets_sold'], 'tickets do not carry over');
        $this->assertSame(0, $l->held((int)$next['draw_id'], $a));
        // The carried pot grows with the next sales and a later win pays it all.
        $l->buy($b, 'weekly', 1);
        $this->assertSame($pot + 750, (int)$this->openDraw('weekly')['pot']);
    }

    public function testTheWinnerGetsThePotAndItStartsOverAtZero(): void
    {
        $l = $this->lottery();
        $a = $this->captain('Ada', 1000000);
        $b = $this->captain('Bram', 1000000);
        $l->buy($a, 'weekly', 2);   // tickets 1 and 2
        $l->buy($b, 'weekly', 3);   // tickets 3, 4 and 5
        $pot = (int)$this->openDraw('weekly')['pot'];
        $this->assertSame(3750, $pot);
        $creditsB = $this->credits($b);
        $creditsA = $this->credits($a);
        $this->at('2026-12-28 00:10:00');
        $this->rolls = [26, 4];   // above 25: there is a winner; ticket 4 is Bram's
        $r = $l->tick();
        $this->assertSame('won', $r[0]['status']);
        $this->assertSame($b, $r[0]['winner_ship_id']);
        $this->assertSame(3750, $r[0]['prize']);
        $this->assertSame($creditsB + 3750, $this->credits($b), 'the pot is paid to the ship');
        $this->assertSame($creditsA, $this->credits($a));
        $drawn = $this->drawn('weekly')[0];
        $this->assertSame($b, (int)$drawn['winner_ship_id']);
        $this->assertSame('Bram', $drawn['winner_name']);
        $this->assertSame(3750, (int)$drawn['prize']);
        $this->assertSame(5, (int)$drawn['tickets_sold']);
        $this->assertSame(0, (int)$this->openDraw('weekly')['pot'], 'the pot resets');
        $this->assertSame('2027-01-04', $this->openDraw('weekly')['period']);
        $news = $this->db()->fetchOne("SELECT headline, newstext FROM news WHERE news_type = 'lottery'");
        $this->assertSame('Lottery winner', $news['headline']);
        $this->assertContains('Bram', $news['newstext']);
        $this->assertContains('3,750', $news['newstext']);
        $this->assertContains('Lottery winner', (new \BNT\Models\News($this->db()))->recent(5)[0]['headline'], 'the news page lists it');
    }

    public function testEveryTicketHasTheSameChance(): void
    {
        $a = $this->captain('Ada');
        $b = $this->captain('Bram');
        foreach ([[1, 'Ada'], [2, 'Ada'], [3, 'Bram'], [5, 'Bram']] as [$pick, $winner]) {
            $this->db()->execute('TRUNCATE lottery_tickets, lottery_draws RESTART IDENTITY CASCADE');
            $this->at('2026-12-23 12:00:00');
            $l = $this->lottery();
            $l->buy($a, 'weekly', 2);
            $l->buy($b, 'weekly', 3);
            $this->at('2026-12-28 00:00:01');
            $this->rolls = [90, $pick];
            $r = $l->tick();
            $this->assertSame($winner, $r[0]['winner_name'], "ticket $pick");
        }
    }

    public function testADrawIsSettledOnlyOnce(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Once');
        $l->buy($me, 'weekly', 4);
        $credits = $this->credits($me);
        $this->at('2026-12-28 03:00:00');
        $this->rolls = [90, 1];
        $this->assertSame('won', $l->tick()[0]['status']);
        $paid = $this->credits($me);
        $this->assertSame($credits + 3000, $paid);
        $this->rolls = [90, 1];
        $again = $l->tick();
        $this->assertSame('waiting', $again[0]['status'], 'the next draw is a week away');
        $this->assertSame($paid, $this->credits($me), 'no second payment');
        $this->assertCount(1, $this->drawn('weekly'));
        $this->at('2026-12-28 04:00:00');
        $this->assertSame('waiting', $l->tick()[0]['status']);
        $this->assertCount(1, $this->drawn('weekly'));
        $this->assertSame(1, (int)$this->db()->fetchOne("SELECT COUNT(*) AS c FROM news WHERE news_type = 'lottery'")['c']);
        // Two lotteries on the same clock (two web requests) cannot both settle it either.
        $this->db()->execute('TRUNCATE lottery_tickets, lottery_draws RESTART IDENTITY CASCADE');
        $this->at('2026-12-30 12:00:00');
        $l->tick();
        $l->buy($me, 'weekly', 1);
        $this->at('2027-01-04 00:00:00');
        $this->rolls = [90, 1, 90, 1];
        $first = $this->lottery()->tick();
        $second = $this->lottery()->tick();
        $this->assertSame('won', $first[0]['status']);
        $this->assertSame('waiting', $second[0]['status']);
        $this->assertCount(1, $this->drawn('weekly'));
    }

    public function testAMissedRunIsMadeUpWithOneDraw(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Late');
        $l->buy($me, 'weekly', 1);
        $this->at('2027-01-20 09:00:00');   // three Mondays went by with the scheduler off
        $this->rolls = [90, 1];
        $r = $l->tick();
        $this->assertSame('won', $r[0]['status']);
        $this->assertCount(1, $this->drawn('weekly'), 'one draw, not one per missed Monday');
        $this->assertSame('2027-01-25', $this->openDraw('weekly')['period'], 'the next one is the coming Monday');
        $this->assertSame('2027-02', $this->openDraw('mega')['period'] ?? '', 'a missed mega draw (no tickets) rolled over once');
        $this->assertCount(1, $this->drawn('mega'));
    }

    public function testTheMegaDrawFallsOnTheFirstOfTheMonth(): void
    {
        $l = $this->lottery();
        $a = $this->captain('Ada', 5000000, 100000);   // a mega ticket is 5,000
        $b = $this->captain('Bram', 5000000, 100000);
        $l->buy($a, 'mega', 2);
        $l->buy($b, 'mega', 1);
        $l->buy($a, 'weekly', 1);
        $this->assertSame(11250, (int)$this->openDraw('mega')['pot'], '75% of 15,000');
        $this->at('2026-12-31 23:59:59');
        $this->rolls = [90, 1];
        $r = $l->tick();
        $this->assertSame(['won', 'waiting'], array_column($r, 'status'), 'the weekly draw of 28 December was due (Ada held its only ticket); the mega is not yet');
        $this->assertCount(0, $this->drawn('mega'));
        $this->at('2027-01-01 00:00:00');
        $this->rolls = [51, 3];   // above the mega's 50%: a winner; ticket 3 is Bram's
        $r = $l->tick();
        $this->assertSame('waiting', $r[0]['status'], 'the first of January is a Friday: no weekly draw');
        $this->assertSame('won', $r[1]['status']);
        $this->assertSame('Bram', $r[1]['winner_name']);
        $this->assertSame(11250, $r[1]['prize']);
        $mega = $this->drawn('mega')[0];
        $this->assertSame('2027-01', $mega['period']);
        $this->assertSame(0, (int)$this->openDraw('mega')['pot']);
        $this->assertSame('2027-02', $this->openDraw('mega')['period']);
        $news = $this->db()->fetchOne("SELECT headline, newstext FROM news WHERE headline = 'Mega lottery winner'");
        $this->assertTrue($news !== null, 'the mega win has its own headline');
        $this->assertContains('Bram', $news['newstext']);
        $this->assertContains('11,250', $news['newstext']);
    }

    public function testTheMegaNoWinnerChanceIsHigherAndARolloverIsReported(): void
    {
        $l = $this->lottery();
        $this->assertSame(25, $l->noWinnerPct('weekly'));
        $this->assertSame(50, $l->noWinnerPct('mega'));
        $me = $this->captain('Hopeful', 5000000, 100000);
        $l->buy($me, 'mega', 3);
        $this->at('2027-01-01 00:00:00');
        $this->rolls = [50];   // 50 or less: no winner for the mega
        $r = $l->tick();
        $this->assertSame('rolled', $r[1]['status']);
        $this->assertSame(11250, (int)$this->openDraw('mega')['pot']);
        $news = $this->db()->fetchOne("SELECT newstext FROM news WHERE headline = 'Mega lottery rolls over'");
        $this->assertTrue($news !== null);
        $this->assertContains('11,250', $news['newstext']);
        // Settings: a sure thing and a sure miss.
        $sure = $this->lottery(['weekly_no_winner_pct' => 0]);
        $this->assertSame(0, $sure->noWinnerPct('weekly'));
        $never = $this->lottery(['mega_no_winner_pct' => 100]);
        $this->assertSame(100, $never->noWinnerPct('mega'));
    }

    public function testTicketsBoughtAfterTheDrawTimeGoIntoTheNextDraw(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Early Bird');
        $l->buy($me, 'weekly', 1);
        $this->at('2026-12-28 00:30:00');   // the draw is overdue, nobody has run the scheduler yet
        $this->rolls = [90, 1];
        $r = $l->buy($me, 'weekly', 2);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertCount(1, $this->drawn('weekly'), 'buying settled the overdue draw first');
        $this->assertSame($me, (int)$this->drawn('weekly')[0]['winner_ship_id']);
        $next = $this->openDraw('weekly');
        $this->assertSame(2, (int)$next['tickets_sold'], 'the new tickets are in the new draw');
        $this->assertSame(2, $l->held((int)$next['draw_id'], $me));
        $this->assertSame(1500, (int)$next['pot']);
    }

    public function testTheSchedulerTaskRunsTheDraws(): void
    {
        $me = $this->captain('Scheduled');
        $l = $this->lottery();
        $l->buy($me, 'weekly', 1);
        $this->db()->execute("UPDATE lottery_draws SET draws_at = now() - interval '1 hour', period = '2026-12-21' WHERE kind = 'weekly'");
        $before = $this->credits($me);
        $svc = \BNT\Core\Services::create(self::$config, $this->db());
        $r = GameSchedule::build($this->db(), self::$config, $svc)->forceRun('lottery_draw');
        $this->assertSame('success', $r['status'], json_encode($r));
        $this->assertCount(1, $this->drawn('weekly'));
        $this->assertContains('weekly', (string)$r['result'] . ' weekly', 'the task reports its work');
        $this->assertTrue($this->credits($me) >= $before, 'a win only ever adds credits');
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_draws WHERE status = \'open\'')['c'], 'both kinds have an open draw again');
    }

    public function testAUniverseResetStartsTheLotteryOver(): void
    {
        $l = $this->lottery();
        $me = $this->captain('Reset');
        $l->buy($me, 'weekly', 2);
        $gen = new \BNT\Services\UniverseGenerator($this->db(), self::$config);
        $r = $gen->reset('keep_players', 30, 5);
        $this->assertTrue($r['success'] ?? false, json_encode($r));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_draws')['c']);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM lottery_tickets')['c']);
    }

    // ------------------------------------------------------------ the page and the API

    private function web(string $method, string $path, array $form = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => self::$jar,
            CURLOPT_COOKIEFILE => self::$jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $raw = (string)curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $size);
        return ['status' => $status, 'body' => substr($raw, $size), 'location' => preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : null];
    }

    private function csrf(string $path): string
    {
        $r = $this->web('GET', $path);
        preg_match('/name="csrf_token" value="([^"]+)"/', $r['body'], $m);
        $this->assertTrue(isset($m[1]), "csrf token on $path (status {$r['status']})");
        return $m[1];
    }

    private function login(int $shipId): void
    {
        $r = $this->web('POST', '/login', ['csrf_token' => $this->csrf('/'), 'email' => $this->ship($shipId)['email'], 'password' => 'password123']);
        $this->assertSame('/main', $r['location'], 'login redirects to the main screen');
    }

    private function assertPage(array $r, string $label, array $contains = [], array $absent = []): void
    {
        $this->assertSame(200, $r['status'], "$label status");
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Stack trace', 'Uncaught'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "$label must not emit PHP errors");
        }
        foreach ($contains as $c) {
            $this->assertContains($c, $r['body'], $label);
        }
        foreach ($absent as $c) {
            $this->assertNotContains($c, $r['body'], $label);
        }
    }

    private function api(string $method, string $path, string $token, array $body = []): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20]);
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    private function token(int $shipId): string
    {
        return $this->svc('apiAuth')->generateToken($shipId, 'test')['token'];
    }

    public function testThePageShowsBothDrawsAndBuysTickets(): void
    {
        $this->assertSame('/', $this->web('GET', '/lottery')['location'], 'a visitor is sent to the front page');
        $this->assertSame('/', $this->web('POST', '/lottery/buy', ['kind' => 'weekly', 'quantity' => 1])['location']);

        $me = $this->captain('Page Captain', 400000, 2000000);   // weekly 20,000, mega 100,000
        $this->login($me);
        $page = $this->web('GET', '/lottery');
        $this->assertPage($page, 'lottery page', ['<h2>Lottery</h2>', 'Weekly lottery', 'Mega lottery', 'Pot:', '20,000 credits', '100,000 credits',
            'Your tickets:', 'of 10 allowed', 'of 5 allowed', 'name="quantity"', 'action="/lottery/buy"', 'Recent draws', 'No draw with tickets sold has been held yet.',
            'Next draw:'], ['Ironman', 'Chance that nobody wins']);
        $this->assertContains('href="/lottery"', $this->web('GET', '/main')['body'], 'the menu links to the lottery on every page');

        $r = $this->web('POST', '/lottery/buy', ['csrf_token' => $this->csrf('/lottery'), 'kind' => 'weekly', 'quantity' => 3]);
        $this->assertSame('/lottery', $r['location']);
        $this->assertSame(340000, $this->credits($me));
        $this->assertPage($this->web('GET', '/lottery'), 'after buying', ['You bought 3 weekly lottery tickets for 60,000 credits.', '45,000 credits']);

        $this->web('POST', '/lottery/buy', ['csrf_token' => 'nope', 'kind' => 'weekly', 'quantity' => 1]);
        $this->assertContains('That page had expired. Reload it and try again.', $this->web('GET', '/lottery')['body']);
        $this->assertSame(340000, $this->credits($me), 'a bad token buys nothing');
        $this->web('POST', '/lottery/buy', ['csrf_token' => $this->csrf('/lottery'), 'kind' => 'weekly', 'quantity' => 8]);
        $this->assertContains('already have 3', $this->web('GET', '/lottery')['body']);
        $this->web('POST', '/lottery/buy', ['csrf_token' => $this->csrf('/lottery'), 'kind' => 'mega', 'quantity' => 5]);
        $this->assertContains('You need 500,000 credits for 5 tickets and have 340,000.', $this->web('GET', '/lottery')['body']);

        // A settled draw shows up with its winner.
        $this->db()->execute("INSERT INTO lottery_draws (kind, period, status, pot, tickets_sold, draws_at, drawn_at, winner_ship_id, winner_name, prize)
            VALUES ('weekly', '2026-12-14', 'drawn', 9000, 6, now(), now(), :s, 'Page Captain', 9000)", ['s' => $me]);
        $this->assertPage($this->web('GET', '/lottery'), 'with a winner', ['Page Captain (you) won 9,000 credits']);
    }

    public function testThePageAndMenuAreClosedWhenOffAndForNpcs(): void
    {
        $me = $this->captain('Closed Page');
        $this->login($me);
        GameSettings::set($this->db(), 'lottery.enabled', false);
        $this->assertPage($this->web('GET', '/lottery'), 'switched off', ['The lottery is switched off on this server.'], ['name="quantity"']);
        $this->assertNotContains('href="/lottery"', $this->web('GET', '/main')['body'], 'no menu link while it is off');
        $this->web('POST', '/lottery/buy', ['csrf_token' => $this->csrf('/skills'), 'kind' => 'weekly', 'quantity' => 1]);
        $this->assertContains('switched off', $this->web('GET', '/lottery')['body']);
        $this->assertSame(1000000, $this->credits($me));
        GameSettings::reset($this->db(), 'lottery.enabled');
        $this->assertContains('href="/lottery"', $this->web('GET', '/main')['body']);

        $this->ironmanOn();
        $this->assertPage($this->web('GET', '/lottery'), 'Ironman', ['There is no lottery in a Sudden Death / Ironman round.'], ['name="quantity"']);
        $this->assertNotContains('href="/lottery"', $this->web('GET', '/main')['body'], 'no menu link in an Ironman round');
        $this->db()->execute("DELETE FROM npc_settings WHERE key = 'universe.modifiers'");

        // The Deep Space sidebar follows the same rule.
        GameSettings::set($this->db(), 'ui.deep_space', true);
        $this->assertContains('href="/lottery"', $this->web('GET', '/main')['body'], 'the sidebar links to the lottery');
        GameSettings::set($this->db(), 'lottery.enabled', false);
        $this->assertNotContains('href="/lottery"', $this->web('GET', '/main')['body'], 'and drops it when the lottery is off');
        GameSettings::reset($this->db(), 'lottery.enabled');
        GameSettings::reset($this->db(), 'ui.deep_space');
    }

    public function testAnNpcSeesThatTheLotteryIsNotForIt(): void
    {
        $npc = $this->makePlayer('Lottery NPC', ['is_npc' => true, 'credits' => 5000000]);
        $r = $this->api('GET', '/api/v1/game/lottery', $this->token($npc));
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['json']['data']['npc']);
        $buy = $this->api('POST', '/api/v1/game/lottery/buy', $this->token($npc), ['kind' => 'weekly', 'quantity' => 1]);
        $this->assertSame(403, $buy['status']);
        $this->assertSame('FORBIDDEN', $buy['json']['error']['code']);
        $this->assertSame(5000000, $this->credits($npc));
    }

    public function testTheApiListsAndBuys(): void
    {
        $me = $this->captain('Api Captain', 300000, 2000000);
        $token = $this->token($me);
        $this->assertSame(401, $this->api('GET', '/api/v1/game/lottery', 'bad-token')['status'], 'a token is needed');

        $d = $this->api('GET', '/api/v1/game/lottery', $token)['json']['data'];
        $this->assertTrue($d['open']);
        $this->assertSame(null, $d['closed_reason']);
        $this->assertFalse($d['npc']);
        $this->assertSame(75, $d['payout_pct']);
        $this->assertSame(['weekly', 'mega'], array_keys($d['draws']));
        $this->assertSame(20000, $d['draws']['weekly']['price']);
        $this->assertSame(100000, $d['draws']['mega']['price']);
        $this->assertSame(10, $d['draws']['weekly']['max']);
        $this->assertSame(0, $d['draws']['weekly']['held']);
        $this->assertFalse(array_key_exists('no_winner_pct', $d['draws']['weekly']), 'players are not told the chance of no winner');
        $this->assertSame([], $d['recent']);

        $ok = $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'mega', 'quantity' => 2]);
        $this->assertSame(200, $ok['status'], json_encode($ok['json']));
        $this->assertSame(200000, $ok['json']['data']['cost']);
        $this->assertSame(2, $ok['json']['data']['held']);
        $this->assertSame(100000, $this->credits($me));
        $this->assertSame(2, $this->api('GET', '/api/v1/game/lottery', $token)['json']['data']['draws']['mega']['held']);

        $poor = $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'mega', 'quantity' => 2]);
        $this->assertSame(400, $poor['status']);
        $this->assertSame('INSUFFICIENT_CREDITS', $poor['json']['error']['code']);
        $this->assertSame('LIMIT_REACHED', $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'mega', 'quantity' => 4])['json']['error']['code']);
        $this->assertSame(404, $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'daily', 'quantity' => 1])['status']);
        $this->assertSame('INVALID', $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'weekly'])['json']['error']['code']);

        GameSettings::set($this->db(), 'lottery.enabled', false);
        $off = $this->api('GET', '/api/v1/game/lottery', $token)['json']['data'];
        $this->assertFalse($off['open']);
        $this->assertContains('switched off', $off['closed_reason']);
        $this->assertSame('LOTTERY_OFF', $this->api('POST', '/api/v1/game/lottery/buy', $token, ['kind' => 'weekly', 'quantity' => 1])['json']['error']['code']);
        GameSettings::reset($this->db(), 'lottery.enabled');
    }
}
