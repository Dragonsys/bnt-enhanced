<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\TurnCap;

/** The stored-turns warning and the opt-in turns-full reminder (GitHub issue #91). */
final class TurnCapTest extends DbTestCase
{
    private array $saved = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->saved = self::$config;
        self::$config['game']['max_turns'] = 1000;
        self::$config['game']['turn_warning_pct'] = 90;
        self::$config['scheduler']['turns'] = 2;
        self::$svc = Services::create(self::$config, self::$db);
    }

    public function tearDown(): void
    {
        self::$config = $this->saved;
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function cap(): TurnCap
    {
        return $this->svc('turnCap');
    }

    public function testStatusAndTimeUntilFull(): void
    {
        $ok = $this->cap()->status(['turns' => 400]);
        $this->assertSame(['ok', 40, 1000], [$ok['state'], $ok['pct'], $ok['max']]);
        $this->assertNull(TurnCap::notice($ok));
        // 600 turns to go at 2 every 2 minutes: 600 minutes.
        $this->assertSame([600, '10 h'], [$ok['minutes_to_full'], $ok['full_in']]);

        $near = $this->cap()->status(['turns' => 950]);
        $this->assertSame(['near', 50, '50 min'], [$near['state'], $near['minutes_to_full'], $near['full_in']]);
        $this->assertSame('Turns are nearly full: 950 of 1,000, full in about 50 min.', TurnCap::notice($near));

        $full = $this->cap()->status(['turns' => 1000]);
        $this->assertSame(['full', null], [$full['state'], $full['minutes_to_full']]);
        $this->assertContains('new turns are being lost', TurnCap::notice($full));

        $this->assertSame('3 h 20 min', TurnCap::duration(200));
        $this->assertSame('12 h', TurnCap::duration(725));
        $this->assertSame('2 d 4 h', TurnCap::duration(2 * 1440 + 245));
    }

    public function testTheReminderIsSentOncePerFullBank(): void
    {
        $this->makeUniverse(6);
        $on = $this->makePlayer('Wants', ['turns' => 1000]);
        $off = $this->makePlayer('Ignores', ['turns' => 1000]);
        $this->cap()->setReminder($on, true);
        $inbox = fn(int $id) => (int)self::$db->fetchOne(
            "SELECT COUNT(*) AS c FROM messages WHERE to_id = :id AND subject = 'Your turns are full'", ['id' => $id])['c'];

        $this->assertSame('Turns-full reminders sent: 1', $this->cap()->remind());
        $this->assertSame([1, 0], [$inbox($on), $inbox($off)]);
        $this->cap()->remind();
        $this->assertSame(1, $inbox($on), 'only once while the bank stays full');

        // Spending turns resets it; the next full bank sends another.
        self::$db->execute('UPDATE ships SET turns = 500 WHERE ship_id = :id', ['id' => $on]);
        $this->cap()->remind();
        self::$db->execute('UPDATE ships SET turns = 1000 WHERE ship_id = :id', ['id' => $on]);
        $this->cap()->remind();
        $this->assertSame(2, $inbox($on));

        $this->cap()->setReminder($on, false);
        self::$db->execute('UPDATE ships SET turns = 10 WHERE ship_id = :id', ['id' => $on]);
        $this->cap()->remind();
        self::$db->execute('UPDATE ships SET turns = 1000 WHERE ship_id = :id', ['id' => $on]);
        $this->cap()->remind();
        $this->assertSame(2, $inbox($on), 'no message once turned off');
    }
}
