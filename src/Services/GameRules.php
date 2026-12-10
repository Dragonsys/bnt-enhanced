<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Game modes and rounds. A round starts when a universe is created or reset: the admin picks a game mode
 * (config/game_modes.php), whose preset settings they may change, and the round is stored in the `rounds` table with
 * the map layout and modifiers. The settings are fixed for the round and applied over config/config.php (and the
 * admin's /admin/settings changes) on every request by apply(), so the rest of the game keeps reading its config.
 */
class GameRules
{
    /**
     * Every round setting: label, type, bounds, the config value it replaces (null = round only) and the value used
     * when neither the mode nor the server has one.
     */
    public const SETTINGS = [
        'round_hours' => ['label' => 'Round length (hours)', 'type' => 'int', 'min' => 1, 'max' => 8760, 'path' => null, 'default' => 720],
        // Starting turns and credits are a Balanced ship's; the other ship types get theirs in proportion (Ship::register).
        'start_turns' => ['label' => 'Starting turns (Balanced ship)', 'type' => 'int', 'min' => 0, 'max' => 1000000, 'path' => 'game.round_start_turns', 'default' => 150],
        'max_turns' => ['label' => 'Most turns a ship can bank', 'type' => 'int', 'min' => 1, 'max' => 1000000, 'path' => 'game.max_turns', 'default' => 2500],
        'start_credits' => ['label' => 'Starting credits (Balanced ship)', 'type' => 'int', 'min' => 0, 'max' => 1000000000000, 'path' => 'game.round_start_credits', 'default' => 3000],
        'turns_per_tick' => ['label' => 'Turns added every 2 minutes', 'type' => 'int', 'min' => 0, 'max' => 1000, 'path' => 'scheduler.turns', 'default' => 2],
        'production_multiplier' => ['label' => 'Production (times normal)', 'type' => 'float', 'min' => 0.1, 'max' => 20, 'path' => null, 'default' => 1.0],
        // A score is the square root of net worth: 100,000 points is 10 billion credits.
        'target_score' => ['label' => 'Target team score (100,000 = a net worth of 10 billion)', 'type' => 'int', 'min' => 1, 'max' => 1000000000, 'path' => null, 'default' => 100000],
        'countdown_minutes' => ['label' => 'Countdown (minutes)', 'type' => 'int', 'min' => 1, 'max' => 10080, 'path' => null, 'default' => 60],
        'control_hours' => ['label' => 'Hours holding sector 1 to win (in total)', 'type' => 'int', 'min' => 1, 'max' => 8760, 'path' => null, 'default' => 24],
        'hives' => ['label' => 'Hive planets', 'type' => 'int', 'min' => 1, 'max' => 50, 'path' => null, 'default' => 5],
        'hive_fighters' => ['label' => 'Fighters defending each hive', 'type' => 'int', 'min' => 0, 'max' => 10000000, 'path' => null, 'default' => 20000],
        'wave_minutes' => ['label' => 'Minutes between raider waves', 'type' => 'int', 'min' => 5, 'max' => 10080, 'path' => null, 'default' => 60],
        'ceasefire_percent' => ['label' => 'Ceasefire between players (percent of the round, from its start)', 'type' => 'int', 'min' => 0, 'max' => 100, 'path' => null, 'default' => 50],
        'upgrade_cost_percent' => ['label' => 'Ship upgrade prices (percent of normal)', 'type' => 'int', 'min' => 10, 'max' => 1000, 'path' => 'game.upgrade_cost_percent', 'default' => 200],
        'gate_cost_percent' => ['label' => 'Stellar Gate tier costs (percent of normal)', 'type' => 'int', 'min' => 1, 'max' => 10000, 'path' => 'wonder.cost_percent', 'default' => 100],
        'port_percent' => ['label' => 'Sectors with a port (percent)', 'type' => 'int', 'min' => 1, 'max' => 100, 'path' => null, 'default' => 57],
        'bounty_target' => ['label' => 'Team bounty to win (credits)', 'type' => 'int', 'min' => 1, 'max' => 1000000000000, 'path' => null, 'default' => 5000000],
        // Three captains with every component at level 25 is 750 levels.
        'ascension_target' => ['label' => 'Team upgrade levels to win (every component of every member\'s ship)', 'type' => 'int', 'min' => 1, 'max' => 100000, 'path' => null, 'default' => 750],
        'bounty_per_infamy' => ['label' => 'Automatic bounty per point of Infamy (credits)', 'type' => 'int', 'min' => 1, 'max' => 10000000, 'path' => 'infamy.bounty_per_infamy', 'default' => 1000],
        'infamy_target' => ['label' => 'Team Infamy to win', 'type' => 'int', 'min' => 1, 'max' => 1000000000, 'path' => null, 'default' => 2500],
        'bounty_per_score' => ['label' => 'Automatic bounty per point of score (credits)', 'type' => 'int', 'min' => 0, 'max' => 1000000, 'path' => 'infamy.bounty_per_score', 'default' => 100],
        'relays' => ['label' => 'Relay planets shielding each Capital', 'type' => 'int', 'min' => 1, 'max' => 20, 'path' => null, 'default' => 3],
        'capital_fighters' => ['label' => 'Fighters defending each Capital', 'type' => 'int', 'min' => 0, 'max' => 10000000, 'path' => null, 'default' => 50000],
        'relay_fighters' => ['label' => 'Fighters defending each relay', 'type' => 'int', 'min' => 0, 'max' => 10000000, 'path' => null, 'default' => 10000],
        'wave_size' => ['label' => 'Raiders in the first wave (one more each wave)', 'type' => 'int', 'min' => 1, 'max' => 50, 'path' => null, 'default' => 3],
        'core_raiders' => ['label' => 'Raiders in the core at once that overrun it', 'type' => 'int', 'min' => 1, 'max' => 500, 'path' => null, 'default' => 10],
        'gate_tier_hours' => ['label' => 'Hours to build each Stellar Gate tier', 'type' => 'int', 'min' => 0, 'max' => 720, 'path' => 'wonder.tier_hours', 'default' => 12],
    ];

    /** Settings every mode has; a mode adds its own (e.g. Blitz's target) by listing them in its defaults. */
    public const COMMON = ['round_hours', 'start_turns', 'max_turns', 'start_credits', 'turns_per_tick', 'production_multiplier'];

    public const DEFAULT_MODE = 'standard';

    private static ?array $modes = null;

    public function __construct(private Database $db, private array $config) {}

    /** @return array<string, array> mode key => preset (config/game_modes.php) */
    public static function modes(): array
    {
        return self::$modes ??= require __DIR__ . '/../../config/game_modes.php';
    }

    /** A mode's name with its variant, e.g. "Xenobe Swarm: Last Stand" (a mode without variants: just its label). */
    public static function title(string $mode): string
    {
        $preset = self::modes()[$mode] ?? null;
        if ($preset === null) {
            return $mode;
        }
        return $preset['label'] . (isset($preset['variant']) ? ': ' . $preset['variant'] : '');
    }

    /** The modes to pick from (a variant is picked after its mode). @return array<string, array> */
    public static function topModes(): array
    {
        return array_filter(self::modes(), fn($p) => !isset($p['variant_of']));
    }

    /** A mode's variants, its own first; empty for a mode without variants. @return array<string, array> key => preset */
    public static function variants(string $mode): array
    {
        $out = array_filter(self::modes(), fn($p) => ($p['variant_of'] ?? null) === $mode);
        return $out ? [$mode => self::modes()[$mode]] + $out : [];
    }

    /** The mode a variant belongs to (a mode is its own). */
    public static function parentOf(string $mode): string
    {
        return self::modes()[$mode]['variant_of'] ?? $mode;
    }

    /** The key a mode and variant choice stands for: the variant's own key, or the mode's (no or an unknown variant). */
    public static function resolve(string $mode, ?string $variant): string
    {
        return $variant !== null && $variant !== '' && (self::modes()[$variant]['variant_of'] ?? null) === $mode ? $variant : $mode;
    }

    /** The settings a mode has, in form order. @return string[] */
    public static function settingsFor(string $mode): array
    {
        $extra = array_diff(array_keys(self::modes()[$mode]['defaults'] ?? []), self::COMMON);
        return array_values(array_merge(self::COMMON, array_intersect(array_keys(self::SETTINGS), $extra)));
    }

    /** A mode's starting value for a setting: the preset's, else the server's (config), else the built-in default. */
    public static function defaultFor(string $mode, string $key, array $config): int|float
    {
        $spec = self::SETTINGS[$key];
        $value = self::modes()[$mode]['defaults'][$key] ?? ($spec['path'] ? self::configValue($config, $spec['path']) : null) ?? $spec['default'];
        return $spec['type'] === 'float' ? (float)$value : (int)$value;
    }

    private static function configValue(array $config, string $path): mixed
    {
        [$section, $name] = explode('.', $path, 2);
        return $config[$section][$name] ?? null;
    }

    /**
     * Check a mode choice. $input holds the admin's values by setting key; a blank or missing value takes the mode's
     * default (defaultFor).
     *
     * @return array{mode: string, settings: array<string, int|float>}|array{success: false, error: string, code: string}
     */
    public static function normalise(string $mode, array $input, array $config): array
    {
        $preset = self::modes()[$mode] ?? null;
        if ($preset === null) {
            return ['success' => false, 'code' => 'INVALID_GAME_MODE', 'error' => 'Choose a game mode'];
        }
        if (empty($preset['available'])) {
            return ['success' => false, 'code' => 'GAME_MODE_NOT_AVAILABLE', 'error' => self::title($mode) . ' is not available yet'];
        }
        $settings = [];
        foreach (self::settingsFor($mode) as $key) {
            $spec = self::SETTINGS[$key];
            $raw = $input[$key] ?? null;
            if ($raw === null || $raw === '') {
                $settings[$key] = self::defaultFor($mode, $key, $config);
                continue;
            }
            if (!is_numeric($raw) || ($spec['type'] === 'int' && (float)$raw != (int)$raw)
                || (float)$raw < $spec['min'] || (float)$raw > $spec['max']) {
                return ['success' => false, 'code' => 'INVALID_ROUND_SETTING',
                    'error' => "{$spec['label']} must be " . ($spec['type'] === 'int' ? 'a whole number ' : '')
                        . 'from ' . self::bound($key, $spec['min']) . ' to ' . self::bound($key, $spec['max'])];
            }
            $settings[$key] = $spec['type'] === 'float' ? round((float)$raw, 2) : (int)$raw;
        }
        return ['mode' => $mode, 'settings' => $settings];
    }

    /** The round's settings over the config (and the admin's /admin/settings changes). No round: the config as it is. */
    public static function apply(Database $db, array $config): array
    {
        try {
            $round = self::latest($db);
        } catch (\Throwable) {
            return $config;   // no rounds table yet
        }
        if ($round === null) {
            return $config;
        }
        foreach ($round['settings'] as $key => $value) {
            $path = self::SETTINGS[$key]['path'] ?? null;
            if ($path !== null) {
                [$section, $name] = explode('.', $path, 2);
                $config[$section][$name] = $value;
            }
        }
        // The mode's own rules for the round (e.g. Citadel Control opens sector 1), unless the round is over.
        if ($round['state'] !== 'ended') {
            foreach (self::modes()[$round['game_mode']]['rules'] ?? [] as $path => $value) {
                [$section, $name] = explode('.', $path, 2);
                $config[$section][$name] = $value;
            }
            // Cold War: no fighting between players for the first part of the round.
            $left = self::ceasefireLeft($round);
            if ($left !== null) {
                $config['coop']['no_pvp'] = true;
                $config['coop']['ceasefire_left'] = $left;
            }
        }
        // Scarcity: ports restock at restock_percent of the normal rate.
        $scarcity = is_array($round['modifiers'] ?? null) ? ($round['modifiers']['scarcity'] ?? null) : null;
        if (is_array($scarcity)) {
            $f = max(0, min(100, (int)($scarcity['restock_percent'] ?? 50))) / 100;
            foreach (($config['trading'] ?? []) as $commodity => $t) {
                if (is_array($t) && isset($t['regeneration_rate'])) {
                    $config['trading'][$commodity]['regeneration_rate'] = $t['regeneration_rate'] * $f;
                }
            }
        }
        $m = (float)($round['settings']['production_multiplier'] ?? 1.0);
        if ($m != 1.0) {
            if (isset($config['planet_economy']['production_rate'])) {
                $config['planet_economy']['production_rate'] *= $m;
            }
            foreach (($config['trading'] ?? []) as $commodity => $t) {
                if (is_array($t) && isset($t['regeneration_rate'])) {
                    $config['trading'][$commodity]['regeneration_rate'] = min(1.0, $t['regeneration_rate'] * $m);
                }
            }
        }
        return $config;
    }

    /** Cold War: seconds of ceasefire left in a running round, or null when there is none (now or at all). */
    public static function ceasefireLeft(array $round): ?int
    {
        $pct = (int)($round['settings']['ceasefire_percent'] ?? 0);
        if ($pct <= 0 || ($round['state'] ?? null) === 'ended' || !isset($round['seconds_total'])) {
            return null;
        }
        $left = intdiv((int)$round['seconds_total'] * $pct, 100) - (int)$round['seconds_in'];
        return $left > 0 ? $left : null;
    }

    /** The newest round, decoded, or null when no universe has been built with rounds yet. */
    private static function latest(Database $db): ?array
    {
        $row = $db->fetchOne('SELECT *, CAST(EXTRACT(EPOCH FROM ends_at - now()) AS BIGINT) AS seconds_left,
            CAST(EXTRACT(EPOCH FROM countdown_ends_at - now()) AS BIGINT) AS countdown_left,
            CAST(EXTRACT(EPOCH FROM now() - started_at) AS BIGINT) AS seconds_in,
            CAST(EXTRACT(EPOCH FROM ends_at - started_at) AS BIGINT) AS seconds_total FROM rounds ORDER BY round_id DESC LIMIT 1');
        if (!$row) {
            return null;
        }
        $row['modifiers'] = json_decode((string)$row['modifiers'], true) ?: [];
        $row['settings'] = json_decode((string)$row['settings'], true) ?: [];
        $row['winner'] = isset($row['winner']) ? json_decode((string)$row['winner'], true) : null;
        return $row;
    }

    /** Start a round (UniverseGenerator, at create and reset). Any round still open is closed first. @return int round id */
    public static function startRound(Database $db, string $mode, array $settings, string $layout, array $modifiers): int
    {
        $db->execute("UPDATE rounds SET state = 'ended', ended_at = now() WHERE state <> 'ended'");
        $row = $db->fetchOne(
            "INSERT INTO rounds (game_mode, layout, modifiers, settings, ends_at)
             VALUES (:m, :l, CAST(:mods AS JSONB), CAST(:s AS JSONB), now() + make_interval(hours => :h))
             RETURNING round_id",
            ['m' => $mode, 'l' => $layout, 'mods' => json_encode($modifiers, JSON_FORCE_OBJECT),
             's' => json_encode($settings, JSON_FORCE_OBJECT), 'h' => (int)($settings['round_hours'] ?? 720)]
        );
        return (int)$row['round_id'];
    }

    /** The current round, or null. */
    public function current(): ?array
    {
        try {
            return self::latest($this->db);
        } catch (\Throwable) {
            return null;
        }
    }

    /** A setting's value for showing to players, e.g. "48 hours", "100,000", "5x". */
    public static function format(string $key, int|float $value): string
    {
        return match ($key) {
            'round_hours' => self::hours((int)$value),
            'production_multiplier' => rtrim(rtrim(number_format((float)$value, 2), '0'), '.') . 'x',
            'countdown_minutes' => number_format((int)$value) . ' minutes',
            'control_hours' => self::hours((int)$value),
            'wave_minutes' => number_format((int)$value) . ' minutes',
            'ceasefire_percent', 'upgrade_cost_percent', 'gate_cost_percent', 'port_percent' => number_format((int)$value) . '%',
            'gate_tier_hours' => self::hours((int)$value),
            default => number_format((int)$value),
        };
    }

    /** A limit in an error message: plain numbers, in the unit the field's label names. */
    private static function bound(string $key, int|float $value): string
    {
        return self::SETTINGS[$key]['type'] === 'float'
            ? rtrim(rtrim(number_format((float)$value, 2), '0'), '.')
            : number_format((int)$value);
    }

    private static function hours(int $h): string
    {
        if ($h >= 48 && $h % 24 === 0) {
            return ($h / 24) . ' days';
        }
        return $h . ($h === 1 ? ' hour' : ' hours');
    }

    /** Seconds left as "2 days 3 hours", "45 minutes" or "ended" (null: "no end set"). */
    public static function timeLeft(?int $s): string
    {
        if ($s === null) {
            return 'no end set';
        }
        if ($s <= 0) {
            return 'ended';
        }
        $d = intdiv($s, 86400);
        $h = intdiv($s % 86400, 3600);
        $m = intdiv($s % 3600, 60);
        $parts = array_filter([$d ? "$d day" . ($d === 1 ? '' : 's') : '', $h ? "$h hour" . ($h === 1 ? '' : 's') : '',
            !$d && $m ? "$m minute" . ($m === 1 ? '' : 's') : '']);
        return $parts ? implode(' ', $parts) : 'less than a minute';
    }

    /**
     * What players are told about the current round (the Round page, the main page and GET /api/v1/game/round).
     * Universes built before rounds existed are reported as Standard with no end.
     */
    public function summary(): array
    {
        $round = $this->current();
        $mode = $round['game_mode'] ?? self::DEFAULT_MODE;
        $preset = self::modes()[$mode] ?? self::modes()[self::DEFAULT_MODE];
        $settings = [];
        foreach ($round['settings'] ?? [] as $key => $value) {
            if (isset(self::SETTINGS[$key])) {
                $settings[] = ['key' => $key, 'label' => self::SETTINGS[$key]['label'], 'value' => $value, 'text' => self::format($key, $value)];
            }
        }
        $layout = $round['layout'] ?? null;
        return [
            'round_id' => isset($round['round_id']) ? (int)$round['round_id'] : null,
            'mode' => $mode,
            'label' => self::title($mode),
            'variant' => $preset['variant'] ?? null,
            'tagline' => $preset['tagline'],
            'description' => $preset['description'],
            'win' => $preset['win'],
            'win_condition' => $preset['win_condition'],
            'layout' => $layout,
            'layout_label' => $layout !== null ? (UniverseGenerator::LAYOUTS[$layout] ?? $layout) : null,
            'modifiers' => $round !== null ? UniverseModifiers::describe($round['modifiers']) : null,
            'state' => $round['state'] ?? 'running',
            'started_at' => $round['started_at'] ?? null,
            'ends_at' => $round['ends_at'] ?? null,
            'seconds_left' => isset($round['seconds_left']) ? max(0, (int)$round['seconds_left']) : null,
            'time_left' => self::timeLeft(isset($round['seconds_left']) ? (int)$round['seconds_left'] : null),
            'settings' => $settings,
            // Blitz: the team holding the target score, and when its countdown ends.
            'countdown' => ($round['state'] ?? null) === 'countdown' ? [
                'team' => $round['countdown_name'], 'ends_at' => $round['countdown_ends_at'],
                'seconds_left' => max(0, (int)$round['countdown_left']), 'time_left' => self::timeLeft(max(0, (int)$round['countdown_left'])),
            ] : null,
            'over' => ($round['state'] ?? null) === 'ended',
            'ended_at' => $round['ended_at'] ?? null,
            'winner' => $round['winner'] ?? null,   // {name, score, members, reason} once the round is over
            'citadel' => $round !== null && $preset['win_condition'] === 'citadel_timer' ? $this->citadel($round) : null,
            'swarm' => $round !== null && $preset['win_condition'] === 'exterminate_hives' ? $this->swarm($round) : null,
            'last_stand' => $round !== null && $preset['win_condition'] === 'survive_waves' ? $this->lastStand($round) : null,
            'wonder' => $round !== null && $preset['win_condition'] === 'wonder_tier' ? $this->wonder($round) : null,
            'infamy' => $round !== null && $preset['win_condition'] === 'infamy_target' ? $this->infamy($round) : null,
            'bounty' => $round !== null && $preset['win_condition'] === 'bounty_target' ? $this->bounty($round) : null,
            'ascension' => $round !== null && $preset['win_condition'] === 'ascension_level' ? $this->ascension($round) : null,
            'factions' => $round !== null && $preset['win_condition'] === 'destroy_enemy_capital' && !empty($round['empire_team']) ? $this->factions($round) : null,
        ];
    }

    /** Asymmetric Factions: each side's players, Capital and relays still held. */
    private function factions(array $round): array
    {
        $out = [];
        foreach ((new AsymmetricFactions($this->db))->status($round) as $side => $s) {
            $out[$side] = ['name' => $s['name'], 'team' => $s['team'], 'players' => $s['players'], 'fallen' => $s['fallen'],
                'capital' => $s['capital'] ? ['name' => $s['capital']['planet_name'], 'sector' => (int)$s['capital']['sector_id']] : null,
                'shielded' => count($s['relays']) > 0, 'relays_total' => $s['relays_total'],
                'relays' => array_map(fn($r) => ['name' => $r['planet_name'], 'sector' => (int)$r['sector_id']], $s['relays'])];
        }
        return $out;
    }

    /** Pirate Havens: the target, the teams' Infamy and the Most Wanted board. */
    private function infamy(array $round): array
    {
        $target = (int)($round['settings']['infamy_target'] ?? self::defaultFor((string)$round['game_mode'], 'infamy_target', $this->config));
        try {
            $service = new InfamyService($this->db, $this->config);
            $teams = $service->teams((new WinConditions($this->db, $this->config))->standings());
            $wanted = $service->mostWanted();
        } catch (\Throwable) {
            [$teams, $wanted] = [[], []];
        }
        return [
            'target' => $target,
            'teams' => array_map(fn($t) => ['key' => $t['key'], 'name' => $t['name'], 'infamy' => $t['infamy'],
                'percent' => $target > 0 ? min(100, intdiv($t['infamy'] * 100, $target)) : 0], array_slice($teams, 0, 10)),
            'most_wanted' => array_map(fn($w) => ['name' => $w['character_name'], 'team' => $w['team_name'], 'infamy' => (int)$w['infamy'],
                'bounty' => (int)$w['bounty']], $wanted),
        ];
    }

    /** Pirate Havens: Bounty Target: each team's bounty towards the target, and the Most Wanted board. */
    private function bounty(array $round): array
    {
        $target = (int)($round['settings']['bounty_target'] ?? self::defaultFor((string)$round['game_mode'], 'bounty_target', $this->config));
        try {
            $service = new InfamyService($this->db, $this->config);
            $teams = $service->teamBounties((new WinConditions($this->db, $this->config))->standings());
            $wanted = $service->mostWanted();
        } catch (\Throwable) {
            [$teams, $wanted] = [[], []];
        }
        return [
            'target' => $target,
            'teams' => array_map(fn($t) => ['key' => $t['key'], 'name' => $t['name'], 'bounty' => $t['bounty'],
                'members' => array_column($t['members'], 'bounty', 'ship_id'),
                'percent' => $target > 0 ? (int)min(100, intdiv($t['bounty'] * 100, $target)) : 0], array_slice($teams, 0, 10)),
            'most_wanted' => array_map(fn($w) => ['name' => $w['character_name'], 'team' => $w['team_name'], 'infamy' => (int)$w['infamy'],
                'bounty' => (int)$w['bounty']], $wanted),
        ];
    }

    /** Cold War: Ascension: the ceasefire and each team's upgrade levels towards the target. */
    private function ascension(array $round): array
    {
        $target = (int)($round['settings']['ascension_target'] ?? self::defaultFor((string)$round['game_mode'], 'ascension_target', $this->config));
        $left = self::ceasefireLeft($round);
        try {
            $teams = (new Ascension($this->db))->teams((new WinConditions($this->db, $this->config))->standings());
        } catch (\Throwable) {
            $teams = [];
        }
        return [
            'target' => $target,
            'ceasefire' => $left !== null,
            'ceasefire_left' => $left !== null ? self::timeLeft($left) : null,
            'teams' => array_map(fn($t) => ['key' => $t['key'], 'name' => $t['name'], 'levels' => $t['levels'], 'members' => $t['ship_levels'],
                'percent' => $target > 0 ? (int)min(100, intdiv($t['levels'] * 100, $target)) : 0], array_slice($teams, 0, 10)),
        ];
    }

    /** Cold War: the ceasefire and the most advanced Stellar Gates. */
    private function wonder(array $round): array
    {
        $left = self::ceasefireLeft($round);
        try {
            $gates = (new StellarGate($this->db, $this->config))->leaders();
        } catch (\Throwable) {
            $gates = [];
        }
        return [
            'ceasefire' => $left !== null,
            'ceasefire_left' => $left !== null ? self::timeLeft($left) : null,
            'tiers' => StellarGate::TIERS,
            'gates' => array_map(fn($g) => ['planet' => $g['planet_name'], 'sector' => (int)$g['sector_id'], 'tier' => (int)$g['wonder_tier'],
                'owner' => $g['owner_name'], 'team' => $g['team_name'], 'building' => $g['wonder_ready_at'] !== null,
                'time_left' => $g['seconds_left'] !== null ? self::timeLeft(max(0, (int)$g['seconds_left'])) : null], $gates),
        ];
    }

    /** Xenobe Swarm: the hives still standing, the swarm raiders out hunting and the next wave. */
    private function swarm(array $round): array
    {
        try {
            $hives = $this->db->fetchAll('SELECT planet_name, sector_id FROM planets WHERE is_hive AND owner = :m ORDER BY planet_id',
                ['m' => (int)($round['swarm_mind'] ?? 0)]);
            $raiders = (int)$this->db->fetchOne(
                "SELECT COUNT(*) AS c FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
                 WHERE (p.state ->> 'swarm') = 'true' AND s.ship_destroyed = FALSE AND (p.state ->> 'retired') IS NULL"
            )['c'];
            $wave = $this->db->fetchOne('SELECT swarm_wave_at, CAST(EXTRACT(EPOCH FROM swarm_wave_at - now()) AS BIGINT) AS s FROM rounds WHERE round_id = :r',
                ['r' => (int)$round['round_id']]);
        } catch (\Throwable) {
            [$hives, $raiders, $wave] = [[], 0, null];
        }
        return [
            'hives' => array_map(fn($h) => ['name' => $h['planet_name'], 'sector' => (int)$h['sector_id']], $hives),
            'alive' => count($hives),
            'total' => (int)($round['swarm_hives'] ?? 0),
            'raiders' => $raiders,
            'next_wave_at' => $wave['swarm_wave_at'] ?? null,
            'next_wave' => isset($wave['s']) ? self::timeLeft(max(0, (int)$wave['s'])) : null,
        ];
    }

    /** Xenobe Swarm: Last Stand: the waves, the raiders out and destroyed, and the core. */
    private function lastStand(array $round): array
    {
        $swarm = new XenobeSwarm($this->db, $this->config, null);
        try {
            $wave = $this->db->fetchOne('SELECT swarm_waves, swarm_killed, swarm_core, CAST(EXTRACT(EPOCH FROM swarm_wave_at - now()) AS BIGINT) AS s FROM rounds WHERE round_id = :r',
                ['r' => (int)$round['round_id']]) ?: [];
            $stats = ['raiders' => $swarm->swarmRaiders(), 'in_core' => $swarm->coreRaiders($wave), 'planets' => $swarm->playerPlanets()];
        } catch (\Throwable) {
            [$wave, $stats] = [[], ['raiders' => 0, 'in_core' => 0, 'planets' => 0]];
        }
        $n = (int)($wave['swarm_waves'] ?? 0);
        return $stats + [
            'wave' => $n,
            'next_wave' => isset($wave['s']) ? self::timeLeft(max(0, (int)$wave['s'])) : null,
            'next_size' => (int)($round['settings']['wave_size'] ?? 3) + $n,
            'killed' => (int)($wave['swarm_killed'] ?? 0),
            'core' => $swarm->coreSectors($wave),
            'limit' => (int)($round['settings']['core_raiders'] ?? 10),
        ];
    }

    /** Citadel Control: who holds the sector and each team's time holding it (the main page's control bar, the Round page). */
    private function citadel(array $round): array
    {
        $target = 3600 * (int)($round['settings']['control_hours'] ?? self::defaultFor((string)$round['game_mode'], 'control_hours', $this->config));
        try {
            $rows = $this->db->fetchAll('SELECT team_key, name, seconds FROM citadel_control WHERE round_id = :r AND seconds > 0
                ORDER BY seconds DESC, name LIMIT 10', ['r' => (int)$round['round_id']]);
        } catch (\Throwable) {
            $rows = [];
        }
        return [
            'sector' => (int)(self::modes()[$round['game_mode']]['rules']['citadel.sector'] ?? 1),
            'holder' => $round['citadel_holder_name'] ?? null,
            'holder_key' => $round['citadel_holder'] ?? null,
            'target_seconds' => $target,
            'target' => self::format('control_hours', intdiv($target, 3600)),
            'teams' => array_map(fn($r) => ['key' => $r['team_key'], 'name' => $r['name'], 'seconds' => (int)$r['seconds'],
                'time' => self::timeLeft((int)$r['seconds']), 'percent' => $target > 0 ? min(100, intdiv((int)$r['seconds'] * 100, $target)) : 0], $rows),
        ];
    }
}
