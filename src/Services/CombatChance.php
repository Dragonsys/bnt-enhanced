<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * Settings for chance in combat (issue #142): config section `combat_chance`, edited on Admin -> Settings. The master
 * switch `enabled` is off by default, and while it is off every fight gives exactly the results it always did. Each of
 * the four rolls (hit chance with damage spread, component damage, lucky hit, escape chance) has its own switch that
 * only counts while the master switch is on.
 */
final class CombatChance
{
    /** Every setting with its default; a fight stores the values it used, so a replay needs no settings. */
    public const DEFAULTS = [
        'enabled' => false,
        'hit_enabled' => true,
        'hit_base_pct' => 85,        // hit chance at equal levels; + hit_per_beam_pct per attacker beams level, - hit_per_engine_pct per defender engines level
        'hit_per_beam_pct' => 5,
        'hit_per_engine_pct' => 5,
        'hit_min_pct' => 10,
        'hit_max_pct' => 95,
        'spread_pct' => 10,          // a hit does 90% to 110% of its damage
        'damage_enabled' => true,
        'damage_chance_pct' => 30,   // chance that a hit that did damage knocks levels off one component of the ship it hit
        'damage_max_levels' => 2,    // it loses 1 up to this many levels
        'lucky_enabled' => true,
        'lucky_chance_pct' => 5,     // the defender's counter-strike that hit does lucky_multiplier times its damage
        'lucky_multiplier' => 2.0,
        'escape_enabled' => true,
        'escape_base_pct' => 30,     // escape chance at equal levels; + escape_per_level_pct per level of the better of the engines and cloak advantages
        'escape_per_level_pct' => 10,
        'escape_min_pct' => 5,
        'escape_max_pct' => 95,
        'escape_damage_pct' => 20,   // chance that a successful escape costs one level of the engines, shields or armour
    ];

    private ?int $nextSeed = null;

    public function __construct(private array $config = [])
    {
    }

    /** Every setting's value now, with defaults for the ones the config does not have. */
    public function settings(): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $value = $this->config['combat_chance'][$key] ?? $default;
            $out[$key] = is_bool($default) ? filter_var($value, FILTER_VALIDATE_BOOLEAN) : (is_float($default) ? (float)$value : (int)$value);
        }
        return $out;
    }

    /** The master switch. */
    public function enabled(): bool
    {
        return (bool)$this->settings()['enabled'];
    }

    /** Whether one roll ('hit', 'damage', 'lucky' or 'escape') is in play: the master switch and its own. */
    public function on(string $roll): bool
    {
        $s = $this->settings();
        return $s['enabled'] && !empty($s[$roll . '_enabled']);
    }

    /** The seed of the next fight: a random one, or the one a test asked for (used once). */
    public function newSeed(): int
    {
        if ($this->nextSeed !== null) {
            $seed = $this->nextSeed;
            $this->nextSeed = null;
            return $seed;
        }
        return random_int(1, CombatRng::MAX_SEED);
    }

    /** Tests: make the next fight use this seed. */
    public function useSeed(?int $seed): void
    {
        $this->nextSeed = $seed;
    }
}
