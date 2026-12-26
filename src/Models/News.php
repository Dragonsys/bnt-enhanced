<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

class News
{
    public function __construct(private Database $db) {}

    /** News types in each filter on the news page and the API (?type=). */
    public const CATEGORIES = [
        'combat' => ['ship_destroyed', 'planet_capture'],
        'milestones' => ['trade_milestone', 'player_milestone', 'team_milestone'],
        'events' => ['event', 'announcement', 'round', 'planet_independence', 'planet_settled', 'lottery', 'self_destruct'],
        'federation' => ['wanted', 'mismatch', 'protection'],
    ];

    /**
     * The WHERE conditions and their parameters for a source and category filter (published items only).
     *
     * @return array{0: string, 1: array}
     */
    private function filter(?string $source, ?string $category): array
    {
        $source = in_array($source, ['journalist', 'system'], true) ? $source : null;
        $types = self::CATEGORIES[$category ?? ''] ?? null;
        $params = $source ? ['src' => $source] : [];
        if ($types) {
            $params['types'] = '{' . implode(',', $types) . '}';
        }
        return ["n.status = 'published'" . ($source ? ' AND n.source = :src' : '') . ($types ? ' AND n.news_type = ANY(CAST(:types AS TEXT[]))' : ''), $params];
    }

    /** Published items, newest first. $source filters to 'journalist' or 'system', $category to a CATEGORIES key. */
    public function recent(int $limit = 50, ?string $source = null, ?string $category = null): array
    {
        $limit = max(1, min($limit, 100));
        [$where, $params] = $this->filter($source, $category);
        return $this->db->fetchAll(
            "SELECT n.headline, n.newstext, n.date, n.news_type, n.source, s.character_name AS byline
             FROM news n LEFT JOIN ships s ON s.ship_id = n.user_id AND n.source = 'journalist'
             WHERE $where
             ORDER BY n.date DESC, n.news_id DESC LIMIT $limit",
            $params
        );
    }

    /** Most items one day's paper reads (the news retention keeps far fewer system items). */
    public const DAY_LIMIT = 500;

    /** The date of the day that is $offset days before today (0 is today), as 'Y-m-d'. The database's clock stamps the news, so it names the days. */
    public function day(int $offset): string
    {
        return (string)$this->db->fetchOne("SELECT to_char(CURRENT_DATE - CAST(:n AS INTEGER), 'YYYY-MM-DD') AS d", ['n' => max(0, $offset)])['d'];
    }

    /** Published items of one day ('Y-m-d'), newest first, with the same source and category filters as recent(). */
    public function forDay(string $day, ?string $source = null, ?string $category = null): array
    {
        [$where, $params] = $this->filter($source, $category);
        return $this->db->fetchAll(
            "SELECT n.headline, n.newstext, n.date, n.news_type, n.source, s.character_name AS byline
             FROM news n LEFT JOIN ships s ON s.ship_id = n.user_id AND n.source = 'journalist'
             WHERE $where AND n.date >= CAST(:day AS DATE) AND n.date < CAST(:day_end AS DATE) + 1
             ORDER BY n.date DESC, n.news_id DESC LIMIT " . self::DAY_LIMIT,
            $params + ['day' => $day, 'day_end' => $day]
        );
    }

    /**
     * How many days before today the nearest day with news is, looking back ($older) or forward from the day
     * ('Y-m-d'). Null when there is no such day. Days without news are skipped, so the paper's links never land on an
     * empty page.
     */
    public function neighbour(string $day, bool $older, ?string $source = null, ?string $category = null): ?int
    {
        [$where, $params] = $this->filter($source, $category);
        $row = $this->db->fetchOne(
            $older
                ? "SELECT CURRENT_DATE - MAX(n.date)::date AS ago FROM news n WHERE $where AND n.date < CAST(:day AS DATE)"
                : "SELECT CURRENT_DATE - MIN(n.date)::date AS ago FROM news n WHERE $where AND n.date >= CAST(:day AS DATE) + 1",
            $params + ['day' => $day]
        );
        return isset($row['ago']) ? max(0, (int)$row['ago']) : null;
    }

    public function publishCombatEvents(): string
    {
        $pdo = $this->db->getConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            // A persistent marker avoids replay after news retention removes old items.
            // No time window: events during quiet periods are still published.
            $events = $this->db->fetchAll(
                "SELECT * FROM attack_logs WHERE news_published = FALSE
                 AND result = 'destroyed' AND attack_type IN ('ship', 'planet')
                 ORDER BY log_id LIMIT 500 FOR UPDATE SKIP LOCKED"
            );
            $published = 0;
            foreach ($events as $event) {
                $captured = $event['attack_type'] === 'planet';
                $headline = $captured ? 'Planet captured' : 'Ship destroyed';
                $target = $event['defender_name'] ?: ($captured ? 'an unnamed planet' : 'an unnamed trader');
                $text = $captured
                    ? $event['attacker_name'] . ' captured ' . $target . '.'
                    : $event['attacker_name'] . ' destroyed the ship of ' . $target . '.';
                // Publish names and outcomes, never private combat/resource details or locations.
                $insert = $this->db->query(
                    'INSERT INTO news (headline, newstext, user_id, date, news_type, source_attack_log_id)
                     VALUES (:headline, :text, NULL, :date, :type, :source)
                     ON CONFLICT (source_attack_log_id) DO NOTHING',
                    ['headline' => $headline, 'text' => $text, 'date' => $event['timestamp'],
                     'type' => $captured ? 'planet_capture' : 'ship_destroyed', 'source' => (int)$event['log_id']]
                );
                $published += $insert->rowCount();
                $this->db->execute('UPDATE attack_logs SET news_published = TRUE WHERE log_id = :id', ['id' => (int)$event['log_id']]);
            }
            // Retention only trims system items; journalist stories are managed in the admin news queue.
            $this->db->execute("DELETE FROM news WHERE news_id IN (
                SELECT news_id FROM news WHERE source = 'system' ORDER BY date DESC, news_id DESC OFFSET 100
            )");
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return "Published $published news items";
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
