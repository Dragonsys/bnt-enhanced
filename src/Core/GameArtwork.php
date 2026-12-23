<?php

declare(strict_types=1);

namespace BNT\Core;

final class GameArtwork
{
    /** A starbase's own picture (issue #176); trading ports and the contested sector keep the station. */
    public const STARBASE = '/assets/art/station-base.webp';
    public const STATION = '/assets/art/station-orbital.webp';
    public const PLANET = '/assets/art/planet-terran.webp';
    public const LOGO = '/assets/art/logo.webp';

    /**
     * The starbase picture with its version, so a replaced picture shows at once: the admin's upload (Admin -> Images, issue
     * #166) when there is one, else the shipped file; the station while both are missing.
     */
    public static function starbase(?string $publicDir = null): string
    {
        if ($custom = ArtImages::customUrl('station-base')) {
            return $custom;
        }
        $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . self::STARBASE);
        return $time ? self::STARBASE . '?v=' . $time : self::station($publicDir);
    }

    /** The trading station picture, with its version. */
    public static function station(?string $publicDir = null): string
    {
        return ArtImages::customUrl('station-orbital') ?? self::versioned(self::STATION, $publicDir);
    }

    /** The planet picture, with its version; an owner kind's own picture (issue #188) once its file exists. */
    public static function planet(?string $publicDir = null, ?string $faction = null): string
    {
        return $faction === null ? (ArtImages::customUrl('planet-terran') ?? self::versioned(self::PLANET, $publicDir)) : self::planetPicture($faction, $publicDir)['src'];
    }

    /** The owner kind of a planet held by a player, of any alignment (outlaws too): not an NPC faction (issue #188). */
    public const PLAYER = 'player';

    /**
     * Each owner kind's planet picture (issue #188): pirates (Xenobe), the Federation (police), the guild and free
     * captains as plain NPCs, and players (outlaws included). Unowned planets keep the terran planet.
     */
    private const FACTION_PLANETS = [
        'xenobe' => ['planet-pirate', 'A pirate-held planet'],
        'police' => ['planet-federation', 'A Federation planet'],
        'guild' => ['planet-npc', 'An NPC-held planet'],
        'free' => ['planet-npc', 'An NPC-held planet'],
        self::PLAYER => ['planet-player', 'A player colony'],
    ];
    /** How notable an owner is in a sector scene: pirate, then Federation, then NPC, then player. */
    private const FACTION_RANK = ['xenobe' => 4, 'police' => 3, 'guild' => 2, 'free' => 2, self::PLAYER => 1];

    /**
     * The picture and alt text of a planet by its owner kind: an NPC faction (xenobe, police, guild, free), 'player' for
     * a planet held by a player, or null for nobody. An owner picture is used as soon as its file exists, with its
     * version; while it is missing the terran planet shows, with $plainAlt as its description.
     *
     * @return array{src: string, alt: string}
     */
    public static function planetPicture(?string $faction, ?string $publicDir = null, string $plainAlt = 'Planet seen from orbit'): array
    {
        if ($faction !== null && isset(self::FACTION_PLANETS[$faction])) {
            [$name, $alt] = self::FACTION_PLANETS[$faction];
            if ($custom = ArtImages::customUrl($name)) {
                return ['src' => $custom, 'alt' => $alt];   // the admin's upload (Admin -> Images)
            }
            $path = '/assets/art/' . $name . '.webp';
            $time = @filemtime(($publicDir ?? dirname(__DIR__, 2) . '/public') . $path);
            if ($time) {
                return ['src' => $path . '?v=' . $time, 'alt' => $alt];
            }
        }
        return ['src' => self::planet($publicDir), 'alt' => $plainAlt];
    }

    /**
     * The picture for a sector scene with these planets (rows with an owner_faction): the most notable owner's, pirate
     * before Federation before NPC before player, else the terran planet. If that owner's file is missing the terran planet shows.
     *
     * @param array<int, array<string, mixed>> $planets
     * @return array{src: string, alt: string}
     */
    public static function sectorPlanetPicture(array $planets, ?string $publicDir = null): array
    {
        $best = null;
        $rank = 0;
        foreach ($planets as $planet) {
            $faction = $planet['owner_faction'] ?? null;
            $r = is_string($faction) ? (self::FACTION_RANK[$faction] ?? 0) : 0;
            if ($r > $rank) {
                $rank = $r;
                $best = $faction;
            }
        }
        return self::planetPicture($best, $publicDir, 'A planet in this sector');
    }

    public static function ship(string $type): string
    {
        if (!in_array($type, ['scout', 'merchant', 'warship', 'balanced', 'phantom', 'seeker'], true)) {
            $type = 'balanced';   // an unknown or custom ship type shows the balanced ship
        }
        return ArtImages::customUrl('ship-' . $type) ?? self::versioned('/assets/art/ship-' . $type . '.webp');
    }

    /** The sector nebula's link when the admin uploaded one (Admin -> Images); the stylesheets use the shipped file otherwise. */
    public static function nebula(): ?string
    {
        return ArtImages::customUrl('sector-nebula');
    }

    /**
     * The game logo for the front page and the admin sign-in page (issue #309): the link with its version and the picture's own
     * size, which the page gives the img as width and height so nothing jumps while it loads. The admin's upload (Admin ->
     * Images) when there is one, else the shipped file; null while both are missing, and the pages then show the game's name
     * as text.
     *
     * @return array{src: string, width: int, height: int}|null
     */
    public static function logo(?string $publicDir = null): ?array
    {
        $file = ArtImages::customFile('logo');
        $src = ArtImages::customUrl('logo');
        if ($file === null || $src === null) {
            $file = ($publicDir ?? dirname(__DIR__, 2) . '/public') . self::LOGO;
            $src = self::versioned(self::LOGO, $publicDir);
        }
        $info = is_file($file) ? @getimagesize($file) : false;
        return is_array($info) && $info[0] > 0 && $info[1] > 0 ? ['src' => $src, 'width' => (int)$info[0], 'height' => (int)$info[1]] : null;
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
