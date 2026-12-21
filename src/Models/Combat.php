<?php

declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;
use BNT\Services\AlignmentRules;
use BNT\Services\BountyService;
use BNT\Services\ComponentDamage;
use BNT\Services\ProtectionRules;
use BNT\Services\SectorRules;

class Combat
{
    private const TORP_DAMAGE_RATE = 10;
    private const FIGHTER_PRICE = 50;
    private const TORPEDO_PRICE = 25;
    private const LEVEL_FACTOR = 1.5;

    public function __construct(
        private Database $db,
        private ?AlignmentRules $rules = null,
        private ?SectorRules $sectors = null,
        private ?BountyService $bounties = null,
        private ?ProtectionRules $protection = null
    ) {}

    /** Starbase sectors are a safe zone, except a contested one (Citadel Control). */
    private function safeStarbase(int $sectorId): bool
    {
        if ($this->sectors !== null) {
            return $this->sectors->isSafeStarbase($sectorId);
        }
        $sector = $this->db->fetchOne('SELECT is_starbase FROM universe WHERE sector_id = :id', ['id' => $sectorId]);
        return (bool)($sector['is_starbase'] ?? false);
    }

    /** No-PvP rounds (Xenobe Swarm): a captain's defences never act on another captain, and the reverse. */
    private function pvpBlocked(bool $ownerIsNpc, bool $victimIsNpc): bool
    {
        return !$ownerIsNpc && !$victimIsNpc && $this->sectors?->noPvp();
    }

    /**
     * Whether a defence owned by $ownerAlignment may act on a ship in this sector.
     * Outside FedSpace (or with alignment disabled) defences always act.
     */
    private function defenceMayAct(int $sectorId, int $ownerAlignment, int $victimAlignment): bool
    {
        if ($this->rules === null || $this->sectors === null || !$this->rules->config('enabled', true)
            || !$this->sectors->isFederation($sectorId)) {
            return true;
        }
        return $this->rules->defenceMayAct(true, $ownerAlignment, $victimAlignment);
    }

    private ?ComponentDamage $damage = null;

    /** Damaged components (issue #140): every fight below reads each ship's working levels, upgrade level minus damage. */
    public function setDamage(ComponentDamage $damage): void
    {
        $this->damage = $damage;
    }

    /** The ship row with damaged components at their working levels (unchanged when nothing is damaged). */
    private function effective(array $ship): array
    {
        return $this->damage?->applyTo($ship) ?? $ship;
    }

    /**
     * Calculate if attack is successful based on engines and cloak
     * Now includes ship type speed bonuses. Damaged components count at their working levels.
     */
    public function canEscape(array $attacker, array $defender): bool
    {
        return $this->escapeCheck($this->effective($attacker), $this->effective($defender));
    }

    /** canEscape() for ships whose working levels are already applied. */
    private function escapeCheck(array $attacker, array $defender): bool
    {
        // Apply ship type speed bonuses if ship_type is present
        $attackerEngines = $attacker['engines'];
        $defenderEngines = $defender['engines'];

        if (isset($attacker['ship_type'])) {
            $attackerSpeedBonus = ShipType::getSpeedBonus($attacker['ship_type']);
            $attackerEngines = (int)($attackerEngines * $attackerSpeedBonus);
        }

        if (isset($defender['ship_type'])) {
            $defenderSpeedBonus = ShipType::getSpeedBonus($defender['ship_type']);
            $defenderEngines = (int)($defenderEngines * $defenderSpeedBonus);
        }

        // Defender can escape if they have better engines (with speed bonus applied)
        if ($defenderEngines > $attackerEngines) {
            return true;
        }

        // Defender can escape if cloaked well enough
        if (ShipType::effectiveCloak($defender) > ShipType::effectiveSensors($attacker)) {   // Phantom / Seeker bonuses
            return true;
        }

        return false;
    }

    /**
     * Calculate beam damage
     */
    public function calculateBeamDamage(int $beamLevel): int
    {
        return (int)round(pow(self::LEVEL_FACTOR, $beamLevel) * 100);
    }

    /**
     * Calculate torpedo damage
     */
    public function calculateTorpedoDamage(int $numTorps): int
    {
        return $numTorps * self::TORP_DAMAGE_RATE;
    }

    /**
     * Calculate fighter damage
     */
    public function calculateFighterDamage(int $numFighters): int
    {
        return (int)($numFighters * 2);
    }

    /**
     * Calculate shield strength
     */
    public function calculateShieldStrength(int $shieldLevel): int
    {
        return (int)round(pow(self::LEVEL_FACTOR, $shieldLevel) * 100);
    }

    /**
     * Calculate armor strength
     */
    public function calculateArmorStrength(int $armorLevel, int $armorPts): int
    {
        $maxArmor = (int)round(pow(self::LEVEL_FACTOR, $armorLevel) * 100);
        return min($armorPts, $maxArmor);
    }

    /**
     * Whether $damage (already past the shields) destroys $defender: the damage gets past the
     * armour level's cap, or it uses up all of the ship's remaining armour points.
     */
    public function destroysShip(array $defender, int $damage): bool
    {
        return $this->destroys($this->effective($defender), $damage);
    }

    /** destroysShip() for a ship whose working levels are already applied. */
    private function destroys(array $defender, int $damage): bool
    {
        if ($damage <= 0) {
            return false;
        }
        $armorStrength = $this->calculateArmorStrength((int)$defender['armor'], (int)$defender['armor_pts']);
        return $damage > $armorStrength || (int)$defender['armor_pts'] <= min($damage, $armorStrength);
    }

    /**
     * Execute ship-to-ship combat
     */
    public function shipVsShip(array $attacker, array $defender): array
    {
        // Damaged components fight at their working levels (issue #140).
        $attacker = $this->effective($attacker);
        $defender = $this->effective($defender);
        $result = [
            'success' => false,
            'escaped' => false,
            'defender_destroyed' => false,
            'attacker_damage' => 0,
            'defender_damage' => 0,
            'torpedos_used' => 0,
            'fighters_lost_attacker' => 0,
            'fighters_lost_defender' => 0,
            'message' => '',
        ];

        // Check if defender can escape
        if ($this->escapeCheck($attacker, $defender)) {
            $result['escaped'] = true;
            $result['message'] = 'Target escaped! They had better engines or cloaking.';
            return $result;
        }

        // Calculate attacker's offensive power
        $beamDamage = $this->calculateBeamDamage($attacker['beams']);

        // Use torpedoes if available
        $torpsToUse = min($attacker['torps'], 10); // Use max 10 torpedoes
        $torpDamage = $this->calculateTorpedoDamage($torpsToUse);
        $result['torpedos_used'] = $torpsToUse;

        // Fighter combat
        $attackerFighters = min($attacker['ship_fighters'], 100); // Deploy max 100
        $defenderFighters = min($defender['ship_fighters'], 100);

        $fighterDamage = 0;
        if ($attackerFighters > $defenderFighters) {
            $fighterDamage = $this->calculateFighterDamage($attackerFighters - $defenderFighters);
            $result['fighters_lost_defender'] = $defenderFighters;
            $result['fighters_lost_attacker'] = (int)($defenderFighters * 0.5);
        } else {
            $result['fighters_lost_attacker'] = $attackerFighters;
            $result['fighters_lost_defender'] = (int)($attackerFighters * 0.5);
        }

        // Total damage to defender
        $totalDamage = $beamDamage + $torpDamage + $fighterDamage;

        // Calculate defender's shields, then apply damage
        $shieldStrength = $this->calculateShieldStrength($defender['shields']);
        $damageAfterShields = max(0, $totalDamage - $shieldStrength);

        $result['defender_damage'] = (int)$damageAfterShields;

        // Defender counterattack (reduced effectiveness)
        $counterBeamDamage = (int)($this->calculateBeamDamage($defender['beams']) * 0.5);
        $counterShieldStrength = $this->calculateShieldStrength($attacker['shields']);
        $attackerDamage = max(0, $counterBeamDamage - $counterShieldStrength);
        $result['attacker_damage'] = (int)$attackerDamage;

        // Check if defender is destroyed
        if ($this->destroys($defender, (int)$damageAfterShields)) {
            $result['defender_destroyed'] = true;
            $result['success'] = true;
            $result['message'] = 'Target destroyed!';
        } else {
            $result['success'] = true;
            $result['message'] = 'Attack successful! Target damaged.';
        }

        return $result;
    }

    /**
     * Execute planet attack. $damageMultiplier (Combat skill x ship type) scales the attacker's damage before it is
     * compared with the planet's defence, so it decides whether the planet is defeated; damage_dealt is the scaled
     * figure.
     */
    public function shipVsPlanet(array $ship, array $planet, float $damageMultiplier = 1.0): array
    {
        $ship = $this->effective($ship);   // damaged components fight at their working levels (issue #140)
        $result = [
            'success' => false,
            'planet_destroyed' => false,
            'planet_captured' => false,
            'base_destroyed' => false,
            'damage_dealt' => 0,
            'ship_damage' => 0,
            'torpedos_used' => 0,
            'fighters_lost_ship' => 0,
            'fighters_lost_planet' => 0,
            'message' => '',
        ];

        // Can't attack your own planet
        if ($planet['owner'] == $ship['ship_id']) {
            $result['message'] = 'You cannot attack your own planet!';
            return $result;
        }

        // Calculate attack power
        $torpsToUse = min($ship['torps'], 20); // Use max 20 torpedoes on planet
        $torpDamage = $this->calculateTorpedoDamage($torpsToUse);
        $result['torpedos_used'] = $torpsToUse;

        $beamDamage = $this->calculateBeamDamage($ship['beams']);

        // Fighter combat
        $shipFighters = min($ship['ship_fighters'], 200);
        $planetFighters = $planet['fighters'];

        $fighterDamage = 0;
        if ($shipFighters > $planetFighters) {
            $fighterDamage = $this->calculateFighterDamage($shipFighters - $planetFighters);
            $result['fighters_lost_planet'] = $planetFighters;
            $result['fighters_lost_ship'] = (int)($planetFighters * 0.3);
        } else {
            // Planet defends successfully
            $result['fighters_lost_ship'] = $shipFighters;
            $result['fighters_lost_planet'] = (int)($shipFighters * 0.3);
            $result['message'] = 'Planet defenses repelled your attack!';

            // Ship takes damage from planet
            $planetBeams = $planet['base'] ? 500 : 100;
            $shieldStrength = $this->calculateShieldStrength($ship['shields']);
            $result['ship_damage'] = max(0, $planetBeams - $shieldStrength);

            return $result;
        }

        $totalDamage = (int)(($beamDamage + $torpDamage + $fighterDamage) * $damageMultiplier);
        $result['damage_dealt'] = $totalDamage;

        // Planet base provides defense
        $baseDefense = $planet['base'] ? 10000 : 0;
        $totalDefense = $baseDefense + ($planet['torps'] * 10);

        if ($totalDamage > $totalDefense) {
            // Planet defeated
            if ($planet['base']) {
                // Destroy base
                $result['base_destroyed'] = true;
                $result['success'] = true;
                $result['message'] = 'Planet base destroyed! You can now capture it.';
            } else {
                // Capture planet
                $result['planet_captured'] = true;
                $result['success'] = true;
                $result['message'] = 'Planet captured!';
            }
        } else {
            // Damage but not captured
            $result['success'] = true;
            $result['message'] = 'Planet damaged but defenses hold!';

            // Ship takes counter damage
            $counterDamage = $planet['base'] ? 1000 : 200;
            $shieldStrength = $this->calculateShieldStrength($ship['shields']);
            $result['ship_damage'] = max(0, $counterDamage - $shieldStrength);
        }

        return $result;
    }

    /**
     * Check for sector mines
     */
    public function checkMines(int $shipId, int $sectorId, int $hullSize, int $mineDeflectors = 0): array
    {
        $result = [
            'hit' => false,
            'damage' => 0,
            'mines_destroyed' => 0,
            'ship_destroyed' => false,
            'message' => '',
            'deflector_used' => false,
        ];

        // Starbase sectors are protected - no mines can attack
        if ($this->safeStarbase($sectorId)) {
            return $result;
        }

        // Small ships can avoid mines
        if ($hullSize < 8) {
            return $result;
        }

        // Mines that can act on this ship: not its own or its team's (rogue mines of a knocked-out Ironman player act on
        // everyone), and subject to FedSpace rules
        $victim = $this->db->fetchOne('SELECT alignment, team, protection_state, respawn_shield_until, is_npc FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if ($victim && $this->protection?->isProtected($victim)) {
            return $result;   // protected ships are never damaged by defences
        }
        $victimAlign = (int)($victim['alignment'] ?? 0);
        $victimTeam = (int)($victim['team'] ?? 0);
        $rows = $this->db->fetchAll(
            "SELECT sd.ship_id, sd.quantity, s.alignment, s.team, s.is_npc, CASE WHEN sd.rogue_since IS NULL THEN 0 ELSE 1 END AS rogue
             FROM sector_defence sd JOIN ships s ON s.ship_id = sd.ship_id
             WHERE sd.sector_id = :sector AND sd.defence_type = 'M' AND sd.quantity > 0
               AND (sd.ship_id != :me OR sd.rogue_since IS NOT NULL)",
            ['sector' => $sectorId, 'me' => $shipId]
        );
        $totalMines = 0;
        $topOwner = null;
        $topQty = 0;
        foreach ($rows as $row) {
            $rogue = (int)$row['rogue'] === 1;
            if (!$rogue && $victimTeam !== 0 && (int)$row['team'] === $victimTeam) {
                continue;
            }
            if ($this->pvpBlocked((bool)$row['is_npc'], !empty($victim['is_npc']))) {
                continue;
            }
            if (!$this->defenceMayAct($sectorId, (int)$row['alignment'], $victimAlign)) {
                continue;
            }
            $totalMines += (int)$row['quantity'];
            if ((int)$row['quantity'] > $topQty) {
                $topQty = (int)$row['quantity'];
                $topOwner = $rogue ? null : (int)$row['ship_id'];   // rogue defences answer to no one
            }
        }

        if ($totalMines === 0) {
            return $result;
        }
        $result['owner_id'] = $topOwner;

        // 20% chance per mine, max 80%
        $hitChance = min(80, $totalMines * 20);

        if (random_int(1, 100) > $hitChance) {
            return $result;
        }

        // Check if mine deflector can prevent the hit
        if ($mineDeflectors > 0) {
            // Mine deflector prevents the hit completely
            $result['hit'] = false;
            $result['deflector_used'] = true;
            $result['message'] = "Mine deflector activated! You avoided $totalMines mine(s).";
            
            // Consume one deflector
            $this->db->execute(
                'UPDATE ships SET dev_minedeflector = dev_minedeflector - 1 WHERE ship_id = :id',
                ['id' => $shipId]
            );
            
            return $result;
        }

        // Hit mines!
        $result['hit'] = true;
        $minesHit = min($totalMines, random_int(1, 3));
        $result['mines_destroyed'] = $minesHit;
        $result['damage'] = $minesHit * 500;
        $result['message'] = "You hit $minesHit mine(s)! Damage: {$result['damage']}";

        return $result;
    }

    /**
     * Check for sector fighters attacking
     */
    public function checkSectorFighters(array $ship, int $sectorId): array
    {
        $result = [
            'attacked' => false,
            'damage' => 0,
            'fighters_destroyed' => 0,
            'ship_destroyed' => false,
            'message' => '',
        ];

        // Starbase sectors are protected - no fighters can attack
        if ($this->safeStarbase($sectorId)) {
            return $result;
        }

        // Get enemy fighters in sector
        $sql = "SELECT sd.quantity, sd.ship_id, s.team, s.alignment, s.is_npc, CASE WHEN sd.rogue_since IS NULL THEN 0 ELSE 1 END AS rogue
                FROM sector_defence sd
                JOIN ships s ON sd.ship_id = s.ship_id
                WHERE sd.sector_id = :sector
                AND sd.defence_type = 'F'
                AND (sd.ship_id != :ship_id OR sd.rogue_since IS NOT NULL)";

        $defenses = $this->db->fetchAll($sql, [
            'sector' => $sectorId,
            'ship_id' => $ship['ship_id']
        ]);

        if (empty($defenses)) {
            return $result;
        }

        if ($this->protection?->isProtected($ship)) {
            return $result;   // protected ships are never damaged by defences
        }

        $victimAlign = (int)($ship['alignment'] ?? 0);
        $victimIsNpc = array_key_exists('is_npc', $ship) ? (bool)$ship['is_npc']
            : (bool)($this->db->fetchOne('SELECT is_npc FROM ships WHERE ship_id = :id', ['id' => $ship['ship_id']])['is_npc'] ?? false);
        $totalEnemyFighters = 0;
        $topOwner = null;
        $topQty = 0;
        foreach ($defenses as $defense) {
            // Don't attack team members (rogue fighters of a knocked-out Ironman player attack everyone)
            $rogue = (int)$defense['rogue'] === 1;
            if (!$rogue && $ship['team'] != 0 && $defense['team'] == $ship['team']) {
                continue;
            }
            if ($this->pvpBlocked((bool)$defense['is_npc'], $victimIsNpc)) {
                continue;
            }
            if (!$this->defenceMayAct($sectorId, (int)$defense['alignment'], $victimAlign)) {
                continue;
            }
            $totalEnemyFighters += $defense['quantity'];
            if ((int)$defense['quantity'] > $topQty) {
                $topQty = (int)$defense['quantity'];
                $topOwner = $rogue ? null : (int)$defense['ship_id'];
            }
        }

        if ($totalEnemyFighters == 0) {
            return $result;
        }
        $result['owner_id'] = $topOwner;

        // Fighters attack!
        $result['attacked'] = true;
        $fighterDamage = $this->calculateFighterDamage($totalEnemyFighters);

        $shieldStrength = $this->calculateShieldStrength($this->effective($ship)['shields']);
        $result['damage'] = max(0, $fighterDamage - $shieldStrength);
        $result['message'] = "Sector fighters attacked! $totalEnemyFighters fighters dealt {$result['damage']} damage!";

        return $result;
    }

    /**
     * Apply damage to ship
     */
    public function applyDamageToShip(int $shipId, int $damage, ?int $killerId = null): bool
    {
        $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $shipId]);

        if (!$ship) {
            return false;
        }

        $armorDamage = min($ship['armor_pts'], $damage);
        $newArmorPts = $ship['armor_pts'] - $armorDamage;

        // If armor is depleted, ship is destroyed
        if ($newArmorPts <= 0) {
            return $this->destroyShip($shipId, $killerId);
        }

        return $this->db->execute(
            'UPDATE ships SET armor_pts = :armor WHERE ship_id = :id',
            ['armor' => $newArmorPts, 'id' => $shipId]
        );
    }

    /**
     * Destroy a ship. $killerId: the ship (or owner of the defences or planet) that destroyed it, when known (Ironman
     * salvage claim). False when the ship was already destroyed: two attacks landing at once destroy it, drop its wreck
     * and pay for it only once (security review, issue #125).
     */
    public function destroyShip(int $shipId, ?int $killerId = null): bool
    {
        $done = $this->db->execute(
            'UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id AND ship_destroyed = FALSE',
            ['id' => $shipId]
        );
        if ($done && $this->onDestroyed) {
            ($this->onDestroyed)($shipId, $killerId);
        }
        return $done;
    }

    /** @var ?callable(int, ?int): void called after a ship is destroyed (Ironman: elimination, derelict planets, salvage) */
    private $onDestroyed = null;

    public function setOnDestroyed(callable $callback): void
    {
        $this->onDestroyed = $callback;
    }

    /**
     * Award credits for kill
     */
    public function awardKillCredits(int $winnerId, array $loser): int
    {
        // Award percentage of loser's score as credits
        $credits = (int)($loser['score'] * 0.1);

        $this->db->execute(
            'UPDATE ships SET credits = credits + :credits WHERE ship_id = :id',
            ['credits' => $credits, 'id' => $winnerId]
        );

        return $credits;
    }

    /**
     * Check and collect bounty
     */
    public function collectBounty(int $killerId, int $targetId): int
    {
        if ($this->bounties === null) {
            return 0;
        }
        return $this->bounties->claim($killerId, $targetId);
    }

    /**
     * Execute defense vs defense combat when defenses are deployed in same sector
     * Fighters attack mines, mines destroy fighters
     */
    public function defenseVsDefense(int $sectorId, int $deployingShipId): array
    {
        $result = [
            'combat_occurred' => false,
            'friendly_losses' => 0,
            'enemy_losses' => 0,
            'message' => '',
        ];

        // Starbase sectors are protected - no defense combat
        if ($this->safeStarbase($sectorId)) {
            return $result;
        }

        // Get deploying ship's team
        $ship = $this->db->fetchOne('SELECT team, is_npc FROM ships WHERE ship_id = :id', ['id' => $deployingShipId]);
        if (!$ship) {
            return $result;
        }

        // Get deploying ship's defenses in this sector
        $sql = "SELECT * FROM sector_defence
                WHERE sector_id = :sector AND ship_id = :ship AND rogue_since IS NULL
                ORDER BY quantity DESC";
        $friendlyDefenses = $this->db->fetchAll($sql, ['sector' => $sectorId, 'ship' => $deployingShipId]);

        if (empty($friendlyDefenses)) {
            return $result;
        }

        // Get enemy defenses (different owner, not same team if team is set; rogue defences are everyone's enemy)
        $sql = "SELECT sd.*, s.team, s.is_npc
                FROM sector_defence sd
                JOIN ships s ON sd.ship_id = s.ship_id
                WHERE sd.sector_id = :sector
                AND (sd.ship_id != :ship OR sd.rogue_since IS NOT NULL)
                ORDER BY sd.quantity DESC";
        $enemyDefenses = $this->db->fetchAll($sql, ['sector' => $sectorId, 'ship' => $deployingShipId]);

        if (empty($enemyDefenses)) {
            return $result;
        }

        // Filter out team members if applicable
        $realEnemies = [];
        foreach ($enemyDefenses as $defense) {
            if ($this->pvpBlocked((bool)$defense['is_npc'], (bool)$ship['is_npc'])) {
                continue;
            }
            if ($defense['rogue_since'] !== null || $ship['team'] == 0 || $defense['team'] != $ship['team']) {
                $realEnemies[] = $defense;
            }
        }

        if (empty($realEnemies)) {
            return $result;
        }

        $result['combat_occurred'] = true;

        // Combat: each side attacks the other
        foreach ($friendlyDefenses as $friendly) {
            foreach ($realEnemies as &$enemy) {
                if ($friendly['quantity'] <= 0 || $enemy['quantity'] <= 0) {
                    continue;
                }

                // Calculate damage
                $friendlyDamage = (int)($friendly['quantity'] * 0.5); // 50% effectiveness
                $enemyDamage = (int)($enemy['quantity'] * 0.5);

                // Apply damage
                $friendlyLosses = min($friendly['quantity'], $enemyDamage);
                $enemyLosses = min($enemy['quantity'], $friendlyDamage);

                // Update quantities
                $this->db->execute(
                    'UPDATE sector_defence SET quantity = quantity - :losses WHERE defence_id = :id',
                    ['losses' => $friendlyLosses, 'id' => $friendly['defence_id']]
                );

                $this->db->execute(
                    'UPDATE sector_defence SET quantity = quantity - :losses WHERE defence_id = :id',
                    ['losses' => $enemyLosses, 'id' => $enemy['defence_id']]
                );

                $result['friendly_losses'] += $friendlyLosses;
                $result['enemy_losses'] += $enemyLosses;

                // Update in-memory values
                $friendly['quantity'] -= $friendlyLosses;
                $enemy['quantity'] -= $enemyLosses;
            }
        }

        // Clean up destroyed defenses
        $this->db->execute('DELETE FROM sector_defence WHERE quantity <= 0');

        if ($result['friendly_losses'] > 0 || $result['enemy_losses'] > 0) {
            $result['message'] = "Defense combat! You lost {$result['friendly_losses']} units, enemies lost {$result['enemy_losses']} units.";
        }

        return $result;
    }
}
