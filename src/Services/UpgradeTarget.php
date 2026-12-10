<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;

/**
 * One saved upgrade target per ship: the component level a captain is saving for, what it costs from here, and how
 * many credits are still needed (issue #94). It only shows sums the Upgrades page could do; buying works as before.
 */
final class UpgradeTarget
{
    public function __construct(
        private Database $db,
        private array $config,
        private ?TradeService $trade = null
    ) {}

    /** @return array{success: bool, error?: string, code?: string, target?: array} */
    public function set(array $ship, string $component, int $level): array
    {
        if (!Upgrade::isValidComponent($component)) {
            return ['success' => false, 'error' => 'Unknown component', 'code' => 'INVALID_COMPONENT'];
        }
        $current = (int)($ship[$component] ?? 0);
        $cap = ShipType::cap((string)($ship['ship_type'] ?? ShipType::BALANCED), $component, $this->config);
        $name = Upgrade::getComponentInfo($component)['name'];
        if ($level <= $current) {
            return ['success' => false, 'error' => "$name is already at level $current; pick a higher level", 'code' => 'TARGET_REACHED'];
        }
        if ($level > $cap) {
            return ['success' => false, 'error' => "$name stops at level $cap for your ship class", 'code' => 'MAX_LEVEL'];
        }
        $this->db->execute('UPDATE ships SET upgrade_target_component = :c, upgrade_target_level = :l WHERE ship_id = :id',
            ['c' => $component, 'l' => $level, 'id' => (int)$ship['ship_id']]);
        $ship['upgrade_target_component'] = $component;
        $ship['upgrade_target_level'] = $level;
        return ['success' => true, 'target' => $this->forShip($ship)];
    }

    public function clear(int $shipId): void
    {
        $this->db->execute('UPDATE ships SET upgrade_target_component = NULL, upgrade_target_level = NULL WHERE ship_id = :id',
            ['id' => $shipId]);
    }

    /**
     * The ship's target with its price, or null when there is none. A target the ship has reached (bought, or a
     * component level that is now past it) clears itself.
     *
     * @return array{component: string, name: string, icon: string, current: int, level: int, levels: int, cost: int,
     *               credits: int, needed: int, ready: bool}|null
     */
    public function forShip(array $ship): ?array
    {
        $component = (string)($ship['upgrade_target_component'] ?? '');
        $level = (int)($ship['upgrade_target_level'] ?? 0);
        if ($component === '' || !Upgrade::isValidComponent($component)) {
            return null;
        }
        $current = (int)($ship[$component] ?? 0);
        $cap = ShipType::cap((string)($ship['ship_type'] ?? ShipType::BALANCED), $component, $this->config);
        if ($current >= min($level, $cap)) {
            $this->clear((int)$ship['ship_id']);
            return null;
        }
        $level = min($level, $cap);   // a refit into a class with a lower limit
        // Priced as a starbase sells it: the Engineering discount and the starbase's alignment prices.
        [$discount, $factor] = $this->trade?->upgradePriceTerms($ship, true) ?? [0.0, 1.0];
        $cost = (int)min(PHP_INT_MAX, Upgrade::upgradeLevelsCost($current, $level - $current, $this->config, $discount, $factor));
        $credits = (int)($ship['credits'] ?? 0);
        $info = Upgrade::getComponentInfo($component);
        return [
            'component' => $component, 'name' => $info['name'], 'icon' => $info['icon'],
            'current' => $current, 'level' => $level, 'levels' => $level - $current,
            'cost' => $cost, 'credits' => $credits, 'needed' => max(0, $cost - $credits), 'ready' => $credits >= $cost,
        ];
    }

    /** "Hull level 20 (3 more levels): 1,234,000 credits. You have 400,000: 834,000 to go." */
    public static function describe(array $t): string
    {
        $head = sprintf('%s level %d (%s): %s credits.', $t['name'], $t['level'],
            $t['levels'] === 1 ? 'the next level' : $t['levels'] . ' more levels', number_format($t['cost']));
        return $t['ready']
            ? $head . ' You have enough: buy it on the Upgrades page at a starbase.'
            : $head . sprintf(' You have %s: %s to go.', number_format($t['credits']), number_format($t['needed']));
    }
}
