<?php
declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

class Upgrade
{
    // Upgradeable ship components
    private const COMPONENTS = [
        'hull' => [
            'name' => 'Hull',
            'description' => 'Increases ship cargo capacity and hull strength',
            'icon' => '🛡️'
        ],
        'engines' => [
            'name' => 'Engines',
            'description' => 'Improves ship speed and maneuverability',
            'icon' => '⚡'
        ],
        'power' => [
            'name' => 'Power Plant',
            'description' => 'Increases energy generation capacity',
            'icon' => '🔋'
        ],
        'computer' => [
            'name' => 'Computer',
            'description' => 'Enhances targeting and navigation systems',
            'icon' => '💻'
        ],
        'sensors' => [
            'name' => 'Sensors',
            'description' => 'Improves long-range scanning capabilities',
            'icon' => '📡'
        ],
        'beams' => [
            'name' => 'Beam Weapons',
            'description' => 'Increases beam weapon effectiveness',
            'icon' => '⚔️'
        ],
        'torp_launchers' => [
            'name' => 'Torpedo Launchers',
            'description' => 'Enhances torpedo firing capabilities',
            'icon' => '🚀'
        ],
        'shields' => [
            'name' => 'Shields',
            'description' => 'Provides better protection from attacks',
            'icon' => '🛡️'
        ],
        'armor' => [
            'name' => 'Armor',
            'description' => 'Increases hull armor and damage resistance',
            'icon' => '🔰'
        ],
        'cloak' => [
            'name' => 'Cloaking Device',
            'description' => 'Improves stealth and detection avoidance',
            'icon' => '👻'
        ]
    ];

    public function __construct(private Database $db) {}

    /**
     * Get all available components for upgrading
     *
     * @return array List of component information
     */
    public static function getComponents(): array
    {
        return self::COMPONENTS;
    }

    /**
     * Get component info by key
     *
     * @param string $component Component key
     * @return array|null Component info or null if not found
     */
    public static function getComponentInfo(string $component): ?array
    {
        return self::COMPONENTS[$component] ?? null;
    }

    /**
     * Check if a component is valid
     *
     * @param string $component Component key
     * @return bool True if valid
     */
    public static function isValidComponent(string $component): bool
    {
        return isset(self::COMPONENTS[$component]);
    }

    /**
     * Calculate upgrade cost for a component
     * Formula: base_cost * (level_factor ^ current_level)
     *
     * @param int $currentLevel Current level of the component
     * @param array $config Game configuration
     * @return int Upgrade cost in credits
     */
    public static function calculateUpgradeCost(int $currentLevel, array $config): int
    {
        $baseCost = $config['upgrade_cost'] ?? 1000;
        $levelFactor = $config['level_factor'] ?? 1.5;

        // Cost increases exponentially with level
        $cost = (int)round($baseCost * pow($levelFactor, $currentLevel) * (int)($config['game']['upgrade_cost_percent'] ?? 100) / 100);   // Cold War raises prices

        return $cost;
    }

    /**
     * Calculate total ship level (sum of all component levels)
     *
     * @param array $ship Ship data
     * @return int Total ship level
     */
    public static function calculateShipLevel(array $ship): int
    {
        $level = 0;
        foreach (array_keys(self::COMPONENTS) as $component) {
            $level += (int)($ship[$component] ?? 0);
        }
        return $level;
    }

    /**
     * Get upgrade information for all components
     *
     * @param array $ship Ship data
     * @param array $config Game configuration
     * @param float $discount Engineering discount in percent, as the purchase applies it
     * @param float $priceFactor Starbase alignment price factor, as the purchase applies it
     * @return array Array of components with current level, cost, and info
     */
    public function getUpgradeInfo(array $ship, array $config, float $discount = 0.0, float $priceFactor = 1.0): array
    {
        $upgradeInfo = [];

        $type = (string)($ship['ship_type'] ?? ShipType::BALANCED);
        foreach (self::COMPONENTS as $key => $info) {
            $currentLevel = (int)($ship[$key] ?? 0);
            $upgradeCost = (int)self::levelPrice($currentLevel, $config, $discount, $priceFactor);
            $cap = ShipType::cap($type, $key, $config);

            $upgradeInfo[$key] = [
                'key' => $key,
                'name' => $info['name'],
                'description' => $info['description'],
                'icon' => $info['icon'],
                'current_level' => $currentLevel,
                'next_level' => $currentLevel + 1,
                'upgrade_cost' => $upgradeCost,
                'max_level' => $cap,
                'maxed' => $currentLevel >= $cap,
                'can_afford' => $currentLevel < $cap && $ship['credits'] >= $upgradeCost,
                'affordable_levels' => self::affordableLevels($currentLevel, (float)$ship['credits'], $config, $discount, $priceFactor, $cap),
            ];
        }

        return $upgradeInfo;
    }

    /** The most levels one order can buy or sell, like the 10,000-unit cap on a commodity order. */
    public const MAX_LEVELS_PER_ORDER = 100;

    /**
     * The highest level a component can reach. At 50 the next level already costs hundreds of billions of credits,
     * and fighters, torpedoes and armour points have long reached what their columns hold.
     */
    public const MAX_LEVEL = 50;

    /**
     * The price of one level, bought at $level, after the engineering discount and the starbase alignment factor.
     * A float, so that a long run of levels at a high level cannot overflow.
     */
    public static function levelPrice(int $level, array $config, float $discount = 0.0, float $priceFactor = 1.0): float
    {
        $cost = self::calculateUpgradeCost($level, $config);
        if ($discount > 0) {
            $cost = max(1, (int)($cost * (1.0 - $discount / 100)));   // engineering skill discount, at least 1 credit
        }
        if ($priceFactor !== 1.0) {
            $cost = max(1, (int)ceil($cost * $priceFactor));          // Paragon discount / Outlaw surcharge
        }
        return (float)$cost;
    }

    /** What $levels levels bought one after another from $currentLevel cost: each priced as if bought on its own. */
    public static function upgradeLevelsCost(int $currentLevel, int $levels, array $config, float $discount = 0.0, float $priceFactor = 1.0): float
    {
        $total = 0.0;
        for ($i = 0; $i < $levels; $i++) {
            $total += self::levelPrice($currentLevel + $i, $config, $discount, $priceFactor);
        }
        return $total;
    }

    /** The refund for selling $levels levels from $currentLevel down: half of what each level cost at base price. */
    public static function downgradeLevelsRefund(int $currentLevel, int $levels, array $config): int
    {
        $refund = 0;
        for ($i = 1; $i <= $levels; $i++) {
            $refund += (int)round(self::calculateUpgradeCost($currentLevel - $i, $config) / 2);
        }
        return $refund;
    }

    /** How many levels from $currentLevel $credits can pay for, up to one order's limit and the cap (MAX_LEVEL by default). */
    public static function affordableLevels(int $currentLevel, float $credits, array $config, float $discount = 0.0, float $priceFactor = 1.0, ?int $cap = null): int
    {
        $n = 0;
        $spent = 0.0;
        $limit = min(self::MAX_LEVELS_PER_ORDER, max(0, ($cap ?? self::MAX_LEVEL) - $currentLevel));
        while ($n < $limit) {
            $spent += self::levelPrice($currentLevel + $n, $config, $discount, $priceFactor);
            if ($spent > $credits) {
                break;
            }
            $n++;
        }
        return $n;
    }

    /**
     * Upgrade a ship component by one or more levels, all or nothing.
     *
     * @param int $shipId Ship ID
     * @param string $component Component to upgrade
     * @param array $config Game configuration
     * @param int $levels How many levels to buy (1 to MAX_LEVELS_PER_ORDER)
     * @return array Result with success/error message
     */
    public function upgradeComponent(int $shipId, string $component, array $config, float $discount = 0.0, float $priceFactor = 1.0, int $levels = 1): array
    {
        if (!self::isValidComponent($component)) {
            return ['success' => false, 'error' => 'Invalid component'];
        }
        if ($levels < 1 || $levels > self::MAX_LEVELS_PER_ORDER) {
            return ['success' => false, 'error' => 'Choose between 1 and ' . self::MAX_LEVELS_PER_ORDER . ' levels'];
        }

        $ship = $this->db->fetchOne(
            "SELECT ship_id, credits, ship_type, $component FROM ships WHERE ship_id = :ship_id AND ship_destroyed = FALSE",
            ['ship_id' => $shipId]
        );
        if (!$ship) {
            return ['success' => false, 'error' => 'Ship not found'];
        }

        // Each class has its own highest level per component (issue #84).
        $type = (string)($ship['ship_type'] ?? ShipType::BALANCED);
        $cap = ShipType::cap($type, $component, $config);
        $currentLevel = (int)$ship[$component];
        if ($currentLevel + $levels > $cap) {
            $left = max(0, $cap - $currentLevel);
            $name = self::COMPONENTS[$component]['name'];
            $class = ShipType::getInfo($type)['name'];
            return ['success' => false, 'code' => 'MAX_LEVEL', 'max_level' => $cap,
                'error' => $left === 0 ? "$name is already at the maximum level for a $class ($cap)"
                    : sprintf('%s can only go up %d more level%s (maximum %d for a %s)', $name, $left, $left === 1 ? '' : 's', $cap, $class)];
        }
        $total = self::upgradeLevelsCost($currentLevel, $levels, $config, $discount, $priceFactor);
        if ($total > (float)$ship['credits']) {
            $affordable = self::affordableLevels($currentLevel, (float)$ship['credits'], $config, $discount, $priceFactor, $cap);
            return [
                'success' => false,
                'error' => $levels === 1 ? 'Insufficient credits'
                    : sprintf('Insufficient credits for %d levels (%s credits); you can afford %d', $levels, number_format($total), $affordable),
                'cost' => (int)$total,
                'credits' => $ship['credits'],
                'affordable_levels' => $affordable,
            ];
        }
        $upgradeCost = (int)$total;
        $newLevel = $currentLevel + $levels;

        // Only if nothing changed since the read: two clicks at once cannot both spend the same credits.
        $done = $this->db->execute(
            "UPDATE ships SET $component = :new_level, credits = credits - :cost
             WHERE ship_id = :ship_id AND $component = :old_level AND credits >= :cost",
            ['new_level' => $newLevel, 'cost' => $upgradeCost, 'ship_id' => $shipId, 'old_level' => $currentLevel]
        );
        if (!$done) {
            return ['success' => false, 'error' => 'Your ship changed while ordering; please try again'];
        }

        return [
            'success' => true,
            'component' => self::getComponentInfo($component)['name'],
            'old_level' => $currentLevel,
            'new_level' => $newLevel,
            'levels' => $levels,
            'cost' => $upgradeCost,
            'remaining_credits' => (int)$ship['credits'] - $upgradeCost
        ];
    }

    /**
     * Downgrade a ship component by one or more levels, refunding half of what each level cost.
     *
     * @param int $shipId Ship ID
     * @param string $component Component to downgrade
     * @param array $config Game configuration
     * @param int $levels How many levels to sell (1 to MAX_LEVELS_PER_ORDER, and no more than the component has)
     * @return array Result with success/error message
     */
    public function downgradeComponent(int $shipId, string $component, array $config, int $levels = 1): array
    {
        if (!self::isValidComponent($component)) {
            return ['success' => false, 'error' => 'Invalid component'];
        }
        if ($levels < 1 || $levels > self::MAX_LEVELS_PER_ORDER) {
            return ['success' => false, 'error' => 'Choose between 1 and ' . self::MAX_LEVELS_PER_ORDER . ' levels'];
        }

        $ship = $this->db->fetchOne(
            'SELECT * FROM ships WHERE ship_id = :ship_id AND ship_destroyed = FALSE',
            ['ship_id' => $shipId]
        );
        if (!$ship) {
            return ['success' => false, 'error' => 'Ship not found'];
        }

        $currentLevel = (int)$ship[$component];
        if ($currentLevel <= 0) {
            return ['success' => false, 'error' => 'Component already at minimum level'];
        }
        if ($levels > $currentLevel) {
            return ['success' => false, 'error' => sprintf('Only %d level%s to sell', $currentLevel, $currentLevel === 1 ? '' : 's')];
        }

        $refund = self::downgradeLevelsRefund($currentLevel, $levels, $config);
        $newLevel = $currentLevel - $levels;
        // What the component limits must still fit at the lower level: no selling the hull out from under the cargo.
        if ($over = ShipCapacity::overflow($ship, [$component => $newLevel])) {
            return ['success' => false, 'error' => sprintf('At %s level %d your ship would carry more than it holds (%s): sell, unload or use some first',
                self::getComponentInfo($component)['name'], $newLevel, ShipCapacity::describeOverflow($over)), 'code' => 'LOAD_TOO_LARGE'];
        }
        [$fits, $fitParams] = ShipCapacity::fitsSql($ship, [$component => $newLevel]);

        $done = $this->db->execute(
            "UPDATE ships SET $component = :new_level, credits = credits + :refund
             WHERE ship_id = :ship_id AND $component = :old_level$fits",
            ['new_level' => $newLevel, 'refund' => $refund, 'ship_id' => $shipId, 'old_level' => $currentLevel] + $fitParams
        );
        if (!$done) {
            return ['success' => false, 'error' => 'Your ship changed while ordering; please try again'];
        }
        // Damage cannot exceed the levels that are left (issue #140).
        (new \BNT\Services\ComponentDamage($this->db))->clamp($shipId, $component, $newLevel);

        return [
            'success' => true,
            'component' => self::getComponentInfo($component)['name'],
            'old_level' => $currentLevel,
            'new_level' => $newLevel,
            'levels' => $levels,
            'refund' => $refund,
            'remaining_credits' => (int)$ship['credits'] + $refund
        ];
    }
}
