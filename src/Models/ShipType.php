<?php

declare(strict_types=1);

namespace BNT\Models;

/**
 * Ship Type definitions and bonuses
 *
 * Six ship classes with different strengths:
 * - Scout: Fast, cheap turns, but weak and small cargo
 * - Merchant: Large cargo, but slow and weak in combat
 * - Warship: Superior combat, but expensive and small cargo
 * - Balanced: Average in all aspects (default)
 * - Phantom: stealth; its cloak counts CLOAK/SENSOR bonus levels higher (issue #84)
 * - Seeker: detection; its sensors count that many levels higher (issue #84)
 *
 * Each class also has its own highest level per component (caps(): strengths 50, weak spots 35-45), which admins can
 * change under ship_types.caps in config/local.php.
 */
class ShipType
{
    public const SCOUT = 'scout';
    public const MERCHANT = 'merchant';
    public const WARSHIP = 'warship';
    public const BALANCED = 'balanced';
    public const PHANTOM = 'phantom';
    public const SEEKER = 'seeker';

    public const TYPES = [
        self::SCOUT,
        self::MERCHANT,
        self::WARSHIP,
        self::BALANCED,
        self::PHANTOM,
        self::SEEKER,
    ];

    /** Levels a Phantom's cloak and a Seeker's sensors count above what is fitted. */
    public const STEALTH_BONUS = 5;

    /**
     * The highest level each class can reach per component (Upgrade::MAX_LEVEL is the ceiling for all). Strengths at
     * 50, weak spots at 35-45. Admins can override any number under ship_types.caps.<type>.<component>.
     */
    public const CAPS = [
        self::SCOUT => ['hull' => 35, 'engines' => 50, 'power' => 45, 'computer' => 50, 'sensors' => 50,
            'beams' => 40, 'torp_launchers' => 40, 'shields' => 40, 'armor' => 35, 'cloak' => 50],
        self::MERCHANT => ['hull' => 50, 'engines' => 45, 'power' => 50, 'computer' => 50, 'sensors' => 45,
            'beams' => 35, 'torp_launchers' => 35, 'shields' => 45, 'armor' => 45, 'cloak' => 40],
        self::WARSHIP => ['hull' => 45, 'engines' => 45, 'power' => 50, 'computer' => 45, 'sensors' => 45,
            'beams' => 50, 'torp_launchers' => 50, 'shields' => 50, 'armor' => 50, 'cloak' => 35],
        self::BALANCED => ['hull' => 45, 'engines' => 45, 'power' => 45, 'computer' => 45, 'sensors' => 45,
            'beams' => 45, 'torp_launchers' => 45, 'shields' => 45, 'armor' => 45, 'cloak' => 45],
        self::PHANTOM => ['hull' => 35, 'engines' => 50, 'power' => 45, 'computer' => 45, 'sensors' => 50,
            'beams' => 35, 'torp_launchers' => 35, 'shields' => 40, 'armor' => 35, 'cloak' => 50],
        self::SEEKER => ['hull' => 40, 'engines' => 45, 'power' => 45, 'computer' => 50, 'sensors' => 50,
            'beams' => 40, 'torp_launchers' => 40, 'shields' => 40, 'armor' => 40, 'cloak' => 40],
    ];

    /** The highest level this class can reach on a component, with the admin's override (ship_types.caps). */
    public static function cap(string $type, string $component, array $config = []): int
    {
        $type = self::isValid($type) ? $type : self::BALANCED;
        $cap = $config['ship_types']['caps'][$type][$component] ?? (self::CAPS[$type][$component] ?? Upgrade::MAX_LEVEL);
        return max(0, min(Upgrade::MAX_LEVEL, (int)$cap));
    }

    /** Every component's cap for this class. @return array<string,int> */
    public static function caps(string $type, array $config = []): array
    {
        $out = [];
        foreach (array_keys(self::CAPS[self::BALANCED]) as $component) {
            $out[$component] = self::cap($type, $component, $config);
        }
        return $out;
    }

    /** Cloak level as it counts against sensors (a Phantom's is higher). */
    public static function effectiveCloak(array $ship): int
    {
        return (int)($ship['cloak'] ?? 0) + (int)(self::getInfo((string)($ship['ship_type'] ?? self::BALANCED))['cloak_bonus'] ?? 0);
    }

    /** Sensor level as it counts against cloaks (a Seeker's is higher). */
    public static function effectiveSensors(array $ship): int
    {
        return (int)($ship['sensors'] ?? 0) + (int)(self::getInfo((string)($ship['ship_type'] ?? self::BALANCED))['sensor_bonus'] ?? 0);
    }

    /** SQL for a ship row's effective cloak, e.g. effectiveCloakSql('s'). */
    public static function effectiveCloakSql(string $alias): string
    {
        $cases = '';
        foreach (self::TYPES as $type) {
            $bonus = (int)(self::getInfo($type)['cloak_bonus'] ?? 0);
            if ($bonus !== 0) {
                $cases .= " WHEN '$type' THEN $bonus";
            }
        }
        $base = "COALESCE($alias.cloak, 0)";
        return $cases === '' ? $base : "($base + CASE $alias.ship_type$cases ELSE 0 END)";
    }

    /**
     * Get ship type information
     */
    public static function getInfo(string $type): array
    {
        $types = [
            self::SCOUT => [
                'name' => 'Scout',
                'description' => 'Fast and efficient. Excels at exploration and evasion.',
                'cargo_multiplier' => 0.7,      // 70% cargo capacity
                'turn_cost_multiplier' => 0.5,  // 50% turn costs (moves cost half as much)
                'combat_multiplier' => 0.8,     // 80% combat damage
                'defense_multiplier' => 0.7,    // 70% armor/shields
                'speed_bonus' => 1.5,           // 50% faster movement
                'icon' => '🚀',
                'color' => '#3498db'
            ],
            self::MERCHANT => [
                'name' => 'Merchant',
                'description' => 'Massive cargo holds. Built for trading and profit.',
                'cargo_multiplier' => 2.0,      // 200% cargo capacity
                'turn_cost_multiplier' => 1.2,  // 120% turn costs (moves cost more)
                'combat_multiplier' => 0.6,     // 60% combat damage
                'defense_multiplier' => 0.8,    // 80% armor/shields
                'speed_bonus' => 0.8,           // 20% slower movement
                'icon' => '🚢',
                'color' => '#2ecc71'
            ],
            self::WARSHIP => [
                'name' => 'Warship',
                'description' => 'Built for combat. Dominates in battle.',
                'cargo_multiplier' => 0.6,      // 60% cargo capacity
                'turn_cost_multiplier' => 1.5,  // 150% turn costs (expensive to move)
                'combat_multiplier' => 1.5,     // 150% combat damage
                'defense_multiplier' => 1.4,    // 140% armor/shields
                'speed_bonus' => 0.9,           // 10% slower movement
                'icon' => '⚔️',
                'color' => '#e74c3c'
            ],
            self::BALANCED => [
                'name' => 'Balanced',
                'description' => 'Well-rounded ship. Good at everything, master of nothing.',
                'cargo_multiplier' => 1.0,      // 100% cargo capacity
                'turn_cost_multiplier' => 1.0,  // 100% turn costs (normal)
                'combat_multiplier' => 1.0,     // 100% combat damage
                'defense_multiplier' => 1.0,    // 100% armor/shields
                'speed_bonus' => 1.0,           // Normal movement speed
                'icon' => '🛸',
                'color' => '#95a5a6'
            ],
            self::PHANTOM => [
                'name' => 'Phantom',
                'description' => 'Built to go unseen. Its cloak hides it from scans and pursuit.',
                'cargo_multiplier' => 0.8,      // 80% cargo capacity
                'turn_cost_multiplier' => 0.8,  // 80% turn costs
                'combat_multiplier' => 0.7,     // 70% combat damage
                'defense_multiplier' => 0.8,    // 80% armor/shields
                'speed_bonus' => 1.2,           // 20% faster movement
                'cloak_bonus' => self::STEALTH_BONUS,
                'icon' => '👻',
                'color' => '#9b59b6'
            ],
            self::SEEKER => [
                'name' => 'Seeker',
                'description' => 'Built to find. Its sensors see through cloaks and stop them escaping.',
                'cargo_multiplier' => 1.0,      // 100% cargo capacity
                'turn_cost_multiplier' => 1.0,  // 100% turn costs
                'combat_multiplier' => 0.8,     // 80% combat damage
                'defense_multiplier' => 0.9,    // 90% armor/shields
                'speed_bonus' => 1.0,           // Normal movement speed
                'sensor_bonus' => self::STEALTH_BONUS,
                'icon' => '🔭',
                'color' => '#f39c12'
            ]
        ];

        return $types[$type] ?? $types[self::BALANCED];
    }

    /**
     * Get all ship types with their info
     */
    public static function getAllTypes(): array
    {
        $result = [];
        foreach (self::TYPES as $type) {
            $result[$type] = self::getInfo($type);
        }
        return $result;
    }

    /**
     * Validate ship type
     */
    public static function isValid(string $type): bool
    {
        return in_array($type, self::TYPES);
    }

    /**
     * Get cargo capacity for ship type
     */
    public static function getCargoCapacity(string $type, int $baseCapacity): int
    {
        $info = self::getInfo($type);
        return (int)($baseCapacity * $info['cargo_multiplier']);
    }

    /** Turns one warp jump costs this ship type on average (Scout 0.5, Merchant 1.2, Warship 1.5). */
    public static function turnsPerJump(string $type): float
    {
        return (float)self::getInfo($type)['turn_cost_multiplier'];
    }

    /**
     * What $jumps warp jumps cost, with fractions carried over between moves.
     *
     * Turns are whole numbers, so a jump is paid for in whole turns and any part of a turn paid but not used is kept
     * as credit on the ship (ships.turn_credit, hundredths of a turn) for the next jump. A Scout pays 1 turn for every
     * 2 jumps, a Merchant 6 turns for every 5 and a Warship 3 turns for every 2. Balanced ships pay 1 turn a jump.
     *
     * @return array{turns: int, credit: int} turns to spend now, and the ship's credit afterwards (0-99)
     */
    public static function jumpCharge(string $type, int $jumps, int $credit = 0): array
    {
        $owed = max(0, $jumps) * (int)round(self::turnsPerJump($type) * 100) - max(0, $credit);
        $turns = $owed > 0 ? intdiv($owed + 99, 100) : 0;
        return ['turns' => $turns, 'credit' => $turns * 100 - $owed];
    }

    /** Whole turns $jumps warp jumps cost now, for a ship carrying $credit hundredths of a turn. */
    public static function jumpTurns(string $type, int $jumps, int $credit = 0): int
    {
        return self::jumpCharge($type, $jumps, $credit)['turns'];
    }

    /**
     * Turn cost scaled by ship type for a multi-turn action (realspace jumps). Never less than 1. Warp jumps use
     * jumpCharge() instead, because a 1-turn base would round every ship type to 1.
     */
    public static function getTurnCost(string $type, int $baseCost = 1): int
    {
        $info = self::getInfo($type);
        return max(1, (int)($baseCost * $info['turn_cost_multiplier']));
    }

    /**
     * Get combat damage multiplier
     */
    public static function getCombatMultiplier(string $type): float
    {
        $info = self::getInfo($type);
        return $info['combat_multiplier'];
    }

    /**
     * Get defense multiplier (for armor/shields)
     */
    public static function getDefenseMultiplier(string $type): float
    {
        $info = self::getInfo($type);
        return $info['defense_multiplier'];
    }

    /**
     * Get speed bonus (affects escape chance, initiative, etc.)
     */
    public static function getSpeedBonus(string $type): float
    {
        $info = self::getInfo($type);
        return $info['speed_bonus'];
    }

    /**
     * Get starting bonuses for new ships
     */
    public static function getStartingBonuses(string $type): array
    {
        $bonuses = [
            self::SCOUT => [
                'credits' => 2000,      // Less starting money
                'turns' => 200,         // More starting turns
                'ship_ore' => 5,
                'ship_organics' => 5,
                'ship_goods' => 5,
                'ship_energy' => 55  // Scout has 70% capacity (70 max), so 5+5+5+55 = 70 (at limit)
            ],
            self::MERCHANT => [
                'credits' => 5000,      // More starting money
                'turns' => 100,         // Fewer starting turns
                'ship_ore' => 20,
                'ship_organics' => 20,
                'ship_goods' => 20,
                'ship_energy' => 120  // Merchant has 200% capacity (200 max), so 20+20+20+120 = 180 is under limit
            ],
            self::WARSHIP => [
                'credits' => 1000,      // Least starting money
                'turns' => 150,
                'ship_ore' => 0,
                'ship_organics' => 0,
                'ship_goods' => 0,
                'ship_energy' => 60,  // Warship has 60% capacity (60 max), so 0+0+0+60 = 60 (at limit)
                'torps' => 10,          // Start with torpedoes
                'ship_fighters' => 5    // Start with fighters
            ],
            self::BALANCED => [
                'credits' => 3000,
                'turns' => 150,
                'ship_ore' => 10,
                'ship_organics' => 10,
                'ship_goods' => 10,
                'ship_energy' => 70  // Reduced from 75 to keep total at 100 (max capacity for hull 0)
            ],
            self::PHANTOM => [
                'credits' => 2500,
                'turns' => 175,
                'ship_ore' => 5,
                'ship_organics' => 5,
                'ship_goods' => 5,
                'ship_energy' => 65  // 80% capacity (80 max): 5+5+5+65 = 80
            ],
            self::SEEKER => [
                'credits' => 3000,
                'turns' => 150,
                'ship_ore' => 10,
                'ship_organics' => 10,
                'ship_goods' => 10,
                'ship_energy' => 70  // 100% capacity: 100
            ]
        ];

        return $bonuses[$type] ?? $bonuses[self::BALANCED];
    }
}
