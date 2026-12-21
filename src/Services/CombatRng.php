<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * The one random source for chance in combat (issue #142). A small xorshift32 generator on plain integers, so a seed gives
 * the same numbers on every PHP version and platform; a fight stores its seed and can be played again roll for roll.
 * Nothing else in the game uses it, and it never touches PHP's own random state.
 */
final class CombatRng
{
    public const MAX_SEED = 2147483647;

    private int $seed;
    private int $state;
    private int $draws = 0;

    /** Any integer is a seed; it is folded into 1..MAX_SEED (a seed already in that range stays as it is), which is what is stored with the fight. */
    public function __construct(int $seed)
    {
        $this->seed = (($seed - 1) % self::MAX_SEED + self::MAX_SEED) % self::MAX_SEED + 1;
        // Spread small seeds over the whole state (a multiplicative hash), never 0 (xorshift would stay there).
        $this->state = (($this->seed * 2654435761) & 0xFFFFFFFF) ?: 0x9E3779B9;
        for ($i = 0; $i < 4; $i++) {
            $this->step();
        }
    }

    /** The seed to store with a fight and to build the generator from again. */
    public function seed(): int
    {
        return $this->seed;
    }

    /** How many numbers have been drawn (a replay must draw as many). */
    public function draws(): int
    {
        return $this->draws;
    }

    private function step(): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        return $this->state = $x & 0xFFFFFFFF;
    }

    /** A float from 0 up to, not including, 1. */
    public function float(): float
    {
        $this->draws++;
        return $this->step() / 4294967296.0;
    }

    /** True with probability $p (a fraction from 0 to 1). */
    public function chance(float $p): bool
    {
        return $this->float() < $p;
    }

    /** A whole number from $min to $max, both included. */
    public function int(int $min, int $max): int
    {
        if ($max <= $min) {
            $this->float();   // draw anyway, so a replay stays in step
            return $min;
        }
        return $min + (int)floor($this->float() * ($max - $min + 1));
    }

    /** One of the items, each equally likely. */
    public function pick(array $items): mixed
    {
        $items = array_values($items);
        return $items[$this->int(0, count($items) - 1)];
    }
}
