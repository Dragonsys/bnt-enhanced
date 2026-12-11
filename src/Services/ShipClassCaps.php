<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipCapacity;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;

/**
 * Per-class upgrade caps (GitHub issue #84). Each ship class has its own highest level per component (ShipType::cap).
 * Levels above the cap are sold back at the normal half refund (Upgrade::downgradeLevelsRefund): for a refit into a
 * class with a lower cap as part of the refit (TradeService), and for ships already above their cap (after this
 * change, or after the admin lowers a cap) by the scheduler, which tells the captain what was sold.
 */
final class ShipClassCaps
{
    public function __construct(private Database $db, private array $config, private ?PressService $press = null) {}

    /**
     * The levels a ship would lose as $type (its own class when null) and the refund for them.
     * @return array{levels: array<string, array{name: string, from: int, to: int}>, refund: int}
     */
    public static function plan(array $ship, ?string $type, array $config): array
    {
        $type ??= (string)($ship['ship_type'] ?? ShipType::BALANCED);
        $levels = [];
        $refund = 0;
        foreach (ShipType::caps($type, $config) as $component => $cap) {
            $have = (int)($ship[$component] ?? 0);
            if ($have > $cap) {
                $levels[$component] = ['name' => Upgrade::getComponentInfo($component)['name'], 'from' => $have, 'to' => $cap];
                $refund += Upgrade::downgradeLevelsRefund($have, $have - $cap, $config);
            }
        }
        return ['levels' => $levels, 'refund' => $refund];
    }

    /** "Hull 48 -> 45, Armor 50 -> 45". */
    public static function describe(array $plan): string
    {
        return implode(', ', array_map(fn($l) => $l['name'] . ' ' . $l['from'] . ' -> ' . $l['to'], $plan['levels']));
    }

    /**
     * Sell back every player ship's levels above its class's caps, at the half refund, and tell each captain.
     * Run by the scheduler. Returns how many ships were trimmed.
     */
    public function trimAll(): int
    {
        $where = [];
        foreach (ShipType::TYPES as $type) {
            $over = [];
            foreach (ShipType::caps($type, $this->config) as $component => $cap) {
                $over[] = "$component > $cap";
            }
            $where[] = "(ship_type = '$type' AND (" . implode(' OR ', $over) . '))';
        }
        $ships = $this->db->fetchAll(
            'SELECT * FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE AND (' . implode(' OR ', $where) . ')'
        );
        $done = 0;
        foreach ($ships as $ship) {
            $plan = self::plan($ship, null, $this->config);
            if (!$plan['levels']) {
                continue;
            }
            $set = ['credits = credits + :refund'];
            $guard = [];
            $params = ['refund' => $plan['refund'], 'id' => (int)$ship['ship_id'], 'type' => (string)$ship['ship_type']];
            foreach ($plan['levels'] as $component => $l) {
                $set[] = "$component = :to_$component";
                $guard[] = "$component = :from_$component";
                $params["to_$component"] = $l['to'];
                $params["from_$component"] = $l['from'];
            }
            // What the lower levels can no longer hold goes too (security review, #125): no keeping a Warship's torpedoes.
            $newLevels = array_map(static fn(array $l): int => (int)$l['to'], $plan['levels']);
            $over = ShipCapacity::overflow($ship, $newLevels);
            unset($over['holds']);   // cargo stays; the captain sells it, and buys no more until it fits
            [$clamp, $clampParams] = ShipCapacity::clampSql($ship, $newLevels);
            $set = array_merge($set, $clamp);
            $params += $clampParams;
            // Guarded: a purchase or refit in between leaves the ship for the next run.
            $ok = $this->db->fetchOne(
                'UPDATE ships SET ' . implode(', ', $set) . ' WHERE ship_id = :id AND ship_type = :type AND '
                    . implode(' AND ', $guard) . ' RETURNING ship_id',
                $params
            );
            if (!$ok) {
                continue;
            }
            $done++;
            $class = ShipType::getInfo((string)$ship['ship_type'])['name'];
            $this->press?->notify((int)$ship['ship_id'], 'Your ship was brought within its class limits',
                "Each ship class now has its own highest level per component. Your $class was above it, so the shipyard sold "
                . 'the extra levels back at the usual half refund: ' . self::describe($plan) . '. You received '
                . number_format($plan['refund']) . ' credits.'
                . ($over ? ' What the lower levels cannot hold was removed: ' . ShipCapacity::describeOverflow($over) . '.' : ''));
        }
        return $done;
    }
}
