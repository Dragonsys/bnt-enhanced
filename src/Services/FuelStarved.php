<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * The Fuel-Starved universe modifier (GitHub issue #83). While it is on, every warp jump burns energy from the hold
 * (energy_per_jump, 10 by default) and a realspace jump burns that much for every turn it costs. A ship without
 * enough energy still jumps, but drifts: the jump costs drift_multiplier times the turns (3 by default) and burns no
 * energy, so nobody is stranded. Fuel scoops gather nothing in a Fuel-Starved round.
 */
final class FuelStarved
{
    private ?array $settings = null;
    private bool $loaded = false;

    /** NPC traders and trade routes keep enough energy for this many jumps when they can buy it. */
    public const RESERVE_JUMPS = 20;

    public function __construct(private \BNT\Core\Database $db, private UniverseModifiers $modifiers) {}

    /** The round's settings (energy_per_jump, drift_multiplier) when the modifier is on, else null. */
    public function settings(): ?array
    {
        if (!$this->loaded) {
            try {
                $s = $this->modifiers->fuelStarved();
            } catch (\Throwable) {
                $s = null;   // no settings table yet
            }
            $this->settings = is_array($s) ? $s : null;
            $this->loaded = true;
        }
        return $this->settings;
    }

    public function active(): bool
    {
        return $this->settings() !== null;
    }

    /** Energy a warp jump burns this round (0 when the modifier is off). */
    public function perJump(): int
    {
        return max(0, (int)($this->settings()['energy_per_jump'] ?? 0));
    }

    public function driftMultiplier(): int
    {
        return max(1, (int)($this->settings()['drift_multiplier'] ?? 3));
    }

    /**
     * What a trip costs in fuel: $jumpUnits is 1 for a warp jump, or the turns a realspace jump costs.
     * @return array{burn: int, drift: bool} burn = energy taken; drift = not enough energy, so the turns are multiplied
     */
    public function plan(array $ship, int $jumpUnits): array
    {
        $need = $this->perJump() * max(0, $jumpUnits);
        if ($need <= 0) {
            return ['burn' => 0, 'drift' => false];
        }
        return (int)($ship['ship_energy'] ?? 0) >= $need ? ['burn' => $need, 'drift' => false] : ['burn' => 0, 'drift' => true];
    }

    /** The energy NPC traders and trade routes keep aboard (0 when the modifier is off). */
    public function reserve(): int
    {
        return $this->perJump() * self::RESERVE_JUMPS;
    }

    /**
     * At a port that sells energy, buy up to the reserve (as far as credits, free holds, stock and a Scarcity limit
     * allow) through the normal trade, so the price and rules are the same as for anyone. Used by NPC traders and
     * trade routes so they plan for fuel. Returns the energy bought.
     */
    public function topUp(TradeService $trade, int $shipId): int
    {
        if (!$this->active()) {
            return 0;
        }
        $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$ship) {
            return 0;
        }
        $want = $this->reserve() - (int)$ship['ship_energy'];
        $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => (int)$ship['sector']]);
        if ($want <= 0 || !$sector || !in_array('energy', TradeService::portSells((string)$sector['port_type']), true)) {
            return 0;
        }
        $unit = max(1, (int)$trade->prices($sector, $trade->bonusFor($ship))['energy']['buy']);
        $space = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
        $amount = min($want, $space, intdiv((int)$ship['credits'], $unit), (int)$sector['port_energy'], TradeService::quotaLeft($sector) ?? PHP_INT_MAX);
        if ($amount <= 0) {
            return 0;
        }
        return !empty($trade->trade($shipId, 'energy', 'buy', $amount)['success']) ? $amount : 0;
    }

    /** Forget the cached settings (a new round started). */
    public function forget(): void
    {
        $this->loaded = false;
        $this->settings = null;
    }
}
