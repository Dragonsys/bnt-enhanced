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
 * Defaults: the first tier of every line pays its Admin -> Settings -> Missions reward, the second pays
 * TIER_MULTIPLIERS[1] times it and the third TIER_MULTIPLIERS[2] times it, with the goals, names and texts in LINES.
 *
 * Admin -> Missions (issue #292) can change any line: switch it off, set the goal and the reward of each tier, and
 * change the name and the text players see. That is stored per line in mission_settings (database update
 * add_mission_settings); a line without a row plays on the defaults, and so does every line while the table is missing.
 * The game reads only effective(), so the player page, the API and claim() always agree. A claimed tier stays claimed
 * whatever the goals become, and progress is the running total, so lowering a goal lets players claim it at once.
 * The smallest trade that counts for the Trader mission is the setting missions.trader_min_value.
 */
final class MissionService
{
    /** Each tier pays this many times the line's reward setting, until the admin sets the rewards on Admin -> Missions. */
    public const TIER_MULTIPLIERS = [1, 3, 10];

    /** Longest name and text the admin can save, and the largest goal and reward. */
    public const NAME_MAX = 40;
    public const TEXT_MAX = 300;
    public const GOAL_MAX = 1_000_000_000_000;
    public const REWARD_MAX = 1_000_000_000_000;

    /**
     * Mission lines: key => name, text, counter key, unit, goals (one per tier), default reward and setting key.
     * The counters and units are fixed in code; everything else has these defaults and can be changed on Admin -> Missions.
     * {min} in a text stands for the smallest trade that counts (missions.trader_min_value).
     */
    public const LINES = [
        'trader' => ['name' => 'Trader', 'text' => 'Make trades at ports. A trade counts when it moves at least {min} credits.',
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

    /** Whether the database update add_mission_settings has been applied: until then every line plays on its defaults. */
    public function settingsAvailable(): bool
    {
        try {
            return $this->db->hasTable('mission_settings');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The smallest trade (in credits moved) that counts as a trade for the Trader mission. */
    public function traderMinimum(): int
    {
        return max(1, (int)($this->config['missions']['trader_min_value'] ?? PlayerCounters::MIN_TRADE_VALUE));
    }

    /**
     * What a line plays on while the admin has not changed it: on, the name and text from LINES, the goals from LINES and
     * the rewards from the setting times the tier multipliers.
     * @return array{enabled: bool, name: string, text: string, goals: list<int>, rewards: list<int>}
     */
    public function defaults(string $line): array
    {
        $def = self::LINES[$line];
        $base = max(0, (int)($this->config['missions'][self::rewardKey($line)] ?? $def['reward']));
        return [
            'enabled' => true,
            'name' => $def['name'],
            'text' => str_replace('{min}', number_format($this->traderMinimum()), $def['text']),
            'goals' => array_values($def['goals']),
            'rewards' => array_map(static fn(int $m): int => $base * $m, self::TIER_MULTIPLIERS),
        ];
    }

    /**
     * Every mission line as the game plays it now: the defaults, or the admin's saved row. The player page, the API and
     * claim() all read this, so they cannot disagree. Lines that are switched off are in it (enabled false).
     * @return array<string, array{key: string, enabled: bool, name: string, text: string, counter: string, unit: string,
     *   goals: list<int>, rewards: list<int>, custom: bool}>
     */
    public function effective(): array
    {
        $saved = $this->saved();
        $out = [];
        foreach (self::LINES as $key => $line) {
            $cfg = $this->defaults($key) + ['key' => $key, 'counter' => $line['counter'], 'unit' => $line['unit'], 'custom' => false];
            if (isset($saved[$key])) {
                $row = $saved[$key];
                $cfg['custom'] = true;
                $cfg['enabled'] = (bool)$row['enabled'];
                $cfg['name'] = ($row['name'] ?? '') !== '' ? (string)$row['name'] : $cfg['name'];
                $cfg['text'] = ($row['description'] ?? '') !== '' ? (string)$row['description'] : $cfg['text'];
                $cfg['goals'] = [(int)$row['goal_1'], (int)$row['goal_2'], (int)$row['goal_3']];
                $cfg['rewards'] = [(int)$row['reward_1'], (int)$row['reward_2'], (int)$row['reward_3']];
            }
            $out[$key] = $cfg;
        }
        return $out;
    }

    /** @return array<string, array> the saved rows by mission key, empty while the table is missing */
    private function saved(): array
    {
        if (!$this->settingsAvailable()) {
            return [];
        }
        try {
            $rows = $this->db->fetchAll('SELECT mission, enabled, name, description, goal_1, goal_2, goal_3, reward_1, reward_2, reward_3 FROM mission_settings');
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            if (isset(self::LINES[(string)$r['mission']])) {
                $out[(string)$r['mission']] = $r;
            }
        }
        return $out;
    }

    /** Credits a tier pays (tier 1 to 3) on a mission line: the admin's reward, or the default. */
    public function reward(string $line, int $tier): int
    {
        if (!isset(self::LINES[$line])) {
            return 0;
        }
        return $this->effective()[$line]['rewards'][$tier - 1] ?? 0;
    }

    /**
     * Every mission line that is switched on, with this ship's progress and tiers. A tier is 'claimed', 'open' (the one to
     * work on or claim) or 'locked' (an earlier tier is not claimed yet).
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
        foreach ($this->effective() as $key => $line) {
            if (!$line['enabled']) {
                continue;   // switched off by the admin: hidden from the page and the API
            }
            $value = $totals[$line['counter']] ?? 0;
            $have = $claimed[$key] ?? 0;
            $tiers = [];
            foreach ($line['goals'] as $i => $goal) {
                $tier = $i + 1;
                $state = $tier <= $have ? 'claimed' : ($tier === $have + 1 ? 'open' : 'locked');
                $tiers[] = ['tier' => $tier, 'goal' => $goal, 'reward' => $line['rewards'][$i], 'state' => $state,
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
        $cfg = $this->effective()[$line];
        if (!$cfg['enabled']) {
            return $this->fail('This mission is switched off on this server', 'MISSIONS_OFF');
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
            $goals = $cfg['goals'];
            $tier = (int)($this->db->fetchOne('SELECT COALESCE(MAX(tier), 0) AS t FROM mission_claims WHERE ship_id = :id AND mission = :m',
                ['id' => $shipId, 'm' => $line])['t'] ?? 0) + 1;
            if ($tier > count($goals)) {
                return $this->abort($own, $this->fail('You have claimed every tier of this mission', 'ALREADY_CLAIMED'));
            }
            $value = $this->counters->get($shipId, $cfg['counter']);
            if ($value < $goals[$tier - 1]) {
                return $this->abort($own, $this->fail('Not there yet: ' . number_format($value) . ' of ' . number_format($goals[$tier - 1])
                    . ' ' . $cfg['unit'], 'NOT_READY'));
            }
            $reward = $cfg['rewards'][$tier - 1];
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
        return ['success' => true, 'message' => $cfg['name'] . " mission, tier $tier: " . number_format($reward) . ' credits claimed',
            'data' => ['mission' => $line, 'tier' => $tier, 'reward' => $reward, 'next_tier' => $tier < count($goals) ? $tier + 1 : null]];
    }

    // ------------------------------------------------------------ Admin -> Missions

    /**
     * Save what the admin typed for one line: enabled, name, text, goals[3] and rewards[3]. A blank name or text means the
     * default. Nothing is saved unless every value is valid: goals are whole numbers above 0 and strictly increasing,
     * rewards whole numbers from 0, the name and text within NAME_MAX and TEXT_MAX. When the result is the same as the
     * defaults the saved row is removed, so an untouched line keeps following the Settings page rewards.
     * @return array{success: bool, error?: string, code?: string, message?: string, changes?: list<string>}
     */
    public function save(string $line, array $input): array
    {
        if (!isset(self::LINES[$line])) {
            return $this->fail('Unknown mission', 'NOT_FOUND');
        }
        if (!$this->settingsAvailable()) {
            return $this->fail('Missions cannot be changed yet: apply the database update add_mission_settings in Admin -> Database.', 'UPDATE_NEEDED');
        }
        $before = $this->effective()[$line];
        $def = $this->defaults($line);
        $label = $before['name'];
        $errors = [];

        $enabledInput = $input['enabled'] ?? '';
        $enabled = !is_array($enabledInput) && !in_array(strtolower(trim((string)$enabledInput)), ['', '0', 'false', 'off', 'no'], true);

        $name = $this->tidy($input['name'] ?? '');
        $text = $this->tidy($input['text'] ?? '');
        if ($name === null || $text === null) {
            $errors[] = "$label: the name and text may not contain control characters or invalid text.";
            $name = $name ?? '';
            $text = $text ?? '';
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            $errors[] = "$label: the name can be at most " . self::NAME_MAX . ' characters.';
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            $errors[] = "$label: the text can be at most " . self::TEXT_MAX . ' characters.';
        }

        $goals = [];
        $rewards = [];
        $goalsValid = true;
        $goalsIn = is_array($input['goals'] ?? null) ? array_values($input['goals']) : [];
        $rewardsIn = is_array($input['rewards'] ?? null) ? array_values($input['rewards']) : [];
        for ($i = 0; $i < 3; $i++) {
            $t = $i + 1;
            $g = $this->whole($goalsIn[$i] ?? null);
            if ($g === null || $g < 1 || $g > self::GOAL_MAX) {
                $errors[] = "$label: the goal for tier $t must be a whole number from 1 to " . number_format(self::GOAL_MAX) . '.';
                $goalsValid = false;
            }
            $goals[] = $g ?? 0;
            $r = $this->whole($rewardsIn[$i] ?? null);
            if ($r === null || $r < 0 || $r > self::REWARD_MAX) {
                $errors[] = "$label: the reward for tier $t must be a whole number from 0 to " . number_format(self::REWARD_MAX) . '.';
            }
            $rewards[] = $r ?? 0;
        }
        if ($goalsValid && !($goals[0] < $goals[1] && $goals[1] < $goals[2])) {
            $errors[] = "$label: each goal must be higher than the one before it.";
        }
        if ($errors) {
            return $this->fail('Nothing saved. ' . implode(' ', $errors), 'INVALID');
        }

        $changes = [];
        if ($enabled !== $before['enabled']) {
            $changes[] = 'enabled: ' . ($before['enabled'] ? 'on' : 'off') . ' -> ' . ($enabled ? 'on' : 'off');
        }
        $newName = $name === '' ? $def['name'] : $name;
        $newText = $text === '' ? $def['text'] : $text;
        if ($newName !== $before['name']) {
            $changes[] = 'name: ' . $before['name'] . ' -> ' . $newName;
        }
        if ($newText !== $before['text']) {
            $changes[] = 'text changed';
        }
        foreach ($goals as $i => $g) {
            if ($g !== $before['goals'][$i]) {
                $changes[] = 'goal ' . ($i + 1) . ': ' . $before['goals'][$i] . ' -> ' . $g;
            }
        }
        foreach ($rewards as $i => $r) {
            if ($r !== $before['rewards'][$i]) {
                $changes[] = 'reward ' . ($i + 1) . ': ' . $before['rewards'][$i] . ' -> ' . $r;
            }
        }
        if (!$changes) {
            return ['success' => true, 'message' => "$label: no changes", 'changes' => []];
        }

        if ($enabled && $newName === $def['name'] && $newText === $def['text'] && $goals === $def['goals'] && $rewards === $def['rewards']) {
            $this->db->execute('DELETE FROM mission_settings WHERE mission = :m', ['m' => $line]);
            return ['success' => true, 'message' => "$label is back to its defaults", 'changes' => $changes];
        }
        // Straight PDO: Database::query() would turn a name or text such as "1" or "true" into a boolean.
        $this->db->getConnection()->prepare(
            'INSERT INTO mission_settings (mission, enabled, name, description, goal_1, goal_2, goal_3, reward_1, reward_2, reward_3, updated_at)
             VALUES (:m, :e, :n, :d, :g1, :g2, :g3, :r1, :r2, :r3, now())
             ON CONFLICT (mission) DO UPDATE SET enabled = EXCLUDED.enabled, name = EXCLUDED.name, description = EXCLUDED.description,
               goal_1 = EXCLUDED.goal_1, goal_2 = EXCLUDED.goal_2, goal_3 = EXCLUDED.goal_3,
               reward_1 = EXCLUDED.reward_1, reward_2 = EXCLUDED.reward_2, reward_3 = EXCLUDED.reward_3, updated_at = now()'
        )->execute(['m' => $line, 'e' => $enabled ? 'true' : 'false', 'n' => $newName === $def['name'] ? null : $newName,
            'd' => $newText === $def['text'] ? null : $newText, 'g1' => $goals[0], 'g2' => $goals[1], 'g3' => $goals[2],
            'r1' => $rewards[0], 'r2' => $rewards[1], 'r3' => $rewards[2]]);
        return ['success' => true, 'message' => "$newName saved", 'changes' => $changes];
    }

    /**
     * Put a line back on its defaults: removes the saved row.
     * @return array{success: bool, error?: string, code?: string, message?: string, changes?: list<string>}
     */
    public function reset(string $line): array
    {
        if (!isset(self::LINES[$line])) {
            return $this->fail('Unknown mission', 'NOT_FOUND');
        }
        if (!$this->settingsAvailable()) {
            return $this->fail('Missions cannot be changed yet: apply the database update add_mission_settings in Admin -> Database.', 'UPDATE_NEEDED');
        }
        $before = $this->effective()[$line];
        if (!$before['custom']) {
            return ['success' => true, 'message' => $before['name'] . ' already plays on its defaults', 'changes' => []];
        }
        $this->db->execute('DELETE FROM mission_settings WHERE mission = :m', ['m' => $line]);
        return ['success' => true, 'message' => $before['name'] . ' is back to its defaults', 'changes' => ['reset to defaults']];
    }

    /** A typed name or text with runs of blanks made one space; null when it holds control characters or is not valid UTF-8. */
    private function tidy(mixed $value): ?string
    {
        if (is_array($value)) {
            return null;
        }
        $s = (string)$value;
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $s) === 1) {
            return null;
        }
        $s = preg_replace('/\s+/u', ' ', $s);
        return $s === null ? null : trim($s);
    }

    /** A whole number typed with or without thousands commas or blanks; null for anything else. */
    private function whole(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $s = str_replace([',', ' '], '', trim((string)$value));
        return preg_match('/^\d{1,15}$/', $s) === 1 ? (int)$s : null;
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
