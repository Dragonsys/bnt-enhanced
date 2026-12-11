<?php
declare(strict_types=1);

namespace BNT\Models;

/**
 * What a ship can hold at its component levels: the same formulas the status page, the port and combat use
 * (1.5 to the power of the level, times the base).
 */
final class ShipCapacity
{
    /** The largest value an INTEGER column (fighters, torpedoes, armour points, device counts) holds. */
    public const COLUMN_MAX = 2147483647;

    /** Cargo holds (ore, organics, goods, energy, colonists and contraband together), from hull level and ship type. */
    public static function holds(int $hull, string $shipType): int
    {
        return ShipType::getCargoCapacity($shipType, (int)round(pow(1.5, $hull) * 100));
    }

    public static function energy(int $power): int
    {
        return (int)round(pow(1.5, $power) * 500);
    }

    /** From about level 42 the formula passes what the column holds, so these three stop at COLUMN_MAX. */
    public static function fighters(int $computer): int
    {
        return (int)min(self::COLUMN_MAX, round(pow(1.5, $computer) * 100));
    }

    public static function torps(int $torpLaunchers): int
    {
        return (int)min(self::COLUMN_MAX, round(pow(1.5, $torpLaunchers) * 100));
    }

    public static function armorPoints(int $armor): int
    {
        return (int)min(self::COLUMN_MAX, round(pow(1.5, $armor) * 100));
    }

    /**
     * Every limit for a ship row.
     * @return array{holds: int, energy: int, fighters: int, torps: int, armor_pts: int}
     */
    public static function limits(array $ship): array
    {
        return [
            'holds' => self::holds((int)$ship['hull'], (string)($ship['ship_type'] ?? ShipType::BALANCED)),
            'energy' => self::energy((int)$ship['power']),
            'fighters' => self::fighters((int)$ship['computer']),
            'torps' => self::torps((int)$ship['torp_launchers']),
            'armor_pts' => self::armorPoints((int)$ship['armor']),
        ];
    }

    /** The load each component's level limits: hull the cargo, power the energy, and so on. */
    public const LIMITED_BY = ['hull' => 'holds', 'power' => 'energy', 'computer' => 'fighters', 'torp_launchers' => 'torps', 'armor' => 'armor_pts'];

    private const LOAD_LABELS = ['holds' => 'cargo', 'energy' => 'energy', 'fighters' => 'fighters', 'torps' => 'torpedoes', 'armor_pts' => 'armour points'];

    /** The same loads as SQL expressions, for guarded UPDATEs. */
    private const LOAD_SQL = [
        'holds' => 'COALESCE(ship_ore, 0) + COALESCE(ship_organics, 0) + COALESCE(ship_goods, 0) + COALESCE(ship_energy, 0)'
            . ' + COALESCE(ship_colonists, 0) + COALESCE(ship_contraband, 0)',
        'energy' => 'COALESCE(ship_energy, 0)',
        'fighters' => 'COALESCE(ship_fighters, 0)',
        'torps' => 'COALESCE(torps, 0)',
        'armor_pts' => 'COALESCE(armor_pts, 0)',
    ];

    /**
     * What the ship carries against each limit (cargo counts every hold: ore, organics, goods, energy, colonists, contraband).
     * @return array{holds: int, energy: int, fighters: int, torps: int, armor_pts: int}
     */
    public static function loads(array $ship): array
    {
        return [
            'holds' => (int)($ship['ship_ore'] ?? 0) + (int)($ship['ship_organics'] ?? 0) + (int)($ship['ship_goods'] ?? 0)
                + (int)($ship['ship_energy'] ?? 0) + (int)($ship['ship_colonists'] ?? 0) + (int)($ship['ship_contraband'] ?? 0),
            'energy' => (int)($ship['ship_energy'] ?? 0),
            'fighters' => (int)($ship['ship_fighters'] ?? 0),
            'torps' => (int)($ship['torps'] ?? 0),
            'armor_pts' => (int)($ship['armor_pts'] ?? 0),
        ];
    }

    /**
     * The loads that would no longer fit if these components went down to these levels. Selling levels, a refit and the
     * class-limit trim must not leave a ship carrying more than its levels hold (security review, issue #125).
     * @param array<string, int> $newLevels component => level
     * @return array<string, array{0: int, 1: int}> limit => [carried, limit at the new level]
     */
    public static function overflow(array $ship, array $newLevels): array
    {
        $limits = self::limits(array_replace($ship, $newLevels));
        $loads = self::loads($ship);
        $out = [];
        foreach (array_keys($newLevels) as $component) {
            $limit = self::LIMITED_BY[$component] ?? null;
            if ($limit !== null && $loads[$limit] > $limits[$limit]) {
                $out[$limit] = [$loads[$limit], $limits[$limit]];
            }
        }
        return $out;
    }

    /** "cargo 5,000 of 3,844, fighters 900 of 500" for an overflow() result. */
    public static function describeOverflow(array $over): string
    {
        $parts = [];
        foreach ($over as $limit => [$have, $max]) {
            $parts[] = self::LOAD_LABELS[$limit] . ' ' . number_format($have) . ' of ' . number_format($max);
        }
        return implode(', ', $parts);
    }

    /**
     * SQL conditions that the loads limited by these components still fit at these levels, for a guarded UPDATE.
     * @param array<string, int> $newLevels component => level
     * @return array{0: string, 1: array<string, int>} [" AND ... <= :fit_holds ...", params]
     */
    public static function fitsSql(array $ship, array $newLevels): array
    {
        $limits = self::limits(array_replace($ship, $newLevels));
        $sql = '';
        $params = [];
        foreach (array_keys($newLevels) as $component) {
            $limit = self::LIMITED_BY[$component] ?? null;
            if ($limit !== null) {
                $sql .= ' AND ' . self::LOAD_SQL[$limit] . " <= :fit_$limit";
                $params["fit_$limit"] = $limits[$limit];
            }
        }
        return [$sql, $params];
    }

    /**
     * SQL assignments that cut the energy, fighters, torpedoes and armour points limited by these components down to
     * these levels (the scheduler's class-limit trim, which cannot ask the captain first). Cargo is left alone.
     * @param array<string, int> $newLevels component => level
     * @return array{0: list<string>, 1: array<string, int>}
     */
    public static function clampSql(array $ship, array $newLevels): array
    {
        $limits = self::limits(array_replace($ship, $newLevels));
        $columns = ['energy' => 'ship_energy', 'fighters' => 'ship_fighters', 'torps' => 'torps', 'armor_pts' => 'armor_pts'];
        $set = [];
        $params = [];
        foreach (array_keys($newLevels) as $component) {
            $limit = self::LIMITED_BY[$component] ?? null;
            if ($limit !== null && isset($columns[$limit])) {
                $set[] = "{$columns[$limit]} = LEAST(COALESCE({$columns[$limit]}, 0), :clamp_$limit)";
                $params["clamp_$limit"] = $limits[$limit];
            }
        }
        return [$set, $params];
    }
}
