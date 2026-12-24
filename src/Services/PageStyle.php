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

    /** Whether the lottery is open on this server (switched on, no Ironman round, database update applied): the menus link to it only then. */
    public static bool $lottery = false;

    /** The game menu for the page being shown: MENU, without the Lottery link while the lottery is closed. */
    public static function playerMenu(): array
    {
        $menu = self::MENU;
        if (!self::$lottery) {
            unset($menu['Trade']['/lottery']);
        }
        return $menu;
    }

    /** The Deep Space sidebar: group => [path => label]. The classic menu lists the same pages in one row. */
    public const MENU = [
        'Ship' => ['/main' => 'Main', '/status' => 'Status', '/scan' => 'Scan', '/galaxy' => 'Galaxy',
            '/devices' => 'Devices', '/upgrades' => 'Upgrades', '/skills' => 'Skills', '/missions' => 'Missions'],
        'Trade' => ['/traderoutes' => 'Routes', '/known-ports' => 'Ports', '/ibank' => 'IGB', '/lottery' => 'Lottery'],
        'Fight' => ['/combat' => 'Combat', '/defenses' => 'Defenses', '/bounties' => 'Bounties', '/alignment' => 'Alignment'],
        'Planets' => ['/planets' => 'Planets'],
        'Talk' => ['/messages' => 'Messages', '/teams' => 'Teams', '/news' => 'News', '/logs' => 'Logs'],
        'Round' => ['/round' => 'Round', '/events' => 'Events', '/hall-of-fame' => 'Hall of Fame', '/ranking' => 'Rankings'],
        'More' => ['/help' => 'Help', '/logout' => 'Logout'],
    ];

    /**
     * The admin menu (issue #171), the same on every admin page: group => [path => label]. Deep Space shows it as a
     * sidebar in these groups; the classic style lists the same links in one row (without Logout, which has its own
     * button there).
     */
    public const ADMIN_MENU = [
        'Overview' => ['/admin' => 'Dashboard', '/admin/statistics' => 'Statistics', '/admin/logs' => 'Logs', '/admin/replays' => 'Replays'],
        'Players' => ['/admin/players' => 'Players', '/admin/teams' => 'Teams', '/admin/bans' => 'Bans', '/admin/contact' => 'Contact',
            '/admin/protection' => 'Protection'],
        'Universe' => ['/admin/universe' => 'Universe', '/admin/planets' => 'Planets', '/admin/events' => 'Events', '/admin/missions' => 'Missions', '/admin/news' => 'News',
            '/admin/rumours' => 'Rumours', '/admin/announcements' => 'Announcements'],
        'NPCs' => ['/admin/npcs' => 'NPCs', '/admin/npcs/global' => 'NPC Controls'],
        'Server' => ['/admin/maintenance' => 'Maintenance', '/admin/database' => 'Database',
            '/admin/performance' => 'Performance', '/admin/backups' => 'Backups', '/admin/settings' => 'Settings',
            '/admin/images' => 'Images', '/admin/game-list' => 'Game list'],
        'Leave' => ['/' => '← Game', '/admin/logout' => 'Logout'],
    ];

    /**
     * True when $path is the page a menu link points at, or a page under it (/planets/5 is under /planets). The two
     * roots, / and /admin, match only themselves.
     */
    public static function isCurrent(string $link, string $path): bool
    {
        $path = rtrim($path, '/') ?: '/';
        if ($link === '/' || $link === '/admin') {
            return $path === $link;
        }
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

    /**
     * The one link of a grouped menu that marks $path: the longest that matches, so /admin/npcs/global marks NPC Controls
     * and not NPCs as well. Null when no link matches.
     *
     * @param array<string, array<string, string>> $menu
     */
    public static function current(array $menu, string $path): ?string
    {
        $best = null;
        foreach ($menu as $links) {
            foreach (array_keys($links) as $link) {
                if (self::isCurrent($link, $path) && ($best === null || strlen($link) > strlen($best))) {
                    $best = $link;
                }
            }
        }
        return $best;
    }

    /** The Deep Space page background (issue #175); the classic style and the sector scenes keep sector-nebula.webp. */
    public const BACKGROUND = '/assets/art/background.webp';

    /** The Deep Space background with its version: the admin's upload (Admin -> Images, issue #166) or the shipped file; null while both are missing (the nebula shows instead). */
    public static function backgroundUrl(): ?string
    {
        return \BNT\Core\ArtImages::customUrl('background')
            ?? (is_file(dirname(__DIR__, 2) . '/public' . self::BACKGROUND) ? self::asset(self::BACKGROUND) : null);
    }

    /** The request's path without the query string. */
    public static function path(?string $uri): string
    {
        $path = parse_url($uri ?? '/', PHP_URL_PATH);
        return is_string($path) && $path !== '' ? $path : '/';
    }
}
