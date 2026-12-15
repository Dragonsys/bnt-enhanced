<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Admin announcements: a banner on every game page until they expire or are ended, optionally also posted to the news.
 */
class AnnouncementService
{
    public const LEVELS = ['info' => 'Notice', 'warning' => 'Important'];

    /** Lengths offered in the admin form, in hours, shortest first (0 = until ended). */
    public const DURATIONS = [
        0 => 'Until I end it', 1 => '1 hour', 2 => '2 hours', 6 => '6 hours', 12 => '12 hours',
        24 => '1 day', 72 => '3 days', 168 => '7 days',
    ];

    /** Announcements for this request's banner (set in public/index.php). */
    public static array $banner = [];

    public function __construct(private Database $db, private array $config) {}

    private function maxLength(): int
    {
        return (int)($this->config['admin_tools']['announcement_max_length'] ?? 500);
    }

    /**
     * @return array{success: bool, error?: string, code?: string, id?: int, message?: string}
     */
    public function create(string $message, string $level = 'info', ?int $hours = null, bool $postNews = false): array
    {
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');
        if ($message === '') {
            return ['success' => false, 'error' => 'The announcement is empty', 'code' => 'EMPTY_MESSAGE'];
        }
        if (mb_strlen($message) > $this->maxLength()) {
            return ['success' => false, 'error' => 'An announcement can be at most ' . $this->maxLength() . ' characters', 'code' => 'MESSAGE_TOO_LONG'];
        }
        if (!isset(self::LEVELS[$level])) {
            return ['success' => false, 'error' => 'Unknown level', 'code' => 'INVALID_LEVEL'];
        }
        if ($hours !== null && ($hours <= 0 || $hours > 24 * 90)) {
            return ['success' => false, 'error' => 'An announcement runs for 1 hour to 90 days, or until ended', 'code' => 'INVALID_DURATION'];
        }
        $row = $this->db->fetchOne(
            'INSERT INTO announcements (message, level, expires_at) VALUES (:m, :l, '
                . ($hours === null ? 'NULL' : 'now() + make_interval(hours => :h)') . ') RETURNING id',
            ['m' => $message, 'l' => $level] + ($hours === null ? [] : ['h' => $hours])
        );
        if ($postNews) {
            $this->db->execute(
                "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'announcement')",
                ['h' => 'Announcement: ' . mb_substr($message, 0, 120) . (mb_strlen($message) > 120 ? '...' : ''), 't' => $message]
            );
        }
        return ['success' => true, 'id' => (int)$row['id'], 'message' => 'Announcement posted' . ($postNews ? ' and added to the news' : '')];
    }

    /** @return array{success: bool, error?: string, code?: string, message?: string} */
    public function end(int $id): array
    {
        $ok = $this->db->execute('UPDATE announcements SET ended_at = now() WHERE id = :id AND ended_at IS NULL', ['id' => $id]);
        return $ok ? ['success' => true, 'message' => 'Announcement ended']
            : ['success' => false, 'error' => 'No such running announcement', 'code' => 'NOT_FOUND'];
    }

    /** Running announcements, newest first. */
    public function active(?int $limit = null): array
    {
        $limit ??= (int)($this->config['admin_tools']['banner_limit'] ?? 3);
        try {
            return $this->db->fetchAll(
                'SELECT id, message, level, created_at, expires_at FROM announcements
                 WHERE ended_at IS NULL AND (expires_at IS NULL OR expires_at > now())
                 ORDER BY created_at DESC, id DESC LIMIT :lim',
                ['lim' => max(1, $limit)]
            );
        } catch (\Throwable) {
            return [];   // migration not applied yet
        }
    }

    /** Recent announcements with their state, newest first. */
    public function recent(int $limit = 30): array
    {
        return array_map(function (array $a) {
            $a['running'] = $a['ended_at'] === null && ($a['expires_at'] === null || strtotime((string)$a['expires_at']) > time());
            return $a;
        }, $this->db->fetchAll(
            'SELECT * FROM announcements ORDER BY created_at DESC, id DESC LIMIT :lim',
            ['lim' => max(1, min($limit, 200))]
        ));
    }
}
