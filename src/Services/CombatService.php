<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\AttackLog;
use BNT\Models\Combat;
use BNT\Models\Planet;
use BNT\Models\Ship;
use BNT\Models\ShipType;
use BNT\Models\Skill;
use BNT\Models\Universe;

/**
 * Ship, planet and defence combat. The single entry point for every attack:
 * web UI, REST API and NPCs all come through here, so starbase and FedSpace
 * rules cannot be bypassed.
 *
 * Every method returns:
 *   success  bool   - the action was carried out (turn spent) or accepted
 *   flash    string - 'message' or 'error' (for the web UI)
 *   text     string - human-readable outcome
 *   code     ?string- stable machine-readable error code when success is false
 *   data     array  - structured outcome for the API
 */
class CombatService
{
    /** Skill points for destroying a ship. */
    public const KILL_SKILL_POINTS = 3;

    /** Skill points for capturing a planet. */
    public const CAPTURE_SKILL_POINTS = 3;

    public function __construct(
        private Database $db,
        private Ship $shipModel,
        private Universe $universe,
        private Planet $planetModel,
        private Combat $combat,
        private AttackLog $attackLog,
        private Skill $skills,
        private AlignmentService $alignment,
        private SectorRules $sectors,
        private NpcEvents $events,
        private array $config,
        private ?NpcMonitor $monitor = null,
        private ?ContrabandService $contraband = null,
        private ?ProtectionService $protection = null
    ) {}

    // ------------------------------------------------------------------ ships

    private ?InfamyService $infamy = null;

    private ?AsymmetricFactions $factions = null;

    private ?PlayerAlerts $alerts = null;

    /** Messages to the player who was attacked, or whose planet was (issue #276). */
    public function setAlerts(PlayerAlerts $alerts): void
    {
        $this->alerts = $alerts;
    }

    /** Tell the owner of the attacked ship (also when it got away, or was destroyed). */
    private function alertShip(array $attacker, int $targetId, int $sector, bool $destroyed = false): void
    {
        $this->alerts?->shipAttacked($targetId, $attacker, $sector, $destroyed);
    }

    public function setInfamy(InfamyService $infamy): void
    {
        $this->infamy = $infamy;
    }

    public function setFactions(AsymmetricFactions $factions): void
    {
        $this->factions = $factions;
    }

    private ?CombatChance $chance = null;

    private ?ComponentDamage $damage = null;

    /** Chance in combat (issue #142): the settings, and where damaged components are written. */
    public function setChance(CombatChance $chance, ?ComponentDamage $damage = null): void
    {
        $this->chance = $chance;
        $this->damage = $damage;
    }

    /**
     * The rolls of a fight, or none: a seeded generator and the settings when the master switch is on, nulls when it is
     * off (the fight is then the fixed one). Without the database update that adds component damage, damage rolls are off.
     * @return array{0: ?CombatRng, 1: ?array}
     */
    private function chanceFor(): array
    {
        if ($this->chance === null || !$this->chance->enabled()) {
            return [null, null];
        }
        $settings = $this->chance->settings();
        if ($this->damage === null || !$this->damage->available()) {
            $settings['damage_enabled'] = false;
            $settings['escape_damage_pct'] = 0;
        }
        return [new CombatRng($this->chance->newSeed()), $settings];
    }

    /** Write the components a fight damaged (the ships that survived it) and add the fight's notes to its report. */
    private function applyChance(array $result, int $attackerId, int $defenderId, bool $attackerLives, bool $defenderLives): string
    {
        if (empty($result['chance'])) {
            return '';
        }
        foreach (['attacker' => [$attackerId, $attackerLives], 'defender' => [$defenderId, $defenderLives]] as $side => [$id, $lives]) {
            if ($lives && $this->damage !== null) {
                foreach ($result['damaged'][$side] as $component => $levels) {
                    $this->damage->add($id, $component, (int)$levels);
                }
            }
        }
        return $result['notes'] ? ' ' . implode(' ', $result['notes']) : '';
    }

    /** What a fight stores with its log: the seed and the inputs a replay needs (nothing for a fixed fight). */
    private function replayOf(array $result, float $damageMultiplier, float $defenseMultiplier, ?array $settings): array
    {
        if (empty($result['chance']) || $settings === null) {
            return [null, null];
        }
        return [(int)$result['seed'], ['v' => 1, 'attacker' => $result['inputs']['attacker'], 'defender' => $result['inputs']['defender'],
            'chance' => $settings, 'multipliers' => ['damage' => $damageMultiplier, 'defense' => $defenseMultiplier]]];
    }

    /** The chance details the API returns with a fight. */
    private function chanceData(array $result, ?int $logId): array
    {
        if (empty($result['chance'])) {
            return [];
        }
        return ['chance' => ['seed' => $result['seed'], 'log_id' => $logId, 'missed' => $result['missed'], 'lucky' => $result['lucky'],
            'rolls' => $result['rolls'], 'notes' => $result['notes'], 'damaged' => $result['damaged']]];
    }

    private ?PlayerCounters $counters = null;

    /** Count ships destroyed and bounties collected for the goal missions (issue #268). */
    public function setCounters(PlayerCounters $counters): void
    {
        $this->counters = $counters;
    }

    private ?DamageRanking $damageRanking = null;

    /**
     * Count fighters and planet damage for the damage ranking (issue #319). Ships destroyed are counted in
     * Combat::destroyShip, so every kill is credited once, whichever fight or defence made it.
     */
    public function setDamageRanking(DamageRanking $damageRanking): void
    {
        $this->damageRanking = $damageRanking;
    }

    private ?BadgeService $badges = null;

    /** A captain who lives through a Xenobe attack on their ship earns the Raid Survivor badge (issue #267). */
    public function setBadges(BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    public function attackShip(array $ship, int $targetId, bool $confirmEndProtection = false): array
    {
        $result = $this->fightShip($ship, $targetId, $confirmEndProtection);
        if ($this->badges !== null && $result['success'] && !empty($ship['is_npc']) && ($result['data']['outcome'] ?? '') !== 'destroyed') {
            $this->raidSurvived((int)$ship['ship_id'], $targetId);
        }
        return $result;
    }

    /**
     * An NPC attacked a ship and the fight is over: when the attacker is a Xenobe raider and the ship it attacked is still
     * flying (it won, got away, was missed, or was damaged and lived), its captain survived a raid.
     */
    private function raidSurvived(int $attackerId, int $targetId): void
    {
        $raider = $this->db->fetchOne("SELECT 1 AS x FROM npc_profiles WHERE ship_id = :id AND faction = 'xenobe'", ['id' => $attackerId]);
        $alive = $this->db->fetchOne('SELECT 1 AS x FROM ships WHERE ship_id = :id AND ship_destroyed = FALSE', ['id' => $targetId]);
        if ($raider && $alive) {
            $this->badges?->award($targetId, 'raid_survivor');
        }
    }

    private function fightShip(array $ship, int $targetId, bool $confirmEndProtection): array
    {
        $sectorId = (int)$ship['sector'];
        $flags = $this->sectors->flags($sectorId);
        if ($flags['starbase'] && !$flags['contested']) {
            return $this->refuse(AlignmentRules::SAFE_ZONE_MESSAGE, 'STARBASE_NO_COMBAT');
        }

        $target = $this->shipModel->find($targetId);
        if (!$target || $target['ship_destroyed'] || $target['on_planet']) {
            return $this->refuse('Target not found', 'TARGET_NOT_FOUND');
        }
        if ((int)$target['sector'] !== $sectorId) {
            return $this->refuse('Target is not in your sector', 'TARGET_NOT_IN_SECTOR');
        }
        if ((int)$target['ship_id'] === (int)$ship['ship_id']) {
            return $this->refuse('You cannot attack yourself', 'INVALID_TARGET');
        }
        if ((int)$ship['team'] !== 0 && (int)$target['team'] === (int)$ship['team']) {
            return $this->refuse('You cannot attack your team members', 'TEAM_MEMBER');
        }
        if ($this->sectors->noPvp() && empty($ship['is_npc']) && empty($target['is_npc'])) {
            return $this->refuse($this->sectors->noPvpMessage(), 'PVP_OFF');
        }
        if ((int)$ship['turns'] < 1) {
            return $this->refuse('Not enough turns', 'INSUFFICIENT_TURNS');
        }

        // Newbie protection: protected ships cannot be attacked; a protected attacker must accept losing it.
        if ($this->protection) {
            if ($this->protection->isProtected($target)) {
                return $this->refuse('That ship is under newbie protection', 'PROTECTED_TARGET');
            }
            if ($this->protection->isProtected($ship) && !$confirmEndProtection) {
                return $this->refuse('Attacking will end your newbie protection. Confirm to continue.', 'PROTECTION_CONFIRM');
            }
        }

        $attackerProfile = $this->alignment->profile((int)$ship['ship_id']) + ['sector' => $sectorId];
        $targetProfile = $this->alignment->profile($targetId);
        $inFed = $this->alignment->enabled() && $flags['federation'];
        $decision = $this->alignment->rules()->combatDecision(
            ['alignment' => (int)$ship['alignment'],
             'is_police' => !empty($attackerProfile['is_npc']) && ($attackerProfile['faction'] ?? null) === 'police'],
            ['alignment' => (int)$target['alignment'], 'wanted' => $this->alignment->isWanted($target)],
            false,
            $inFed
        );
        if (!$decision['allowed']) {
            return $this->refuse($decision['message'], 'FEDSPACE_PROTECTED');
        }
        $offence = $decision['fedspace_offence'];
        if (!empty($attackerProfile['is_npc']) && !empty($targetProfile['is_npc'])
            && ($attackerProfile['faction'] ?? null) === ($targetProfile['faction'] ?? null)) {
            // NPCs never fight their own faction: refuse and raise an anomaly alert for the admins.
            $this->monitor?->friendlyFire($attackerProfile, $targetProfile);
            return $this->refuse('You cannot attack a member of your own faction', 'FACTION_LOYALTY');
        }

        $this->protection?->onAggressiveAction($ship);

        $skills = $this->skills->getSkills((int)$ship['ship_id']);
        $combatSkillMultiplier = $this->skills->getCombatMultiplier($skills['combat']);
        $shipTypeCombatMultiplier = ShipType::getCombatMultiplier($ship['ship_type']);

        [$rng, $chanceSettings] = $this->chanceFor();
        $result = $this->combat->shipVsShip($ship, $target, $rng, $chanceSettings);
        $base = [
            'target_id' => $targetId,
            'attacker_alignment_tier' => $this->alignment->rules()->label((int)$ship['alignment']),
        ];

        // Emergency Warp Drive: defender jumps away
        if (!$result['escaped'] && ($target['dev_emerwarp'] ?? 0) > 0) {
            $randomSector = $this->universe->getRandomSector((int)$target['sector']);
            if ($randomSector) {
                $this->shipModel->update($targetId, [
                    'sector' => $randomSector,
                    'dev_emerwarp' => max(0, ($target['dev_emerwarp'] ?? 0) - 1),
                ]);
                Docking::undock($this->db, $targetId);   // the warp takes the ship away from any starbase (issue #297)
                $this->db->execute(
                    'INSERT INTO logs (ship_id, log_type, log_data, logged_at) VALUES (:ship_id, 100, :log_data, NOW())',
                    ['ship_id' => $targetId, 'log_data' => json_encode([
                        'action' => 'emergency_warp_activated',
                        'from_sector' => (int)$target['sector'],
                        'to_sector' => $randomSector,
                        'attacker_id' => (int)$ship['ship_id'],
                        'attacker_name' => $ship['character_name'],
                        'reason' => 'Attacked by another player',
                    ])]
                );
                $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], $targetId,
                    $target['character_name'], 'ship', 'escaped', 0, $sectorId);
                $this->alignment->recordShipAttack($attackerProfile, $targetProfile, false, $inFed, $offence);
                $this->events->queue($targetId, 'attacked', ['by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'],
                    'hull_lost_pct' => 0, 'sector' => $sectorId]);
                $this->alertShip($ship, $targetId, $sectorId);
                return $this->ok("Target activated Emergency Warp Drive and escaped to Sector $randomSector!", 'message',
                    $base + ['outcome' => 'escaped']);
            }
        }

        // Skill and ship-type multipliers on damage dealt: destruction is decided again on the scaled damage, by the same
        // rule as Combat::shipVsShip (remaining armour points, not the armour upgrade level).
        $total = $combatSkillMultiplier * $shipTypeCombatMultiplier;
        $defenseMultiplier = ShipType::getDefenseMultiplier($ship['ship_type']);
        $result = $this->combat->scaleResult($result, $target, $total, $defenseMultiplier);
        [$seed, $replay] = $this->replayOf($result, $total, $defenseMultiplier, $chanceSettings);

        $this->shipModel->useTurns((int)$ship['ship_id'], 1);

        if ($result['escaped']) {
            $logId = $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], $targetId,
                $target['character_name'], 'ship', 'escaped', 0, $sectorId, $seed, $replay);
            $notes = $this->applyChance($result, (int)$ship['ship_id'], $targetId, true, true);
            $this->alignment->recordShipAttack($attackerProfile, $targetProfile, false, $inFed, $offence);
            $this->events->queue($targetId, 'attacked', ['by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'],
                'hull_lost_pct' => 0, 'sector' => $sectorId]);
            $this->alertShip($ship, $targetId, $sectorId);
            return $this->ok($result['message'] . $notes, 'error', $base + ['outcome' => 'escaped'] + $this->chanceData($result, $logId));
        }

        if ($result['torpedos_used'] > 0) {
            $this->shipModel->update((int)$ship['ship_id'], ['torps' => $ship['torps'] - $result['torpedos_used']]);
        }
        $this->shipModel->update((int)$ship['ship_id'], ['ship_fighters' => $ship['ship_fighters'] - $result['fighters_lost_attacker']]);
        $this->shipModel->update($targetId, ['ship_fighters' => max(0, $target['ship_fighters'] - $result['fighters_lost_defender'])]);
        // Each side is credited with the fighters it shot down, no more than the other ship actually carried.
        $this->damageRanking?->fightersDestroyed((int)$ship['ship_id'], min((int)$result['fighters_lost_defender'], (int)$target['ship_fighters']));
        $this->damageRanking?->fightersDestroyed($targetId, min((int)$result['fighters_lost_attacker'], (int)$ship['ship_fighters']));
        if ($result['attacker_damage'] > 0) {
            $this->combat->applyDamageToShip((int)$ship['ship_id'], $result['attacker_damage'], $targetId);
        }

        $hullPct = (int)min(100, round(100 * $result['defender_damage'] / max(1, (int)$target['armor_pts'])));

        if ($result['defender_destroyed']) {
            if (!$this->combat->destroyShip($targetId, (int)$ship['ship_id'])) {
                // Another attack destroyed it a moment earlier: that one is paid for the kill, not this one.
                return $this->refuse('Your target was destroyed by someone else first', 'TARGET_GONE');
            }
            $credits = $this->combat->awardKillCredits((int)$ship['ship_id'], $target);
            $bounty = $this->combat->collectBounty((int)$ship['ship_id'], $targetId);
            $this->counters?->increment((int)$ship['ship_id'], PlayerCounters::SHIPS_DESTROYED);
            if ($bounty > 0) {
                $this->counters?->increment((int)$ship['ship_id'], PlayerCounters::BOUNTIES_COLLECTED);
            }
            $looted = $this->contraband?->lootOnKill((int)$ship['ship_id'], $targetId) ?? 0;
            $text = "Target destroyed! You earned $credits credits";
            if ($bounty > 0) {
                $text .= " + $bounty bounty";
            }
            $text .= ' = ' . ($credits + $bounty) . ' total!';
            if ($looted > 0) {
                $text .= " You salvaged $looted " . $this->contraband->name() . '.';
            }
            $infamy = $this->infamy?->kill($ship, $target, $bounty) ?? 0;
            if ($infamy > 0) {
                $text .= " +$infamy Infamy.";
            }
            $logId = $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], $targetId,
                $target['character_name'], 'ship', 'destroyed', $result['defender_damage'], $sectorId, $seed, $replay);
            $text .= $this->applyChance($result, (int)$ship['ship_id'], $targetId, true, false);
            $this->skills->awardSkillPoints((int)$ship['ship_id'], self::KILL_SKILL_POINTS);
            $this->alignment->recordShipAttack($attackerProfile, $targetProfile, true, $inFed, $offence);
            $this->events->queue($targetId, 'attacked', ['by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'],
                'hull_lost_pct' => 100, 'sector' => $sectorId, 'destroyed' => true]);
            $this->alertShip($ship, $targetId, $sectorId, true);
            return $this->ok($text, 'message', $base + ['outcome' => 'destroyed', 'credits' => $credits, 'bounty' => $bounty,
                'contraband_looted' => $looted, 'infamy' => $infamy, 'damage' => $result['defender_damage']] + $this->chanceData($result, $logId));
        }

        if ($result['defender_damage'] > 0) {
            $this->combat->applyDamageToShip($targetId, $result['defender_damage'], (int)$ship['ship_id']);
        }
        $missed = !empty($result['missed']) && $result['defender_damage'] === 0;
        $logId = $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], $targetId,
            $target['character_name'], 'ship', $missed ? 'failure' : 'success', $result['defender_damage'], $sectorId, $seed, $replay);
        $notes = $this->applyChance($result, (int)$ship['ship_id'], $targetId, true, true);
        $this->alignment->recordShipAttack($attackerProfile, $targetProfile, false, $inFed, $offence);
        $this->events->queue($targetId, 'attacked', ['by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'],
            'hull_lost_pct' => $hullPct, 'sector' => $sectorId]);
        $this->alertShip($ship, $targetId, $sectorId);
        return $this->ok($result['message'] . " Damage dealt: {$result['defender_damage']}" . $notes, 'message',
            $base + ['outcome' => $missed ? 'missed' : 'damaged', 'damage' => $result['defender_damage']] + $this->chanceData($result, $logId));
    }

    // ---------------------------------------------------------------- planets

    public function attackPlanet(array $ship, int $planetId, bool $confirmEndProtection = false): array
    {
        $target = $this->planetTarget($ship, $planetId, $confirmEndProtection, 5, 'Need at least 5 turns to attack a planet');
        if (isset($target['refusal'])) {
            return $target['refusal'];
        }
        ['planet' => $planet, 'sector' => $sectorId, 'owner_id' => $ownerId, 'attacker' => $attackerProfile,
         'in_fed' => $inFed, 'offence' => $offence] = $target;
        if (empty($planet['derelict'])) {
            $this->protection?->onAggressiveAction($ship);
        }

        $skills = $this->skills->getSkills((int)$ship['ship_id']);
        $total = $this->skills->getCombatMultiplier($skills['combat']) * ShipType::getCombatMultiplier($ship['ship_type']);

        // The multiplier goes in before the planet's defence is checked, so it can decide the fight.
        $result = $this->combat->shipVsPlanet($ship, $planet, $total);
        $defenseMultiplier = ShipType::getDefenseMultiplier($ship['ship_type']);
        if ($defenseMultiplier != 1.0 && $result['ship_damage'] > 0) {
            $result['ship_damage'] = (int)($result['ship_damage'] / $defenseMultiplier);
        }

        $this->shipModel->useTurns((int)$ship['ship_id'], 5);
        if ($result['torpedos_used'] > 0) {
            $this->shipModel->update((int)$ship['ship_id'], ['torps' => $ship['torps'] - $result['torpedos_used']]);
        }
        if ($result['fighters_lost_ship'] > 0) {
            $this->shipModel->update((int)$ship['ship_id'], ['ship_fighters' => $ship['ship_fighters'] - $result['fighters_lost_ship']]);
        }
        if ($result['fighters_lost_planet'] > 0) {
            $this->planetModel->update($planetId, ['fighters' => max(0, $planet['fighters'] - $result['fighters_lost_planet'])]);
            $this->damageRanking?->planetDamage((int)$ship['ship_id'], min((int)$result['fighters_lost_planet'], max(0, (int)$planet['fighters'])));
        }
        if ($result['ship_damage'] > 0) {
            $this->combat->applyDamageToShip((int)$ship['ship_id'], $result['ship_damage'], (int)($planet['owner'] ?? 0) ?: null);
        }

        $captured = false;
        if ($result['planet_captured']) {
            $this->planetModel->capture($planetId, (int)$ship['ship_id']);
            $this->damageRanking?->planetTaken((int)$ship['ship_id']);
            $this->skills->awardSkillPoints((int)$ship['ship_id'], self::CAPTURE_SKILL_POINTS);
            $text = 'Planet captured!';
            $flash = 'message';
            $resultType = 'destroyed';
            $damage = (int)$result['damage_dealt'];
            $captured = true;
        } elseif ($result['success']) {
            // Only a defeated planet loses its base; "damaged but defenses hold" keeps it.
            if ($planet['base'] && !empty($result['base_destroyed'])) {
                $this->planetModel->update($planetId, ['base' => false]);
            }
            $text = $result['message'];
            $flash = 'message';
            $resultType = 'success';
            $damage = (int)$result['damage_dealt'];
        } else {
            $text = $result['message'];
            $flash = 'error';
            $resultType = 'failure';
            $damage = 0;
        }

        $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], $ownerId > 0 ? $ownerId : null,
            $planet['planet_name'] ?? "Planet {$planetId}", 'planet', $resultType, $damage, $sectorId);

        $infamy = 0;
        if ($captured || !empty($result['base_destroyed'])) {
            $infamy = $this->infamy?->raid($ship, $ownerId, $captured) ?? 0;
            if ($infamy > 0) {
                $text .= " +$infamy Infamy.";
            }
        }
        if ($captured) {
            $this->alignment->recordPlanetCapture($attackerProfile, $ownerId > 0 ? $ownerId : null, $inFed, $offence);
            if ($ownerId > 0) {
                $this->events->queue($ownerId, 'planet_lost', ['planet_id' => $planetId, 'planet_name' => $planet['planet_name'],
                    'by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'], 'sector' => $sectorId]);
                $this->alerts?->planetCaptured($ownerId, $ship, (string)($planet['planet_name'] ?? "Planet $planetId"), $sectorId);
            }
        } elseif ($offence) {
            $this->alignment->fedspaceOffence($attackerProfile, $ownerId > 0 ? $ownerId : null);
        }
        if (!$captured && $ownerId > 0) {
            $this->events->queue($ownerId, 'planet_attacked', ['planet_id' => $planetId, 'planet_name' => $planet['planet_name'],
                'by' => (int)$ship['ship_id'], 'by_name' => $ship['character_name'], 'sector' => $sectorId]);
            $this->alerts?->planetAttacked($ownerId, $ship, (string)($planet['planet_name'] ?? "Planet $planetId"), $sectorId);
        }
        return $this->ok($text, $flash, ['outcome' => $resultType, 'captured' => $captured, 'damage' => $damage, 'planet_id' => $planetId,
            'infamy' => $infamy]);
    }

    /** SOFA settings (combat.sofa_*), with the defaults the planet attack uses for planet beams. */
    private function sofa(string $key, int|bool $default): int|bool
    {
        return $this->config['combat'][$key] ?? $default;
    }

    public function sofaEnabled(): bool
    {
        return (bool)$this->sofa('sofa_enabled', true);
    }

    public function sofaTurnCost(): int
    {
        return max(1, (int)$this->sofa('sofa_turn_cost', 1));
    }

    /**
     * SOFA (sub-orbital fighter attack): launch fighters at a planet to wear down its fighters before a full attack.
     * The planet's beams shoot down attacking fighters first (one per beam, limited by the planet's energy, which they
     * use up); the rest destroy the planet's fighters one for one; survivors return to the ship. The ship itself is not
     * engaged, so it takes no damage, and a bombing run never captures the planet or harms its base.
     *
     * $fighters = 0 launches every fighter the ship carries.
     */
    public function bombPlanet(array $ship, int $planetId, int $fighters = 0, bool $confirmEndProtection = false): array
    {
        if (!$this->sofaEnabled()) {
            return $this->refuse('Fighter bombing is turned off in this game', 'SOFA_DISABLED');
        }
        if ($fighters < 0) {
            return $this->refuse('Launch a positive number of fighters', 'INVALID_AMOUNT');
        }
        $cost = $this->sofaTurnCost();
        $target = $this->planetTarget($ship, $planetId, $confirmEndProtection, $cost,
            "Need at least $cost turn" . ($cost === 1 ? '' : 's') . ' for a bombing run');
        if (isset($target['refusal'])) {
            return $target['refusal'];
        }
        ['planet' => $planet, 'sector' => $sectorId, 'owner_id' => $ownerId, 'offence' => $offence,
         'attacker' => $attackerProfile] = $target;
        $shipId = (int)$ship['ship_id'];
        if ((int)$ship['ship_fighters'] <= 0) {
            return $this->refuse('You have no fighters to launch', 'NO_FIGHTERS');
        }
        if (empty($planet['derelict'])) {
            $this->protection?->onAggressiveAction($ship);
        }

        $this->db->beginTransaction();
        try {
            $fresh = $this->db->fetchOne('SELECT ship_fighters FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $planet = $this->db->fetchOne('SELECT * FROM planets WHERE planet_id = :p FOR UPDATE', ['p' => $planetId]);
            $carried = (int)($fresh['ship_fighters'] ?? 0);
            $sent = $fighters > 0 ? min($fighters, $carried) : $carried;
            if ($sent <= 0 || !$planet) {
                $this->db->rollback();
                return $this->refuse('You have no fighters to launch', 'NO_FIGHTERS');
            }
            $beams = min((int)$this->sofa($planet['base'] ? 'sofa_base_beams' : 'sofa_planet_beams', $planet['base'] ? 500 : 100),
                max(0, (int)$planet['energy']));
            $shotDown = min($beams, $sent);
            $left = $sent - $shotDown;
            $destroyed = min($left, max(0, (int)$planet['fighters']));
            $returned = $left - $destroyed;
            $lost = $shotDown + $destroyed;

            $this->db->execute('UPDATE planets SET fighters = fighters - :f, energy = energy - :e WHERE planet_id = :p',
                ['f' => $destroyed, 'e' => $shotDown, 'p' => $planetId]);
            $this->db->execute('UPDATE ships SET ship_fighters = ship_fighters - :l WHERE ship_id = :id', ['l' => $lost, 'id' => $shipId]);
            $this->damageRanking?->planetDamage($shipId, $destroyed);   // in the same transaction as the bombing run
            $this->shipModel->useTurns($shipId, $cost);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        $planetFightersLeft = (int)$planet['fighters'] - $destroyed;
        $name = (string)($planet['planet_name'] ?? "Planet $planetId");
        $this->attackLog->logAttack($shipId, $ship['character_name'], $ownerId > 0 ? $ownerId : null, $name, 'planet',
            $destroyed > 0 ? 'success' : 'failure', $destroyed, $sectorId);
        if ($offence) {
            $this->alignment->fedspaceOffence($attackerProfile, $ownerId > 0 ? $ownerId : null);
        }
        if ($ownerId > 0) {
            $this->events->queue($ownerId, 'planet_attacked', ['planet_id' => $planetId, 'planet_name' => $name, 'sofa' => true,
                'fighters_lost' => $destroyed, 'by' => $shipId, 'by_name' => $ship['character_name'], 'sector' => $sectorId]);
            $this->alerts?->planetAttacked($ownerId, $ship, $name, $sectorId);
        }

        $text = sprintf('You launched %s fighters at %s. Planet beams shot down %s; your fighters destroyed %s planet fighters%s; %s returned to your ship.',
            number_format($sent), $name, number_format($shotDown), number_format($destroyed),
            $planetFightersLeft > 0 ? ' (' . number_format($planetFightersLeft) . ' left)' : ' (none left)', number_format($returned));
        return $this->ok($text, $destroyed > 0 ? 'message' : 'error', [
            'outcome' => $destroyed > 0 ? 'success' : 'failure', 'planet_id' => $planetId, 'fighters_sent' => $sent,
            'shot_down' => $shotDown, 'planet_fighters_destroyed' => $destroyed, 'fighters_returned' => $returned,
            'planet_fighters_left' => $planetFightersLeft, 'planet_energy_used' => $shotDown, 'turns_used' => $cost,
        ]);
    }

    /**
     * Checks shared by every attack on a planet: starbase safe zone, same sector, not your own, turns, newbie protection,
     * team mates and the FedSpace / alignment decision. Returns ['refusal' => result] or the attack context.
     */
    private function planetTarget(array $ship, int $planetId, bool $confirmEndProtection, int $turns, string $turnsMessage): array
    {
        $sectorId = (int)$ship['sector'];
        $flags = $this->sectors->flags($sectorId);
        if ($flags['starbase'] && !$flags['contested']) {
            return ['refusal' => $this->refuse(AlignmentRules::SAFE_ZONE_MESSAGE, 'STARBASE_NO_COMBAT')];
        }
        $planet = $this->planetModel->find($planetId);
        if (!$planet) {
            return ['refusal' => $this->refuse('Planet not found', 'PLANET_NOT_FOUND')];
        }
        if ((int)$planet['sector_id'] !== $sectorId) {
            return ['refusal' => $this->refuse('Planet is not in your sector', 'PLANET_NOT_IN_SECTOR')];
        }
        if ((int)$planet['owner'] === (int)$ship['ship_id']) {
            return ['refusal' => $this->refuse('You cannot attack your own planet', 'INVALID_TARGET')];
        }
        if ((int)$ship['turns'] < $turns) {
            return ['refusal' => $this->refuse($turnsMessage, 'INSUFFICIENT_TURNS')];
        }

        if ($this->protection) {
            if ($this->protection->isPlanetProtected($planet)) {
                return ['refusal' => $this->refuse('That planet is under newbie protection', 'PROTECTED_TARGET')];
            }
            if ($this->protection->isProtected($ship)) {
                if ($this->protection->hostileDefencesIn($sectorId, $ship)) {
                    return ['refusal' => $this->refuse('A protected ship cannot claim or capture a planet in a sector where another player has defences', 'PROTECTED_NO_DEFENCE_WALL')];
                }
                // A derelict planet (Ironman) belongs to nobody: fighting it does not end newbie protection.
                if (!$confirmEndProtection && empty($planet['derelict'])) {
                    return ['refusal' => $this->refuse('Attacking will end your newbie protection. Confirm to continue.', 'PROTECTION_CONFIRM')];
                }
            }
        }

        $ownerId = $planet['owner'] !== null ? (int)$planet['owner'] : 0;
        $ownerProfile = $ownerId > 0 ? $this->alignment->profile($ownerId) : null;
        if ($ownerProfile && $this->sectors->noPvp() && empty($ship['is_npc']) && empty($ownerProfile['is_npc'])) {
            return ['refusal' => $this->refuse($this->sectors->noPvpMessage(), 'PVP_OFF')];
        }
        if ($ownerProfile && (int)$ship['team'] !== 0 && (int)$ownerProfile['team'] === (int)$ship['team']) {
            return ['refusal' => $this->refuse('You cannot attack your team members', 'TEAM_MEMBER')];
        }
        // Asymmetric Factions: a Capital cannot be attacked while its side holds any of its relays.
        if ($this->factions && ($shield = $this->factions->shielded($planet))) {
            return ['refusal' => $this->refuse($shield, 'CAPITAL_SHIELDED')];
        }
        $attackerProfile = $this->alignment->profile((int)$ship['ship_id']) + ['sector' => $sectorId];
        $inFed = $this->alignment->enabled() && $flags['federation'];
        $decision = $this->alignment->rules()->combatDecision(
            ['alignment' => (int)$ship['alignment'],
             'is_police' => !empty($attackerProfile['is_npc']) && ($attackerProfile['faction'] ?? null) === 'police'],
            $ownerProfile ? ['alignment' => (int)$ownerProfile['alignment'], 'wanted' => $this->alignment->isWanted($ownerProfile)] : null,
            false,
            $inFed
        );
        if (!$decision['allowed']) {
            return ['refusal' => $this->refuse($decision['message'], 'FEDSPACE_PROTECTED')];
        }
        $offence = $decision['fedspace_offence'];
        return ['planet' => $planet, 'sector' => $sectorId, 'owner_id' => $ownerId, 'owner' => $ownerProfile,
            'attacker' => $attackerProfile, 'in_fed' => $inFed, 'offence' => $offence];
    }

    // -------------------------------------------------------------- defences

    /** @param string $type 'F' fighters or 'M' mines (mines use the torpedo stock, as in the web UI) */
    public function deployDefence(array $ship, string $type, int $quantity, bool $confirmEndProtection = false): array
    {
        $sectorId = (int)$ship['sector'];
        $flags = $this->sectors->flags($sectorId);
        if ($flags['starbase'] && !$flags['contested']) {
            return $this->refuse('Defenses cannot be deployed in starbase sectors', 'STARBASE_NO_DEFENCES');
        }
        if (!in_array($type, ['F', 'M'], true)) {
            return $this->refuse('Invalid defense type', 'INVALID_DEFENCE_TYPE');
        }
        if ($quantity <= 0) {
            return $this->refuse('Quantity must be positive', 'INVALID_QUANTITY');
        }
        if ($this->alignment->enabled() && $flags['federation']
            && !$this->alignment->rules()->mayDeployInFedSpace((int)$ship['alignment'])) {
            return $this->refuse('Sector defences cannot be deployed in Federation space by outlaws', 'FEDSPACE_NO_DEFENCES');
        }
        $name = $type === 'F' ? 'fighters' : 'mines';
        $column = $type === 'F' ? 'ship_fighters' : 'torps';
        if ((int)$ship[$column] < $quantity) {
            return $this->refuse("Not enough $name", 'INSUFFICIENT_STOCK');
        }

        // Sector defences are hostile acts: a protected ship must accept losing protection to deploy them.
        if ($this->protection && $this->protection->isProtected($ship)) {
            if (!$confirmEndProtection) {
                return $this->refuse('Deploying sector defences will end your newbie protection. Confirm to continue.', 'PROTECTION_CONFIRM');
            }
            $this->protection->onAggressiveAction($ship);
        }

        $existing = $this->db->fetchOne(
            'SELECT * FROM sector_defence WHERE sector_id = :sector AND ship_id = :ship AND defence_type = :type AND rogue_since IS NULL',
            ['sector' => $sectorId, 'ship' => $ship['ship_id'], 'type' => $type]
        );
        if ($existing) {
            $this->db->execute('UPDATE sector_defence SET quantity = quantity + :qty WHERE defence_id = :id',
                ['qty' => $quantity, 'id' => $existing['defence_id']]);
        } else {
            $this->db->execute('INSERT INTO sector_defence (ship_id, sector_id, defence_type, quantity) VALUES (:ship, :sector, :type, :qty)',
                ['ship' => $ship['ship_id'], 'sector' => $sectorId, 'type' => $type, 'qty' => $quantity]);
        }
        $this->shipModel->update((int)$ship['ship_id'], [$column => $ship[$column] - $quantity]);

        $text = "Deployed $quantity $name in this sector";
        $dvd = $this->combat->defenseVsDefense($sectorId, (int)$ship['ship_id']);
        if ($dvd['combat_occurred']) {
            $text = "Deployed $quantity $name. " . $dvd['message'];
            $this->attackLog->logAttack((int)$ship['ship_id'], $ship['character_name'], null, null, 'defense',
                ($dvd['success'] ?? true) ? 'success' : 'failure', $dvd['damage_dealt'] ?? 0, $sectorId);
        }
        return $this->ok($text, 'message', ['deployed' => $quantity, 'type' => $type]);
    }

    // ---------------------------------------------------------------- helpers

    private function refuse(string $text, string $code): array
    {
        return ['success' => false, 'flash' => 'error', 'text' => $text, 'code' => $code, 'data' => []];
    }

    private function ok(string $text, string $flash, array $data): array
    {
        return ['success' => true, 'flash' => $flash, 'text' => $text, 'code' => null, 'data' => $data];
    }
}
