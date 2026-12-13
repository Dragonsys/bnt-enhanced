<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * Which look the pages use (issue #167): the classic style, or the Deep Space style with a sidebar menu. The admin
 * chooses it for the whole game (Admin -> Settings -> Look, config key ui.deep_space); public/index.php sets it on
 * every request and src/Views/layout.php reads it.
 */
final class PageStyle
{
    public static bool $deepSpace = false;

    /** The page width cap in pixels, 0 for the full window (issue #165). */
    public static int $maxWidth = 0;

    /** Smallest cap that still fits the pages; a smaller setting is raised to it. */
    public const MIN_WIDTH = 800;

    /** The cap in pixels to apply, or 0 for full width. */
    public static function maxWidth(): int
    {
        return self::$maxWidth <= 0 ? 0 : max(self::MIN_WIDTH, self::$maxWidth);
    }

    /** The Deep Space sidebar: group => [path => label]. The classic menu lists the same pages in one row. */
    public const MENU = [
        'Ship' => ['/main' => 'Main', '/status' => 'Status', '/scan' => 'Scan', '/galaxy' => 'Galaxy',
            '/devices' => 'Devices', '/upgrades' => 'Upgrades', '/skills' => 'Skills'],
        'Trade' => ['/traderoutes' => 'Routes', '/known-ports' => 'Ports', '/ibank' => 'IGB'],
        'Fight' => ['/combat' => 'Combat', '/defenses' => 'Defenses', '/bounties' => 'Bounties', '/alignment' => 'Alignment'],
        'Planets' => ['/planets' => 'Planets'],
        'Talk' => ['/messages' => 'Messages', '/teams' => 'Teams', '/news' => 'News', '/logs' => 'Logs'],
        'Round' => ['/round' => 'Round', '/events' => 'Events', '/hall-of-fame' => 'Hall of Fame', '/ranking' => 'Rankings'],
        'More' => ['/help' => 'Help', '/logout' => 'Logout'],
    ];

    /** True when $path is the page a menu link points at, or a page under it (/planets/5 is under /planets). */
    public static function isCurrent(string $link, string $path): bool
    {
        $path = rtrim($path, '/') ?: '/';
        return $path === $link || str_starts_with($path, $link . '/');
    }

    /**
     * A file under public/ with its change time added (/assets/css/space.css?v=1765...), so browsers and caches such
     * as Cloudflare fetch it again after an update instead of serving the old copy for hours.
     */
    public static function asset(string $path): string
    {
        $time = @filemtime(dirname(__DIR__, 2) . '/public' . $path);
        return $time ? $path . '?v=' . $time : $path;
    }

    /** The request's path without the query string. */
    public static function path(?string $uri): string
    {
        $path = parse_url($uri ?? '/', PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : '/';
    }
}
