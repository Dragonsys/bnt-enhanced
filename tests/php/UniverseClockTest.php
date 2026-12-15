<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\UniverseClock;

/** Universe Time (issue #226): the GSD "D.FF" is whole days since the universe began (from 1) and hundredths of the day. */
final class UniverseClockTest extends DbTestCase
{
    private const DAY = 86400;

    private function epoch(): int
    {
        return (int)strtotime('2026-12-01 08:00:00');
    }

    public function tearDown(): void
    {
        UniverseClock::$current = null;
        self::$db->execute('DELETE FROM rounds');
        self::$db->execute('DELETE FROM ships');
    }

    public function testTheFirstMomentIsDayOne(): void
    {
        $e = $this->epoch();
        $this->assertSame('1.00', UniverseClock::gsd($e, $e));
        $this->assertSame('1.00', UniverseClock::gsd($e, $e + 863), 'under 1% of the day is still .00');
        $this->assertSame('1.01', UniverseClock::gsd($e, $e + 864));
    }

    public function testTheFirstDayLastsTwentyFourHours(): void
    {
        $e = $this->epoch();
        $this->assertSame('1.50', UniverseClock::gsd($e, $e + self::DAY / 2));
        $this->assertSame('1.99', UniverseClock::gsd($e, $e + self::DAY - 1), 'the last second of day 1');
        $this->assertSame('2.00', UniverseClock::gsd($e, $e + self::DAY), 'day 2 starts after 24 hours');
    }

    public function testSeventeenThirtyThreeIntoDayThirtySevenIsThirtySevenSeventyThree(): void
    {
        $e = $this->epoch();
        $this->assertSame('37.73', UniverseClock::gsd($e, $e + 36 * self::DAY + 17 * 3600 + 33 * 60));
    }

    public function testTheHundredthsAreCutNeverRoundedSoThereIsNoDotOneHundred(): void
    {
        $e = $this->epoch();
        for ($s = 0; $s < self::DAY; $s += 7) {
            $fraction = substr(UniverseClock::gsd($e, $e + 5 * self::DAY + $s), strpos(UniverseClock::gsd($e, $e + 5 * self::DAY + $s), '.') + 1);
            $this->assertSame(2, strlen($fraction), 'two digits at ' . $s);
            $this->assertTrue((int)$fraction <= 99, 'never .100 at ' . $s);
        }
        $this->assertSame('6.99', UniverseClock::gsd($e, $e + 6 * self::DAY - 1));
        $this->assertSame('6.00', UniverseClock::gsd($e, $e + 5 * self::DAY));
    }

    public function testBeforeTheEpochItIsDayOneNotZeroOrNegative(): void
    {
        $e = $this->epoch();
        $this->assertSame('1.00', UniverseClock::gsd($e, $e - 1));
        $this->assertSame('1.00', UniverseClock::gsd($e, $e - 40 * self::DAY));
    }

    public function testWithoutAnEpochTheDayBeingShownIsDayOne(): void
    {
        $moment = (int)strtotime('2026-12-14 12:00:00');
        $this->assertSame('1.50', UniverseClock::gsd(null, $moment), 'noon of the day shown');
        $this->assertSame('1.00', UniverseClock::gsd(null, (int)strtotime('2026-12-14 00:00:00')));
    }

    public function testParseTakesDatabaseTimestamps(): void
    {
        $this->assertSame((int)strtotime('2026-12-14 10:00:00'), UniverseClock::parse('2026-12-14 10:00:00'));
        $this->assertSame((int)strtotime('2026-12-14 10:00:00'), UniverseClock::parse('2026-12-14 10:00:00.123456'), 'fractional seconds are dropped');
        $this->assertNull(UniverseClock::parse(null));
        $this->assertNull(UniverseClock::parse(''));
        $this->assertNull(UniverseClock::parse('not a date'));
    }

    public function testAClockWithAFixedEpochLabelsDatabaseTimestamps(): void
    {
        $clock = new UniverseClock(null, (int)strtotime('2026-12-01 00:00:00'));
        $this->assertSame('14.73', $clock->at('2026-12-14 17:33:00'));
        $this->assertSame('14.73', $clock->at('2026-12-14 17:33:20.5'));
        UniverseClock::$current = $clock;
        $this->assertSame('GSD 14.73', UniverseClock::label('2026-12-14 17:33:00'));
        $this->assertSame('2026-12-14 17:33:00', UniverseClock::real('2026-12-14 17:33:00.99'));
        $this->assertSame(1, preg_match('/^GSD \d+\.\d\d$/', UniverseClock::label()), 'no timestamp means now');
    }

    public function testWithNoClockTheLabelFallsBackToDayOne(): void
    {
        UniverseClock::$current = null;
        $this->assertSame('GSD 1.73', UniverseClock::label('2026-12-14 17:33:00'));
    }

    public function testTheEpochIsTheNewestRoundsStart(): void
    {
        self::$db->execute("INSERT INTO rounds (started_at, state, ended_at) VALUES ('2026-10-01 00:00:00', 'ended', '2026-11-01 00:00:00')");
        self::$db->execute("INSERT INTO rounds (started_at) VALUES ('2026-12-01 06:00:00')");
        $clock = new UniverseClock(self::$db);
        $this->assertSame((int)strtotime('2026-12-01 06:00:00'), $clock->epoch(), 'a reset starts a new universe time');
        $this->assertSame('1.00', $clock->at('2026-12-01 06:00:00'));
        $this->assertSame('3.25', $clock->at('2026-12-03 12:00:00'));
    }

    public function testTheEpochIsLookedUpOncePerRequest(): void
    {
        self::$db->execute("INSERT INTO rounds (started_at) VALUES ('2026-12-01 00:00:00')");
        $clock = new UniverseClock(self::$db);
        $first = $clock->epoch();
        self::$db->execute("UPDATE rounds SET started_at = '2026-12-10 00:00:00'");
        $this->assertSame($first, $clock->epoch(), 'cached');
        $this->assertTrue((new UniverseClock(self::$db))->epoch() !== $first, 'a new request looks again');
    }

    public function testWithoutARoundTheOldestShipIsTheEpochAndWithoutAnythingThereIsNone(): void
    {
        $this->assertNull((new UniverseClock(self::$db))->epoch(), 'nothing in the universe yet');
        $this->assertSame('1.50', (new UniverseClock(self::$db))->at('2026-12-14 12:00:00'), 'the fallback still gives a GSD');
        self::$db->execute("INSERT INTO ships (email, password_hash, character_name, created_at) VALUES ('a@example.test', 'x', 'Old Hand', '2026-12-01 00:00:00'), ('b@example.test', 'x', 'Newer', '2026-12-05 00:00:00')");
        $clock = new UniverseClock(self::$db);
        $this->assertSame((int)strtotime('2026-12-01 00:00:00'), $clock->epoch());
        $this->assertSame('14.50', $clock->at('2026-12-14 12:00:00'));
    }

    public function testNowComesFromTheDatabaseClockLikeTheStories(): void
    {
        // PHP and the database may run in different time zones; a story stamped now() must read as now, not hours off.
        self::$db->execute("INSERT INTO rounds (started_at) VALUES (LOCALTIMESTAMP - interval '3 days')");
        $stamp = (string)self::$db->fetchOne("SELECT to_char(LOCALTIMESTAMP, 'YYYY-MM-DD HH24:MI:SS') AS t")['t'];
        $clock = new UniverseClock(self::$db);
        $this->assertSame(substr($stamp, 0, 15), substr($clock->now(), 0, 15), 'the database clock');
        $this->assertSame($clock->at($stamp), $clock->at(), 'now and a story stamped now give the same GSD');
        $this->assertSame('4.00', $clock->at(), 'three days after the round began is day 4');
    }

    public function testAMissingRoundsTableDoesNotBreakThePage(): void
    {
        $broken = new UniverseClock(new class extends \BNT\Core\Database {
            public function __construct() {}
            public function fetchOne(string $sql, array $params = []): ?array
            {
                throw new \RuntimeException('relation does not exist');
            }
        });
        $this->assertNull($broken->epoch());
        $this->assertSame('1.50', $broken->at('2026-12-14 12:00:00'));
    }

    public function testBothPageStylesShowTheGsdNextToTheTitleAndStyleIt(): void
    {
        $root = dirname(__DIR__, 2);
        $layout = (string)file_get_contents($root . '/src/Views/layout.php');
        $this->assertSame(1, preg_match('/ds-brand".*?<span class="ds-gsd" title="[^"]*server time">.*?Universe Time/s', $layout), 'Deep Space: after the brand');
        $this->assertSame(1, preg_match('/<h1>BlackNova Traders<\/h1>\s*<\?php if[^?]*\?>\s*<p class="gsd" title="[^"]*server time">.*?Universe Time/s', $layout), 'classic: under the title');
        $this->assertSame(1, preg_match('/\.gsd\s*\{/', (string)file_get_contents($root . '/public/assets/css/space.css')));
        $this->assertSame(1, preg_match('/\.ds \.ds-gsd\s*\{/', (string)file_get_contents($root . '/public/assets/css/deep-space.css')));
    }
}
