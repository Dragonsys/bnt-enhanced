<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\Message;

/** Deleting many messages at once: id cleaning and the model's bulk delete (issue #249). */
class MessageDeleteTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    private function add(int $from, int $to, string $subject = 's'): int
    {
        return (int)$this->db()->fetchOne('INSERT INTO messages (from_id, to_id, subject, message) VALUES (:f, :t, :s, :m) RETURNING message_id',
            ['f' => $from, 't' => $to, 's' => $subject, 'm' => 'x'])['message_id'];
    }

    private function flags(int $id): ?array
    {
        return $this->db()->fetchOne('SELECT deleted_by_sender AS s, deleted_by_recipient AS r FROM messages WHERE message_id = :id', ['id' => $id]);
    }

    public function testCleanIdsKeepsDistinctPositiveIntegersOnly(): void
    {
        $this->assertSame([], Message::cleanIds(null));
        $this->assertSame([], Message::cleanIds('5'));
        $this->assertSame([], Message::cleanIds([]));
        $this->assertSame([3, 7, 12], Message::cleanIds([3, '7', 7, '12', 3]));
        $this->assertSame([5], Message::cleanIds([0, -1, '0', '-2', 'abc', '1.5', 2.5, true, null, [9], ' 4', '5', '05']));
        $this->assertSame([], Message::cleanIds(['99999999999999999999']), 'too long to be a message id');
    }

    public function testDeleteManyHidesOnlyThePlayersOwnSide(): void
    {
        $a = $this->makePlayer('Mm Alice');
        $b = $this->makePlayer('Mm Bob');
        $c = $this->makePlayer('Mm Cara');
        $model = new Message($this->db());
        $in1 = $this->add($b, $a);
        $in2 = $this->add($c, $a);
        $out = $this->add($a, $b);
        $foreign = $this->add($b, $c);

        $this->assertSame(0, $model->deleteMany([], $a));
        $this->assertSame(0, $model->deleteMany(['x', -1], $a), 'junk is dropped');
        $this->assertSame(1, $model->deleteMany([$in1, $out, $foreign, 987654], $a, 'inbox'), 'the Inbox counts messages sent to the player only');
        $this->assertSame(['s' => false, 'r' => true], array_map('boolval', $this->flags($in1)));
        $this->assertSame(['s' => false, 'r' => false], array_map('boolval', $this->flags($out)));
        $this->assertSame(0, $model->deleteMany([$in1], $a, 'inbox'), 'already deleted: not counted again');
        $this->assertSame(1, $model->deleteMany([$in1, $out], $a, 'sent'), 'Sent counts messages the player sent');
        $this->assertSame(['s' => true, 'r' => false], array_map('boolval', $this->flags($out)));
        $this->assertSame(['s' => false, 'r' => false], array_map('boolval', $this->flags($foreign)));

        $this->assertSame(1, $model->deleteMany([$in2, $in1, $out, $foreign], $a), 'any side: only what is left of hers');
        $this->assertSame(['s' => false, 'r' => true], array_map('boolval', $this->flags($in2)));

        // Once the other side has deleted too, the row is removed.
        $this->assertSame(2, $model->deleteMany([$in1, $out], $b));
        $this->assertNull($this->flags($in1));
        $this->assertNull($this->flags($out));
        $this->assertNotNull($this->flags($in2));
        $this->assertNotNull($this->flags($foreign));
    }

    public function testDeleteManyTakesAtMostTheCap(): void
    {
        $a = $this->makePlayer('Cap Alice');
        $b = $this->makePlayer('Cap Bob');
        $model = new Message($this->db());
        $ids = [];
        for ($i = 0; $i < Message::MAX_BULK_IDS + 3; $i++) {
            $ids[] = $this->add($b, $a);
        }
        $this->assertSame(Message::MAX_BULK_IDS, $model->deleteMany($ids, $a, 'inbox'));
        $this->assertSame(3, $model->deleteMany(array_slice($ids, Message::MAX_BULK_IDS), $a, 'inbox'), 'the rest goes in a second request');
    }
}
