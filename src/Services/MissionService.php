<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Goal missions with claimable rewards (GitHub issue #268): long-term goals that pay credits once, such as 50 trades or
 * 3 bases built. Each mission line has three tiers; only the first tier not yet claimed is open, the later ones unlock
 * as the earlier ones are claimed (50 trades, then 250, then 1,000).
 *
 * Progress is a running total from PlayerCounters, never reset when a tier is claimed, so a player who is already past
 * the next goal can claim it straight away. Missions belong to the round: a universe reset clears the totals and the
 * claims. NPC ships take no part (they are not counted and cannot claim). The reward is paid once: the claim row's
 * primary key (ship, mission, tier) refuses a second claim even when two requests race, and the ship row is locked for
 * the claim.
 *
 * Reward sizes are settings (Admin -> Settings -> Missions): the first tier of every line pays its setting, the second
 * pays TIER_MULTIPLIERS[1] times it and the third TIER_MULTIPLIERS[2] times it.
 */
final class MissionService
{
    /** Each tier pays this many times the line's reward setting. */
    public const TIER_MULTIPLIERS = [1, 3, 10];

    /**
     * Mission lines: key => name, text, counter key, unit, goals (one per tier), default reward and setting key.
     * Goals and counters are fixed in code; the reward amounts and the on/off switch are settings.
     */
    public const LINES = [
        'trader' => ['name' => 'Trader', 'text' => 'Make trades at ports. A trade counts when it moves at least 1,000 credits.',
            'counter' => PlayerCounters::TRADES, 'unit' => 'trades', 'goals' => [50, 250, 1000], 'reward' => 20_000],
        'merchant' => ['name' => 'Merchant', 'text' => 'Move cargo worth this many credits through the ports, buying and selling together.',
            'counter' => PlayerCounters::CREDITS_TRADED, 'unit' => 'credits traded', 'goals' => [1_000_000, 10_000_000, 100_000_000], 'reward' => 50_000],
        'explorer' => ['name' => 'Explorer', 'text' => 'Visit sectors you have not been in before this round. A sector counts once, and a sector only scanned from afar does not count.',
            'counter' => PlayerCounters::SECTORS_EXPLORED, 'unit' => 'sectors explored', 'goals' => [50, 200, 500], 'reward' => 25_000],
        'builder' => ['name' => 'Builder', 'text' => 'Finish bases on your planets.',
            'counter' => PlayerCounters::BASES_BUILT, 'unit' => 'bases built', 'goals' => [1, 3, 10], 'reward' => 250_000],
        'bounty_hunter' => ['name' => 'Bounty Hunter', 'text' => 'Destroy ships that have a bounty on them and collect it.',
            'counter' => PlayerCounters::BOUNTIES_COLLECTED, 'unit' => 'bounties collected', 'goals' => [1, 5, 20], 'reward' => 100_000],
        'warrior' => ['name' => 'Warrior', 'text' => 'Destroy other captains\' ships in combat.',
            'counter' => PlayerCounters::SHIPS_DESTROYED, 'unit' => 'ships destroyed', 'goals' => [1, 10, 50], 'reward' => 50_000],
    ];

    /** Config key (missions.<key>) holding the first-tier reward of a line. */
    public static function rewardKey(string $line): string
    {
        return 'reward_' . $line;
    }

    public function __construct(private Database $db, private array $config, private PlayerCounters $counters) {}

    /** The admin's on/off switch (Admin -> Settings -> Missions). */
    public function enabled(): bool
    {
        return (bool)($this->config['missions']['enabled'] ?? true);
    }

    /** Whether the database update add_missions has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('player_counters') && $this->db->hasTable('mission_claims');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Credits a tier pays (tier 1 to 3) on a mission line, from the setting. */
    public function reward(string $line, int $tier): int
    {
        $base = (int)($this->config['missions'][self::rewardKey($line)] ?? self::LINES[$line]['reward'] ?? 0);
        return max(0, $base) * (self::TIER_MULTIPLIERS[$tier - 1] ?? 0);
    }

    /**
     * Every mission line with this ship's progress and tiers. A tier is 'claimed', 'open' (the one to work on or claim)
     * or 'locked' (an earlier tier is not claimed yet).
     * @return list<array{key: string, name: string, text: string, unit: string, value: int, tier: ?int, done: bool,
     *   tiers: list<array{tier: int, goal: int, reward: int, state: string, progress: int, claimable: bool}>}>
     */
    public function forShip(int $shipId): array
    {
        $totals = $this->counters->all($shipId);
        $claimed = [];
        if ($this->available()) {
            foreach ($this->db->fetchAll('SELECT mission, MAX(tier) AS tier FROM mission_claims WHERE ship_id = :id GROUP BY mission', ['id' => $shipId]) as $r) {
                $claimed[(string)$r['mission']] = (int)$r['tier'];
            }
        }
        $out = [];
        foreach (self::LINES as $key => $line) {
            $value = $totals[$line['counter']] ?? 0;
            $have = $claimed[$key] ?? 0;
            $tiers = [];
            foreach ($line['goals'] as $i => $goal) {
                $tier = $i + 1;
                $state = $tier <= $have ? 'claimed' : ($tier === $have + 1 ? 'open' : 'locked');
                $tiers[] = ['tier' => $tier, 'goal' => $goal, 'reward' => $this->reward($key, $tier), 'state' => $state,
                    'progress' => min($value, $goal), 'claimable' => $state === 'open' && $value >= $goal];
            }
            $out[] = ['key' => $key, 'name' => $line['name'], 'text' => $line['text'], 'unit' => $line['unit'], 'value' => $value,
                'tier' => $have < count($line['goals']) ? $have + 1 : null, 'done' => $have >= count($line['goals']), 'tiers' => $tiers];
        }
        return $out;
    }

    /** How many tiers on the page can be claimed now (for a hint in menus or the API). */
    public function claimableCount(int $shipId): int
    {
        $n = 0;
        foreach ($this->forShip($shipId) as $line) {
            foreach ($line['tiers'] as $t) {
                $n += $t['claimable'] ? 1 : 0;
            }
        }
        return $n;
    }

    /**
     * Claim the open tier of one mission line: the reward is paid once.
     * @return array{success: bool, error?: string, code?: string, message?: string, data?: array}
     */
    public function claim(int $shipId, string $line): array
    {
        if (!isset(self::LINES[$line])) {
            return $this->fail('Unknown mission', 'NOT_FOUND');
        }
        if (!$this->enabled()) {
            return $this->fail('Missions are switched off on this server', 'MISSIONS_OFF');
        }
        if (!$this->available()) {
            return $this->fail('Missions need a database update (add_missions); ask the server admin to apply it', 'UPDATE_NEEDED');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ship = $this->db->fetchOne('SELECT ship_id, is_npc FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                return $this->abort($own, $this->fail('Ship not found', 'NOT_FOUND'));
            }
            if ($ship['is_npc']) {
                return $this->abort($own, $this->fail('NPC ships take no part in missions', 'FORBIDDEN'));
            }
            $goals = self::LINES[$line]['goals'];
            $tier = (int)($this->db->fetchOne('SELECT COALESCE(MAX(tier), 0) AS t FROM mission_claims WHERE ship_id = :id AND mission = :m',
                ['id' => $shipId, 'm' => $line])['t'] ?? 0) + 1;
            if ($tier > count($goals)) {
                return $this->abort($own, $this->fail('You have claimed every tier of this mission', 'ALREADY_CLAIMED'));
            }
            $value = $this->counters->get($shipId, self::LINES[$line]['counter']);
            if ($value < $goals[$tier - 1]) {
                return $this->abort($own, $this->fail('Not there yet: ' . number_format($value) . ' of ' . number_format($goals[$tier - 1])
                    . ' ' . self::LINES[$line]['unit'], 'NOT_READY'));
            }
            $reward = $this->reward($line, $tier);
            $inserted = $this->db->execute(
                'INSERT INTO mission_claims (ship_id, mission, tier, reward) VALUES (:id, :m, :t, :r) ON CONFLICT (ship_id, mission, tier) DO NOTHING',
                ['id' => $shipId, 'm' => $line, 't' => $tier, 'r' => $reward]
            );
            if (!$inserted) {
                return $this->abort($own, $this->fail('This tier has already been claimed', 'ALREADY_CLAIMED'));
            }
            if ($reward > 0) {
                $this->db->execute('UPDATE ships SET credits = credits + :r WHERE ship_id = :id', ['r' => $reward, 'id' => $shipId]);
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
        $name = self::LINES[$line]['name'];
        return ['success' => true, 'message' => "$name mission, tier $tier: " . number_format($reward) . ' credits claimed',
            'data' => ['mission' => $line, 'tier' => $tier, 'reward' => $reward, 'next_tier' => $tier < count($goals) ? $tier + 1 : null]];
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }

    /** Roll back a claim this call started, and pass the refusal on. */
    private function abort(bool $own, array $result): array
    {
        if ($own && $this->db->getConnection()->inTransaction()) {
            $this->db->getConnection()->rollBack();
        }
        return $result;
    }
}
