<?php

declare(strict_types=1);

namespace BNT\Core;

final class GameArtwork
{
    /** A starbase's own picture (issue #176); trading ports and the contested sector keep the station. */
    public const STARBASE = '/assets/art/station-base.webp';
    public const STATION = '/assets/art/station-orbital.webp';

    /** The starbase picture with its version, so a replaced picture shows at once; the station while the file is missing. */
    public static function starbase(?string $publicDir = null): string
    {
        $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . self::STARBASE);
        return $time ? self::STARBASE . '?v=' . $time : self::STATION;
    }

    public static function ship(string $type): string
    {
        if (!in_array($type, ['scout', 'merchant', 'warship', 'balanced', 'phantom', 'seeker'], true)) {
            $type = 'balanced';   // an unknown or custom ship type shows the balanced ship
        }
        return '/assets/art/ship-' . $type . '.webp';
    }

    public static function sectorTheme(int $sectorId): string
    {
        return ['sector-teal', 'sector-violet', 'sector-amber'][abs($sectorId % 3)];
    }
}
