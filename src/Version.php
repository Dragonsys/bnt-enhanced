<?php

declare(strict_types=1);

namespace BNT;

/**
 * The game's version: the one place it is set (docs/VERSIONING.md). The page footer, Admin -> Dashboard, backups and
 * the update check all read it from here, so a copy of the code (a clone, or a release's zip from GitHub) always says
 * which version it is. It is only shown and compared; whether a database needs upgrading is decided by its migrations
 * (Admin -> Database), never by this string.
 */
final class Version
{
    /** MAJOR.MINOR.PATCH, with -dev while working toward the next release (docs/VERSIONING.md). */
    public const CURRENT = '3.1.0-dev';

    public const NAME = 'BlackNova Traders';

    /** "BlackNova Traders 2.0.0": the footer's link to the source code. */
    public static function display(): string
    {
        return self::NAME . ' ' . self::CURRENT;
    }

    /** A version without its leading "v", or null if it is not MAJOR.MINOR.PATCH with an optional -dev or -rc.N. */
    public static function normalise(string $version): ?string
    {
        return preg_match('/\Av?((0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})(-(dev|rc\.[1-9]\d{0,8}))?)\z/', trim($version), $m) === 1
            ? $m[1] : null;
    }

    /** Whether $other is newer than $current: 2.1.0 > 2.1.0-rc.1 > 2.1.0-dev > 2.0.0. */
    public static function isNewer(string $other, string $current = self::CURRENT): bool
    {
        $a = self::normalise($other);
        $b = self::normalise($current);
        return $a !== null && $b !== null && version_compare($a, $b, '>');
    }
}
