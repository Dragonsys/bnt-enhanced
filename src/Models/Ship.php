<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

class Ship extends Model
{
    protected string $table = 'ships';
    protected string $primaryKey = 'ship_id';

    public function findByEmail(string $email): ?array
    {
        return $this->findBy('email', $email);
    }

    public function findByName(string $name): ?array
    {
        return $this->findBy('character_name', $name);
    }

    public function authenticate(string $email, string $password): ?array
    {
        $ship = $this->findByEmail($email);

        if (!$ship || !empty($ship['is_npc']) || !password_verify($password, $ship['password_hash'])) {
            return null;
        }

        // Update last login. Use the database clock: the column has no time zone and "online" is judged against NOW(),
        // so a PHP-formatted time in another zone (PHP is UTC, the database may not be) would make everyone look offline.
        $this->db->execute("UPDATE {$this->table} SET last_login = NOW() WHERE ship_id = :id", ['id' => (int)$ship['ship_id']]);
        if (($ship['protection_state'] ?? 'none') !== 'none') {
            $this->markActive((int)$ship['ship_id']);
        }

        return $ship;
    }

    /**
     * A ship type's starting bonuses. A game-mode round sets the Balanced ship's starting turns and credits
     * (game.round_start_turns / round_start_credits); the other types keep their proportion to it, and turns
     * never pass max_turns.
     */
    public static function startingBonuses(string $shipType, array $game): array
    {
        $bonuses = ShipType::getStartingBonuses($shipType);
        $balanced = ShipType::getStartingBonuses(ShipType::BALANCED);
        foreach (['credits' => 'round_start_credits', 'turns' => 'round_start_turns'] as $field => $key) {
            if (isset($game[$key], $bonuses[$field])) {
                $bonuses[$field] = (int)round($bonuses[$field] * (int)$game[$key] / max(1, (int)$balanced[$field]));
            }
        }
        if (isset($game['round_start_turns'], $bonuses['turns'], $game['max_turns'])) {
            $bonuses['turns'] = min($bonuses['turns'], (int)$game['max_turns']);
        }
        return $bonuses;
    }

    public function register(string $email, string $password, string $characterName, array $config, string $shipType = 'balanced'): int
    {
        return $this->registerWithHash($email, password_hash($password, PASSWORD_DEFAULT), $characterName, $config, $shipType);
    }

    /**
     * The new player's ship and IGB account, for a password that is already hashed. register() uses it, and so does the
     * start-over after a lost ship (StartOverService), which gives the account's existing hash to a brand-new ship.
     */
    public function registerWithHash(string $email, string $passwordHash, string $characterName, array $config, string $shipType = 'balanced'): int
    {
        // Get ship type specific starting bonuses (scaled to the round's starting turns and credits)
        $startingBonuses = self::startingBonuses($shipType, $config);

        $data = [
            'email' => $email,
            'password_hash' => $passwordHash,
            'character_name' => $characterName,
            'ship_type' => $shipType,
            'credits' => $startingBonuses['credits'] ?? $config['start_credits'],
            'turns' => $startingBonuses['turns'] ?? $config['start_turns'],
            'ship_energy' => $startingBonuses['ship_energy'] ?? $config['start_energy'],
            'ship_fighters' => $startingBonuses['ship_fighters'] ?? $config['start_fighters'],
            'ship_ore' => $startingBonuses['ship_ore'] ?? 0,
            'ship_organics' => $startingBonuses['ship_organics'] ?? 0,
            'ship_goods' => $startingBonuses['ship_goods'] ?? 0,
            'torps' => $startingBonuses['torps'] ?? 0,
            'armor_pts' => $config['start_armor'],
            'sector' => 1,
        ];

        $shipId = $this->create($data);

        // Create IGB account
        $this->db->execute(
            'INSERT INTO ibank_accounts (ship_id, balance, loan) VALUES (:ship_id, 0, 0)',
            ['ship_id' => $shipId]
        );

        return $shipId;
    }

    public function isDestroyed(int $shipId): bool
    {
        $ship = $this->find($shipId);
        return $ship && $ship['ship_destroyed'];
    }

    public function getShipsInSector(int $sectorId, ?int $excludeShipId = null): array
    {
        $sql = "SELECT s.ship_id, s.character_name, s.score, s.team, s.alignment, s.wanted_until, s.is_npc,
                       s.protection_state, s.respawn_shield_until, p.faction
                FROM {$this->table} s
                LEFT JOIN npc_profiles p ON p.ship_id = s.ship_id
                WHERE s.sector = :sector
                AND s.ship_destroyed = FALSE
                AND s.on_planet = FALSE";

        $params = ['sector' => $sectorId];

        if ($excludeShipId !== null) {
            $sql .= " AND s.ship_id != :exclude";
            $params['exclude'] = $excludeShipId;
        }

        return $this->db->fetchAll($sql, $params);
    }

    /** Count today as an active day for a protected ship (one cheap guarded UPDATE). */
    /**
     * Record that a player is active right now (shown as Online for 5 minutes). Throttled to one write a minute
     * so ordinary page loads stay read-mostly. NPCs are updated by the scheduler instead.
     */
    public function touchLastSeen(int $shipId): void
    {
        $this->db->execute(
            "UPDATE {$this->table} SET last_login = NOW()
             WHERE ship_id = :id AND is_npc = FALSE AND (last_login IS NULL OR last_login < NOW() - INTERVAL '60 seconds')",
            ['id' => $shipId]
        );
    }

    public function markActive(int $shipId): void
    {
        $this->db->execute(
            "UPDATE {$this->table} SET active_days = active_days + 1, last_active_date = CURRENT_DATE
             WHERE ship_id = :id AND last_active_date IS DISTINCT FROM CURRENT_DATE",
            ['id' => $shipId]
        );
    }

    /**
     * Every ship column a brand-new ship starts with, for a ship of $shipType: the round's starting credits, turns, energy,
     * fighters, armour and the type's bonus cargo, every component at level 0, no devices, no skills, the score at 0 and the
     * ship in sector 1 and not destroyed. It is the one list the Ironman restart and the self-destruct share, so what a new
     * player starts with stays in one place (register() is the same start). Columns an older database does not have yet
     * (contraband, shielded holds, survey probes) are left out. The rest of the account (bank, planets, team, alignment) is
     * for the caller to deal with.
     *
     * @param array $game the config's 'game' section
     * @return array<string, mixed>
     */
    public function startOverFields(string $shipType, array $game): array
    {
        $bonus = self::startingBonuses($shipType, $game);
        $fields = [
            'credits' => $bonus['credits'] ?? $game['start_credits'], 'turns' => $bonus['turns'] ?? $game['start_turns'],
            'ship_energy' => $bonus['ship_energy'] ?? $game['start_energy'], 'ship_fighters' => $bonus['ship_fighters'] ?? $game['start_fighters'],
            'ship_ore' => $bonus['ship_ore'] ?? 0, 'ship_organics' => $bonus['ship_organics'] ?? 0, 'ship_goods' => $bonus['ship_goods'] ?? 0,
            'torps' => $bonus['torps'] ?? 0, 'armor_pts' => $game['start_armor'],
        ] + array_fill_keys(self::COMPONENTS, 0) + [
            'ship_colonists' => 0, 'ship_contraband' => 0, 'seized_contraband' => 0, 'ship_damage' => 0, 'score' => 0,
            'dev_warpedit' => 0, 'dev_genesis' => 0, 'dev_beacon' => 0, 'dev_emerwarp' => 0, 'dev_minedeflector' => 0,
            'dev_escapepod' => false, 'dev_fuelscoop' => false, 'dev_lssd' => false, 'dev_shieldedholds' => 0, 'dev_surveyprobe' => 0,
            'skill_trading' => 0, 'skill_combat' => 0, 'skill_engineering' => 0, 'skill_leadership' => 0, 'skill_points' => 0,
            'sector' => 1, 'planet_id' => 0, 'on_planet' => false, 'ship_destroyed' => false,
        ];
        // These columns come with later database updates (#246 for the survey probes).
        foreach (['ship_contraband', 'seized_contraband', 'dev_shieldedholds', 'dev_surveyprobe'] as $optional) {
            if (!$this->db->hasColumn('ships', $optional)) {
                unset($fields[$optional]);
            }
        }
        return $fields;
    }

    /** The ten ship components, in the order the score, the upgrades and the free rebuild count them. */
    public const COMPONENTS = ['hull', 'engines', 'power', 'computer', 'sensors', 'beams', 'torp_launchers', 'shields', 'armor', 'cloak'];

    /**
     * The fields every restart after a destroyed ship sets, whatever kind of restart it is (escape pod or free rebuild;
     * web and API sign-in use the same list, so they cannot drift): the ship is back in sector 1 with a basic load, no
     * cargo and no devices, and it is no longer destroyed. Credits, bank, planets and the rest stay as they were.
     * dev_surveyprobe exists once the database update add_blind_navigation has been applied (#246).
     *
     * @return array<string, mixed>
     */
    public function restartFields(): array
    {
        return [
            'torps' => 0,
            'armor_pts' => 100,
            'ship_ore' => 0,
            'ship_organics' => 0,
            'ship_goods' => 0,
            'ship_energy' => 1000,
            'ship_colonists' => 0,
            'ship_fighters' => 100,
            'ship_damage' => 0,
            'ship_destroyed' => false,
            'dev_escapepod' => false,
            // The other devices went down with the ship.
            'dev_fuelscoop' => false, 'dev_lssd' => false, 'dev_warpedit' => 0, 'dev_beacon' => 0,
            'dev_emerwarp' => 0, 'dev_minedeflector' => 0, 'dev_genesis' => 0,
            ...($this->db->hasColumn('ships', 'dev_surveyprobe') ? ['dev_surveyprobe' => 0] : []),
            'sector' => 1,
        ];
    }

    /**
     * Whether a destroyed ship without an escape pod gets a free rebuild (GitHub issue #160), from the config section
     * 'rebuild': a ship whose average component level is at or below rebuild.max_average_level, at most once every
     * rebuild.cooldown_days. Never in a Sudden Death / Ironman round (a knocked-out captain has their own rules), and
     * not before the database update add_free_rebuild has been applied (the column ships.last_free_rebuild_at).
     *
     * @return array{state: string, wait: int} state: 'off' (no free rebuild here), 'too_big' (the ship is above the
     *         limit), 'wait' (small enough, but one was used lately; wait is the seconds until the next) or 'ready'
     */
    public function freeRebuildState(array $ship, array $config): array
    {
        $cfg = $config['rebuild'] ?? [];
        $off = ['state' => 'off', 'wait' => 0];
        if (empty($cfg['enabled']) || !empty($ship['is_npc']) || !empty($ship['eliminated_at'])
            || !$this->db->hasColumn('ships', 'last_free_rebuild_at')
            || (new \BNT\Services\UniverseModifiers($this->db))->ironman() !== null) {
            return $off;
        }
        $total = 0;
        foreach (self::COMPONENTS as $component) {
            $total += (int)($ship[$component] ?? 0);
        }
        if ($total > (float)($cfg['max_average_level'] ?? 8) * count(self::COMPONENTS)) {
            return ['state' => 'too_big', 'wait' => 0];
        }
        $days = max(0, (int)($cfg['cooldown_days'] ?? 7));
        $row = $this->db->fetchOne(
            'SELECT CEIL(EXTRACT(EPOCH FROM (last_free_rebuild_at + make_interval(days => :d) - now()))) AS wait FROM ships WHERE ship_id = :id',
            ['d' => $days, 'id' => (int)$ship['ship_id']]
        );
        $wait = (int)($row['wait'] ?? 0);   // NULL (never rebuilt) reads as 0
        return $wait > 0 ? ['state' => 'wait', 'wait' => $wait] : ['state' => 'ready', 'wait' => 0];
    }

    /**
     * What signing in does for a destroyed ship (web and API). With an escape pod the ship starts over: every component
     * back to 0, the pod used up, and a respawn shield (protection.respawn_shield_*). Without one, a small ship gets a
     * free rebuild (freeRebuildState): the same ship, components kept, repaired and reloaded to the pod's basic load,
     * with no respawn shield; otherwise the ship is gone, and the captain starts over on the same account with a new ship
     * (the start-over page and POST /api/v1/auth/start-over, StartOverService; issue #328).
     * Ironman eliminations never get here changed (see freeRebuildState); NPCs respawn through NpcService.
     *
     * @return array{outcome: string, message: string, note?: string} outcome: 'pod', 'rebuild' or 'gone'; the message is what to show
     *         (for 'gone', note says when a free rebuild would be possible again, when the ship was small enough for one)
     */
    public function restartAfterDestruction(array $ship, array $config): array
    {
        $id = (int)$ship['ship_id'];
        if (!empty($ship['dev_escapepod'])) {
            $this->update($id, array_fill_keys(self::COMPONENTS, 0) + $this->restartFields());
            (new \BNT\Services\ComponentDamage($this->db))->clear($id);   // the rebuilt ship is new (issue #140)
            $protection = $config['protection'] ?? [];
            if (!empty($protection['enabled'])) {
                $this->grantRespawnShield($id, (int)$protection['respawn_shield_hours'], (int)$protection['respawn_shield_cooldown_days']);
            }
            return ['outcome' => 'pod', 'message' => 'Your escape pod has saved you! Starting over...'];
        }

        $rebuild = $this->freeRebuildState($ship, $config);
        if ($rebuild['state'] === 'ready') {
            $this->update($id, $this->restartFields());
            (new \BNT\Services\ComponentDamage($this->db))->clear($id);   // the free rebuild repairs the ship (issue #140)
            $this->db->execute("UPDATE {$this->table} SET last_free_rebuild_at = now() WHERE ship_id = :id", ['id' => $id]);
            $days = max(0, (int)($config['rebuild']['cooldown_days'] ?? 7));
            return ['outcome' => 'rebuild', 'message' => 'Your ship was small enough for a free rebuild. Starting over in sector 1'
                . ($days > 0 ? ' (the next free rebuild is ' . \BNT\Services\GameRules::timeLeft($days * 86400) . ' away).' : '.')];
        }
        $note = '';
        if ($rebuild['state'] === 'wait') {
            $note = 'It was small enough for a free rebuild, but you had one lately: the next is in '
                . \BNT\Services\GameRules::timeLeft($rebuild['wait']) . '.';
        }
        return ['outcome' => 'gone', 'message' => 'Your ship has been destroyed and cannot be rebuilt. You can start over on this account with a new ship.', 'note' => $note];
    }

    /** Respawn shield for a ship rebuilt from an escape pod; at most once per cooldown. */
    public function grantRespawnShield(int $shipId, int $hours, int $cooldownDays): bool
    {
        return $this->db->execute(
            "UPDATE {$this->table} SET respawn_shield_until = now() + make_interval(hours => :h), last_respawn_shield_at = now()
             WHERE ship_id = :id AND is_npc = FALSE
               AND (last_respawn_shield_at IS NULL OR last_respawn_shield_at < now() - make_interval(days => :d))",
            ['h' => $hours, 'd' => $cooldownDays, 'id' => $shipId]
        );
    }

    /** Remember where an account signed up from (multi-account signals for admins). Never blocks registration. */
    public function recordSignup(int $shipId, ?string $ip, ?string $device): void
    {
        try {
            $this->db->execute('UPDATE ships SET signup_ip = :ip, signup_device = :dev WHERE ship_id = :id',
                ['ip' => $ip, 'dev' => $device !== null ? mb_substr($device, 0, 100) : null, 'id' => $shipId]);
        } catch (\Throwable) {
            // protection migration not applied yet
        }
    }

    public function addTurns(int $shipId, int $turns): bool
    {
        $sql = "UPDATE {$this->table}
                SET turns = LEAST(turns + :turns, 2500)
                WHERE ship_id = :ship_id";

        return $this->db->execute($sql, [
            'turns' => $turns,
            'ship_id' => $shipId
        ]);
    }

    public function useTurns(int $shipId, int $turns): bool
    {
        $sql = "UPDATE {$this->table}
                SET turns = GREATEST(turns - :turns, 0),
                    turns_used = turns_used + :turns
                WHERE ship_id = :ship_id
                AND turns >= :turns";

        return $this->db->execute($sql, [
            'turns' => $turns,
            'ship_id' => $shipId
        ]);
    }

    public function calculateScore(int $shipId): int
    {
        // Get ship value
        $ship = $this->find($shipId);
        if (!$ship) {
            return 0;
        }

        // A destroyed ship keeps the score it had when it was destroyed (the rankings list it with that score).
        // Starting over clears the flag, and the score is worked out again from then on.
        $destroyed = $ship['ship_destroyed'] ?? false;
        if ($destroyed === true || $destroyed === 't' || $destroyed === 1 || $destroyed === '1') {
            return (int)$ship['score'];
        }

        $score = 0;

        // Ship upgrades value: each component's own 2^level (as in BlackNova). Raising 2 to the components' total
        // instead overflowed the score past about 52 levels in all.
        $upgradeCost = 1000;
        $upgradeFactor = 2;
        foreach (self::COMPONENTS as $component) {
            $score += pow($upgradeFactor, (int)$ship[$component]) * $upgradeCost;
        }

        // Cargo value
        $score += $ship['ship_ore'] * 11;
        $score += $ship['ship_organics'] * 5;
        $score += $ship['ship_goods'] * 15;
        $score += $ship['ship_energy'] * 3;
        $score += $ship['ship_colonists'] * 5;
        $score += ($ship['ship_contraband'] ?? 0) * 1000; // contraband at its base market price
        $score += $ship['ship_fighters'] * 50;
        $score += $ship['torps'] * 25;
        $score += $ship['armor_pts'] * 5;

        // Credits
        $score += $ship['credits'];

        // Devices
        $score += $ship['dev_genesis'] * 1000000;
        $score += $ship['dev_emerwarp'] * 1000000;
        $score += $ship['dev_warpedit'] * 100000;
        $score += ($ship['dev_escapepod'] ? 100000 : 0);
        $score += ($ship['dev_fuelscoop'] ? 100000 : 0);
        $score += ($ship['dev_lssd'] ? 10000000 : 0);
        $score += (int)($ship['dev_shieldedholds'] ?? 0) * 250000;

        // Planet value
        $sql = "SELECT
                SUM(organics * 5 + ore * 11 + goods * 15 + energy * 3) as goods_value,
                SUM(colonists * 5) as colonist_value,
                SUM(fighters * 50 + torps * 25) as defense_value,
                SUM(credits) as planet_credits
                FROM planets
                WHERE owner = :ship_id";

        $planets = $this->db->fetchOne($sql, ['ship_id' => $shipId]);
        if ($planets) {
            $score += $planets['goods_value'] ?? 0;
            $score += $planets['colonist_value'] ?? 0;
            $score += $planets['defense_value'] ?? 0;
            $score += $planets['planet_credits'] ?? 0;
        }

        // IGB balance
        $igb = $this->db->fetchOne(
            'SELECT balance - loan as net FROM ibank_accounts WHERE ship_id = :ship_id',
            ['ship_id' => $shipId]
        );
        if ($igb) {
            $score += $igb['net'] ?? 0;
        }

        // Final score is square root of total value
        $finalScore = (int)min(2147483647, round(sqrt(max($score, 0))));   // the score column is an INTEGER

        // Update score in database
        $this->update($shipId, ['score' => $finalScore]);

        return $finalScore;
    }
}
