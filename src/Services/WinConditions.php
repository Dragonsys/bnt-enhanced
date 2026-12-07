<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;

/**
 * Decides when a round is won (docs: GAME_MODES.md, "Win-condition handler"). Runs as the scheduler's round_check task.
 *
 * Teams win: a team's score is the sum of its members' ships.score, and a captain without a team competes alone.
 * NPC ships never count. When the round ends its winner and final top 10 go to the Hall of Fame, which every reset
 * keeps, and the game is locked (AccessGate refuses actions with ROUND_OVER) until the admin starts the next round.
 *
 * - Standard (net_worth_timer): the highest team score when the round's time runs out.
 * - Blitz (target_networth_countdown): the first team to reach the target score starts a countdown, announced in the
 *   news; if it is still at or above the target when the countdown ends, it wins. Dropping below the target cancels
 *   the countdown. If nobody wins by the end of the round, the highest team score wins.
 */
class WinConditions
{
    /** Teams kept in the Hall of Fame for each round. */
    public const TOP = 10;

    /** This request's round summary (GameRules::summary), for the countdown and round-over banner; set in public/index.php. */
    public static ?array $banner = null;

    public function __construct(private Database $db, private array $config) {}

    /** The latest round when it has ended (the game is locked), else null. */
    public function endedRound(): ?array
    {
        try {
            $row = $this->db->fetchOne('SELECT round_id, state, ended_at, winner FROM rounds ORDER BY round_id DESC LIMIT 1');
        } catch (\Throwable) {
            return null;   // no rounds table yet
        }
        return $row && $row['state'] === 'ended' ? $row : null;
    }

    public function isOver(): bool
    {
        return $this->endedRound() !== null;
    }

    /** The Hall of Fame entry of one round (its final top 10), or null. */
    public function results(int $roundId): ?array
    {
        return $this->hallOfFame(1, $roundId)[0] ?? null;
    }

    /**
     * Team standings, best first. A team is keyed "team:ID"; a captain without a team is "ship:ID".
     * @return list<array{key: string, team_id: ?int, name: string, score: int, members: list<array{ship_id: int, name: string, score: int}>}>
     */
    public function standings(?int $limit = null): array
    {
        $rows = $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.score, s.team, t.team_name
             FROM ships s LEFT JOIN teams t ON t.id = s.team
             WHERE s.is_npc = FALSE AND s.ship_destroyed = FALSE
             ORDER BY s.score DESC, s.character_name"
        );
        $teams = [];
        foreach ($rows as $r) {
            $teamId = (int)$r['team'] > 0 && $r['team_name'] !== null ? (int)$r['team'] : null;
            $key = $teamId ? "team:$teamId" : 'ship:' . (int)$r['ship_id'];
            $teams[$key] ??= ['key' => $key, 'team_id' => $teamId, 'name' => $teamId ? (string)$r['team_name'] : (string)$r['character_name'],
                'score' => 0, 'members' => []];
            $teams[$key]['score'] += (int)$r['score'];
            $teams[$key]['members'][] = ['ship_id' => (int)$r['ship_id'], 'name' => (string)$r['character_name'], 'score' => (int)$r['score']];
        }
        $teams = array_values($teams);
        usort($teams, fn($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
        return $limit !== null ? array_slice($teams, 0, $limit) : $teams;
    }

    /** The scheduler task: refresh the players' scores, then see whether the round is won. */
    public function check(): string
    {
        $round = $this->db->fetchOne(
            "SELECT *, CAST(EXTRACT(EPOCH FROM ends_at - now()) AS BIGINT) AS seconds_left,
                    CAST(EXTRACT(EPOCH FROM countdown_ends_at - now()) AS BIGINT) AS countdown_left
             FROM rounds ORDER BY round_id DESC LIMIT 1"
        );
        if (!$round) {
            return 'No round';
        }
        if ($round['state'] === 'ended') {
            return 'The round is over';
        }
        $ships = new Ship($this->db);
        foreach ($this->db->fetchAll('SELECT ship_id FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE') as $row) {
            $ships->calculateScore((int)$row['ship_id']);
        }
        $standings = $this->standings();
        $settings = json_decode((string)$round['settings'], true) ?: [];
        $mode = (string)$round['game_mode'];
        $condition = GameRules::modes()[$mode]['win_condition'] ?? 'net_worth_timer';

        if ($condition === 'target_networth_countdown') {
            $result = $this->countdown($round, $settings, $standings);
            if ($result !== null) {
                return $result;
            }
        }
        if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
            $this->end((int)$round['round_id'], $standings[0] ?? null, 'time');
            return 'Round over: time ran out' . ($standings ? ", {$standings[0]['name']} wins" : '');
        }
        return 'Round running' . ($standings ? ", leader {$standings[0]['name']} (" . number_format($standings[0]['score']) . ')' : '');
    }

    /** Blitz: start, cancel or finish the countdown. Returns a result when it decided something, else null. */
    private function countdown(array $round, array $settings, array $standings): ?string
    {
        $mode = (string)$round['game_mode'];
        $target = (int)($settings['target_score'] ?? GameRules::defaultFor($mode, 'target_score', $this->config));
        $minutes = (int)($settings['countdown_minutes'] ?? GameRules::defaultFor($mode, 'countdown_minutes', $this->config));
        $id = (int)$round['round_id'];

        if ($round['state'] === 'countdown') {
            $holder = null;
            foreach ($standings as $team) {
                if ($team['key'] === $round['countdown_team']) {
                    $holder = $team;
                }
            }
            if ($holder === null || $holder['score'] < $target) {
                $this->db->execute(
                    "UPDATE rounds SET state = 'running', countdown_team = NULL, countdown_name = NULL, countdown_ends_at = NULL WHERE round_id = :id",
                    ['id' => $id]
                );
                $this->news('The countdown is broken',
                    "{$round['countdown_name']} fell below the target score of " . number_format($target) . '. The race for the billions is open again.');
                return "Countdown cancelled: {$round['countdown_name']} fell below the target";
            }
            if ((int)$round['countdown_left'] <= 0) {
                $this->end($id, $holder, 'target');
                return "Round over: {$holder['name']} held the target score to the end of the countdown";
            }
            return null;
        }

        $leader = $standings[0] ?? null;
        if ($leader !== null && $leader['score'] >= $target && (int)$round['seconds_left'] > 0) {
            $this->db->execute(
                "UPDATE rounds SET state = 'countdown', countdown_team = :k, countdown_name = :n,
                        countdown_ends_at = now() + make_interval(mins => :m) WHERE round_id = :id",
                ['k' => $leader['key'], 'n' => $leader['name'], 'm' => $minutes, 'id' => $id]
            );
            $this->news("{$leader['name']} reached the target",
                "{$leader['name']} reached a score of " . number_format($leader['score']) . ', past the target of ' . number_format($target)
                . ". If they stay above it for $minutes minutes, they win the round.");
            return "Countdown started for {$leader['name']}";
        }
        return null;
    }

    /** End the round now (Admin -> Universe): the highest team score wins. */
    public function endNow(): array
    {
        $round = $this->db->fetchOne('SELECT round_id, state FROM rounds ORDER BY round_id DESC LIMIT 1');
        if (!$round) {
            return ['success' => false, 'error' => 'There is no round to end', 'code' => 'NO_ROUND'];
        }
        if ($round['state'] === 'ended') {
            return ['success' => false, 'error' => 'The round is already over', 'code' => 'ROUND_OVER'];
        }
        $ships = new Ship($this->db);
        foreach ($this->db->fetchAll('SELECT ship_id FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE') as $row) {
            $ships->calculateScore((int)$row['ship_id']);
        }
        $standings = $this->standings();
        $this->end((int)$round['round_id'], $standings[0] ?? null, 'admin');
        return ['success' => true, 'message' => 'The round is over' . ($standings ? ": {$standings[0]['name']} wins" : '; nobody was playing')];
    }

    /** Close the round, record the winner, write the Hall of Fame entry and the news. */
    private function end(int $roundId, ?array $winner, string $reason): void
    {
        $standings = array_map(fn($t) => ['name' => $t['name'], 'score' => $t['score'], 'members' => array_column($t['members'], 'name')],
            $this->standings(self::TOP));
        // The scheduler runs each task inside its own transaction; only open one when called from elsewhere.
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $round = $this->db->fetchOne('SELECT * FROM rounds WHERE round_id = :id FOR UPDATE', ['id' => $roundId]);
            if (!$round || $round['state'] === 'ended') {
                if ($own) {
                    $pdo->rollBack();
                }
                return;
            }
            $w = $winner ? ['name' => $winner['name'], 'score' => $winner['score'], 'members' => array_column($winner['members'], 'name'),
                'reason' => $reason] : ['name' => null, 'score' => 0, 'members' => [], 'reason' => $reason];
            $this->db->execute(
                "UPDATE rounds SET state = 'ended', ended_at = now(), countdown_ends_at = NULL, winner = CAST(:w AS JSONB) WHERE round_id = :id",
                ['w' => json_encode($w), 'id' => $roundId]
            );
            $mode = (string)$round['game_mode'];
            $label = GameRules::modes()[$mode]['label'] ?? $mode;
            $modifiers = json_decode((string)$round['modifiers'], true) ?: [];
            $this->db->execute(
                'INSERT INTO hall_of_fame (round_id, game_mode, mode_label, layout, modifiers, started_at, reason, winner_name, winner_score, winner_members, standings)
                 VALUES (:r, :m, :l, :layout, :mods, :s, :reason, :wn, :ws, CAST(:wm AS JSONB), CAST(:st AS JSONB))',
                ['r' => $roundId, 'm' => $mode, 'l' => $label, 'layout' => $round['layout'], 'mods' => UniverseModifiers::describe($modifiers) ?: null,
                 's' => $round['started_at'], 'reason' => $reason, 'wn' => $w['name'], 'ws' => $w['score'],
                 'wm' => json_encode($w['members']), 'st' => json_encode($standings)]
            );
            if ($winner) {
                $how = match ($reason) {
                    'target' => 'held the target score until the countdown ran out',
                    'admin' => 'led when the administrators closed the round',
                    default => 'had the highest score when time ran out',
                };
                $this->news("{$winner['name']} wins the round", "{$winner['name']} $how, with a score of " . number_format($winner['score'])
                    . ". The round of $label is over; the results are in the Hall of Fame.");
            } else {
                $this->news('The round is over', "The round of $label is over with no winner.");
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function news(string $headline, string $text): void
    {
        $this->db->execute("INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'round')",
            ['h' => mb_substr($headline, 0, 200), 't' => $text]);
    }

    /** Hall of Fame entries, newest first (or the one of a round). */
    public function hallOfFame(int $limit = 50, ?int $roundId = null): array
    {
        try {
            $rows = $this->db->fetchAll('SELECT * FROM hall_of_fame' . ($roundId !== null ? ' WHERE round_id = :r' : '')
                . ' ORDER BY ended_at DESC, id DESC LIMIT ' . max(1, min($limit, 200)), $roundId !== null ? ['r' => $roundId] : []);
        } catch (\Throwable) {
            return [];
        }
        return array_map(function ($r) {
            $layout = $r['layout'] !== null ? (UniverseGenerator::LAYOUTS[$r['layout']] ?? $r['layout']) : null;
            return [
                'round_id' => (int)$r['round_id'], 'mode' => $r['game_mode'], 'mode_label' => $r['mode_label'],
                'layout' => $r['layout'], 'layout_label' => $layout, 'modifiers' => $r['modifiers'],
                'started_at' => $r['started_at'], 'ended_at' => $r['ended_at'], 'reason' => $r['reason'],
                'winner' => $r['winner_name'] !== null ? ['name' => $r['winner_name'], 'score' => (int)$r['winner_score'],
                    'members' => json_decode((string)$r['winner_members'], true) ?: []] : null,
                'standings' => json_decode((string)$r['standings'], true) ?: [],
            ];
        }, $rows);
    }
}
