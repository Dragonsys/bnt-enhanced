<?php
declare(strict_types=1);

namespace BNT\Models;

/**
 * What a ship can hold at its component levels: the same formulas the status page, the port and combat use
 * (1.5 to the power of the level, times the base).
 */
final class ShipCapacity
{
    /** Cargo holds (ore, organics, goods, energy, colonists and contraband together), from hull level and ship type. */
    public static function holds(int $hull, string $shipType): int
    {
        return ShipType::getCargoCapacity($shipType, (int)round(pow(1.5, $hull) * 100));
    }

    public static function energy(int $power): int
    {
        return (int)round(pow(1.5, $power) * 500);
    }

    public static function fighters(int $computer): int
    {
        return (int)round(pow(1.5, $computer) * 100);
    }

    public static function torps(int $torpLaunchers): int
    {
        return (int)round(pow(1.5, $torpLaunchers) * 100);
    }

    public static function armorPoints(int $armor): int
    {
        return (int)round(pow(1.5, $armor) * 100);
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
}
