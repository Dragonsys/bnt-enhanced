<?php

declare(strict_types=1);

namespace BNT\Core;

use BNT\Core\Database;

class SchedulerTasks
{
    public function __construct(
        private Database $db,
        private array $config
    ) {}

    private ?\BNT\Services\EventService $events = null;
    private ?\BNT\Services\IronmanService $ironman = null;

    private ?\BNT\Services\SalvageService $salvage = null;

    /** Sudden Death / Ironman: clears expired rogue sector defences with the fighter degradation task. */
    public function setIronman(\BNT\Services\IronmanService $ironman): void
    {
        $this->ironman = $ironman;
    }

    /** Salvage (Ironman or Wreck Fields): clears expired wrecks with the fighter degradation task. */
    public function setSalvage(\BNT\Services\SalvageService $salvage): void
    {
        $this->salvage = $salvage;
    }

    private ?\BNT\Services\ShipClassCaps $classCaps = null;

    /** Per-class upgrade caps (#84): sells back levels above a class's caps with the fighter degradation task. */
    public function setClassCaps(\BNT\Services\ShipClassCaps $caps): void
    {
        $this->classCaps = $caps;
    }

    /** Server-wide events (turn surge, harvest season). */
    public function setEvents(\BNT\Services\EventService $events): void
    {
        $this->events = $events;
    }

    private ?\BNT\Services\PressService $press = null;

    /** Inbox notices to players (a ship towed out of sector 1). */
    public function setPress(\BNT\Services\PressService $press): void
    {
        $this->press = $press;
    }

    /**
     * Generate new turns for all active players
     * 
     * @param int $cycles Number of scheduler cycles that have passed (defaults to 1)
     */
    public function generateTurns(int $cycles = 1): string
    {
        $turnsPerCycle = $this->config['scheduler']['turns'];
        $maxTurns = $this->config['game']['max_turns'];
        
        // Calculate total turns to add based on missed cycles
        $turnsToAdd = $turnsPerCycle * $cycles;
        
        // Safety cap: never add more than 24 hours worth of turns at once
        // (assuming 2 minute intervals, that's 720 cycles = 1440 turns max)
        $maxTurnsPerUpdate = $turnsPerCycle * 720; // 24 hours worth
        $turnsToAdd = min($turnsToAdd, $maxTurnsPerUpdate);
        if ($this->events) {
            $turnsToAdd = (int)round($turnsToAdd * max(0.0, $this->events->modifier('turn_multiplier', 1.0)));
        }

        $result = $this->db->execute(
            "UPDATE ships
             SET turns = LEAST(turns + :turns, :max_turns)
             WHERE ship_destroyed = FALSE
             AND last_login > NOW() - INTERVAL '30 days'",
            ['turns' => $turnsToAdd, 'max_turns' => $maxTurns]
        );

        // Faction turn multipliers (admin-visible NPC advantage; >1.0 only)
        foreach ($this->config['npc']['factions'] ?? [] as $faction => $tpl) {
            $multiplier = (float)($tpl['turn_multiplier'] ?? 1.0);
            if ($multiplier > 1.0) {
                $this->db->execute(
                    "UPDATE ships SET turns = LEAST(turns + :extra, :max_turns)
                     WHERE is_npc = TRUE AND ship_destroyed = FALSE
                     AND ship_id IN (SELECT ship_id FROM npc_profiles WHERE faction = :faction)",
                    ['extra' => (int)round($turnsToAdd * ($multiplier - 1.0)), 'max_turns' => $maxTurns, 'faction' => $faction]
                );
            }
        }

        $count = $this->db->fetchOne("SELECT COUNT(*) as count FROM ships WHERE ship_destroyed = FALSE")['count'];
        
        $cyclesInfo = $cycles > 1 ? " ($cycles cycles)" : "";

        return "Added $turnsToAdd turns to $count active players$cyclesInfo";
    }

    /**
     * Port production - generate and consume commodities at ports. A starbase with no trade port (such as sector 1)
     * trades no commodities, but it does load and unload colonists, so its colonists grow back here too.
     * Implements regeneration (asymptotic growth) for export commodities
     * Implements consumption (decay) for import commodities
     */
    public function portProduction(): string
    {
        $ports = $this->db->fetchAll(
            "SELECT sector_id, port_type, port_ore, port_organics, port_goods, port_energy, port_colonists, ring_tier 
             FROM universe 
             WHERE (port_type IS NOT NULL AND port_type != 'none' AND port_type != 'special') OR is_starbase"
        );

        // Black-market contraband stock recovers slowly toward its cap
        $cb = $this->config['contraband'] ?? [];
        if (!empty($cb['enabled'])) {
            $limit = (int)($cb['stock_limit'] ?? 200);
            $this->db->execute(
                'UPDATE universe SET port_contraband = LEAST(:lim, port_contraband + CEIL((:lim2 - port_contraband) * CAST(:rate AS NUMERIC)))
                 WHERE is_blackmarket AND port_contraband < :lim3',
                ['lim' => $limit, 'lim2' => $limit, 'lim3' => $limit, 'rate' => (float)($cb['regeneration_rate'] ?? 0.01)]
            );
        }

        $updated = 0;
        $restock = $this->config['topology']['rings']['restock_factor'] ?? [];
        foreach ($ports as $port) {
            $portType = $port['port_type'];
            $updates = [];
            // Concentric Rings: core ports restock faster, rim ports slower; the Super-Port is always full.
            $factor = $portType === \BNT\Services\TradeService::SUPER_PORT ? INF
                : ($port['ring_tier'] !== null ? (float)($restock[(int)$port['ring_tier']] ?? 1.0) : 1.0);

            // Get what this port exports (sells) and imports (buys)
            $exportCommodities = $this->getPortExportCommodities($portType);
            $importCommodities = $this->getPortImportCommodities($portType);

            // Exports: the port refills its own product towards its limit. This does not depend on what it imports;
            // by default the refill rate equals the consumption rate, so a product recovers as fast as imports drain.
            foreach ($exportCommodities as $commodity) {
                $config = $this->config['trading'][$commodity];
                $currentStock = min((int)$port["port_$commodity"], (int)$config['limit']);
                $emptySpace = $config['limit'] - $currentStock;
                $regeneration = $factor === INF ? $emptySpace : (int)ceil($emptySpace * min(1.0, $config['regeneration_rate'] * $factor));
                $newStock = min($currentStock + $regeneration, $config['limit']);
                if ($newStock != (int)$port["port_$commodity"]) {
                    $updates["port_$commodity"] = $newStock;
                }
            }

            // Imports: the port uses up a share of what it buys (never below zero or above its limit).
            foreach ($importCommodities as $commodity) {
                $config = $this->config['trading'][$commodity];
                $currentStock = min((int)$port["port_$commodity"], (int)$config['limit']);
                $consumption = (int)($currentStock * $config['consumption_rate']);
                $newStock = max($currentStock - $consumption, 0);
                if ($newStock != (int)$port["port_$commodity"]) {
                    $updates["port_$commodity"] = $newStock;
                }
            }

            // Colonist generation: Ports generate colonists over time
            // Uses regeneration formula similar to commodities
            $currentColonists = (int)($port['port_colonists'] ?? 0);
            $maxColonists = 100000; // Maximum colonists at a port
            $colonistRegenerationRate = 0.02; // 2% of empty space per tick
            
            $emptySpace = $maxColonists - $currentColonists;
            $colonistGrowth = (int)($emptySpace * $colonistRegenerationRate);
            $newColonists = min($currentColonists + $colonistGrowth, $maxColonists);

            if ($newColonists != $currentColonists) {
                $updates['port_colonists'] = $newColonists;
            }

            // Apply updates if any
            if (!empty($updates)) {
                $setParts = [];
                foreach ($updates as $col => $value) {
                    $setParts[] = "$col = :$col";
                }
                $setClause = implode(', ', $setParts);

                $params = ['sector' => $port['sector_id']];
                foreach ($updates as $col => $value) {
                    $params[$col] = $value;
                }

                $this->db->execute(
                    "UPDATE universe SET $setClause WHERE sector_id = :sector",
                    $params
                );
                $updated++;
            }
        }

        return "Updated production/consumption for $updated ports";
    }

    /**
     * Get commodities that a port exports (sells)
     */
    private function getPortExportCommodities(string $portType): array
    {
        return \BNT\Services\TradeService::portSells($portType);
    }

    /**
     * Get commodities that a port imports (buys)
     */
    private function getPortImportCommodities(string $portType): array
    {
        return \BNT\Services\TradeService::portBuys($portType);
    }

    /**
     * Planet production - produce resources based on colonist allocation
     */
    public function planetProduction(int $cycles = 1): string
    {
        $cycles = max(1, min($cycles, 720));
        $settings = $this->config['planet_economy'] ?? [];
        $boost = $this->events ? max(0.0, $this->events->modifier('production_multiplier', 1.0)) : 1.0;
        if ($boost !== 1.0) {
            $rate = (float)($settings['production_rate'] ?? PlanetEconomy::DEFAULTS['production_rate']);
            $settings['production_rate'] = min(1.0, $rate * $boost);
        }
        $economy = new PlanetEconomy($settings);
        $pdo = $this->db->getConnection();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $planets = $this->db->fetchAll(
                'SELECT * FROM planets WHERE owner > 0 AND colonists > 0 ORDER BY planet_id FOR UPDATE'
            );
            foreach ($planets as $planet) {
                for ($cycle = 0; $cycle < $cycles; $cycle++) {
                    $planet = $economy->cycle($planet)['planet'];
                }
                $params = ['id' => (int)$planet['planet_id']];
                $sets = [];
                foreach (['ore', 'organics', 'goods', 'energy', 'fighters', 'torps', 'colonists', 'credits'] as $field) {
                    $sets[] = "$field = :$field";
                    $params[$field] = (int)$planet[$field];
                }
                $this->db->execute('UPDATE planets SET ' . implode(', ', $sets) . ' WHERE planet_id = :id', $params);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return 'Updated economy for ' . count($planets) . " planets ($cycles cycles)";
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * IGB Interest - pay deposit interest on balances and charge loan interest on outstanding loans
     * (config `ibank.interest` and `ibank.loan_interest`, per tick). Missed ticks compound.
     *
     * @param int $cycles Number of scheduler cycles that have passed (defaults to 1)
     */
    public function igbInterest(int $cycles = 1): string
    {
        $bank = \BNT\Models\IBank::settings($this->config);
        $cycles = max(1, $cycles);
        $parts = [];

        foreach ([['balance', $bank['interest'], 'Applied interest to %d bank accounts'],
                  ['loan', $bank['loan_interest'], 'charged loan interest on %d loans']] as [$column, $rate, $label]) {
            $count = (int)$this->db->fetchOne("SELECT COUNT(*) AS count FROM ibank_accounts WHERE $column > 0")['count'];
            // Growth over all cycles at once: (1 + rate)^cycles - 1.
            $factor = $rate > 0 ? (1 + $rate) ** $cycles - 1 : 0.0;
            if ($factor > 0 && $count > 0) {
                $this->db->execute(
                    "UPDATE ibank_accounts SET $column = $column + FLOOR($column * CAST(:factor AS NUMERIC)) WHERE $column > 0",
                    ['factor' => sprintf('%.12F', $factor)]
                );
            } else {
                $count = 0;
            }
            $parts[] = sprintf($label, $count);
        }

        return implode('; ', $parts);
    }

    /**
     * Update player rankings
     */
    public function updateRankings(): string
    {
        // The rankings page sorts on ships.score, which a player's own status page also refreshes; recalculating it
        // here keeps the board current for players who have not logged in. (This used to fill a "rankings" table
        // that never existed, so the task failed on every run.)
        $ships = new \BNT\Models\Ship($this->db);
        $ids = $this->db->fetchAll('SELECT ship_id FROM ships WHERE ship_destroyed = FALSE ORDER BY ship_id');
        foreach ($ids as $row) {
            $ships->calculateScore((int)$row['ship_id']);
        }
        return 'Recalculated scores for ' . count($ids) . ' ships';
    }

    /**
     * Generate game news from recent events
     */
    public function generateNews(): string
    {
        return (new \BNT\Models\News($this->db))->publishCombatEvents();
    }

    /**
     * Degrade deployed fighters - fighters decay over time
     */
    public function degradeFighters(): string
    {
        $degradeRate = 0.01; // 1% degradation per cycle

        $result = $this->db->execute(
            "UPDATE sector_defence
             SET quantity = GREATEST(FLOOR(quantity * CAST(:rate AS NUMERIC)), 0)
             WHERE defence_type = 'F'
             AND quantity > 0",
            ['rate' => (1 - $degradeRate)]
        );

        // Remove defenses with 0 quantity
        $this->db->execute("DELETE FROM sector_defence WHERE quantity = 0");

        $count = $this->db->fetchOne(
            "SELECT COUNT(*) as count FROM sector_defence WHERE defence_type = 'F'"
        )['count'];

        $rogue = $this->ironman?->clearRogueDefences() ?? 0;

        $wrecks = $this->salvage?->clearExpired() ?? 0;

        $trimmed = $this->classCaps?->trimAll() ?? 0;

        return "Degraded $count fighter deployments" . ($rogue > 0 ? ", cleared $rogue rogue defences" : '')
            . ($wrecks > 0 ? ", cleared $wrecks expired salvage" : '')
            . ($trimmed > 0 ? ", brought $trimmed ships within their class limits" : '');
    }

    /**
     * Clean up expired sessions and inactive players
     */
    public function cleanup(): string
    {
        $actions = [];

        // Forget used and long-expired password reset tokens
        $this->db->execute("DELETE FROM password_resets WHERE expires_at < NOW() - INTERVAL '7 days'");
        $actions[] = "cleaned password resets";

        // Clear old logs (keep last 30 days)
        $this->db->execute("DELETE FROM logs WHERE logged_at < NOW() - INTERVAL '30 days'");
        $actions[] = "cleaned old logs";

        // Clear old team invitations (older than 7 days)
        $this->db->execute("DELETE FROM team_invitations WHERE created_date < NOW() - INTERVAL '7 days'");
        $actions[] = "cleaned old invitations";

        return "Cleanup: " . implode(", ", $actions);
    }

    /**
     * What players are told about the towing rules of sector 1: the hull rule, plus the score rule when it is on.
     * Empty in Citadel Control, which tows nobody.
     */
    public static function towRuleText(array $config): string
    {
        if (isset($config['citadel']['sector'])) {
            return '';
        }
        $hull = (int)($config['starbase']['max_hull_level'] ?? 5);
        $score = max(0, (int)($config['starbase']['max_score'] ?? 0));
        $text = "Sector 1's starbase only berths ships with a hull of level $hull or less";
        if ($score > 0) {
            $text .= ' and a score of ' . number_format($score) . ' or less (the score on the Rankings page, which counts planets and credits)';
        }
        $wait = \BNT\Services\Docking::minutes($config);
        return $text . '; the Federation tows bigger ships out every few minutes, though it waits while you are docked at the starbase, for up to '
            . $wait . ' minute' . ($wait === 1 ? '' : 's') . '.';
    }

    /**
     * Tow large ships out of sector 1 (starbase)
     * Ships above the configured hull level are automatically towed to a random connected sector. A second, optional
     * rule (starbase.max_score, 0 = off) tows ships whose score (the Rankings score) is above that limit as well. A ship
     * that is docked at the starbase is left alone until it leaves, or until it has been docked for starbase.tow_wait_minutes
     * (issue #297); then the first run after that tows it.
     */
    public function towLargeShips(): string
    {
        if (isset($this->config['citadel']['sector'])) {
            return 'Citadel Control: large ships may stay in sector 1';
        }
        $maxHullLevel = (int)($this->config['starbase']['max_hull_level'] ?? 5);
        $maxScore = max(0, (int)($this->config['starbase']['max_score'] ?? 0));

        // Find ships in sector 1 with hull above threshold, or (when the score rule is on) a score above its limit
        $params = ['max_hull' => $maxHullLevel];
        $tooBig = 'hull > :max_hull';
        if ($maxScore > 0) {
            $tooBig .= ' OR score > :max_score';
            $params['max_score'] = $maxScore;
        }
        // A ship docked at the starbase is left alone until it leaves, or until it has been docked for starbase.tow_wait_minutes
        $docked = \BNT\Services\Docking::waitingSql($this->db, 1, \BNT\Services\Docking::minutes($this->config));
        $ships = $this->db->fetchAll(
            "SELECT ship_id, character_name, hull, score, sector
             FROM ships
             WHERE sector = 1
             AND ($tooBig)
             AND NOT ($docked)
             AND ship_destroyed = FALSE",
            $params
        );

        if (empty($ships)) {
            return "No large ships to tow from sector 1";
        }

        $towedCount = 0;
        $errors = [];

        foreach ($ships as $ship) {
            // Get connected sectors from sector 1
            $linkedSectors = $this->db->fetchAll(
                "SELECT u.sector_id 
                 FROM universe u
                 INNER JOIN links l ON u.sector_id = l.link_dest
                 WHERE l.link_start = 1
                 ORDER BY u.sector_id",
                []
            );

            if (empty($linkedSectors)) {
                $errors[] = "Ship {$ship['character_name']} (ID: {$ship['ship_id']}) - No connected sectors found";
                continue;
            }

            // Randomly select a connected sector
            $randomIndex = array_rand($linkedSectors);
            $targetSector = (int)$linkedSectors[$randomIndex]['sector_id'];

            // Move the ship
            $this->db->execute(
                "UPDATE ships SET sector = :sector WHERE ship_id = :ship_id",
                ['sector' => $targetSector, 'ship_id' => $ship['ship_id']]
            );
            \BNT\Services\Docking::undock($this->db, (int)$ship['ship_id']);

            $overHull = (int)$ship['hull'] > $maxHullLevel;
            $overScore = $maxScore > 0 && (int)$ship['score'] > $maxScore;
            $reasons = [];
            if ($overHull) {
                $reasons[] = "Hull level {$ship['hull']} exceeds maximum allowed level {$maxHullLevel}";
            }
            if ($overScore) {
                $reasons[] = "Score {$ship['score']} exceeds maximum allowed score {$maxScore}";
            }

            // Create log entry
            // Log type 99 = tow event (using a high number to avoid conflicts)
            $logData = json_encode([
                'action' => 'towed_from_starbase',
                'from_sector' => 1,
                'to_sector' => $targetSector,
                'reason' => implode('; ', $reasons),
                'hull_level' => $ship['hull'],
                'score' => (int)$ship['score']
            ]);

            $this->db->execute(
                "INSERT INTO logs (ship_id, log_type, log_data, logged_at) 
                 VALUES (:ship_id, 99, :log_data, NOW())",
                ['ship_id' => $ship['ship_id'], 'log_data' => $logData]
            );

            // Tell the player, or the jump looks random.
            if ($overHull) {
                $body = sprintf(
                    "Federation tugs towed your ship out of Sector 1 to sector %d. Sector 1's starbase only berths ships "
                    . "with a hull of level %d or less, and yours is level %d. Ships with a bigger hull are towed out "
                    . "every few minutes, though not while you are docked at the starbase. You can still buy upgrades and "
                    . "devices at Sector 1 between tows; to stay there, sell hull levels on the Upgrades page.",
                    $targetSector, $maxHullLevel, (int)$ship['hull']
                );
                if ($overScore) {
                    $body .= sprintf(
                        " Ships with a score above %s are towed out too, and yours is %s.",
                        number_format($maxScore), number_format((int)$ship['score'])
                    );
                }
            } else {
                $body = sprintf(
                    "Federation tugs towed your ship out of Sector 1 to sector %d. Sector 1's starbase only berths ships "
                    . "with a score of %s or less (the score on the Rankings page, which counts your planets and credits), "
                    . "and yours is %s. Ships with a higher score are towed out every few minutes, though not while you "
                    . "are docked at the starbase. You can still buy upgrades and devices at Sector 1 between tows.",
                    $targetSector, number_format($maxScore), number_format((int)$ship['score'])
                );
            }
            $this->press?->notify((int)$ship['ship_id'], "Your ship was towed to sector $targetSector", $body);

            $towedCount++;
        }

        $result = "Towed $towedCount large ship(s) from sector 1";
        if (!empty($errors)) {
            $result .= ". Errors: " . implode('; ', $errors);
        }

        return $result;
    }
}
