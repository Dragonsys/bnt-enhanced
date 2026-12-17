<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

/**
 * Player mail for the web Messages pages. Reads the `messages` table (from_id, to_id, message, sent_at, read) and
 * returns rows with the names the views use: sender_id, recipient_id, body, sent_date, is_read. Sending goes through
 * MessagingService, so the web and the API share the same limits and filters.
 */
class Message
{
    private const COLUMNS = 'm.message_id, m.from_id AS sender_id, m.to_id AS recipient_id, m.subject,
        m.message AS body, m.sent_at AS sent_date, m.read AS is_read, m.deleted_by_sender, m.deleted_by_recipient';

    public function __construct(private Database $db) {}

    /**
     * Counts the signed-in player's unread inbox messages for the menu. public/index.php sets it; the layout calls it
     * while drawing the page, after the page's own work, so a message just opened is no longer counted.
     */
    public static ?\Closure $navUnreadCounter = null;

    /** Unread messages for the menu's Messages link; 0 when nobody is signed in or the count fails. */
    public static function navUnread(): int
    {
        try {
            return self::$navUnreadCounter ? max(0, (int)(self::$navUnreadCounter)()) : 0;
        } catch (\Throwable) {
            return 0;   // never break a page over the menu badge
        }
    }

    /**
     * Find message by ID
     */
    public function find(int $id): ?array
    {
        $result = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ',
                    s1.character_name as sender_name,
                    s2.character_name as recipient_name
             FROM messages m
             JOIN ships s1 ON m.from_id = s1.ship_id
             JOIN ships s2 ON m.to_id = s2.ship_id
             WHERE m.message_id = :id',
            ['id' => $id]
        );

        return $result ?: null;
    }

    /**
     * Get inbox messages for a player
     */
    public function getInbox(int $playerId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ', s.character_name as sender_name
             FROM messages m
             JOIN ships s ON m.from_id = s.ship_id
             WHERE m.to_id = :player AND m.deleted_by_recipient = FALSE
             ORDER BY m.sent_at DESC, m.message_id DESC
             LIMIT :limit OFFSET :offset',
            ['player' => $playerId, 'limit' => $limit, 'offset' => $offset]
        );
    }

    /**
     * Get sent messages for a player
     */
    public function getSent(int $playerId, int $limit = 50, int $offset = 0): array
    {
        return $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ', s.character_name as recipient_name
             FROM messages m
             JOIN ships s ON m.to_id = s.ship_id
             WHERE m.from_id = :player AND m.deleted_by_sender = FALSE
             ORDER BY m.sent_at DESC, m.message_id DESC
             LIMIT :limit OFFSET :offset',
            ['player' => $playerId, 'limit' => $limit, 'offset' => $offset]
        );
    }

    /**
     * Get unread message count
     */
    public function getUnreadCount(int $playerId): int
    {
        $result = $this->db->fetchOne(
            'SELECT COUNT(*) as count FROM messages
             WHERE to_id = :player AND read = FALSE AND deleted_by_recipient = FALSE',
            ['player' => $playerId]
        );

        return (int)($result['count'] ?? 0);
    }

    /**
     * Mark message as read
     */
    public function markAsRead(int $messageId, int $playerId): bool
    {
        return $this->db->execute(
            'UPDATE messages SET read = TRUE WHERE message_id = :id AND to_id = :player',
            ['id' => $messageId, 'player' => $playerId]
        );
    }

    /**
     * Mark all messages as read
     */
    public function markAllAsRead(int $playerId): bool
    {
        return $this->db->execute(
            'UPDATE messages SET read = TRUE WHERE to_id = :player AND read = FALSE',
            ['player' => $playerId]
        );
    }

    /**
     * Delete a message from the player's own list. The row is removed once both sides have deleted it.
     */
    public function delete(int $messageId, int $playerId, bool $isSender = false): bool
    {
        $result = $isSender
            ? $this->db->execute(
                'UPDATE messages SET deleted_by_sender = TRUE WHERE message_id = :id AND from_id = :player',
                ['id' => $messageId, 'player' => $playerId]
            )
            : $this->db->execute(
                'UPDATE messages SET deleted_by_recipient = TRUE WHERE message_id = :id AND to_id = :player',
                ['id' => $messageId, 'player' => $playerId]
            );

        $this->db->execute(
            'DELETE FROM messages WHERE message_id = :id AND deleted_by_sender = TRUE AND deleted_by_recipient = TRUE',
            ['id' => $messageId]
        );

        return $result;
    }

    /** The most message ids one bulk delete takes. */
    public const MAX_BULK_IDS = 500;

    /**
     * Turns a submitted list of message ids into distinct positive integers, dropping anything else (text, zero,
     * negative numbers, nested values). Anything that is not a list gives an empty result.
     *
     * @return int[]
     */
    public static function cleanIds(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $ids = [];
        foreach ($raw as $value) {
            if (is_int($value) ? $value > 0 : (is_string($value) && preg_match('/^[1-9][0-9]{0,17}$/', $value) === 1)) {
                $ids[(int)$value] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Deletes several messages from the player's own lists in one go, like delete() does for one: each side only hides
     * the message for itself, and a row goes once both sides have deleted it. `$folder` says which side counts:
     * 'inbox' (the player is the recipient), 'sent' (the player is the sender) or 'any' (whichever side the player is
     * on). Ids that are not the player's, or are already deleted on their side, are ignored.
     *
     * @param int[] $ids
     * @return int how many messages were deleted
     */
    public function deleteMany(array $ids, int $playerId, string $folder = 'any'): int
    {
        $ids = array_slice(self::cleanIds($ids), 0, self::MAX_BULK_IDS);
        if ($ids === []) {
            return 0;
        }
        $list = '{' . implode(',', $ids) . '}';

        $sql = match ($folder) {
            'inbox' => 'UPDATE messages SET deleted_by_recipient = TRUE
                        WHERE message_id = ANY(:ids::bigint[]) AND to_id = :player AND deleted_by_recipient = FALSE',
            'sent' => 'UPDATE messages SET deleted_by_sender = TRUE
                       WHERE message_id = ANY(:ids::bigint[]) AND from_id = :player AND deleted_by_sender = FALSE',
            default => 'UPDATE messages
                        SET deleted_by_recipient = deleted_by_recipient OR to_id = :player,
                            deleted_by_sender = deleted_by_sender OR from_id = :player
                        WHERE message_id = ANY(:ids::bigint[])
                          AND ((to_id = :player AND deleted_by_recipient = FALSE) OR (from_id = :player AND deleted_by_sender = FALSE))',
        };
        $deleted = $this->db->query($sql, ['ids' => $list, 'player' => $playerId])->rowCount();

        if ($deleted > 0) {
            $this->db->execute(
                'DELETE FROM messages WHERE message_id = ANY(:ids::bigint[]) AND deleted_by_sender = TRUE AND deleted_by_recipient = TRUE',
                ['ids' => $list]
            );
        }

        return $deleted;
    }

    /**
     * Delete all messages for a player (inbox or sent)
     */
    public function deleteAll(int $playerId, bool $isSent = false): bool
    {
        $result = $isSent
            ? $this->db->execute('UPDATE messages SET deleted_by_sender = TRUE WHERE from_id = :player', ['player' => $playerId])
            : $this->db->execute('UPDATE messages SET deleted_by_recipient = TRUE WHERE to_id = :player', ['player' => $playerId]);

        $this->db->execute('DELETE FROM messages WHERE deleted_by_sender = TRUE AND deleted_by_recipient = TRUE');

        return $result;
    }

    /**
     * Check if player can view message
     */
    public function canView(int $messageId, int $playerId): bool
    {
        $message = $this->db->fetchOne(
            'SELECT from_id, to_id, deleted_by_sender, deleted_by_recipient FROM messages WHERE message_id = :id',
            ['id' => $messageId]
        );

        if (!$message) {
            return false;
        }

        if ((int)$message['from_id'] === $playerId && !$message['deleted_by_sender']) {
            return true;
        }

        return (int)$message['to_id'] === $playerId && !$message['deleted_by_recipient'];
    }

    /**
     * Get inbox statistics
     */
    public function getStatistics(int $playerId): array
    {
        $inbox = $this->db->fetchOne(
            'SELECT COUNT(*) as total, COUNT(*) FILTER (WHERE read = FALSE) as unread
             FROM messages
             WHERE to_id = :player AND deleted_by_recipient = FALSE',
            ['player' => $playerId]
        );

        $sent = $this->db->fetchOne(
            'SELECT COUNT(*) as total FROM messages WHERE from_id = :player AND deleted_by_sender = FALSE',
            ['player' => $playerId]
        );

        return [
            'inbox_total' => (int)($inbox['total'] ?? 0),
            'inbox_unread' => (int)($inbox['unread'] ?? 0),
            'sent_total' => (int)($sent['total'] ?? 0),
        ];
    }
}
