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
