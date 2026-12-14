<?php

declare(strict_types=1);

namespace BNT\Core;

final class GameArtwork
{
    /** A starbase's own picture (issue #176); trading ports and the contested sector keep the station. */
    public const STARBASE = '/assets/art/station-base.webp';
    public const STATION = '/assets/art/station-orbital.webp';
    public const PLANET = '/assets/art/planet-terran.webp';

    /** The starbase picture with its version, so a replaced picture shows at once; the station while the file is missing. */
    public static function starbase(?string $publicDir = null): string
    {
        $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . self::STARBASE);
        return $time ? self::STARBASE . '?v=' . $time : self::station($publicDir);
    }

    /** The trading station picture, with its version. */
    public static function station(?string $publicDir = null): string
    {
        return self::versioned(self::STATION, $publicDir);
    }

    /** The planet picture, with its version. */
    public static function planet(?string $publicDir = null): string
    {
        return self::versioned(self::PLANET, $publicDir);
    }

    public static function ship(string $type): string
    {
        if (!in_array($type, ['scout', 'merchant', 'warship', 'balanced', 'phantom', 'seeker'], true)) {
            $type = 'balanced';   // an unknown or custom ship type shows the balanced ship
        }
        return self::versioned('/assets/art/ship-' . $type . '.webp');
    }

    /**
     * The picture's link with the file's version (?v=), so a cache such as Cloudflare serves a replaced picture at once
     * (issues #192, #194); the plain link while the file is missing.
     */
    private static function versioned(string $path, ?string $publicDir = null): string
    {
        $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . $path);
        return $time ? $path . '?v=' . $time : $path;
    }

    public static function sectorTheme(int $sectorId): string
    {
        return ['sector-teal', 'sector-violet', 'sector-amber'][abs($sectorId % 3)];
    }
}
