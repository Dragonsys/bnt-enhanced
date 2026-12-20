<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\ContactService;

/** Contacts and the block list for messages (issue #274): the rules, the delivery of blocked mail, the limits. */
class ContactsTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(10);
    }

    private function contacts(): ContactService
    {
        return $this->svc('contactService');
    }

    private function send(int $from, int $to, string $body = 'Hello there'): array
    {
        return $this->svc('messagingService')->send($this->ship($from), $to, $body, 'Hi');
    }

    private function mail(): \BNT\Models\Message
    {
        return new \BNT\Models\Message($this->db());
    }

    private function inboxCount(int $id): int
    {
        return (int)$this->mail()->getStatistics($id)['inbox_total'];
    }

    /** Many players at once: copies of one registered ship (registering each one hashes a password, which is slow). */
    private function bulkPlayers(int $n): array
    {
        $tpl = $this->makePlayer('Template');
        $this->db()->execute("CREATE TEMP TABLE bulk_ships AS SELECT s.*, g AS gen FROM ships s, generate_series(1, $n) g WHERE s.ship_id = :i", ['i' => $tpl]);
        $this->db()->execute("UPDATE bulk_ships SET ship_id = 100000 + gen, email = 'bulk' || gen || '@example.com', character_name = 'Bulk' || gen");
        $this->db()->execute('ALTER TABLE bulk_ships DROP COLUMN gen');
        $this->db()->execute('INSERT INTO ships SELECT * FROM bulk_ships');
        $this->db()->execute('DROP TABLE bulk_ships');
        $this->db()->execute('DELETE FROM ships WHERE ship_id = :i', ['i' => $tpl]);
        return range(100001, 100000 + $n);
    }

    public function testAddAndRemoveContacts(): void
    {
        $me = $this->makePlayer('Owner');
        $a = $this->makePlayer('Alpha');
        $b = $this->makePlayer('Bravo');
        $this->assertTrue($this->contacts()->addContact($me, $b)['success']);
        $this->assertTrue($this->contacts()->addContact($me, $a)['success']);
        $this->assertTrue($this->contacts()->addContact($me, $a)['success'], 'adding twice is harmless');
        $names = array_column($this->contacts()->contacts($me), 'character_name');
        $this->assertSame(['Alpha', 'Bravo'], $names, 'listed by name, once each');
        $this->assertSame([], $this->contacts()->contacts($a), 'a contact is one-way');
        $this->assertTrue($this->contacts()->isContact($me, $a));
        $this->assertFalse($this->contacts()->isContact($a, $me));

        $this->contacts()->removeContact($me, $a);
        $this->assertFalse($this->contacts()->isContact($me, $a));
        $this->assertTrue($this->contacts()->removeContact($me, $a)['success'], 'removing a stranger is harmless');
        $this->assertSame(['Bravo'], array_column($this->contacts()->contacts($me), 'character_name'));
    }

    public function testYouCannotAddOrBlockYourselfOrAMissingPlayer(): void
    {
        $me = $this->makePlayer('Loner');
        $gone = $this->makePlayer('Gone');
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :i', ['i' => $gone]);
        foreach (['addContact', 'block'] as $method) {
            $self = $this->contacts()->$method($me, $me);
            $this->assertFalse($self['success'], "$method self");
            $this->assertSame('INVALID_TARGET', $self['code']);
            $this->assertSame('TARGET_NOT_FOUND', $this->contacts()->$method($me, 99999)['code'], "$method unknown");
            $this->assertSame('TARGET_NOT_FOUND', $this->contacts()->$method($me, $gone)['code'], "$method destroyed");
        }
        $this->assertSame([], $this->contacts()->contacts($me));
        $this->assertSame([], $this->contacts()->blocks($me));
    }

    public function testBlockingDropsTheMessageQuietly(): void
    {
        $me = $this->makePlayer('Blocker');
        $pest = $this->makePlayer('Pest');
        $friend = $this->makePlayer('Friend');
        $this->assertTrue($this->contacts()->block($me, $pest)['success']);
        $this->assertTrue($this->contacts()->isBlocked($me, $pest));
        $this->assertFalse($this->contacts()->isBlocked($pest, $me), 'a block is one-way');

        $sent = $this->send($pest, $me, 'You will not read this');
        $this->assertTrue($sent['success'], 'the sender is told nothing');
        $this->assertTrue(isset($sent['message_id']) && $sent['message_id'] > 0, 'and gets a message id like any other send');
        $this->assertSame(0, $this->inboxCount($me), 'it is not in the blocker\'s inbox');
        $this->assertSame(0, (int)$this->mail()->getStatistics($me)['inbox_unread'], 'no unread count either');
        $this->assertSame([], $this->svc('messagingService')->inbox($me), 'nor in the API inbox');
        $this->assertSame(1, (int)$this->mail()->getStatistics($pest)['sent_total'], 'the sender sees it in Sent');
        $this->assertFalse($this->mail()->canView($sent['message_id'], $me), 'the blocker cannot open it');

        $this->assertTrue($this->send($friend, $me, 'Hello from a friend')['success']);
        $this->assertSame(1, $this->inboxCount($me), 'other players still get through');

        $this->contacts()->unblock($me, $pest);
        $this->assertFalse($this->contacts()->isBlocked($me, $pest));
        $this->send($pest, $me, 'Now it arrives');
        $this->assertSame(2, $this->inboxCount($me), 'after unblocking, new messages arrive');
        $this->assertSame(2, (int)$this->mail()->getStatistics($me)['inbox_unread'], 'the earlier blocked one stays gone');
    }

    public function testBlockedSenderStillGetsTheSameChecks(): void
    {
        $me = $this->makePlayer('Strict');
        $pest = $this->makePlayer('Annoying');
        $this->contacts()->block($me, $pest);
        $this->assertSame('EMPTY_MESSAGE', $this->send($pest, $me, '   ')['code'], 'validation does not reveal the block either way');
        $this->assertSame('PROFANITY', $this->send($pest, $me, 'you piece of shit')['code']);
    }

    public function testSystemAndAdminMessagesAreNeverBlocked(): void
    {
        $me = $this->makePlayer('Blocker');
        $courier = $this->svc('pressService')->reporterId();
        $this->assertTrue($courier !== null && $courier > 0);
        // Even with the Courier on the block list, its notices (written outside MessagingService::send) arrive.
        $this->assertTrue($this->contacts()->block($me, $courier)['success']);
        $this->svc('pressService')->notify($me, 'Notice', 'A system message');
        $this->assertSame(1, $this->inboxCount($me), 'a system message still arrives');
        $this->assertSame(1, (int)$this->mail()->getStatistics($me)['inbox_unread']);
        // An admin message is a plain row from the admin (no ship needs to be blocked or unblocked for it).
        $this->db()->execute("INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, 'Admin', 'From the admin')", ['f' => $courier, 't' => $me]);
        $this->assertSame(2, $this->inboxCount($me));
    }

    public function testBlockingRemovesTheContactAndAContactCannotBeAddedWhileBlocked(): void
    {
        $me = $this->makePlayer('Tidy');
        $other = $this->makePlayer('Other');
        $this->contacts()->addContact($me, $other);
        $this->contacts()->block($me, $other);
        $this->assertSame([], $this->contacts()->contacts($me), 'blocking removes the contact');
        $this->assertSame(['Other'], array_column($this->contacts()->blocks($me), 'character_name'));
        $again = $this->contacts()->addContact($me, $other);
        $this->assertFalse($again['success']);
        $this->assertSame('BLOCKED', $again['code'], 'unblock first');
        $this->contacts()->unblock($me, $other);
        $this->assertTrue($this->contacts()->addContact($me, $other)['success']);
    }

    public function testLimits(): void
    {
        $me = $this->makePlayer('Collector');
        $ids = $this->bulkPlayers(ContactService::MAX_CONTACTS + 1);
        for ($i = 0; $i < ContactService::MAX_CONTACTS; $i++) {
            $this->assertTrue($this->contacts()->addContact($me, $ids[$i])['success']);
        }
        $over = $this->contacts()->addContact($me, $ids[ContactService::MAX_CONTACTS]);
        $this->assertSame('CONTACT_LIMIT', $over['code']);
        $this->assertTrue($this->contacts()->addContact($me, $ids[0])['success'], 'a contact already saved is not over the limit');
        $this->assertSame(ContactService::MAX_CONTACTS, count($this->contacts()->contacts($me)));
    }

    /** Before the update add_contacts_blocks is applied, messaging must keep working: nobody is blocked, changes are refused. */
    public function testWithoutTheUpdateMessagingPlaysOn(): void
    {
        $root = dirname(__DIR__, 2);
        $me = $this->makePlayer('Early');
        $other = $this->makePlayer('Sender');
        $this->contacts()->addContact($me, $other);
        $this->db()->execute('DROP TABLE player_contacts, player_blocks');
        Database::forgetColumns();
        try {
            $this->assertFalse($this->contacts()->available());
            $this->assertFalse($this->contacts()->isBlocked($me, $other));
            $this->assertFalse($this->contacts()->isContact($me, $other));
            $this->assertSame([], $this->contacts()->contacts($me));
            $this->assertSame([], $this->contacts()->blocks($me));
            foreach (['addContact', 'removeContact', 'block', 'unblock'] as $method) {
                $r = $this->contacts()->$method($me, $other);
                $this->assertFalse($r['success'], $method);
                $this->assertSame('UPDATE_NEEDED', $r['code'], $method);
                $this->assertContains('add_contacts_blocks', $r['error']);
            }
            $sent = $this->send($other, $me, 'Still arrives');
            $this->assertTrue($sent['success'], 'a normal message still sends: ' . ($sent['error'] ?? ''));
            $this->assertSame(1, $this->inboxCount($me), 'and is delivered');
        } finally {
            $this->db()->getConnection()->exec((string)file_get_contents($root . '/database/migrations/add_contacts_blocks.sql'));
            Database::forgetColumns();
        }
        $this->assertTrue($this->contacts()->available(), 'applying the update brings it back');
        $this->assertTrue($this->contacts()->block($me, $other)['success']);
        $this->assertTrue($this->contacts()->isBlocked($me, $other));
    }

    public function testRowsGoWhenAShipIsDeleted(): void
    {
        $me = $this->makePlayer('Keeper');
        $other = $this->makePlayer('Leaver');
        $this->contacts()->addContact($me, $other);
        $this->contacts()->block($other, $me);
        $this->db()->execute('DELETE FROM ships WHERE ship_id = :i', ['i' => $other]);
        $this->assertSame([], $this->contacts()->contacts($me));
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM player_blocks')['n']);
    }
}
