<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Which ships are docked at a starbase right now (GitHub issue #297).
 *
 * The Federation tow clears sector 1 every few minutes, and a captain who is in the middle of buying at the starbase should
 * not be cut off. So a ship that docks is marked on its own row (docked_sector and docked_at), and the tow leaves a marked
 * ship alone until it leaves, or until it has been docked longer than starbase.tow_wait_minutes. The time counts from the
 * first dock, not from the last page load, so nobody can stay in sector 1 for ever by keeping the port page open.
 *
 * Whatever moves a ship, lands it on a planet or sends it out of the port takes the mark off again (undock). The two columns
 * come with the database update add_ship_docked; until it is applied every call here does nothing and the tow waits for nobody.
 */
final class Docking
{
    /** Minutes the tow waits for a docked ship when the config has no starbase.tow_wait_minutes. */
    public const DEFAULT_MINUTES = 15;

    /** Whether the database update that adds the two columns has been applied. */
    public static function available(Database $db): bool
    {
        try {
            return $db->hasColumn('ships', 'docked_sector') && $db->hasColumn('ships', 'docked_at');
        } catch (\Throwable) {
            return false;
        }
    }

    /** How many minutes the tow waits for a docked ship (starbase.tow_wait_minutes), at least 1. */
    public static function minutes(array $config): int
    {
        return max(1, (int)($config['starbase']['tow_wait_minutes'] ?? self::DEFAULT_MINUTES));
    }

    /**
     * The ship is docked at the starbase of $sector. A ship that was already docked there keeps its first dock time, so the
     * wait cannot be stretched by docking again; docking at another sector starts a new wait.
     */
    public static function dock(Database $db, int $shipId, int $sector): void
    {
        if (!self::available($db)) {
            return;
        }
        $db->execute(
            'UPDATE ships SET docked_at = CASE WHEN docked_sector = :s THEN COALESCE(docked_at, now()) ELSE now() END, docked_sector = :s2
              WHERE ship_id = :id',
            ['s' => $sector, 's2' => $sector, 'id' => $shipId]
        );
    }

    /**
     * dock(), but only when $sector has a starbase. The REST API has no port page to open, so a call that uses the starbase
     * (trade, upgrade, repair, refit, devices) counts as docking there, and the wait runs out the same way.
     */
    public static function dockAtStarbase(Database $db, int $shipId, int $sector): void
    {
        if (!self::available($db)) {
            return;
        }
        $db->execute(
            'UPDATE ships SET docked_at = CASE WHEN docked_sector = :s THEN COALESCE(docked_at, now()) ELSE now() END, docked_sector = :s2
              WHERE ship_id = :id AND EXISTS (SELECT 1 FROM universe WHERE sector_id = :s3 AND is_starbase)',
            ['s' => $sector, 's2' => $sector, 's3' => $sector, 'id' => $shipId]
        );
    }

    /** The ship is no longer docked: it left the port, moved, landed or logged out. Cheap when it was not docked at all. */
    public static function undock(Database $db, int $shipId): void
    {
        if (!self::available($db)) {
            return;
        }
        $db->execute(
            'UPDATE ships SET docked_sector = NULL, docked_at = NULL WHERE ship_id = :id AND docked_sector IS NOT NULL',
            ['id' => $shipId]
        );
    }

    /**
     * An SQL condition, over ships (with no alias), that is true for a ship the tow should wait for: docked at the starbase of
     * sector $sector and not yet docked longer than $minutes (never NULL: a ship that is not docked gives FALSE). Before the database update it is FALSE too, so
     * nobody is waited for.
     */
    public static function waitingSql(Database $db, int $sector, int $minutes): string
    {
        if (!self::available($db)) {
            return 'FALSE';
        }
        return 'COALESCE(docked_sector = ' . (int)$sector . " AND docked_at > now() - interval '1 minute' * " . max(1, $minutes) . ', FALSE)';
    }
}
