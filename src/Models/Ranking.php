<?php
declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;
use BNT\Services\DamageRanking;

class Ranking
{
    public function __construct(private Database $db) {}

    /**
     * Get player rankings with optional sorting. A destroyed ship stays on the list with the score it had when it was
     * destroyed (the score is frozen while the ship is destroyed); only destroyed NPCs are left out, because they are
     * stood down or waiting to respawn rather than lost.
     *
     * @param string $sortBy Sort column (score, damage, turns, login, good, bad, alliance, efficiency)
     * @param int $limit Maximum number of results
     * @param ?DamageRanking $damage when it is shown, every row also carries the round's damage totals and `damage_score`,
     *        and 'damage' sorts by that score; without it (switched off, or the database update is not applied) 'damage' falls back to the score
     * @return array List of ranked players
     */
    public function getRankings(string $sortBy = 'score', int $limit = 100, bool $includeNpcs = false, ?DamageRanking $damage = null): array
    {
        $damage = $damage !== null && $damage->enabled() ? $damage : null;
        $orderBy = match($sortBy) {
            'damage' => $damage !== null ? 'damage_score DESC, s.score DESC, s.character_name ASC' : 's.score DESC, s.character_name ASC',
            'turns' => 's.turns_used DESC, s.character_name ASC',
            'login' => 's.last_login DESC, s.character_name ASC',
            'good', 'alignment' => 's.alignment DESC, s.character_name ASC',
            'bad' => 's.alignment ASC, s.character_name ASC',
            'alliance' => 't.team_name DESC, s.character_name ASC',
            'efficiency' => 'efficiency DESC, s.character_name ASC',
            default => 's.score DESC, s.character_name ASC'
        };

        $npcFilter = $includeNpcs ? '' : 'AND s.is_npc = FALSE';
        $damageColumns = $damage !== null ? $damage->selectSql('s') : '';

        $query = "
            SELECT
                s.ship_id,
                s.character_name,
                s.score,
                s.turns_used,
                s.last_login,
                EXTRACT(EPOCH FROM s.last_login) as last_login_timestamp,
                s.alignment as rating,
                s.alignment,
                s.wanted_until,
                s.is_npc,
                s.ship_destroyed,
                s.protection_state,
                s.respawn_shield_until,
                t.team_name{$damageColumns},
                CASE
                    WHEN s.turns_used < 150 THEN 0
                    ELSE ROUND(s.score::numeric / NULLIF(s.turns_used, 0))
                END as efficiency,
                CASE
                    WHEN EXTRACT(EPOCH FROM (NOW() - s.last_login)) <= 300 THEN true
                    ELSE false
                END as is_online
            FROM ships s
            LEFT JOIN teams t ON s.team = t.id
            WHERE (s.ship_destroyed = FALSE OR s.is_npc = FALSE)
            {$npcFilter}
            ORDER BY {$orderBy}
            LIMIT " . (int)$limit;

        return $this->db->fetchAll($query);
    }

    /**
     * Get total count of ranked players, destroyed ships included
     *
     * @return int Total number of ranked players
     */
    public function getPlayerCount(bool $includeNpcs = false): int
    {
        $result = $this->db->fetchOne(
            'SELECT COUNT(*) as count FROM ships WHERE (ship_destroyed = FALSE OR is_npc = FALSE)' . ($includeNpcs ? '' : ' AND is_npc = FALSE')
        );

        return (int)($result['count'] ?? 0);
    }

    /**
     * Get a player's current rank by score
     *
     * @param int $playerId Player's ship ID
     * @return int|null The player's rank (1-based) or null if not found
     */
    public function getPlayerRank(int $playerId, bool $includeNpcs = false): ?int
    {
        $npc = $includeNpcs ? '' : 'AND is_npc = FALSE';
        $query = "
            SELECT rank FROM (
                SELECT
                    ship_id,
                    ROW_NUMBER() OVER (ORDER BY score DESC, character_name ASC) as rank
                FROM ships
                WHERE (ship_destroyed = FALSE OR is_npc = FALSE) $npc
            ) ranked
            WHERE ship_id = :player_id
        ";

        $result = $this->db->fetchOne($query, ['player_id' => $playerId]);

        return $result ? (int)$result['rank'] : null;
    }

    /**
     * Get top players by team. A destroyed member still counts, with the score the ship had when it was destroyed.
     *
     * @param int $limit Maximum number of teams to return
     * @return array List of top teams with total score
     */
    public function getTeamRankings(int $limit = 20): array
    {
        $query = "
            SELECT
                t.id as team_id,
                t.team_name,
                COUNT(s.ship_id) as member_count,
                SUM(s.score) as total_score,
                AVG(s.score)::integer as avg_score,
                MAX(s.score) as top_player_score
            FROM teams t
            INNER JOIN ships s ON t.id = s.team
            GROUP BY t.id, t.team_name
            HAVING COUNT(s.ship_id) > 0
            ORDER BY total_score DESC
            LIMIT " . (int)$limit;

        return $this->db->fetchAll($query);
    }

    /**
     * Calculate and format the rating value (good/evil alignment)
     * Square root of absolute value, negative if rating is negative
     *
     * @param float $rating Raw rating value
     * @return int Formatted rating
     */
    public static function formatRating(float $rating): int
    {
        $formattedRating = (int)round(sqrt(abs($rating)));

        return $rating < 0 ? -$formattedRating : $formattedRating;
    }

    /**
     * Faction leaderboard: NPC strength per faction (kept separate from the player top 100).
     */
    public function getFactionLeaderboard(): array
    {
        return $this->db->fetchAll(
            "SELECT p.faction,
                    COUNT(*) AS members,
                    COUNT(*) FILTER (WHERE s.ship_destroyed = FALSE) AS alive,
                    COALESCE(SUM(s.score), 0) AS total_score,
                    COALESCE(MAX(s.score), 0) AS top_score,
                    COALESCE(SUM(s.credits), 0) AS total_credits
             FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
             WHERE (p.state ->> 'retired') IS NULL
             GROUP BY p.faction ORDER BY total_score DESC"
        );
    }
}
