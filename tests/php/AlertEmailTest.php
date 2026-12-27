<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\AlertEmail;
use BNT\Services\GameSettings;
use BNT\Services\Mailer;
use BNT\Services\PlayerAlerts;

/**
 * Issue #317: a captain who asks for it gets the player alerts that came in while they were away in one email. Alerts
 * raised while they are active stay in the inbox only, emails are bundled and spaced out, nothing is sent twice, and none of
 * it happens when the admin switch is off, the mail driver is 'none' or the database update has not been applied.
 */
class AlertEmailTest extends DbTestCase
{
    private string $log = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $this->log = sys_get_temp_dir() . '/bnt_alert_mail_' . bin2hex(random_bytes(4)) . '.log';
        $this->assertGreaterThan(0, (int)$this->svc('pressService')->reporterId());
    }

    public function tearDown(): void
    {
        @unlink($this->log);
    }

    private function config(array $alerts = [], string $driver = 'log'): array
    {
        $config = self::$config;
        $config['alerts'] = $alerts + ($config['alerts'] ?? []);
        $config['mail'] = ['driver' => $driver, 'log_path' => $this->log, 'from' => 'game@example.com', 'from_name' => 'BNT'];
        $config['app_url'] = 'https://game.example.com';
        return $config;
    }

    private function email(array $alerts = [], string $driver = 'log'): AlertEmail
    {
        $config = $this->config($alerts, $driver);
        return new AlertEmail($this->db(), $config, new Mailer($config), fn(): string => 'https://game.example.com');
    }

    private function alerts(AlertEmail $email, array $over = []): PlayerAlerts
    {
        $config = $this->config($over);
        $alerts = new PlayerAlerts($this->db(), $config, $this->svc('pressService'));
        $alerts->setEmail($email);
        return $alerts;
    }

    /** Set when the captain last loaded a page. */
    private function away(int $shipId, int $minutes): void
    {
        $this->db()->execute("UPDATE ships SET last_login = now() - (CAST(:m AS INTEGER) * interval '1 minute') WHERE ship_id = :id", ['m' => $minutes, 'id' => $shipId]);
    }

    private function who(int $shipId): array
    {
        return ['ship_id' => $shipId, 'character_name' => $this->ship($shipId)['character_name']];
    }

    /** @return array<int, array<string, mixed>> */
    private function inbox(int $shipId): array
    {
        return $this->db()->fetchAll('SELECT * FROM messages WHERE to_id = :id ORDER BY message_id', ['id' => $shipId]);
    }

    private function due(int $shipId): int
    {
        return (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages WHERE to_id = :id AND alert_email_due = TRUE', ['id' => $shipId])['c'];
    }

    /** @return list<array{to: string, subject: string, body: string}> the emails the log driver wrote */
    private function mails(): array
    {
        $out = [];
        foreach (array_filter(explode("\n=====\n", (string)@file_get_contents($this->log))) as $entry) {
            [$head, $body] = explode("\n\n", $entry, 2) + [1 => ''];
            preg_match('/^To: (.+)$/m', $head, $to);
            preg_match('/^Subject: (.+)$/m', $head, $subject);
            $out[] = ['to' => trim($to[1] ?? ''), 'subject' => trim($subject[1] ?? ''), 'body' => $body];
        }
        return $out;
    }

    /** A captain who has been away for $minutes, and asked for the emails unless $wants is false. */
    private function player(string $name, int $minutes = 30, bool $wants = true): int
    {
        $id = $this->makePlayer($name, ['ship_name' => $name . ' Runner', 'alert_email' => $wants ? 't' : 'f']);
        $this->away($id, $minutes);
        return $id;
    }

    private function emailedAt(int $shipId, ?int $minutesAgo): void
    {
        $this->db()->execute($minutesAgo === null ? 'UPDATE ships SET alert_emailed_at = NULL WHERE ship_id = :id'
            : "UPDATE ships SET alert_emailed_at = now() - (CAST(:m AS INTEGER) * interval '1 minute') WHERE ship_id = :id",
            ['id' => $shipId] + ($minutesAgo === null ? [] : ['m' => $minutesAgo]));
    }

    // ------------------------------------------------------------ the choice

    public function testTheChoiceIsSavedAndStartsOff(): void
    {
        $email = $this->email();
        $me = $this->makePlayer('Chooser');
        $this->assertFalse(AlertEmail::wanted($this->ship($me)), 'off by default');
        $this->assertTrue($email->setWanted($me, true));
        $this->assertTrue(AlertEmail::wanted($this->ship($me)));
        $this->assertTrue($email->setWanted($me, false));
        $this->assertFalse(AlertEmail::wanted($this->ship($me)));
    }

    public function testTheChoiceIsOfferedOnlyWhereMailCanBeSent(): void
    {
        $this->assertTrue($this->email()->available());
        $this->assertFalse($this->email([], 'none')->available(), 'the mail driver is none');
        $this->assertFalse($this->email(['email_enabled' => false])->available(), 'the admin switch is off');
        $this->assertTrue($this->email([], 'smtp')->available());
        $this->assertTrue($this->email()->ready());
    }

    // ------------------------------------------------------------ away and active

    public function testAnAlertWhileTheCaptainIsActiveStaysInTheInbox(): void
    {
        $email = $this->email();
        $victim = $this->player('Victim', 2);
        $raider = $this->makePlayer('Raider');
        $this->alerts($email)->shipAttacked($victim, $this->who($raider), 6);

        $this->assertCount(1, $this->inbox($victim), 'the in-game alert is there as before');
        $this->assertSame(0, $this->due($victim), 'but it is not marked for an email');
        $this->assertSame('Alert emails sent: 0', $email->send());
        $this->assertSame([], $this->mails());
    }

    public function testAnAlertWhileAwayIsEmailedOnce(): void
    {
        $email = $this->email();
        $victim = $this->player('Victim', 30);
        $raider = $this->makePlayer('Raider');
        $this->alerts($email)->shipAttacked($victim, $this->who($raider), 6);

        $mail = $this->inbox($victim);
        $this->assertCount(1, $mail, 'the in-game alert is unchanged');
        $this->assertSame('Raider attacked your ship in sector 6.', $mail[0]['message']);
        $this->assertFalse($mail[0]['read']);
        $this->assertSame(1, $this->due($victim));

        $this->assertSame('Alert emails sent: 1', $email->send());
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame($this->ship($victim)['email'], $mails[0]['to']);
        $this->assertSame('Your ship was attacked', $mails[0]['subject']);
        $this->assertContains('Hello, captain of the Victim Runner.', $mails[0]['body']);
        $this->assertContains('- Raider attacked your ship in sector 6.', $mails[0]['body']);
        $this->assertContains('https://game.example.com/', $mails[0]['body']);
        $this->assertContains('Status page', $mails[0]['body']);
        $this->assertNotContains('laude', $mails[0]['body']);
        $this->assertSame(0, $this->due($victim), 'marked as mailed');
        $this->assertNotNull($this->ship($victim)['alert_emailed_at']);
        $this->assertCount(1, $this->inbox($victim), 'the inbox message stays');
        $this->assertFalse($this->inbox($victim)[0]['read'], 'and is still unread');
    }

    public function testACaptainWhoDidNotAskGetsNothing(): void
    {
        $email = $this->email();
        $victim = $this->player('Quiet', 30, false);
        $this->alerts($email)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $this->assertSame(0, $this->due($victim));
        $email->send();
        $this->assertSame([], $this->mails());
    }

    public function testTheAwayTimeIsASetting(): void
    {
        $victim = $this->player('Victim', 10);
        $raider = $this->makePlayer('Raider');
        $this->alerts($this->email())->shipAttacked($victim, $this->who($raider), 6);
        $this->assertSame(0, $this->due($victim), '10 minutes is inside the default 15');

        $short = $this->email(['email_away_minutes' => 5]);
        $this->alerts($short)->planetScanned($victim, $this->who($raider), 'Home', 6);
        $this->assertSame(1, $this->due($victim), '10 minutes is away when the limit is 5');
    }

    public function testACaptainWhoComesBackBeforeTheEmailGoesOutIsLeftAlone(): void
    {
        $email = $this->email();
        $victim = $this->player('Victim', 30);
        $this->alerts($email)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $this->away($victim, 1);
        $email->send();
        $this->assertSame([], $this->mails(), 'they are playing again');

        $this->away($victim, 30);
        $this->db()->execute('UPDATE messages SET read = TRUE WHERE to_id = :id', ['id' => $victim]);
        $email->send();
        $this->assertSame([], $this->mails(), 'they read it themselves');
        $this->assertSame(1, $this->due($victim), 'still marked, but never sent');
    }

    // ------------------------------------------------------------ bundling and the gap

    public function testEverythingWaitingGoesInOneEmail(): void
    {
        $email = $this->email();
        $alerts = $this->alerts($email);
        $victim = $this->player('Victim', 30);
        $a = $this->makePlayer('Raider');
        $b = $this->makePlayer('Pirate');
        $alerts->shipAttacked($victim, $this->who($a), 6);
        $alerts->planetScanned($victim, $this->who($b), 'Haven', 7);
        $alerts->bountyPlaced($victim, $this->who($a), 5000, true);

        $this->assertSame('Alert emails sent: 1', $email->send());
        $mails = $this->mails();
        $this->assertCount(1, $mails, 'one email for three alerts');
        $this->assertSame('3 alerts while you were away', $mails[0]['subject']);
        $this->assertContains('- Raider attacked your ship in sector 6.', $mails[0]['body']);
        $this->assertContains('- Pirate scanned your planet Haven in sector 7.', $mails[0]['body']);
        $this->assertContains('An anonymous captain placed a bounty of 5,000 credits on you.', $mails[0]['body']);
        $this->assertNotContains('Raider placed a bounty', $mails[0]['body'], 'an anonymous bounty stays anonymous');
    }

    public function testRepeatsOfOneKindAreOneLine(): void
    {
        $email = $this->email();
        $alerts = $this->alerts($email);
        $victim = $this->player('Victim', 30);
        $alerts->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $alerts->shipAttacked($victim, $this->who($this->makePlayer('Pirate')), 6);
        $this->assertCount(1, $this->inbox($victim), 'bundled in the inbox as before');
        $email->send();
        $mails = $this->mails();
        $this->assertCount(1, $mails);
        $this->assertSame('Your ship was attacked', $mails[0]['subject']);
        $this->assertContains('- Your ship was attacked 2 times in the last hour, by Raider and Pirate.', $mails[0]['body']);
        $this->assertNotContains('Raider: 1 attack', $mails[0]['body'], 'only the summary, not the tally lines');
    }

    public function testNoMoreThanOneEmailEveryGap(): void
    {
        $email = $this->email();
        $alerts = $this->alerts($email);
        $victim = $this->player('Victim', 30);
        $raider = $this->makePlayer('Raider');
        $alerts->shipAttacked($victim, $this->who($raider), 6);
        $email->send();
        $this->assertCount(1, $this->mails());

        $alerts->planetScanned($victim, $this->who($raider), 'Haven', 7);
        $this->assertSame(1, $this->due($victim));
        $email->send();
        $this->assertCount(1, $this->mails(), 'inside the gap: it waits');
        $this->assertSame(1, $this->due($victim));

        $this->emailedAt($victim, 59);
        $email->send();
        $this->assertCount(1, $this->mails(), 'still inside the 60 minutes');

        $this->emailedAt($victim, 61);
        $email->send();
        $mails = $this->mails();
        $this->assertCount(2, $mails, 'the gap is over');
        $this->assertSame('Your planet Haven was scanned', $mails[1]['subject']);
        $this->assertNotContains('attacked your ship', $mails[1]['body'], 'only what is new since the last email');
    }

    public function testTheGapIsASetting(): void
    {
        $email = $this->email(['email_min_gap_minutes' => 10]);
        $alerts = $this->alerts($email);
        $victim = $this->player('Victim', 30);
        $raider = $this->makePlayer('Raider');
        $alerts->shipAttacked($victim, $this->who($raider), 6);
        $email->send();
        $alerts->planetScanned($victim, $this->who($raider), 'Haven', 7);
        $this->emailedAt($victim, 11);
        $email->send();
        $this->assertCount(2, $this->mails());
    }

    public function testAnAlertIsNeverSentTwice(): void
    {
        $email = $this->email();
        $victim = $this->player('Victim', 30);
        $this->alerts($email)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $email->send();
        $email->send();
        $this->emailedAt($victim, null);
        $email->send();
        $this->emailedAt($victim, 500);
        $email->send();
        $this->assertCount(1, $this->mails(), 'a gap that is long over still finds nothing new');
    }

    public function testARepeatAfterTheEmailIsMailedWithTheNewCount(): void
    {
        $email = $this->email();
        $alerts = $this->alerts($email);
        $victim = $this->player('Victim', 30);
        $alerts->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $email->send();
        $alerts->shipAttacked($victim, $this->who($this->makePlayer('Pirate')), 6);   // folds into the unread message
        $this->assertCount(1, $this->inbox($victim));
        $this->emailedAt($victim, 61);
        $email->send();
        $mails = $this->mails();
        $this->assertCount(2, $mails);
        $this->assertContains('attacked 2 times', $mails[1]['body']);
    }

    // ------------------------------------------------------------ who gets nothing

    public function testNothingWhileTheSwitchIsOff(): void
    {
        $victim = $this->player('Victim', 30);
        $raider = $this->makePlayer('Raider');
        $off = $this->email(['email_enabled' => false]);
        $this->alerts($off)->shipAttacked($victim, $this->who($raider), 6);
        $this->assertCount(1, $this->inbox($victim), 'the in-game alert still arrives');
        $this->assertSame(0, $this->due($victim), 'not marked');
        $this->assertSame('Alert emails are off', $off->send());

        // Marked while it was on, then switched off before it went out.
        $on = $this->email();
        $this->alerts($on)->planetScanned($victim, $this->who($raider), 'Haven', 7);
        $this->assertSame(1, $this->due($victim));
        $this->assertSame('Alert emails are off', $off->send());
        $this->assertSame([], $this->mails());
        $this->assertSame('Alert emails sent: 1', $on->send(), 'and it goes out when switched back on');
    }

    public function testNothingWhileTheMailDriverIsNone(): void
    {
        $victim = $this->player('Victim', 30);
        $none = $this->email([], 'none');
        $this->alerts($none)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $this->assertCount(1, $this->inbox($victim));
        $this->assertSame(0, $this->due($victim));
        $this->assertSame('Alert emails are off', $none->send());
        $this->assertSame([], $this->mails());
    }

    public function testNothingForACaptainWithoutAnAddress(): void
    {
        $email = $this->email();
        $victim = $this->player('Nobody', 30);
        $this->alerts($email)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $this->assertSame(1, $this->due($victim));
        $this->db()->execute("UPDATE ships SET email = '' WHERE ship_id = :id", ['id' => $victim]);
        $email->send();
        $this->assertSame([], $this->mails());
        $this->alerts($email)->planetScanned($victim, $this->who($this->makePlayer('Scout')), 'Home', 6);
        $this->assertSame(1, $this->due($victim), 'no new mark for a captain without an address');
    }

    public function testNothingForABannedCaptain(): void
    {
        $email = $this->email();
        $victim = $this->player('Banned', 30);
        $this->alerts($email)->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);
        $this->db()->execute("INSERT INTO bans (ship_id, reason) VALUES (:id, 'test')", ['id' => $victim]);
        $email->send();
        $this->assertSame([], $this->mails(), 'a banned account is not mailed');

        $this->db()->execute('UPDATE bans SET lifted_at = now() WHERE ship_id = :id', ['id' => $victim]);
        $email->send();
        $this->assertCount(1, $this->mails(), 'once the ban is lifted it goes out');
    }

    public function testNpcsAreNeverMailed(): void
    {
        $email = $this->email();
        $npc = $this->makePlayer('Bot', ['is_npc' => 't', 'alert_email' => 't']);
        $this->away($npc, 90);
        $this->alerts($email)->shipAttacked($npc, $this->who($this->makePlayer('Raider')), 6);
        $this->assertCount(0, $this->inbox($npc));
        $email->send();
        $this->assertSame([], $this->mails());
    }

    // ------------------------------------------------------------ before the database update

    public function testNothingHappensBeforeTheDatabaseUpdate(): void
    {
        $email = $this->email();
        $victim = $this->player('Victim', 30);
        $raider = $this->makePlayer('Raider');
        $db = $this->db();
        $db->execute('ALTER TABLE messages DROP COLUMN alert_email_due');
        Database::forgetColumns();
        try {
            $this->assertFalse($email->ready());
            $this->alerts($email)->shipAttacked($victim, $this->who($raider), 6);
            $this->assertCount(1, $this->inbox($victim), 'the alert itself still arrives');
            $this->assertContains('add_alert_email', $email->send());
            $this->assertSame([], $this->mails());
        } finally {
            $db->execute('ALTER TABLE messages ADD COLUMN IF NOT EXISTS alert_email_due BOOLEAN NOT NULL DEFAULT FALSE');
            Database::forgetColumns();
        }

        $db->execute('ALTER TABLE ships DROP COLUMN alert_email');
        Database::forgetColumns();
        try {
            $this->assertFalse($email->ready());
            $this->assertFalse($email->setWanted($victim, true), 'the choice cannot be saved yet');
            $this->assertFalse($email->wantsAlert($victim));
            $this->alerts($email)->planetScanned($victim, $this->who($raider), 'Haven', 7);
            $this->assertCount(2, $this->inbox($victim));
            $this->assertContains('add_alert_email', $email->send());
        } finally {
            $db->execute('ALTER TABLE ships ADD COLUMN IF NOT EXISTS alert_email BOOLEAN NOT NULL DEFAULT FALSE');
            Database::forgetColumns();
        }
        $this->assertTrue($email->ready(), 'works again once the update is applied');
    }

    // ------------------------------------------------------------ the mail server

    public function testAnEmailThatFailsIsTriedAgain(): void
    {
        $victim = $this->player('Victim', 30);
        $this->alerts($this->email())->shipAttacked($victim, $this->who($this->makePlayer('Raider')), 6);

        $bad = $this->config();
        $bad['mail']['log_path'] = sys_get_temp_dir() . '/no_such_folder_' . bin2hex(random_bytes(4)) . '/mail.log';
        $broken = new AlertEmail($this->db(), $bad, new Mailer($bad));
        set_error_handler(static fn() => true);
        try {
            $result = $broken->send();
        } finally {
            restore_error_handler();
        }
        $this->assertContains('Alert emails sent: 0', $result);
        $this->assertSame(1, $this->due($victim), 'still waiting');
        $this->assertNull($this->ship($victim)['alert_emailed_at']);

        $this->assertSame('Alert emails sent: 1', $this->email()->send());
        $this->assertCount(1, $this->mails());
    }

    public function testALongListIsCut(): void
    {
        $email = $this->email();
        $ship = $this->ship($this->player('Victim', 30));
        $alerts = [];
        for ($i = 1; $i <= AlertEmail::MAX_LINES + 3; $i++) {
            $alerts[] = ['subject' => "Alert $i", 'message' => "Line $i.\n\nmore"];
        }
        $body = $email->body($ship, $alerts);
        $this->assertContains('- Line 1.', $body);
        $this->assertContains('- Line ' . AlertEmail::MAX_LINES . '.', $body);
        $this->assertNotContains('- Line ' . (AlertEmail::MAX_LINES + 1) . '.', $body);
        $this->assertContains('...and 3 more', $body);
    }

    public function testThereIsNoLinkWithoutAPublicAddress(): void
    {
        $config = $this->config();
        $config['app_url'] = '';
        $email = new AlertEmail($this->db(), $config, new Mailer($config), fn(): string => 'http://attacker.example');
        $body = $email->body($this->ship($this->player('Victim', 30)), [['subject' => 'x', 'message' => 'Something happened.']]);
        $this->assertNotContains('http', $body);
        $this->assertContains('Status page', $body);
    }

    // ------------------------------------------------------------ settings and schedule

    public function testTheSettingsAreInThePlayerAlertsGroup(): void
    {
        $specs = GameSettings::specs();
        foreach (['alerts.email_enabled' => ['bool', true], 'alerts.email_away_minutes' => ['int', 15], 'alerts.email_min_gap_minutes' => ['int', 60]] as $key => [$type, $default]) {
            $this->assertSame([$type, 'Player alerts'], [$specs[$key]['type'], $specs[$key]['group']], $key);
            $this->assertSame($default, GameSettings::get(self::$config, $key), "$key default");
        }
    }

    public function testTheTaskIsScheduled(): void
    {
        $this->assertNotNull($this->svc('alertEmail'));
        $tasks = array_keys(\BNT\Core\GameSchedule::build($this->db(), self::$config, self::$svc)->getStatus());
        $this->assertTrue(in_array('alert_email', $tasks, true));
    }
}
