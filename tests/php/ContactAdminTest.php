<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\ContactRequestService;
use BNT\Services\Mailer;

/**
 * Contact the admin (GitHub issue #266): a player sends a request, the daily limit holds, the admin answers it (the answer
 * reaches the player as an in-game message and is kept with the request) and closes it. The pages are in WebSmokeTest.
 */
final class ContactAdminTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function contact(array $contact = [], ?Mailer $mailer = null): ContactRequestService
    {
        $config = self::$config;
        $config['contact'] = $contact + ['daily_limit' => 5, 'email_admin' => false, 'admin_email' => ''];
        return new ContactRequestService($this->db(), $this->svc('pressService'), $mailer ?? $this->svc('mailer'), $config);
    }

    private function send(ContactRequestService $c, int $shipId, string $subject = 'Stuck in sector 9', string $category = 'bug', string $message = 'The port page will not load.'): array
    {
        return $c->submit($this->ship($shipId), $category, $subject, $message);
    }

    public function testAPlayerSendsARequest(): void
    {
        $me = $this->makePlayer('Writer');
        $c = $this->contact();
        $this->assertTrue($c->available());
        $r = $this->send($c, $me, "  Stuck   in sector 9 ");
        $this->assertTrue($r['success'], 'sent');
        $row = $c->find($r['id']);
        $this->assertSame('Stuck in sector 9', $row['subject'], 'blanks in the subject are tidied');
        $this->assertSame('bug', $row['category']);
        $this->assertSame('open', $row['status']);
        $this->assertNull($row['admin_read_at'], 'unread');
        $this->assertSame($me, (int)$row['ship_id']);
        $this->assertCount(1, $c->forShip($me));
        $this->assertSame(['open' => 1, 'unread' => 1], $c->counts());
    }

    public function testBadInputIsRefusedAndNothingIsStored(): void
    {
        $me = $this->makePlayer('Careless');
        $c = $this->contact();
        $this->assertFalse($this->send($c, $me, '', 'bug')['success'], 'subject needed');
        $this->assertFalse($this->send($c, $me, 'Hi', 'bug', '   ')['success'], 'message needed');
        $this->assertFalse($this->send($c, $me, 'Hi', 'nonsense')['success'], 'category must be one of the list');
        $this->assertFalse($this->send($c, $me, str_repeat('s', ContactRequestService::SUBJECT_MAX + 1))['success'], 'subject too long');
        $this->assertFalse($this->send($c, $me, 'Hi', 'bug', str_repeat('m', ContactRequestService::MESSAGE_MAX + 1))['success'], 'message too long');
        $this->assertTrue($this->send($c, $me, str_repeat('s', ContactRequestService::SUBJECT_MAX), 'bug', str_repeat('m', ContactRequestService::MESSAGE_MAX))['success'], 'the limits themselves are fine');
        $this->assertCount(1, $c->forShip($me), 'only the valid one was stored');

        $npc = $this->makePlayer('Robot');
        $this->db()->execute('UPDATE ships SET is_npc = TRUE WHERE ship_id = :id', ['id' => $npc]);
        $this->assertFalse($this->send($c, $npc)['success'], 'NPC ships cannot write to the admin');
    }

    public function testTheDailyLimitHoldsPerPlayerAndRolls(): void
    {
        $a = $this->makePlayer('Chatty');
        $b = $this->makePlayer('Quiet');
        $c = $this->contact(['daily_limit' => 2]);
        $this->assertTrue($this->send($c, $a, 'One')['success']);
        $this->assertTrue($this->send($c, $a, 'Two')['success']);
        $third = $this->send($c, $a, 'Three');
        $this->assertFalse($third['success'], 'the third request in a day is refused');
        $this->assertContains('2 requests', $third['error']);
        $this->assertSame(2, $c->sentToday($a));
        $this->assertCount(2, $c->forShip($a));
        $this->assertTrue($this->send($c, $b, 'Mine')['success'], 'the limit is per player');

        $this->db()->execute("UPDATE contact_requests SET created_at = now() - interval '25 hours' WHERE subject = 'One'");
        $this->assertSame(1, $c->sentToday($a), 'a request older than 24 hours no longer counts');
        $this->assertTrue($this->send($c, $a, 'Four')['success'], 'so there is room again');
    }

    public function testALimitOfZeroClosesThePage(): void
    {
        $me = $this->makePlayer('Locked Out');
        $c = $this->contact(['daily_limit' => 0]);
        $this->assertFalse($c->enabled());
        $this->assertFalse($this->send($c, $me)['success']);
        $this->assertCount(0, $c->forShip($me));
    }

    public function testTheLimitIsCheckedInsideTheInsert(): void
    {
        $me = $this->makePlayer('Racer');
        $c = $this->contact(['daily_limit' => 1]);
        $this->assertTrue($this->send($c, $me)['success']);
        // A second sender that read the count before the first insert still cannot add a row.
        $this->assertFalse($this->send($c, $me, 'Again')['success']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM contact_requests')['c']);
    }

    public function testTheInboxListsUnreadFirstAndOpeningReadsIt(): void
    {
        $me = $this->makePlayer('Sender');
        $c = $this->contact(['daily_limit' => 10]);
        $old = $this->send($c, $me, 'Old one')['id'];
        $mid = $this->send($c, $me, 'Middle one')['id'];
        $new = $this->send($c, $me, 'New one')['id'];
        $this->db()->execute("UPDATE contact_requests SET created_at = now() - interval '3 hours' WHERE id = :i", ['i' => $old]);
        $this->db()->execute("UPDATE contact_requests SET created_at = now() - interval '2 hours' WHERE id = :i", ['i' => $mid]);
        $c->markRead($new);   // the newest has been read; the older two have not

        $ids = array_map(static fn(array $r): int => (int)$r['id'], $c->inbox());
        $this->assertSame([$mid, $old, $new], $ids, 'unread first (newest first), then the read ones');
        $this->assertSame('Sender', $c->inbox()[0]['character_name']);
        $this->assertSame(['open' => 3, 'unread' => 2], $c->counts());

        $c->setStatus($old, true);
        $this->assertSame([$old], array_map(static fn(array $r): int => (int)$r['id'], $c->inbox('done')));
        $this->assertCount(3, $c->inbox('all'));
        $this->assertCount(2, $c->inbox('open'), 'done requests leave the open list');
    }

    public function testTheAdminsReplyReachesThePlayerAndIsKept(): void
    {
        $me = $this->makePlayer('Asker');
        $c = $this->contact();
        $id = $this->send($c, $me, 'How do I tow?')['id'];

        $r = $c->reply($id, "Sector 1 has the starbase.\nGo there.", false);
        $this->assertTrue($r['success'], 'replied');
        $msg = $this->db()->fetchOne('SELECT * FROM messages WHERE to_id = :id', ['id' => $me]);
        $this->assertNotNull($msg, 'a message arrived');
        $this->assertSame('Re: How do I tow?', $msg['subject']);
        $this->assertContains('Sector 1 has the starbase.', (string)$msg['message']);
        $this->assertFalse((bool)$msg['read']);

        $row = $c->find($id);
        $this->assertSame("Sector 1 has the starbase.\nGo there.", $row['reply']);
        $this->assertNotNull($row['replied_at']);
        $this->assertNotNull($row['admin_read_at'], 'answering counts as reading');
        $this->assertSame('open', $row['status'], 'not closed unless asked');

        $c->reply($id, 'One more thing.', true);
        $row = $c->find($id);
        $this->assertContains('Sector 1 has the starbase.', (string)$row['reply'], 'the earlier reply is kept');
        $this->assertContains('One more thing.', (string)$row['reply'], 'the new one is added');
        $this->assertSame('done', $row['status'], 'closed with the reply');
        $this->assertNotNull($row['closed_at']);
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages WHERE to_id = :id', ['id' => $me])['c']);

        $this->assertFalse($c->reply($id, '   ', false)['success'], 'an empty reply is refused');
        $this->assertFalse($c->reply(999999, 'Hello', false)['success'], 'an unknown request is refused');
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages WHERE to_id = :id', ['id' => $me])['c'], 'no message from a refused reply');
    }

    public function testMarkDoneAndOpenAgain(): void
    {
        $me = $this->makePlayer('Closer');
        $c = $this->contact();
        $id = $this->send($c, $me)['id'];
        $this->assertTrue($c->setStatus($id, true));
        $row = $c->find($id);
        $this->assertSame('done', $row['status']);
        $this->assertNotNull($row['closed_at']);
        $this->assertNotNull($row['admin_read_at']);
        $this->assertSame(['open' => 0, 'unread' => 0], $c->counts());
        $this->assertTrue($c->setStatus($id, false));
        $row = $c->find($id);
        $this->assertSame('open', $row['status']);
        $this->assertNull($row['closed_at']);
        $this->assertFalse($c->setStatus(999999, true), 'an unknown request');
    }

    public function testNewRequestsAreEmailedOnlyWhenSwitchedOnAndMailWorks(): void
    {
        $me = $this->makePlayer('Mailer Test');
        $log = sys_get_temp_dir() . '/bnt_contact_mail_' . bin2hex(random_bytes(4)) . '.log';
        $mailer = new Mailer(['mail' => ['driver' => 'log', 'log_path' => $log, 'from' => 'game@example.com']]);

        $this->send($this->contact(['daily_limit' => 10, 'email_admin' => false, 'admin_email' => 'admin@example.com'], $mailer), $me, 'Off');
        $this->assertFalse(is_file($log), 'switched off: no email');
        $this->send($this->contact(['daily_limit' => 10, 'email_admin' => true, 'admin_email' => ''], $mailer), $me, 'No address');
        $this->assertFalse(is_file($log), 'no address: no email');

        $r = $this->send($this->contact(['daily_limit' => 10, 'email_admin' => true, 'admin_email' => 'admin@example.com'], $mailer), $me, 'On');
        $this->assertTrue($r['success']);
        $text = (string)@file_get_contents($log);
        $this->assertContains('admin@example.com', $text);
        $this->assertContains('Contact request: On', $text);
        $this->assertContains('Mailer Test', $text);
        @unlink($log);

        $none = new Mailer(['mail' => ['driver' => 'none']]);
        $this->assertTrue($this->send($this->contact(['daily_limit' => 10, 'email_admin' => true, 'admin_email' => 'admin@example.com'], $none), $me, 'No mail')['success'],
            'a server without mail still saves the request');
    }

    public function testTheSettingsAreListedInTheCommunicationGroup(): void
    {
        $specs = \BNT\Services\GameSettings::specs();
        $this->assertSame('Communication', $specs['contact.daily_limit']['group']);
        $this->assertSame('Communication', $specs['contact.email_admin']['group']);
        $this->assertSame(5, self::$config['contact']['daily_limit']);
        $this->assertFalse(self::$config['contact']['email_admin']);
    }
}
