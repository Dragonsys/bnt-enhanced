<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Player, trade and team milestones. The `milestone_news` scheduler task measures every player and team against
 * the levels in config milestones.*, records each level once in the milestones table and posts a wire report for
 * the highest new level (lower ones crossed at the same time are recorded quietly).
 *
 * The first scan on a server only records what has already been reached, so an existing galaxy is not flooded
 * with news about old achievements.
 */
class MilestoneService
{
    /** Kind => [subject, news_type, default levels]. Levels are ascending; config milestones.levels.<kind> overrides. */
    public const KINDS = [
        'trade_volume' => ['ship', 'trade_milestone', [1_000_000, 10_000_000, 100_000_000, 1_000_000_000]],
        'score' => ['ship', 'player_milestone', [2_500, 10_000, 25_000, 100_000]],
        'planets' => ['ship', 'player_milestone', [1, 5, 10, 25]],
        'kills' => ['ship', 'player_milestone', [1, 10, 50, 100]],
        'turns_used' => ['ship', 'player_milestone', [1_000, 10_000, 100_000]],
        'team_members' => ['team', 'team_milestone', [5, 10, 20]],
        'team_score' => ['team', 'team_milestone', [10_000, 50_000, 250_000]],
        'team_planets' => ['team', 'team_milestone', [10, 25, 50, 100]],
        'team_trade_volume' => ['team', 'team_milestone', [10_000_000, 100_000_000, 1_000_000_000]],
        'team_kills' => ['team', 'team_milestone', [10, 50, 100]],
    ];

    public function __construct(private Database $db, private array $config) {}

    private ?BadgeService $badges = null;

    /** Save the matching badge tier (issue #267) whenever a level is recorded for a ship. */
    public function setBadges(BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    public function enabled(): bool
    {
        return (bool)($this->config['milestones']['enabled'] ?? true);
    }

    /** @return list<int> ascending levels for a kind (empty = kind switched off) */
    public function levels(string $kind): array
    {
        $levels = $this->config['milestones']['levels'][$kind] ?? self::KINDS[$kind][2];
        $levels = array_values(array_unique(array_map('intval', (array)$levels)));
        sort($levels);
        return array_values(array_filter($levels, fn($l) => $l > 0));
    }

    /**
     * Current value of every kind for every subject.
     * @return array<string, array<int, array{value: int, name: string}>> kind => subject id => value and name
     */
    public function measure(): array
    {
        $npcs = (bool)($this->config['milestones']['include_npcs'] ?? false);
        $who = 's.ship_destroyed = FALSE' . ($npcs ? '' : ' AND s.is_npc = FALSE');
        $out = [];
        $queries = [
            'trade_volume' => "SELECT s.ship_id AS id, s.character_name AS name, s.trade_volume AS v FROM ships s WHERE $who AND s.trade_volume > 0",
            'score' => "SELECT s.ship_id AS id, s.character_name AS name, s.score AS v FROM ships s WHERE $who AND s.score > 0",
            'planets' => "SELECT s.ship_id AS id, s.character_name AS name, COUNT(p.planet_id) AS v
                          FROM ships s JOIN planets p ON p.owner = s.ship_id WHERE $who GROUP BY s.ship_id, s.character_name",
            'kills' => "SELECT s.ship_id AS id, s.character_name AS name, COUNT(l.log_id) AS v
                        FROM ships s JOIN attack_logs l ON l.attacker_id = s.ship_id AND l.attack_type = 'ship' AND l.result = 'destroyed'
                        WHERE $who GROUP BY s.ship_id, s.character_name",
            'turns_used' => "SELECT s.ship_id AS id, s.character_name AS name, s.turns_used AS v FROM ships s WHERE $who AND s.turns_used > 0",
            'team_members' => "SELECT t.id, t.team_name AS name, COUNT(s.ship_id) AS v
                               FROM teams t JOIN ships s ON s.team = t.id WHERE $who GROUP BY t.id, t.team_name",
            'team_score' => "SELECT t.id, t.team_name AS name, SUM(s.score) AS v
                             FROM teams t JOIN ships s ON s.team = t.id WHERE $who GROUP BY t.id, t.team_name",
            'team_planets' => "SELECT t.id, t.team_name AS name, COUNT(p.planet_id) AS v
                               FROM teams t JOIN ships s ON s.team = t.id JOIN planets p ON p.owner = s.ship_id WHERE $who GROUP BY t.id, t.team_name",
            'team_trade_volume' => "SELECT t.id, t.team_name AS name, SUM(s.trade_volume) AS v
                                    FROM teams t JOIN ships s ON s.team = t.id WHERE $who GROUP BY t.id, t.team_name",
            'team_kills' => "SELECT t.id, t.team_name AS name, COUNT(l.log_id) AS v
                             FROM teams t JOIN ships s ON s.team = t.id
                             JOIN attack_logs l ON l.attacker_id = s.ship_id AND l.attack_type = 'ship' AND l.result = 'destroyed'
                             WHERE $who GROUP BY t.id, t.team_name",
        ];
        foreach ($queries as $kind => $sql) {
            if (!$this->levels($kind)) {
                continue;
            }
            foreach ($this->db->fetchAll($sql) as $r) {
                $out[$kind][(int)$r['id']] = ['value' => (int)$r['v'], 'name' => (string)$r['name']];
            }
        }
        return $out;
    }

    /**
     * Record newly reached levels and post the news. Returns counts.
     * @return array{reached: int, announced: int, baseline: bool}
     */
    public function scan(): array
    {
        $out = ['reached' => 0, 'announced' => 0, 'baseline' => false];
        if (!$this->enabled()) {
            return $out;
        }
        $baseline = !$this->db->fetchOne("SELECT 1 AS x FROM npc_settings WHERE key = 'milestones_baseline'");
        $out['baseline'] = $baseline;
        $done = [];
        foreach ($this->db->fetchAll('SELECT subject_type, subject_id, kind, MAX(level) AS level FROM milestones GROUP BY subject_type, subject_id, kind') as $r) {
            $done[$r['kind']][(int)$r['subject_id']] = (int)$r['level'];
        }
        foreach ($this->measure() as $kind => $subjects) {
            [$subjectType, $newsType] = self::KINDS[$kind];
            $levels = $this->levels($kind);
            foreach ($subjects as $id => $m) {
                $have = $done[$kind][$id] ?? 0;
                $new = array_values(array_filter($levels, fn($l) => $l > $have && $m['value'] >= $l));
                if (!$new) {
                    continue;
                }
                $top = end($new);
                foreach ($new as $level) {
                    $announce = !$baseline && $level === $top;
                    $inserted = $this->db->execute(
                        'INSERT INTO milestones (subject_type, subject_id, kind, level, value, announced)
                         VALUES (:t, :id, :k, :l, :v, :a) ON CONFLICT (subject_type, subject_id, kind, level) DO NOTHING',
                        ['t' => $subjectType, 'id' => $id, 'k' => $kind, 'l' => $level, 'v' => $m['value'], 'a' => $announce ? 'true' : 'false']
                    );
                    if (!$inserted) {
                        continue;
                    }
                    $out['reached']++;
                    if ($subjectType === 'ship') {
                        $this->badges?->awardMilestone($id, $kind, $level, $levels);
                    }
                    if ($announce) {
                        [$headline, $text] = $this->story($kind, $m['name'], $level, $levels);
                        $this->db->execute(
                            'INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, :type)',
                            ['h' => mb_substr($headline, 0, 200), 't' => $text, 'type' => $newsType]
                        );
                        $out['announced']++;
                    }
                }
            }
        }
        if ($baseline) {
            $this->db->getConnection()->prepare(
                "INSERT INTO npc_settings (key, value, updated_at) VALUES ('milestones_baseline', :v, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()"
            )->execute(['v' => date('c')]);
        }
        return $out;
    }

    /** Headline and text for a milestone. Names are game data; amounts are rounded the way a reporter would. */
    public function story(string $kind, string $name, int $level, array $levels = []): array
    {
        $first = $levels && $level === $levels[0];
        $n = number_format($level);
        $big = self::short($level);
        return match ($kind) {
            'trade_volume' => ["$name passes $big credits in trade",
                "Port ledgers show $name has now moved more than $n credits worth of cargo through the galaxy's ports."],
            'score' => ["$name reaches a score of $n",
                "$name's holdings now rate a score of $n, putting the captain among the galaxy's established names."],
            'planets' => $level === 1
                ? ["$name claims a first world", "$name now owns a planet and joins the ranks of the galaxy's landholders."]
                : ["$name now holds $n planets", "With $n planets under its flag, $name's holdings keep growing."],
            'kills' => $level === 1
                ? ["$name scores a first kill", "$name destroyed another captain's ship for the first time."]
                : ["$name: $n ships destroyed", "$name has now destroyed $n ships in combat."],
            'turns_used' => ["$name logs $n turns", "$name has now spent $n turns plying the space lanes" . ($first ? '.' : ', a true veteran.')],
            'team_members' => ["$name grows to $n members", "The team $name now counts $n captains in its ranks."],
            'team_score' => ["$name reaches a combined score of $n", "The captains of $name now hold a combined score of $n."],
            'team_planets' => ["$name holds $n planets", "Members of the team $name now control $n planets between them."],
            'team_trade_volume' => ["$name passes $big credits in trade", "The captains of $name have together moved more than $n credits worth of cargo."],
            'team_kills' => ["$name: $n ships destroyed", "Members of the team $name have now destroyed $n ships in combat."],
            default => ["$name reaches a milestone", "$name reached $n."],
        };
    }

    /** 10000000 -> "10 million" */
    public static function short(int $n): string
    {
        foreach ([1_000_000_000 => 'billion', 1_000_000 => 'million'] as $div => $word) {
            if ($n >= $div && $n % $div === 0) {
                return number_format(intdiv($n, $div)) . " $word";
            }
        }
        return number_format($n);
    }

    /** Milestones of one ship (or team), newest first, for profile pages and the API. */
    public function of(string $subjectType, int $id): array
    {
        return array_map(function ($r) {
            $r['level'] = (int)$r['level'];
            $r['announced'] = (bool)$r['announced'];
            return $r;
        }, $this->db->fetchAll(
            'SELECT kind, level, achieved_at, announced FROM milestones WHERE subject_type = :t AND subject_id = :id ORDER BY achieved_at DESC, level DESC',
            ['t' => $subjectType, 'id' => $id]
        ));
    }

    /** Label for a recorded milestone, for lists. */
    public function label(string $kind, int $level): string
    {
        return match ($kind) {
            'trade_volume', 'team_trade_volume' => self::short($level) . ' credits traded',
            'score' => 'Score ' . number_format($level),
            'team_score' => 'Combined score ' . number_format($level),
            'planets', 'team_planets' => number_format($level) . ($level === 1 ? ' planet' : ' planets'),
            'kills', 'team_kills' => number_format($level) . ($level === 1 ? ' ship destroyed' : ' ships destroyed'),
            'turns_used' => number_format($level) . ' turns',
            'team_members' => number_format($level) . ' members',
            default => $kind . ' ' . $level,
        };
    }
}
