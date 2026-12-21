<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Contact the admin (GitHub issue #266). A signed-in player sends the admin a request (a category, a subject and a
 * message) from /contact-admin; the admin reads it in Admin -> Contact, answers it (the answer goes to the player as an
 * in-game message from the Galactic Courier, and is kept with the request so the player can read it on the contact page)
 * and marks it done. A player may send contact.daily_limit requests in any 24 hours, which keeps the inbox free of spam.
 * When contact.email_admin is on and mail works, each new request is also emailed to contact.admin_email.
 * Needs the database update add_contact_requests; until it is applied the page says so.
 */
class ContactRequestService
{
    /** category key => label shown on both pages */
    public const CATEGORIES = ['bug' => 'Bug', 'report' => 'Report a player', 'question' => 'Question', 'other' => 'Other'];

    public const SUBJECT_MAX = 100;
    public const MESSAGE_MAX = 2000;

    public function __construct(
        private Database $db,
        private PressService $press,
        private Mailer $mailer,
        private array $config
    ) {}

    /** Whether the update that adds the table has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('contact_requests');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Requests one player may send in 24 hours; 0 means the page is closed. */
    public function dailyLimit(): int
    {
        return max(0, (int)($this->config['contact']['daily_limit'] ?? 5));
    }

    public function enabled(): bool
    {
        return $this->dailyLimit() > 0;
    }

    /** How many requests this player has sent in the last 24 hours. */
    public function sentToday(int $shipId): int
    {
        return (int)$this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM contact_requests WHERE ship_id = :id AND created_at > now() - interval '24 hours'",
            ['id' => $shipId]
        )['c'];
    }

    /**
     * Send a request to the admin.
     *
     * @return array{success: bool, error?: string, message?: string, id?: int}
     */
    public function submit(array $ship, string $category, string $subject, string $message): array
    {
        if (!$this->enabled()) {
            return ['success' => false, 'error' => 'Contacting the admin is switched off on this server.'];
        }
        if (!$this->available()) {
            return ['success' => false, 'error' => 'Contacting the admin is not ready yet: the server admin has to apply the database update add_contact_requests.'];
        }
        if (!empty($ship['is_npc'])) {
            return ['success' => false, 'error' => 'NPC ships cannot contact the admin.'];
        }
        $subject = trim(preg_replace('/\s+/u', ' ', $subject) ?? '');
        $message = trim(str_replace("\r\n", "\n", $message));
        if (!isset(self::CATEGORIES[$category])) {
            return ['success' => false, 'error' => 'Choose what your request is about.'];
        }
        if ($subject === '') {
            return ['success' => false, 'error' => 'Enter a subject.'];
        }
        if (mb_strlen($subject) > self::SUBJECT_MAX) {
            return ['success' => false, 'error' => 'The subject is too long (at most ' . self::SUBJECT_MAX . ' characters).'];
        }
        if ($message === '') {
            return ['success' => false, 'error' => 'Write your message.'];
        }
        if (mb_strlen($message) > self::MESSAGE_MAX) {
            return ['success' => false, 'error' => 'The message is too long (at most ' . number_format(self::MESSAGE_MAX) . ' characters).'];
        }

        // The limit is checked inside the INSERT, so two requests sent at the same moment cannot both pass it.
        $limit = $this->dailyLimit();
        $row = $this->db->fetchOne(
            "INSERT INTO contact_requests (ship_id, category, subject, message)
             SELECT CAST(:ship AS INTEGER), CAST(:cat AS TEXT), CAST(:subject AS VARCHAR), CAST(:body AS TEXT)
             WHERE (SELECT COUNT(*) FROM contact_requests WHERE ship_id = :ship2 AND created_at > now() - interval '24 hours') < :lim
             RETURNING id",
            ['ship' => (int)$ship['ship_id'], 'ship2' => (int)$ship['ship_id'], 'cat' => $category, 'subject' => $subject, 'body' => $message, 'lim' => $limit]
        );
        if (!$row) {
            return ['success' => false, 'error' => "You have already sent $limit request" . ($limit === 1 ? '' : 's') . ' in the last 24 hours. Please wait before sending another.'];
        }
        $this->emailAdmin((int)$row['id'], $ship, $category, $subject, $message);
        return ['success' => true, 'id' => (int)$row['id'], 'message' => 'Your request was sent to the admin. Their answer will arrive as a message and on this page.'];
    }

    /** Best effort: a failed email never fails the request. */
    private function emailAdmin(int $id, array $ship, string $category, string $subject, string $message): void
    {
        $to = trim((string)($this->config['contact']['admin_email'] ?? ''));
        if (empty($this->config['contact']['email_admin']) || $to === '' || !$this->mailer->enabled()) {
            return;
        }
        $body = sprintf("New request #%d to the admin\nFrom: %s (ship %d)\nCategory: %s\nSubject: %s\n\n%s\n\nRead and answer it in Admin -> Contact.\n",
            $id, (string)$ship['character_name'], (int)$ship['ship_id'], self::CATEGORIES[$category], $subject, $message);
        $this->mailer->send($to, '[BNT] Contact request: ' . $subject, $body);
    }

    /** @return list<array> a player's own requests, newest first */
    public function forShip(int $shipId, int $limit = 20): array
    {
        if (!$this->available()) {
            return [];
        }
        return $this->db->fetchAll(
            'SELECT id, category, subject, message, status, reply, replied_at, created_at FROM contact_requests
             WHERE ship_id = :id ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(100, $limit)),
            ['id' => $shipId]
        );
    }

    // ------------------------------------------------------------------ the admin's side

    /** How many requests wait: open ones, and how many of those the admin has not opened yet. */
    public function counts(): array
    {
        if (!$this->available()) {
            return ['open' => 0, 'unread' => 0];
        }
        $row = $this->db->fetchOne(
            "SELECT COUNT(*) FILTER (WHERE status = 'open') AS open,
                    COUNT(*) FILTER (WHERE status = 'open' AND admin_read_at IS NULL) AS unread
             FROM contact_requests"
        );
        return ['open' => (int)($row['open'] ?? 0), 'unread' => (int)($row['unread'] ?? 0)];
    }

    /**
     * The inbox: unread requests first, then the other open ones, then the done ones; the newest first in each group.
     *
     * @param string $show open (default) | done | all
     * @return list<array>
     */
    public function inbox(string $show = 'open', int $limit = 200): array
    {
        if (!$this->available()) {
            return [];
        }
        $where = match ($show) {
            'done' => "WHERE r.status = 'done'",
            'all' => '',
            default => "WHERE r.status = 'open'",
        };
        return $this->db->fetchAll(
            "SELECT r.id, r.ship_id, s.character_name, r.category, r.subject, r.status, r.admin_read_at, r.replied_at, r.created_at
             FROM contact_requests r JOIN ships s ON s.ship_id = r.ship_id $where
             ORDER BY (r.status = 'open' AND r.admin_read_at IS NULL) DESC, (r.status = 'open') DESC, r.created_at DESC, r.id DESC
             LIMIT " . max(1, min(500, $limit))
        );
    }

    /** One request with its sender's name; null when there is none. */
    public function find(int $id): ?array
    {
        if (!$this->available()) {
            return null;
        }
        return $this->db->fetchOne(
            'SELECT r.*, s.character_name, s.email FROM contact_requests r JOIN ships s ON s.ship_id = r.ship_id WHERE r.id = :id',
            ['id' => $id]
        ) ?: null;
    }

    /** The admin opened the request. */
    public function markRead(int $id): void
    {
        $this->db->execute('UPDATE contact_requests SET admin_read_at = now() WHERE id = :id AND admin_read_at IS NULL', ['id' => $id]);
    }

    /**
     * Answer a request: the reply is sent to the player as an in-game message from the Galactic Courier and kept with the
     * request (another reply is added below the first). With $close the request is marked done as well.
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public function reply(int $id, string $text, bool $close): array
    {
        $request = $this->find($id);
        if (!$request) {
            return ['success' => false, 'error' => 'That request was not found.'];
        }
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return ['success' => false, 'error' => 'Write a reply first.'];
        }
        if (mb_strlen($text) > self::MESSAGE_MAX) {
            return ['success' => false, 'error' => 'The reply is too long (at most ' . number_format(self::MESSAGE_MAX) . ' characters).'];
        }
        $kept = trim((string)($request['reply'] ?? '')) === '' ? $text : $request['reply'] . "\n\n---\n\n" . $text;
        $this->db->execute(
            'UPDATE contact_requests SET reply = :r, replied_at = now(), admin_read_at = COALESCE(admin_read_at, now())'
            . ($close ? ", status = 'done', closed_at = COALESCE(closed_at, now())" : '') . ' WHERE id = :id',
            ['r' => $kept, 'id' => $id]
        );
        $delivered = $this->press->reporterId() !== null;
        $this->press->notify(
            (int)$request['ship_id'],
            'Re: ' . $request['subject'],
            "The admin answered your request \"{$request['subject']}\":\n\n$text\n\nYou can read this again, and send another request, on the Contact the admin page."
        );
        return ['success' => true, 'message' => 'Reply saved' . ($delivered ? ' and sent to ' . $request['character_name'] . ' as a message' : ' (the player can read it on the contact page; there is no Galactic Courier to send a message from)')
            . ($close ? '; the request is done.' : '.')];
    }

    /** Mark a request done, or open it again. */
    public function setStatus(int $id, bool $done): bool
    {
        if (!$this->find($id)) {
            return false;
        }
        $this->db->execute(
            'UPDATE contact_requests SET status = :s, closed_at = ' . ($done ? 'now()' : 'NULL')
            . ', admin_read_at = COALESCE(admin_read_at, now()) WHERE id = :id',
            ['s' => $done ? 'done' : 'open', 'id' => $id]
        );
        return true;
    }
}
