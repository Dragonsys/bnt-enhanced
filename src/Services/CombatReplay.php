<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Models\AttackLog;
use BNT\Models\Combat;

/**
 * Plays a stored fight again (issue #142). A fight that used chance in combat keeps its seed and the two ships and
 * settings it used with its attack log; this runs the same rolls again from them, with the same skill and ship type
 * multipliers, and returns what happened. It only reads: nothing in the game changes, and no component is damaged.
 */
final class CombatReplay
{
    public function __construct(private Combat $combat, private AttackLog $logs)
    {
    }

    /** Whether fights can be stored and played again (the database update add_combat_replay is applied). */
    public function available(): bool
    {
        return $this->logs->hasReplayColumns();
    }

    /** The newest fights that can be played again. */
    public function recent(int $limit = 50): array
    {
        return $this->logs->replayable($limit);
    }

    /** The attack log result a fight with this outcome is stored as (success, failure, destroyed or escaped). */
    public static function logResult(array $result): string
    {
        if (!empty($result['escaped'])) {
            return 'escaped';
        }
        if (!empty($result['defender_destroyed'])) {
            return 'destroyed';
        }
        return !empty($result['missed']) && (int)$result['defender_damage'] === 0 ? 'failure' : 'success';
    }

    /**
     * The fight of one attack log, played again.
     * @return array{log: array, result: array, outcome: string, matches: bool}|null null when the log has no stored replay
     */
    public function replay(int $logId): ?array
    {
        $row = $this->logs->replayOf($logId);
        if ($row === null) {
            return null;
        }
        $stored = $row['replay'];
        if (!isset($stored['attacker'], $stored['defender'], $stored['chance']) || !is_array($stored['chance'])) {
            return null;
        }
        $result = $this->combat->replay($stored['attacker'], $stored['defender'], (int)$row['seed'], $stored['chance']);
        $m = $stored['multipliers'] ?? [];
        $result = $this->combat->scaleResult($result, $stored['defender'], (float)($m['damage'] ?? 1.0), (float)($m['defense'] ?? 1.0), false);
        $outcome = self::logResult($result);
        $damage = $result['escaped'] ? 0 : (int)$result['defender_damage'];
        return ['log' => $row, 'result' => $result, 'outcome' => $outcome,
            'matches' => $outcome === $row['result'] && $damage === (int)$row['damage_dealt']];
    }
}
