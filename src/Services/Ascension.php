<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Upgrade;

/**
 * Cold War: Ascension: the upgrade race. A ship's upgrade level is the sum of its ten component levels (hull, engines,
 * power, computer, sensors, beams, torpedo launchers, shields, armor and cloak; Upgrade::calculateShipLevel), and a
 * team's is the sum of its members' ships (a captain without a team competes alone; NPCs and destroyed ships never
 * count). The first team to `ascension_target` wins (WinConditions); when time runs out, the team with the most levels.
 *
 * Every round check announces a team passing 25, 50, 75 or 90% of the target in the news (once each, the highest
 * passed), so rivals know who to strike once the ceasefire ends: a captain who is destroyed starts over in a new ship.
 */
class Ascension
{
    /** The share of the target announced in the news. */
    public const MILESTONES = [25, 50, 75, 90];

    public function __construct(private Database $db) {}

    /**
     * Each team's upgrade levels, most first (ties keep the standings' order, best score first).
     * @param list<array{key: string, name: string, members: list<array{ship_id: int}>}> $standings WinConditions::standings()
     * @return list<array{key: string, team_id: ?int, name: string, score: int, members: list<array>, levels: int, ship_levels: array<int, int>}>
     *         the standings entry with its levels, and each member's (ship ID => levels)
     */
    public function teams(array $standings): array
    {
        $ids = array_merge(...array_map(fn($t) => array_column($t['members'], 'ship_id'), $standings ?: [['members' => []]]));
        $levels = [];
        if ($ids) {
            $cols = implode(', ', array_keys(Upgrade::getComponents()));
            foreach ($this->db->fetchAll("SELECT ship_id, $cols FROM ships WHERE ship_id IN (" . implode(',', array_map('intval', $ids)) . ')') as $row) {
                $levels[(int)$row['ship_id']] = Upgrade::calculateShipLevel($row);
            }
        }
        $teams = [];
        foreach ($standings as $i => $t) {
            $members = [];
            foreach ($t['members'] as $m) {
                $members[(int)$m['ship_id']] = $levels[(int)$m['ship_id']] ?? 0;
            }
            $teams[] = $t + ['levels' => array_sum($members), 'ship_levels' => $members, 'order' => $i];
        }
        usort($teams, fn($a, $b) => [$b['levels'], $a['order']] <=> [$a['levels'], $b['order']]);
        return array_map(function ($t) {
            unset($t['order']);
            return $t;
        }, $teams);
    }

    /**
     * Announce the milestones newly passed (one news item per team per check, the highest passed).
     * @return list<array{name: string, milestone: int}> what was announced
     */
    public function announce(int $roundId, array $teams, int $target): array
    {
        if ($target <= 0) {
            return [];
        }
        $row = $this->db->fetchOne('SELECT ascension_announced FROM rounds WHERE round_id = :r', ['r' => $roundId]);
        $done = json_decode((string)($row['ascension_announced'] ?? ''), true) ?: [];
        $out = [];
        foreach ($teams as $t) {
            $percent = intdiv($t['levels'] * 100, $target);
            $passed = array_filter(self::MILESTONES, fn($m) => $m > (int)($done[$t['key']] ?? 0) && $percent >= $m && $percent < 100);
            if (!$passed) {
                continue;
            }
            $m = max($passed);
            $done[$t['key']] = $m;
            $this->db->execute("INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'round')", [
                'h' => mb_substr("{$t['name']} is $m% of the way to Ascension", 0, 200),
                't' => "The ships of {$t['name']} have reached " . number_format($t['levels']) . ' upgrade levels of the ' . number_format($target) . ' that win the round.',
            ]);
            $out[] = ['name' => $t['name'], 'milestone' => $m];
        }
        if ($out) {
            $this->db->execute('UPDATE rounds SET ascension_announced = CAST(:a AS JSONB) WHERE round_id = :r',
                ['a' => json_encode($done), 'r' => $roundId]);
        }
        return $out;
    }
}
