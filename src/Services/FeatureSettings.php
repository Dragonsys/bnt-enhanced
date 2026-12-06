<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Admin-togglable switches for the protection, news, rumour and event features, set from their own admin pages.
 * Config-file values are the defaults; rows in npc_settings (keys like "news.review_mode") override them at runtime.
 * GameSettings lists these too and applies every override.
 */
class FeatureSettings
{
    /** Keys an admin may change at runtime. */
    public const KEYS = ['protection.enabled', 'news.journalist_enabled', 'news.review_mode', 'rumours.enabled', 'rumours.require_line_approval', 'events.enabled'];

    /** @return array the config with overrides applied (all of GameSettings, which includes these switches) */
    public static function apply(Database $db, array $config): array
    {
        return GameSettings::apply($db, $config);
    }

    public static function set(Database $db, string $key, bool $value): void
    {
        if (!in_array($key, self::KEYS, true)) {
            throw new \InvalidArgumentException("$key cannot be changed at runtime");
        }
        // Straight PDO: Database::query() would turn the strings 'true'/'false' into booleans.
        $db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => $key, 'v' => $value ? 'true' : 'false']);
    }
}
