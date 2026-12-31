<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Achievement badges on the player profile (GitHub issue #267). A badge is something a captain keeps for good and shows off:
 * it pays no credits, no skill points and nothing else, so there is nothing to farm.
 *
 * Two kinds. The tiered badges ride on the milestones (MilestoneService): when the milestone scan records a level for a
 * captain, the matching tier of the badge is saved with it, and the first use after the database update turns the levels
 * that were already reached into badges (backfill(), run by the profile, the API or any award, and by the milestone task). The one-time badges are saved at the moment the thing happens: the
 * 100th visited sector, the first bounty collected, a Xenobe raid survived, a lottery win, a founded team.
 *
 *   trader (credits traded), commander (score), colonist (planets), warrior (ships destroyed), veteran (turns used): tiers
 *     follow the milestone levels, so the admin's `milestones.levels.<kind>` settings change them. Tier 1 to 4 are shown as a
 *     Bronze, Silver, Gold and Platinum ring; a kind with fewer levels simply stops at a lower ring.
 *   explorer, bounty_hunter, raid_survivor, lottery_winner, team_founder: earned once.
 *
 * NPC ships never earn one. Badges belong to the ship row: a destroyed ship keeps its own, and a captain who starts over
 * after losing the ship (issue #328) begins on a new row with none. A universe reset leaves them alone.
 *
 * The table comes with the database update add_player_badges. Until it is applied every call here does nothing and every
 * read finds nothing, so the game plays on. The switch `badges.enabled` only hides the badge case and the API field; badges
 * keep being earned while it is off.
 */
final class BadgeService
{
    /** Tiered badge => the milestone kind it follows. */
    public const TIERED = [
        'trader' => 'trade_volume',
        'commander' => 'score',
        'colonist' => 'planets',
        'warrior' => 'kills',
        'veteran' => 'turns_used',
    ];

    /** Badges earned once, in the order the badge case shows them (after the tiered ones). */
    public const ONE_TIME = ['explorer', 'bounty_hunter', 'raid_survivor', 'lottery_winner', 'team_founder'];

    /** The ring a tier gets, lowest first. A tier past the last name keeps the last one. */
    public const TIER_NAMES = ['Bronze', 'Silver', 'Gold', 'Platinum'];

    /** Different sectors a captain must have visited for the Explorer badge. */
    public const EXPLORER_SECTORS = 100;

    /** npc_settings key that remembers the backfill has run. */
    public const BACKFILL_KEY = 'badges_backfill';

    /** Badge => [name, what it is for]. The text for a tiered badge says what the tiers count. */
    private const TEXT = [
        'trader' => ['Trader', 'Move cargo through the ports of the galaxy.'],
        'commander' => ['Commander', 'Build up your score.'],
        'colonist' => ['Colonist', 'Own planets.'],
        'warrior' => ['Warrior', 'Destroy other ships in combat.'],
        'veteran' => ['Veteran', 'Spend turns flying the space lanes.'],
        'explorer' => ['Explorer', 'Visit ' . self::EXPLORER_SECTORS . ' different sectors.'],
        'bounty_hunter' => ['Bounty Hunter', 'Collect a bounty by destroying a ship that carried one.'],
        'raid_survivor' => ['Raid Survivor', 'Survive an attack on your ship by Xenobe raiders.'],
        'lottery_winner' => ['Lottery Winner', 'Win a draw of the galaxy lottery.'],
        'team_founder' => ['Team Founder', 'Found a team.'],
    ];

    private ?MilestoneService $milestones = null;

    public function __construct(private Database $db, private array $config) {}

    // ------------------------------------------------------------------ switches

    /** Whether badges are shown (profile, API). Earning goes on either way. */
    public function enabled(): bool
    {
        return (bool)($this->config['badges']['enabled'] ?? true);
    }

    /** Whether the database update that adds the table has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('player_badges');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Shown now: switched on and installed. */
    public function visible(): bool
    {
        return $this->enabled() && $this->available();
    }

    private function milestones(): MilestoneService
    {
        return $this->milestones ??= new MilestoneService($this->db, $this->config);
    }

    // ------------------------------------------------------------------ catalogue

    /** @return list<string> every badge key, tiered ones first */
    public static function keys(): array
    {
        return array_merge(array_keys(self::TIERED), self::ONE_TIME);
    }

    public static function isBadge(string $key): bool
    {
        return isset(self::TEXT[$key]);
    }

    public static function name(string $key): string
    {
        return self::TEXT[$key][0] ?? $key;
    }

    public static function description(string $key): string
    {
        return self::TEXT[$key][1] ?? '';
    }

    /** "Silver" for tier 2; a tier past the last ring keeps the last name. Empty for tier 0. */
    public static function tierName(int $tier): string
    {
        return $tier < 1 ? '' : self::TIER_NAMES[min($tier, count(self::TIER_NAMES)) - 1];
    }

    /** @return list<int> the levels a tiered badge goes by (its milestone kind's levels; empty when the kind is switched off) */
    public function levels(string $badge): array
    {
        $kind = self::TIERED[$badge] ?? null;
        return $kind === null ? [] : $this->milestones()->levels($kind);
    }

    /** What a tier asks for, in the words of the milestone list ("10,000 turns"). */
    public function requirement(string $badge, int $tier): ?string
    {
        $kind = self::TIERED[$badge] ?? null;
        $levels = $this->levels($badge);
        if ($kind === null || !isset($levels[$tier - 1])) {
            return null;
        }
        return $this->milestones()->label($kind, $levels[$tier - 1]);
    }

    /**
     * The picture of a badge as a link with its version, or null while the file is missing (the page then draws a plain
     * circle with the badge's initial). The pictures are public/assets/art/badges/<key>.webp.
     */
    public static function imageUrl(string $key, ?string $publicDir = null): ?string
    {
        if (!self::isBadge($key)) {
            return null;
        }
        $path = '/assets/art/badges/' . $key . '.webp';
        $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . $path);
        return $time ? $path . '?v=' . $time : null;
    }

    // ------------------------------------------------------------------ awarding

    /**
     * Give a ship a badge (a tier of it). Does nothing for an NPC, for a ship that does not exist, for a badge it has
     * already or while the table is missing. $at is when it was earned (default now). True when a new row was saved.
     */
    public function award(int $shipId, string $badge, int $tier = 1, ?string $at = null): bool
    {
        if ($shipId <= 0 || $tier < 1 || !self::isBadge($badge) || !$this->available()) {
            return false;
        }
        $this->ensureBackfilled();
        return $this->db->execute(
            'INSERT INTO player_badges (ship_id, badge, tier, earned_at)
             SELECT ship_id, :b, :t, COALESCE(CAST(:at AS TIMESTAMPTZ), now()) FROM ships WHERE ship_id = :id AND is_npc = FALSE
             ON CONFLICT (ship_id, badge, tier) DO NOTHING',
            ['b' => $badge, 't' => $tier, 'at' => $at, 'id' => $shipId]
        );
    }

    /**
     * The milestone scan recorded $level of $kind for a ship: save the matching tier. $levels are the kind's levels, so the
     * tier is how many of them the level has reached. Kinds with no badge (the team ones) do nothing.
     */
    public function awardMilestone(int $shipId, string $kind, int $level, array $levels, ?string $at = null): bool
    {
        $badge = array_search($kind, self::TIERED, true);
        if ($badge === false) {
            return false;
        }
        $tier = count(array_filter($levels, fn($l) => $l <= $level));
        return $tier >= 1 && $this->award($shipId, (string)$badge, $tier, $at);
    }

    // ------------------------------------------------------------------ reading

    /**
     * Every badge a ship has earned: the highest tier of each, with when that tier was earned.
     * @return array<string, array{tier: int, earned_at: string}> badge => highest tier and its date (ISO 8601)
     */
    public function earned(int $shipId): array
    {
        if (!$this->available()) {
            return [];
        }
        $this->ensureBackfilled();
        $out = [];
        foreach ($this->db->fetchAll('SELECT badge, tier, earned_at FROM player_badges WHERE ship_id = :id ORDER BY tier', ['id' => $shipId]) as $r) {
            if (self::isBadge((string)$r['badge'])) {
                $out[(string)$r['badge']] = ['tier' => (int)$r['tier'], 'earned_at' => (new \DateTimeImmutable((string)$r['earned_at']))->format('c')];   // ascending tier: the last row wins
            }
        }
        return $out;
    }

    /**
     * The badge case of a ship, every badge in catalogue order, for the profile page and the API.
     * `tier` is 0 for a badge not earned yet; `max_tier` is 1 for a one-time badge and the number of levels for a tiered one;
     * `goal` says what the next tier (or the badge itself) asks for; `image` is the picture link or null.
     * @return list<array{key: string, name: string, description: string, tiered: bool, earned: bool, tier: int, tier_name: string,
     *   max_tier: int, earned_at: ?string, goal: ?string, image: ?string}>
     */
    public function caseOf(int $shipId, ?string $publicDir = null): array
    {
        $have = $this->earned($shipId);
        $out = [];
        foreach (self::keys() as $key) {
            $tiered = isset(self::TIERED[$key]);
            $levels = $tiered ? $this->levels($key) : [];
            $row = $have[$key] ?? null;
            if ($tiered && !$levels && $row === null) {
                continue;   // the admin switched this kind of milestone off and the captain never earned it
            }
            $tier = $row['tier'] ?? 0;
            $max = $tiered ? max(count($levels), $tier) : 1;
            $goal = null;
            if ($tiered && $tier < $max && ($next = $this->requirement($key, $tier + 1)) !== null) {
                $goal = self::tierName($tier + 1) . ' at ' . $next;
            } elseif (!$tiered && $tier === 0) {
                $goal = self::description($key);
            }
            $out[] = [
                'key' => $key,
                'name' => self::name($key),
                'description' => self::description($key),
                'tiered' => $tiered,
                'earned' => $tier >= 1,
                'tier' => $tier,
                'tier_name' => $tiered ? self::tierName($tier) : '',
                'max_tier' => $max,
                'earned_at' => $row['earned_at'] ?? null,
                'goal' => $goal,
                'image' => self::imageUrl($key, $publicDir),
            ];
        }
        return $out;
    }

    // ------------------------------------------------------------------ backfill

    /**
     * Turn what captains had already done before the database update into badges, once: the milestone levels already
     * recorded (the tier follows the current levels), and for the one-time badges the sectors visited, bounties collected,
     * lottery draws won, teams founded and Xenobe attacks survived that the game's own records still show. The times are the
     * original ones where the records have them. Runs again only after the marker is cleared. Returns how many rows it saved.
     *
     * It runs by itself the first time the badges are used after the table exists (the profile's case, the API, any award), and
     * the scheduler's milestone task calls it too. The marker row is claimed first, in one statement, so of several requests that
     * arrive together only one does the work; the badge rows are saved with ON CONFLICT DO NOTHING in any case.
     */
    public function backfill(): int
    {
        if ($this->backfilling || !$this->available()) {
            return 0;
        }
        $claimed = $this->db->execute(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now()) ON CONFLICT (key) DO NOTHING',
            ['k' => self::BACKFILL_KEY, 'v' => date('c')]
        );
        $this->backfillDone = true;
        if (!$claimed) {
            return 0;
        }
        $this->backfilling = true;
        try {
            return $this->backfillRecords();
        } catch (\Throwable $e) {
            $this->db->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => self::BACKFILL_KEY]);   // try again next time
            throw $e;
        } finally {
            $this->backfilling = false;
        }
    }

    /** What the first use of the badges does: the backfill, once per request at most and only while the marker is not set. */
    private function ensureBackfilled(): void
    {
        if ($this->backfillDone || $this->backfilling || !$this->available()) {
            return;
        }
        try {
            $this->backfill();
        } catch (\Throwable) {
            // a page never fails over this; the scheduler's run reports it
        }
        $this->backfillDone = true;
    }

    private bool $backfillDone = false;
    private bool $backfilling = false;

    private function backfillRecords(): int
    {
        $saved = 0;
        foreach (self::TIERED as $badge => $kind) {
            $levels = $this->milestones()->levels($kind);
            if (!$levels) {
                continue;
            }
            foreach ($this->db->fetchAll(
                "SELECT m.subject_id, m.level, m.achieved_at FROM milestones m JOIN ships s ON s.ship_id = m.subject_id AND s.is_npc = FALSE
                  WHERE m.subject_type = 'ship' AND m.kind = :k", ['k' => $kind]
            ) as $r) {
                $saved += (int)$this->awardMilestone((int)$r['subject_id'], $kind, (int)$r['level'], $levels, (string)$r['achieved_at']);
            }
        }
        $oneTime = [
            'explorer' => ['ship_explored_sectors',
                "SELECT ship_id AS id, (array_agg(first_seen_at ORDER BY first_seen_at))[" . self::EXPLORER_SECTORS . "] AS ts
                   FROM ship_explored_sectors WHERE how = 'visit' GROUP BY ship_id HAVING COUNT(*) >= " . self::EXPLORER_SECTORS],
            'bounty_hunter' => ['bounties', 'SELECT claimed_by AS id, MIN(claimed_at) AS ts FROM bounties WHERE claimed_by IS NOT NULL GROUP BY claimed_by'],
            'lottery_winner' => ['lottery_draws', 'SELECT winner_ship_id AS id, MIN(drawn_at) AS ts FROM lottery_draws WHERE winner_ship_id IS NOT NULL GROUP BY winner_ship_id'],
            'team_founder' => ['teams', 'SELECT creator AS id, MIN(created_at) AS ts FROM teams GROUP BY creator'],
            'raid_survivor' => ['attack_logs',
                "SELECT l.defender_id AS id, MIN(l.timestamp) AS ts FROM attack_logs l
                   JOIN npc_profiles p ON p.ship_id = l.attacker_id AND p.faction = 'xenobe'
                  WHERE l.attack_type = 'ship' AND l.result <> 'destroyed' AND l.defender_id IS NOT NULL GROUP BY l.defender_id"],
        ];
        foreach ($oneTime as $badge => [$table, $sql]) {
            try {
                if (!$this->db->hasTable($table) || ($badge === 'raid_survivor' && !$this->db->hasTable('npc_profiles'))) {
                    continue;
                }
                foreach ($this->db->fetchAll($sql) as $r) {
                    $saved += (int)$this->award((int)$r['id'], $badge, 1, $r['ts'] === null ? null : (string)$r['ts']);
                }
            } catch (\Throwable) {
                // a record that is not there on this server just gives no badges
            }
        }
        return $saved;
    }
}
