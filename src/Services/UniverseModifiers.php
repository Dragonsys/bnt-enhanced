<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Universe modifiers: switches chosen when a universe is created or reset (Admin -> Universe or
 * scripts/create_universe.php) and fixed until the next reset. Stored as JSON in npc_settings under KEY, beside the
 * map layout. Today there is one: Sudden Death / Ironman (IronmanService).
 */
class UniverseModifiers
{
    public const KEY = 'universe.modifiers';
    public const LABELS = ['ironman' => 'Sudden Death / Ironman'];
    public const DEATH_PENALTIES = [
        'cooldown_reset' => 'Start over after a cooldown',
        'permadeath_spectator' => 'Out for the rest of the round (spectator)',
    ];

    public function __construct(private Database $db) {}

    /** @return array<string, array> the active modifiers and their settings, e.g. ['ironman' => ['death_penalty' => ..., 'cooldown_hours' => 24]] */
    public function active(): array
    {
        $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::KEY]);
        $mods = json_decode((string)($row['value'] ?? ''), true);
        return is_array($mods) ? $mods : [];
    }

    /** Ironman settings when the modifier is on, else null. */
    public function ironman(): ?array
    {
        return $this->active()['ironman'] ?? null;
    }

    /**
     * Check what an admin chose. $input: 'ironman' (truthy to switch it on), 'ironman_death_penalty',
     * 'ironman_cooldown_hours' and 'ironman_rogue_defence_hours' (defaults from config modifiers.ironman.*).
     *
     * @return array{modifiers: array}|array{success: false, error: string, code: string}
     */
    public static function normalise(array $input, array $config): array
    {
        $mods = [];
        if (!empty($input['ironman'])) {
            $defaults = $config['modifiers']['ironman'] ?? [];
            $penalty = (string)($input['ironman_death_penalty'] ?? ($defaults['death_penalty'] ?? 'cooldown_reset'));
            if (!isset(self::DEATH_PENALTIES[$penalty])) {
                return ['success' => false, 'error' => 'Choose what happens to a destroyed player in Ironman', 'code' => 'INVALID_MODIFIER'];
            }
            $hours = $input['ironman_cooldown_hours'] ?? ($defaults['cooldown_hours'] ?? 24);
            if (!is_numeric($hours) || (int)$hours < 0 || (int)$hours > 24 * 30) {
                return ['success' => false, 'error' => 'The Ironman cooldown must be 0 to 720 hours', 'code' => 'INVALID_MODIFIER'];
            }
            $rogue = $input['ironman_rogue_defence_hours'] ?? ($defaults['rogue_defence_hours'] ?? 24);
            if (!is_numeric($rogue) || (int)$rogue < 0 || (int)$rogue > 24 * 30) {
                return ['success' => false, 'error' => 'Rogue defences must last 0 to 720 hours', 'code' => 'INVALID_MODIFIER'];
            }
            $mods['ironman'] = ['death_penalty' => $penalty, 'cooldown_hours' => (int)$hours, 'rogue_defence_hours' => (int)$rogue];
        }
        return ['modifiers' => $mods];
    }

    /** One line for the admin status, e.g. "Sudden Death / Ironman (start over after 24 hours; rogue defences 24 hours)". */
    public static function describe(array $mods): string
    {
        $parts = [];
        if (isset($mods['ironman'])) {
            $i = $mods['ironman'];
            $rogue = (int)($i['rogue_defence_hours'] ?? 24);
            $parts[] = self::LABELS['ironman'] . ' (' . ($i['death_penalty'] === 'permadeath_spectator'
                ? 'permadeath' : 'start over after ' . self::hours((int)$i['cooldown_hours']))
                . '; rogue defences ' . ($rogue === 0 ? 'until destroyed' : self::hours($rogue)) . ')';
        }
        return $parts ? implode(', ', $parts) : 'none';
    }

    private static function hours(int $h): string
    {
        return $h . ($h === 1 ? ' hour' : ' hours');
    }
}
