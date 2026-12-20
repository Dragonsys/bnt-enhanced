<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * A player's contacts and block list (GitHub issue #274).
 *
 * Contacts are captains saved to pick from when sending a message. A block makes the blocker stop receiving the
 * other captain's player-to-player messages: MessagingService::send() still reports success to the sender, but files the
 * message so that the blocker never sees it. Admin and system messages (the Courier, admin replies) are written
 * without going through that method, so they are never blocked. Blocking someone removes them from your contacts.
 *
 * Every method returns {success, error?, code?, message?}; the codes are the API error codes.
 */
class ContactService
{
    /** The most contacts and blocked captains one player may hold. */
    public const MAX_CONTACTS = 100;
    public const MAX_BLOCKS = 200;

    public function __construct(private Database $db) {}

    /**
     * Whether the database update `add_contacts_blocks` has been applied (both tables exist). Until then nobody is
     * blocked, the lists are empty and changes are refused, so player messaging keeps working. Database::hasTable()
     * remembers a hit for the request; a miss is asked again, so applying the update takes effect at once.
     */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('player_contacts') && $this->db->hasTable('player_blocks');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The refusal shown (and sent as UPDATE_NEEDED over the API) while the tables are missing. */
    public function updateNeeded(): array
    {
        return $this->fail(
            'Contacts and blocking are not ready yet: the server admin has to apply the database update add_contacts_blocks (Admin -> Database).',
            'UPDATE_NEEDED'
        );
    }

    /** @return list<array{ship_id: int, character_name: string, is_npc: bool, destroyed: bool, since: string}> */
    public function contacts(int $shipId): array
    {
        if (!$this->available()) {
            return [];
        }
        return $this->listOf('player_contacts', 'ship_id', 'contact_id', $shipId);
    }

    /** @return list<array{ship_id: int, character_name: string, is_npc: bool, destroyed: bool, since: string}> */
    public function blocks(int $shipId): array
    {
        if (!$this->available()) {
            return [];
        }
        return $this->listOf('player_blocks', 'blocker_id', 'blocked_id', $shipId);
    }

    /** Whether $blockerId has blocked $senderId. */
    public function isBlocked(int $blockerId, int $senderId): bool
    {
        return $this->available() && $this->db->fetchOne(
            'SELECT 1 AS x FROM player_blocks WHERE blocker_id = :b AND blocked_id = :s',
            ['b' => $blockerId, 's' => $senderId]
        ) !== null;
    }

    public function isContact(int $shipId, int $otherId): bool
    {
        return $this->available() && $this->db->fetchOne(
            'SELECT 1 AS x FROM player_contacts WHERE ship_id = :a AND contact_id = :b',
            ['a' => $shipId, 'b' => $otherId]
        ) !== null;
    }

    public function addContact(int $shipId, int $targetId): array
    {
        if (!$this->available()) {
            return $this->updateNeeded();
        }
        $bad = $this->checkTarget($shipId, $targetId, 'add yourself as a contact');
        if ($bad) {
            return $bad;
        }
        if ($this->isBlocked($shipId, $targetId)) {
            return $this->fail('You have blocked that player. Unblock them first.', 'BLOCKED');
        }
        if (!$this->isContact($shipId, $targetId)) {
            $count = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM player_contacts WHERE ship_id = :i', ['i' => $shipId])['c'];
            if ($count >= self::MAX_CONTACTS) {
                return $this->fail('You can save at most ' . self::MAX_CONTACTS . ' contacts', 'CONTACT_LIMIT');
            }
            $this->db->execute(
                'INSERT INTO player_contacts (ship_id, contact_id) VALUES (:a, :b) ON CONFLICT DO NOTHING',
                ['a' => $shipId, 'b' => $targetId]
            );
        }
        return ['success' => true, 'message' => $this->nameOf($targetId) . ' is in your contacts'];
    }

    public function removeContact(int $shipId, int $targetId): array
    {
        if (!$this->available()) {
            return $this->updateNeeded();
        }
        $this->db->execute('DELETE FROM player_contacts WHERE ship_id = :a AND contact_id = :b', ['a' => $shipId, 'b' => $targetId]);
        return ['success' => true, 'message' => 'Removed from your contacts'];
    }

    public function block(int $shipId, int $targetId): array
    {
        if (!$this->available()) {
            return $this->updateNeeded();
        }
        $bad = $this->checkTarget($shipId, $targetId, 'block yourself');
        if ($bad) {
            return $bad;
        }
        if (!$this->isBlocked($shipId, $targetId)) {
            $count = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM player_blocks WHERE blocker_id = :i', ['i' => $shipId])['c'];
            if ($count >= self::MAX_BLOCKS) {
                return $this->fail('You can block at most ' . self::MAX_BLOCKS . ' players', 'BLOCK_LIMIT');
            }
            $this->db->execute(
                'INSERT INTO player_blocks (blocker_id, blocked_id) VALUES (:a, :b) ON CONFLICT DO NOTHING',
                ['a' => $shipId, 'b' => $targetId]
            );
        }
        $this->removeContact($shipId, $targetId);
        return ['success' => true, 'message' => $this->nameOf($targetId) . ' is blocked. Their messages will not reach you.'];
    }

    public function unblock(int $shipId, int $targetId): array
    {
        if (!$this->available()) {
            return $this->updateNeeded();
        }
        $this->db->execute('DELETE FROM player_blocks WHERE blocker_id = :a AND blocked_id = :b', ['a' => $shipId, 'b' => $targetId]);
        return ['success' => true, 'message' => 'Unblocked'];
    }

    /** A target must be another captain whose ship exists and is not destroyed. */
    private function checkTarget(int $shipId, int $targetId, string $selfText): ?array
    {
        if ($targetId === $shipId) {
            return $this->fail("You cannot $selfText", 'INVALID_TARGET');
        }
        $row = $this->db->fetchOne('SELECT ship_destroyed FROM ships WHERE ship_id = :id', ['id' => $targetId]);
        if (!$row || $row['ship_destroyed']) {
            return $this->fail('Player not found', 'TARGET_NOT_FOUND');
        }
        return null;
    }

    private function nameOf(int $shipId): string
    {
        return (string)($this->db->fetchOne('SELECT character_name FROM ships WHERE ship_id = :id', ['id' => $shipId])['character_name'] ?? 'That player');
    }

    private function listOf(string $table, string $ownerCol, string $otherCol, int $shipId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.is_npc, s.ship_destroyed, t.created_at
             FROM $table t JOIN ships s ON s.ship_id = t.$otherCol
             WHERE t.$ownerCol = :id ORDER BY lower(s.character_name), s.ship_id",
            ['id' => $shipId]
        );
        return array_map(static fn(array $r): array => [
            'ship_id' => (int)$r['ship_id'], 'character_name' => (string)$r['character_name'],
            'is_npc' => !empty($r['is_npc']), 'destroyed' => !empty($r['ship_destroyed']), 'since' => (string)$r['created_at'],
        ], $rows);
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
