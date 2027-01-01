<?php
declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;
use BNT\Core\TableSort;
use BNT\Services\AlignmentRules;

class AttackLog
{
    /**
     * The columns of the Attacks Made and Attacks Received pages that can be sorted (issue #283): key => SQL. The results
     * sort by the wording the page shows, which differs a little between the two pages.
     *
     * @return array<string, string>
     */
    public static function sortColumns(string $side): array
    {
        $made = $side === 'made';
        $other = $made ? 'defender_name' : 'attacker_name';
        return [
            ($made ? 'target' : 'attacker') => "lower($other)",
            'type' => 'attack_type',
            'result' => $made
                ? "CASE result WHEN 'success' THEN 'Success' WHEN 'failure' THEN 'Failed' ELSE initcap(result) END"
                : "CASE result WHEN 'success' THEN 'Hit' WHEN 'failure' THEN 'Defended' ELSE initcap(result) END",
            'damage' => 'damage_dealt',
            'sector' => 'sector',
            'time' => 'timestamp',
        ];
    }

    public function __construct(private Database $db, private ?AlignmentRules $rules = null) {}

    private function tierOf(?int $shipId): ?string
    {
        if ($this->rules === null || !$shipId || !$this->rules->config('enabled', true)) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT alignment FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        return $row ? $this->rules->label((int)$row['alignment']) : null;
    }

    /**
     * Log an attack event
     *
     * @param int $attackerId Attacker's ship ID
     * @param string $attackerName Attacker's character name
     * @param int|null $defenderId Defender's ship/planet ID (null for defenses)
     * @param string|null $defenderName Defender's name
     * @param string $attackType Type of attack (ship, planet, defense)
     * @param string $result Result of attack (success, failure, destroyed, escaped)
     * @param int $damageDealttotal Damage dealt in the attack
     * @param int $sector Sector where attack occurred
     * @param int|null $seed Seed of a fight that used chance in combat (issue #142), with $replay what a replay needs
     * @param array|null $replay The two ships and the settings as the fight used them
     * @return int Log ID
     */
    public function logAttack(
        int $attackerId,
        string $attackerName,
        ?int $defenderId,
        ?string $defenderName,
        string $attackType,
        string $result,
        int $damageDealt = 0,
        int $sector = 0,
        ?int $seed = null,
        ?array $replay = null
    ): int {
        // The replay columns come with the database update add_combat_replay; before it a fight is logged without them.
        $withReplay = $seed !== null && $replay !== null && $this->hasReplayColumns();
        $this->db->execute(
            'INSERT INTO attack_logs
            (attacker_id, attacker_name, defender_id, defender_name, attack_type, result, damage_dealt, sector, attacker_tier, defender_tier'
            . ($withReplay ? ', seed, replay' : '') . ')
            VALUES (:attacker_id, :attacker_name, :defender_id, :defender_name, :attack_type, :result, :damage, :sector, :atier, :dtier'
            . ($withReplay ? ', :seed, :replay' : '') . ')',
            ($withReplay ? ['seed' => $seed, 'replay' => json_encode($replay, JSON_THROW_ON_ERROR)] : []) + [
                'attacker_id' => $attackerId,
                'attacker_name' => $attackerName,
                'defender_id' => $defenderId,
                'defender_name' => $defenderName,
                'attack_type' => $attackType,
                'result' => $result,
                'damage' => $damageDealt,
                'sector' => $sector,
                'atier' => $this->tierOf($attackerId),
                'dtier' => $this->tierOf($defenderId),
            ]
        );

        return (int)$this->db->lastInsertId();
    }

    /** Whether the database update add_combat_replay (the columns seed and replay) is applied. */
    public function hasReplayColumns(): bool
    {
        return $this->db->hasColumn('attack_logs', 'replay') && $this->db->hasColumn('attack_logs', 'seed');
    }

    /** One logged fight with its stored replay, decoded; null when there is none (a fixed fight, or no such log). */
    public function replayOf(int $logId): ?array
    {
        if (!$this->hasReplayColumns()) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT log_id, attacker_id, attacker_name, defender_id, defender_name, result, damage_dealt, sector, timestamp, seed, replay
            FROM attack_logs WHERE log_id = :id AND replay IS NOT NULL', ['id' => $logId]);
        if ($row === null) {
            return null;
        }
        $row['replay'] = json_decode((string)$row['replay'], true) ?: null;
        return $row['replay'] === null ? null : $row;
    }

    /** The newest fights that can be replayed, for the admin's list. */
    public function replayable(int $limit = 50): array
    {
        if (!$this->hasReplayColumns()) {
            return [];
        }
        return $this->db->fetchAll('SELECT log_id, attacker_name, defender_name, result, damage_dealt, sector, timestamp, seed
            FROM attack_logs WHERE replay IS NOT NULL ORDER BY log_id DESC LIMIT ' . max(1, min(500, $limit)));
    }

    /**
     * Get attacks made by a player
     *
     * @param int $playerId Player's ship ID
     * @param int $limit Maximum results
     * @param int $offset Offset for pagination
     * @return array List of attack logs
     */
    public function getAttacksMadeBy(int $playerId, int $limit = 50, int $offset = 0, ?TableSort $sort = null): array
    {
        // PDO requires LIMIT/OFFSET to be integers, so we cast them in the query
        $sql = 'SELECT * FROM attack_logs
            WHERE attacker_id = :player_id
            ' . ($sort?->orderBy() ?? 'ORDER BY timestamp DESC') . '
            LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        
        return $this->db->fetchAll($sql, ['player_id' => $playerId]);
    }

    /**
     * Get attacks received by a player
     *
     * @param int $playerId Player's ship ID
     * @param int $limit Maximum results
     * @param int $offset Offset for pagination
     * @return array List of attack logs
     */
    public function getAttacksReceivedBy(int $playerId, int $limit = 50, int $offset = 0, ?TableSort $sort = null): array
    {
        // PDO requires LIMIT/OFFSET to be integers, so we cast them in the query
        $sql = 'SELECT * FROM attack_logs
            WHERE defender_id = :player_id
            ' . ($sort?->orderBy() ?? 'ORDER BY timestamp DESC') . '
            LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset;
        
        return $this->db->fetchAll($sql, ['player_id' => $playerId]);
    }

    /**
     * Get recent attacks (both made and received) for a player
     *
     * @param int $playerId Player's ship ID
     * @param int $limit Maximum results
     * @return array List of attack logs
     */
    public function getRecentActivity(int $playerId, int $limit = 20): array
    {
        // PDO requires LIMIT to be an integer, so we cast it in the query
        $sql = 'SELECT * FROM attack_logs
            WHERE attacker_id = :player_id OR defender_id = :player_id
            ORDER BY timestamp DESC
            LIMIT ' . (int)$limit;
        
        return $this->db->fetchAll($sql, ['player_id' => $playerId]);
    }

    /**
     * Get attack statistics for a player
     *
     * @param int $playerId Player's ship ID
     * @return array Attack statistics
     */
    public function getStatistics(int $playerId): array
    {
        // Attacks made
        $attacksMade = $this->db->fetchOne(
            'SELECT
                COUNT(*) as total,
                SUM(CASE WHEN result IN (\'success\', \'destroyed\') THEN 1 ELSE 0 END) as successful,
                SUM(damage_dealt) as total_damage
            FROM attack_logs
            WHERE attacker_id = :player_id',
            ['player_id' => $playerId]
        ) ?? [];

        // Attacks received
        $attacksReceived = $this->db->fetchOne(
            'SELECT
                COUNT(*) as total,
                SUM(CASE WHEN result = \'destroyed\' THEN 1 ELSE 0 END) as times_destroyed,
                SUM(damage_dealt) as total_damage_received
            FROM attack_logs
            WHERE defender_id = :player_id',
            ['player_id' => $playerId]
        ) ?? [];

        return [
            'attacks_made' => (int)($attacksMade['total'] ?? 0),
            'successful_attacks' => (int)($attacksMade['successful'] ?? 0),
            'total_damage_dealt' => (int)($attacksMade['total_damage'] ?? 0),
            'attacks_received' => (int)($attacksReceived['total'] ?? 0),
            'times_destroyed' => (int)($attacksReceived['times_destroyed'] ?? 0),
            'total_damage_received' => (int)($attacksReceived['total_damage_received'] ?? 0)
        ];
    }

    /**
     * Delete old attack logs (cleanup)
     *
     * @param int $daysOld Delete logs older than this many days
     * @return int Number of logs deleted
     */
    public function deleteOldLogs(int $daysOld = 30): int
    {
        $result = $this->db->execute(
            'DELETE FROM attack_logs WHERE timestamp < NOW() - INTERVAL \':days days\'',
            ['days' => $daysOld]
        );

        return $result;
    }

    /**
     * Count total logs for a player
     *
     * @param int $playerId Player's ship ID
     * @param string $type Type of logs (made, received, all)
     * @return int Total count
     */
    public function getLogCount(int $playerId, string $type = 'all'): int
    {
        $query = match($type) {
            'made' => 'SELECT COUNT(*) as count FROM attack_logs WHERE attacker_id = :player_id',
            'received' => 'SELECT COUNT(*) as count FROM attack_logs WHERE defender_id = :player_id',
            default => 'SELECT COUNT(*) as count FROM attack_logs WHERE attacker_id = :player_id OR defender_id = :player_id'
        };

        $result = $this->db->fetchOne($query, ['player_id' => $playerId]);
        return (int)($result['count'] ?? 0);
    }
}
