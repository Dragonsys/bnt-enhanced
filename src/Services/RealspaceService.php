<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipType;

/**
 * Realspace navigation: sector positions and the cost of flying straight to a sector.
 *
 * Every sector has a position in light-years (universe.x/y/z) with sector 1 at the centre of a flat disc of
 * realspace.galaxy_radius. Positions follow the warp links, so linked sectors sit near each other: a breadth-first
 * walk from sector 1 puts each sector further out than the one it was reached from, in roughly the same direction,
 * then a little smoothing pulls linked sectors together. A galaxy created before realspace existed gets its
 * positions the first time they are needed; a sector added later is placed beside a linked neighbour.
 *
 * A jump costs ceil(distance / speed) turns, speed = base_speed * engine_factor ^ engines, then the ship type's turn
 * multiplier and realspace.cost_multiplier; never less than 1. MovementService::realspace() does the flying.
 */
class RealspaceService
{
    /** @var array<int, array{0: float, 1: float, 2: float}> positions read this request */
    private array $positions = [];
    private bool $checked = false;

    public function __construct(private Database $db, private array $config) {}

    private ?ComponentDamage $damage = null;

    /** Damaged engines fly at their working level (issue #140). */
    public function setDamage(ComponentDamage $damage): void
    {
        $this->damage = $damage;
    }

    private function cfg(string $key, float|int|bool $default): float|int|bool
    {
        return $this->config['realspace'][$key] ?? $default;
    }

    public function enabled(): bool
    {
        return (bool)$this->cfg('enabled', true);
    }

    public function radius(): float
    {
        return max(10.0, (float)$this->cfg('galaxy_radius', 1000));
    }

    /** Light-years per turn for this ship, at its engines' working level (upgrade level less damage). */
    public function speed(array $ship): float
    {
        $engines = max(0, (int)($ship['engines'] ?? 0));
        if ($this->damage !== null && $engines > 0 && isset($ship['ship_id'])) {
            $engines = $this->damage->effective($ship, 'engines');
        }
        return max(0.1, (float)$this->cfg('base_speed', 10)) * pow(max(1.0, (float)$this->cfg('engine_factor', 1.2)), $engines);
    }

    /** Turns to fly $distance light-years. */
    public function turnsFor(array $ship, float $distance): int
    {
        $base = (int)ceil($distance / $this->speed($ship) * max(0.01, (float)$this->cfg('cost_multiplier', 1.0)) - 1e-9);
        return ShipType::getTurnCost((string)($ship['ship_type'] ?? 'balanced'), max(1, $base));
    }

    /** Energy a fuel scoop gathers on a jump of $distance light-years (before the free-hold limit). */
    public function scoopEnergy(float $distance): int
    {
        return (int)round($distance * max(0.0, (float)$this->cfg('scoop_energy_per_ly', 1)));
    }

    // ------------------------------------------------------------------ positions

    /** @return array{0: float, 1: float, 2: float}|null */
    public function position(int $sector): ?array
    {
        $this->ensureCoordinates();
        if (!isset($this->positions[$sector])) {
            $row = $this->db->fetchOne('SELECT x, y, z FROM universe WHERE sector_id = :s', ['s' => $sector]);
            if (!$row || $row['x'] === null) {
                return null;
            }
            $this->positions[$sector] = [(float)$row['x'], (float)$row['y'], (float)$row['z']];
        }
        return $this->positions[$sector];
    }

    public function distance(int $from, int $to): ?float
    {
        $a = $this->position($from);
        $b = $this->position($to);
        return ($a === null || $b === null) ? null : self::between($a, $b);
    }

    /** @param array{0: float, 1: float, 2: float} $a */
    public static function between(array $a, array $b): float
    {
        return sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
    }

    /** Forget positions read this request (after a new universe is built). */
    public function forget(): void
    {
        $this->positions = [];
        $this->checked = false;
    }

    /**
     * Give every sector without a position one. With none placed yet the whole galaxy is laid out; otherwise each
     * missing sector goes beside a linked neighbour. @return int sectors placed
     */
    public function ensureCoordinates(): int
    {
        if ($this->checked) {
            return 0;
        }
        $this->checked = true;
        $missing = $this->db->fetchAll('SELECT sector_id FROM universe WHERE x IS NULL ORDER BY sector_id');
        if (!$missing) {
            return 0;
        }
        $adjacency = [];
        foreach ($this->db->fetchAll('SELECT link_start, link_dest FROM links') as $l) {
            $adjacency[(int)$l['link_start']][(int)$l['link_dest']] = true;
            $adjacency[(int)$l['link_dest']][(int)$l['link_start']] = true;
        }
        $ids = array_map(fn($r) => (int)$r['sector_id'], $missing);
        $placed = [];
        foreach ($this->db->fetchAll('SELECT sector_id, x, y, z FROM universe WHERE x IS NOT NULL') as $r) {
            $placed[(int)$r['sector_id']] = [(float)$r['x'], (float)$r['y'], (float)$r['z']];
        }
        $new = $placed ? $this->placeBeside($ids, $placed, $adjacency) : $this->layout($ids, $adjacency);
        $this->save($new);
        $this->positions = [];
        return count($new);
    }

    /**
     * Positions for a whole galaxy.
     * @param int[] $ids
     * @param array<int, array<int, bool>> $adjacency
     * @return array<int, array{0: float, 1: float, 2: float}>
     */
    public function layout(array $ids, array $adjacency): array
    {
        if (!$ids) {
            return [];
        }
        $radius = $this->radius();
        $known = array_flip($ids);
        $root = isset($known[1]) ? 1 : $ids[0];
        // Breadth-first from the centre: depth and the sector each one was reached from.
        $depth = [$root => 0];
        $parent = [];
        $order = [$root];
        for ($i = 0; $i < count($order); $i++) {
            $node = $order[$i];
            foreach (array_keys($adjacency[$node] ?? []) as $n) {
                if (isset($known[$n]) && !isset($depth[$n])) {
                    $depth[$n] = $depth[$node] + 1;
                    $parent[$n] = $node;
                    $order[] = $n;
                }
            }
        }
        $maxDepth = max(1, max($depth));
        foreach ($ids as $id) {                       // unreachable sectors: scattered on the rim
            if (!isset($depth[$id])) {
                $depth[$id] = $maxDepth;
                $order[] = $id;
            }
        }

        $angle = [$root => 0.0];
        $pos = [$root => [0.0, 0.0, 0.0]];
        $firstRing = 0;
        $golden = M_PI * (3 - sqrt(5));
        foreach ($order as $id) {
            if ($id === $root) {
                continue;
            }
            $d = $depth[$id];
            if (isset($parent[$id]) && $parent[$id] !== $root) {
                $spread = 1.2 / $d;
                $angle[$id] = $angle[$parent[$id]] + $spread * (2 * $this->rand() - 1);
            } elseif (isset($parent[$id])) {
                $angle[$id] = $firstRing++ * $golden;    // sector 1's neighbours spread evenly around it
            } else {
                $angle[$id] = 2 * M_PI * $this->rand();
            }
            $r = $radius * min(1.0, max(0.02, ($d - 0.5 + 0.9 * $this->rand()) / ($maxDepth + 0.4)));
            $pos[$id] = [$r * cos($angle[$id]), $r * sin($angle[$id]), $radius * 0.04 * (2 * $this->rand() - 1)];
        }

        // Pull linked sectors a little closer (sector 1 stays put), then stretch back out to the full radius.
        for ($pass = 0; $pass < 2; $pass++) {
            $next = $pos;
            foreach ($pos as $id => $p) {
                if ($id === $root) {
                    continue;
                }
                $near = array_values(array_filter(array_keys($adjacency[$id] ?? []), fn($n) => isset($pos[$n])));
                if (!$near) {
                    continue;
                }
                $avg = [0.0, 0.0, 0.0];
                foreach ($near as $n) {
                    for ($k = 0; $k < 3; $k++) {
                        $avg[$k] += $pos[$n][$k] / count($near);
                    }
                }
                for ($k = 0; $k < 3; $k++) {
                    $next[$id][$k] = 0.7 * $p[$k] + 0.3 * $avg[$k];
                }
            }
            $pos = $next;
        }
        $far = 0.0;
        foreach ($pos as $p) {
            $far = max($far, sqrt($p[0] ** 2 + $p[1] ** 2));
        }
        $scale = $far > 0 ? $radius / $far : 1.0;
        foreach ($pos as $id => $p) {
            $pos[$id] = [round($p[0] * $scale, 2), round($p[1] * $scale, 2), round($p[2], 2)];
        }
        return $pos;
    }

    /**
     * New sectors in a galaxy that already has positions: beside a placed neighbour, or at a random spot inside the disc.
     * @return array<int, array{0: float, 1: float, 2: float}>
     */
    private function placeBeside(array $ids, array $placed, array $adjacency): array
    {
        $radius = $this->radius();
        $out = [];
        foreach ($ids as $id) {
            $anchor = null;
            foreach (array_keys($adjacency[$id] ?? []) as $n) {
                if (isset($placed[$n])) {
                    $anchor = $placed[$n];
                    break;
                }
            }
            if ($anchor === null) {
                $a = 2 * M_PI * $this->rand();
                $r = $radius * sqrt($this->rand());
                $anchor = [$r * cos($a), $r * sin($a), 0.0];
            }
            $a = 2 * M_PI * $this->rand();
            $step = $radius * 0.03;
            $p = [$anchor[0] + $step * cos($a), $anchor[1] + $step * sin($a), $anchor[2]];
            $len = sqrt($p[0] ** 2 + $p[1] ** 2);
            if ($len > $radius) {
                $p[0] *= $radius / $len;
                $p[1] *= $radius / $len;
            }
            $out[$id] = $placed[$id] = [round($p[0], 2), round($p[1], 2), round($p[2], 2)];
        }
        return $out;
    }

    /** @param array<int, array{0: float, 1: float, 2: float}> $positions */
    public function save(array $positions): void
    {
        foreach (array_chunk($positions, 500, true) as $chunk) {
            $values = [];
            $params = [];
            $i = 0;
            foreach ($chunk as $id => $p) {
                $values[] = "(CAST(:i$i AS INT), CAST(:x$i AS DOUBLE PRECISION), CAST(:y$i AS DOUBLE PRECISION), CAST(:z$i AS DOUBLE PRECISION))";
                $params += ["i$i" => $id, "x$i" => $p[0], "y$i" => $p[1], "z$i" => $p[2]];
                $i++;
            }
            $this->db->execute('UPDATE universe u SET x = v.x, y = v.y, z = v.z FROM (VALUES ' . implode(', ', $values)
                . ') AS v(id, x, y, z) WHERE u.sector_id = v.id', $params);
        }
    }

    private function rand(): float
    {
        return mt_rand() / mt_getrandmax();   // NOSONAR: game randomness, not security
    }

    // ------------------------------------------------------------------ quotes

    /**
     * What a jump from the ship's sector to $target would cost. Moves nothing.
     * @return array{success: bool, error?: string, code?: string, target?: int, distance?: float, speed?: float,
     *   turns_needed?: int, turns_available?: int, enough_turns?: bool, scoop_energy?: int}
     */
    public function quote(array $ship, int $target): array
    {
        if (!$this->enabled()) {
            return ['success' => false, 'error' => 'Realspace travel is switched off on this server', 'code' => 'REALSPACE_DISABLED'];
        }
        if ($target < 1 || !$this->db->fetchOne('SELECT 1 AS x FROM universe WHERE sector_id = :s', ['s' => $target])) {
            return ['success' => false, 'error' => 'There is no sector ' . $target, 'code' => 'SECTOR_NOT_FOUND'];
        }
        if ($target === (int)$ship['sector']) {
            return ['success' => false, 'error' => "You are already in sector $target", 'code' => 'ALREADY_THERE'];
        }
        $distance = $this->distance((int)$ship['sector'], $target);
        if ($distance === null) {
            return ['success' => false, 'error' => 'Your position in space is unknown', 'code' => 'NO_POSITION'];
        }
        $turns = $this->turnsFor($ship, $distance);
        return [
            'success' => true,
            'target' => $target,
            'distance' => round($distance, 1),
            'speed' => round($this->speed($ship), 1),
            'turns_needed' => $turns,
            'turns_available' => (int)$ship['turns'],
            'enough_turns' => (int)$ship['turns'] >= $turns,
            'scoop_energy' => empty($ship['dev_fuelscoop']) ? 0 : $this->scoopEnergy($distance),
        ];
    }
}
