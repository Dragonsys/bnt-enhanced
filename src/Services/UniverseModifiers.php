<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Universe modifiers: switches chosen when a universe is created or reset (Admin -> Universe or
 * scripts/create_universe.php) and fixed until the next reset. Stored as JSON in npc_settings under KEY, beside the
 * map layout: Living Galaxy (the NPC factions run this round, NpcService / NpcSettings), Smuggling (contraband trading,
 * ContrabandService), Sudden Death / Ironman (IronmanService) and Blind Navigation (BlindNavigation).
 */
class UniverseModifiers
{
    public const KEY = 'universe.modifiers';
    public const LABELS = ['living_galaxy' => 'Living Galaxy', 'smuggling' => 'Smuggling', 'ironman' => 'Sudden Death / Ironman',
        'scarcity' => 'Scarcity', 'fuel_starved' => 'Fuel-Starved', 'wreck_fields' => 'Wreck Fields', 'blind_navigation' => 'Blind Navigation'];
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

    /** Living Galaxy settings when the modifier is on, else null. */
    public function livingGalaxy(): ?array
    {
        return $this->active()['living_galaxy'] ?? null;
    }

    /** Scarcity settings when the modifier is on (quota_min, quota_max, restock_percent), else null. */
    public function scarcity(): ?array
    {
        return $this->active()['scarcity'] ?? null;
    }

    /** Wreck Fields settings when the modifier is on (percent, claim_minutes, hours), else null. */
    public function wreckFields(): ?array
    {
        return $this->active()['wreck_fields'] ?? null;
    }

    /** Fuel-Starved settings when the modifier is on (energy_per_jump, drift_multiplier), else null. */
    public function fuelStarved(): ?array
    {
        return $this->active()['fuel_starved'] ?? null;
    }

    /** Blind Navigation (a switch with no settings of its own) when the modifier is on, else null. */
    public function blindNavigation(): ?array
    {
        return $this->active()['blind_navigation'] ?? null;
    }

    /** Ironman settings when the modifier is on, else null. */
    public function ironman(): ?array
    {
        return $this->active()['ironman'] ?? null;
    }

    /**
     * Check what an admin chose. $input: 'ironman' (truthy to switch it on), 'ironman_death_penalty',
     * 'ironman_cooldown_hours', 'ironman_rogue_defence_hours', 'ironman_salvage_percent', 'ironman_salvage_claim_minutes'
     * and 'ironman_salvage_hours' (defaults from config modifiers.ironman.*).
     *
     * @return array{modifiers: array}|array{success: false, error: string, code: string}
     */
    public static function normalise(array $input, array $config): array
    {
        $mods = [];
        if (!empty($input['living_galaxy'])) {
            $d = $config['modifiers']['living_galaxy'] ?? [];
            $pct = $input['living_galaxy_population_percent'] ?? ($d['population_percent'] ?? 100);
            if (!is_numeric($pct) || (int)$pct < 25 || (int)$pct > 400) {
                return ['success' => false, 'error' => 'The NPC population must be 25 to 400 percent', 'code' => 'INVALID_MODIFIER'];
            }
            $llm = array_key_exists('living_galaxy_llm', $input) ? !empty($input['living_galaxy_llm']) && $input['living_galaxy_llm'] !== '0'
                : (bool)($d['llm'] ?? false);
            $mods['living_galaxy'] = ['population_percent' => (int)$pct, 'llm' => $llm];
        }
        if (!empty($input['smuggling'])) {
            $mods['smuggling'] = [];
        }
        if (!empty($input['blind_navigation'])) {
            $mods['blind_navigation'] = [];
        }
        if (!empty($input['scarcity'])) {
            $d = $config['modifiers']['scarcity'] ?? [];
            $s = [];
            foreach (['quota_min' => [1000, 100000000, 200000, 'The smallest port trade limit must be 1,000 to 100,000,000 units'],
                      'quota_max' => [1000, 100000000, 800000, 'The largest port trade limit must be 1,000 to 100,000,000 units'],
                      'restock_percent' => [0, 100, 50, 'Port restocking must be 0 to 100 percent']] as $key => [$min, $max, $def, $error]) {
                $v = $input['scarcity_' . $key] ?? ($d[$key] ?? $def);
                if (!is_numeric($v) || (int)$v < $min || (int)$v > $max) {
                    return ['success' => false, 'error' => $error, 'code' => 'INVALID_MODIFIER'];
                }
                $s[$key] = (int)$v;
            }
            if ($s['quota_min'] > $s['quota_max']) {
                return ['success' => false, 'error' => 'The smallest port trade limit cannot be above the largest', 'code' => 'INVALID_MODIFIER'];
            }
            $mods['scarcity'] = $s;
        }
        if (!empty($input['fuel_starved'])) {
            $d = $config['modifiers']['fuel_starved'] ?? [];
            $f = [];
            foreach (['energy_per_jump' => [1, 100000, 10, 'The energy a jump burns must be 1 to 100,000'],
                      'drift_multiplier' => [1, 20, 3, 'Drifting must cost 1 to 20 times the turns']] as $key => [$min, $max, $def, $error]) {
                $v = $input['fuel_starved_' . $key] ?? ($d[$key] ?? $def);
                if (!is_numeric($v) || (int)$v < $min || (int)$v > $max) {
                    return ['success' => false, 'error' => $error, 'code' => 'INVALID_MODIFIER'];
                }
                $f[$key] = (int)$v;
            }
            $mods['fuel_starved'] = $f;
        }
        if (!empty($input['wreck_fields'])) {
            $d = $config['modifiers']['wreck_fields'] ?? [];
            $w = [];
            foreach (['percent' => [1, 100, 35, 'Wrecks must hold 1 to 100 percent of the ship'],
                      'claim_minutes' => [0, 1440, 30, 'The first claim on a wreck must last 0 to 1440 minutes'],
                      'hours' => [1, 720, 48, 'Wrecks must last 1 to 720 hours']] as $key => [$min, $max, $def, $error]) {
                $v = $input['wreck_fields_' . $key] ?? ($d[$key] ?? $def);
                if (!is_numeric($v) || (int)$v < $min || (int)$v > $max) {
                    return ['success' => false, 'error' => $error, 'code' => 'INVALID_MODIFIER'];
                }
                $w[$key] = (int)$v;
            }
            $mods['wreck_fields'] = $w;
        }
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
            $salvage = [];
            foreach (['salvage_percent' => [0, 100, 35, 'Salvage must be 0 to 100 percent'],
                      'salvage_claim_minutes' => [0, 1440, 30, 'The first claim on salvage must last 0 to 1440 minutes'],
                      'salvage_hours' => [1, 720, 48, 'Salvage must last 1 to 720 hours']] as $key => [$min, $max, $def, $error]) {
                $v = $input['ironman_' . $key] ?? ($defaults[$key] ?? $def);
                if (!is_numeric($v) || (int)$v < $min || (int)$v > $max) {
                    return ['success' => false, 'error' => $error, 'code' => 'INVALID_MODIFIER'];
                }
                $salvage[$key] = (int)$v;
            }
            $mods['ironman'] = ['death_penalty' => $penalty, 'cooldown_hours' => (int)$hours, 'rogue_defence_hours' => (int)$rogue] + $salvage;
        }
        return ['modifiers' => $mods];
    }

    /** One line for the admin status, e.g. "Sudden Death / Ironman (start over after 24 hours; rogue defences 24 hours; salvage 35%)". */
    public static function describe(array $mods): string
    {
        $parts = [];
        if (isset($mods['living_galaxy'])) {
            $g = $mods['living_galaxy'];
            $parts[] = self::LABELS['living_galaxy'] . ' (NPC population ' . (int)$g['population_percent'] . '%'
                . (!empty($g['llm']) ? ', LLM on' : '') . ')';
        }
        if (isset($mods['smuggling'])) {
            $parts[] = self::LABELS['smuggling'];
        }
        if (isset($mods['blind_navigation'])) {
            $parts[] = self::LABELS['blind_navigation'] . ' (unexplored sectors are hidden on the map; weaker long-range scan)';
        }
        if (isset($mods['scarcity'])) {
            $s = $mods['scarcity'];
            $parts[] = self::LABELS['scarcity'] . ' (port trade limits ' . number_format((int)$s['quota_min']) . '-'
                . number_format((int)$s['quota_max']) . ' units by zone; restock ' . (int)$s['restock_percent'] . '%)';
        }
        if (isset($mods['wreck_fields'])) {
            $w = $mods['wreck_fields'];
            $parts[] = self::LABELS['wreck_fields'] . ' (' . (int)$w['percent'] . '% of cargo and parts; first claim '
                . (int)$w['claim_minutes'] . ' min; wrecks last ' . (int)$w['hours'] . ' h' . (isset($mods['ironman']) ? '; Ironman salvage applies' : '') . ')';
        }
        if (isset($mods['fuel_starved'])) {
            $f = $mods['fuel_starved'];
            $parts[] = self::LABELS['fuel_starved'] . ' (' . number_format((int)$f['energy_per_jump']) . ' energy a jump; drifting costs '
                . (int)$f['drift_multiplier'] . 'x turns)';
        }
        if (isset($mods['ironman'])) {
            $i = $mods['ironman'];
            $rogue = (int)($i['rogue_defence_hours'] ?? 24);
            $parts[] = self::LABELS['ironman'] . ' (' . ($i['death_penalty'] === 'permadeath_spectator'
                ? 'permadeath' : 'start over after ' . self::hours((int)$i['cooldown_hours']))
                . '; rogue defences ' . ($rogue === 0 ? 'until destroyed' : self::hours($rogue))
                . '; salvage ' . ((int)($i['salvage_percent'] ?? 35) === 0 ? 'off' : (int)($i['salvage_percent'] ?? 35) . '%') . ')';
        }
        return $parts ? implode(', ', $parts) : 'none';
    }

    private static function hours(int $h): string
    {
        return $h . ($h === 1 ? ' hour' : ' hours');
    }
}
