<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * One running total per player and counter key, for what a captain has done this round (GitHub issue #268): trades,
 * sectors explored, bases built and so on. The goal missions (MissionService) read these totals; the starter
 * checklist (#262) and achievement badges (#267) are meant to read the same table, so a new counter is one more key
 * here and one increment() call where the action happens.
 *
 * NPC ships are never counted: the increment only writes for a ship that is not an NPC. A universe reset clears the
 * table (a new round starts every total over). The table comes with the database update add_missions: without it every
 * call does nothing and reads 0, so the game plays on.
 */
final class PlayerCounters
{
    /** Counter keys the game counts today. */
    public const TRADES = 'trades';                          // port trades worth at least MIN_TRADE_VALUE credits
    public const CREDITS_TRADED = 'credits_traded';          // credits moved by every port trade
    public const SECTORS_EXPLORED = 'sectors_explored';      // distinct sectors the ship has been in
    public const BASES_BUILT = 'bases_built';                // planet bases the player completed
    public const BOUNTIES_COLLECTED = 'bounties_collected';  // destroyed ships that paid a bounty
    public const SHIPS_DESTROYED = 'ships_destroyed';        // ships the player destroyed in combat

    /**
     * A trade counts toward TRADES when it moves at least this many credits, so one-unit trades cannot pad the total.
     * This is the default; the admin sets it with the setting missions.trader_min_value (Admin -> Missions).
     */
    public const MIN_TRADE_VALUE = 1000;

    public function __construct(private Database $db) {}

    /** Whether the database update that adds the table has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('player_counters');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Add $by to a player's counter. Does nothing for an NPC, for a ship that does not exist, or when the table is not there yet. */
    public function increment(int $shipId, string $key, int $by = 1): void
    {
        if ($by <= 0 || $shipId <= 0 || preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1 || !$this->available()) {
            return;
        }
        $this->db->execute(
            'INSERT INTO player_counters (ship_id, counter, value)
             SELECT ship_id, :k, :n FROM ships WHERE ship_id = :id AND is_npc = FALSE
             ON CONFLICT (ship_id, counter) DO UPDATE SET value = player_counters.value + EXCLUDED.value, updated_at = now()',
            ['k' => $key, 'n' => $by, 'id' => $shipId]
        );
    }

    /** One total (0 when never counted). */
    public function get(int $shipId, string $key): int
    {
        return $this->all($shipId)[$key] ?? 0;
    }

    /** @return array<string, int> every total of one player, by key */
    public function all(int $shipId): array
    {
        if (!$this->available()) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT counter, value FROM player_counters WHERE ship_id = :id', ['id' => $shipId]) as $r) {
            $out[(string)$r['counter']] = (int)$r['value'];
        }
        return $out;
    }
}
