<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;

/**
 * Damaged ship components (GitHub issue #140). A component can lose levels until it is repaired at a starbase or,
 * slowly, on its captain's own planet; the table ship_component_damage holds the levels lost per ship and component.
 * A component works at its upgrade level minus its damage, never below 0 (effective()); combat, escape and realspace
 * speed read that level. The upgrade level itself never changes, so nothing is lost when a component is repaired.
 *
 * Needs the database update add_component_damage; until it is applied nothing is damaged (available() is false,
 * forShip() is empty and every component works at its upgrade level).
 */
final class ComponentDamage
{
    public function __construct(private Database $db) {}

    /** Whether the database update add_component_damage has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('ship_component_damage');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The levels each damaged component has lost.
     * @return array<string, int> component => levels (only components with damage)
     */
    public function forShip(int $shipId): array
    {
        if (!$this->available()) {
            return [];
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT component, levels FROM ship_component_damage WHERE ship_id = :id', ['id' => $shipId]) as $row) {
            if (in_array($row['component'], Ship::COMPONENTS, true)) {
                $out[$row['component']] = (int)$row['levels'];
            }
        }
        return $out;
    }

    /**
     * Damage a component by $levels. A component cannot lose more levels than it has, so the damage is clamped to its
     * upgrade level (and an undamaged-level-0 component takes none). Hitting a component again restarts its own-planet
     * repair clock.
     *
     * @return int the levels actually added (0 when the update is missing, the ship is gone, or nothing is left to lose)
     */
    public function add(int $shipId, string $component, int $levels): int
    {
        if ($levels < 1 || !in_array($component, Ship::COMPONENTS, true) || !$this->available()) {
            return 0;
        }
        $row = $this->db->fetchOne("SELECT $component AS level FROM ships WHERE ship_id = :id", ['id' => $shipId]);
        if (!$row || (int)$row['level'] < 1) {
            return 0;
        }
        $installed = (int)$row['level'];
        $before = $this->forShip($shipId)[$component] ?? 0;
        $after = min($installed, $before + $levels);
        if ($after <= $before) {
            return 0;
        }
        $this->db->execute(
            'INSERT INTO ship_component_damage (ship_id, component, levels, updated_at) VALUES (:id, :c, :l, now())
             ON CONFLICT (ship_id, component) DO UPDATE SET levels = EXCLUDED.levels, updated_at = now()',
            ['id' => $shipId, 'c' => $component, 'l' => $after]
        );
        return $after - $before;
    }

    /**
     * Repair up to $levels levels of a component (all of its damage when $levels is 0 or more than it has).
     * @return int the levels repaired
     */
    public function repair(int $shipId, string $component, int $levels = 0): int
    {
        if (!in_array($component, Ship::COMPONENTS, true) || !$this->available()) {
            return 0;
        }
        $have = $this->forShip($shipId)[$component] ?? 0;
        if ($have < 1) {
            return 0;
        }
        $fix = $levels < 1 ? $have : min($levels, $have);
        if ($have - $fix < 1) {
            $this->db->execute('DELETE FROM ship_component_damage WHERE ship_id = :id AND component = :c', ['id' => $shipId, 'c' => $component]);
        } else {
            $this->db->execute('UPDATE ship_component_damage SET levels = :l, updated_at = now() WHERE ship_id = :id AND component = :c',
                ['l' => $have - $fix, 'id' => $shipId, 'c' => $component]);
        }
        return $fix;
    }

    /**
     * Clear every damage row of a ship (an escape-pod or free rebuild, or the admin).
     * @return int the components that were damaged
     */
    public function clear(int $shipId): int
    {
        if (!$this->available()) {
            return 0;
        }
        $count = count($this->forShip($shipId));
        if ($count > 0) {
            $this->db->execute('DELETE FROM ship_component_damage WHERE ship_id = :id', ['id' => $shipId]);
        }
        return $count;
    }

    /**
     * After a component's upgrade level has gone down (a downgrade or a refit), damage can be no larger than what is
     * left: trim it, and drop the row when nothing is.
     */
    public function clamp(int $shipId, string $component, int $level): void
    {
        if (!in_array($component, Ship::COMPONENTS, true) || !$this->available()) {
            return;
        }
        if ($level < 1) {
            $this->db->execute('DELETE FROM ship_component_damage WHERE ship_id = :id AND component = :c', ['id' => $shipId, 'c' => $component]);
        } else {
            $this->db->execute('UPDATE ship_component_damage SET levels = :l WHERE ship_id = :id AND component = :c AND levels > :l2',
                ['l' => $level, 'id' => $shipId, 'c' => $component, 'l2' => $level]);
        }
    }

    // ------------------------------------------------------------------ effective levels

    /** The level a component works at: its upgrade level minus its damage, never below 0. */
    public static function level(int $installed, int $damage): int
    {
        return max(0, $installed - max(0, $damage));
    }

    /**
     * One component's working level for a ship row.
     */
    public function effective(array $ship, string $component): int
    {
        $installed = (int)($ship[$component] ?? 0);
        if ($installed < 1 || !isset($ship['ship_id'])) {
            return max(0, $installed);
        }
        return self::level($installed, $this->forShip((int)$ship['ship_id'])[$component] ?? 0);
    }

    /**
     * The ship row with every damaged component at its working level: what combat and the escape check read. A ship
     * without damage comes back unchanged, so a fight with no damage anywhere plays exactly as it did before.
     */
    public function applyTo(array $ship): array
    {
        if (!isset($ship['ship_id'])) {
            return $ship;
        }
        foreach ($this->forShip((int)$ship['ship_id']) as $component => $damage) {
            if (isset($ship[$component])) {
                $ship[$component] = self::level((int)$ship[$component], $damage);
            }
        }
        return $ship;
    }

    /**
     * Each component with its upgrade level, its damage and its working level, for the status page and the API.
     * @return array<string, array{level: int, damage: int, effective: int}>
     */
    public function summary(array $ship): array
    {
        $damage = isset($ship['ship_id']) ? $this->forShip((int)$ship['ship_id']) : [];
        $out = [];
        foreach (Ship::COMPONENTS as $component) {
            $level = (int)($ship[$component] ?? 0);
            $lost = min($level, $damage[$component] ?? 0);
            $out[$component] = ['level' => $level, 'damage' => $lost, 'effective' => self::level($level, $lost)];
        }
        return $out;
    }

    /**
     * The own-planet repair (scheduler task planet_repair): each damaged component of a captain's ship that is in a sector
     * holding one of the captain's own planets (landed on it or not) gets one level back once $hours hours have passed
     * since it was last damaged or repaired.
     *
     * @return int the levels repaired
     */
    public function repairAtOwnPlanets(int $hours): int
    {
        if ($hours < 1 || !$this->available()) {
            return 0;
        }
        $rows = $this->db->fetchAll(
            "SELECT d.ship_id, d.component FROM ship_component_damage d
             JOIN ships s ON s.ship_id = d.ship_id
             WHERE s.ship_destroyed = FALSE AND s.is_npc = FALSE
               AND d.updated_at <= now() - make_interval(hours => :h)
               AND EXISTS (SELECT 1 FROM planets p WHERE p.owner = s.ship_id AND p.sector_id = s.sector)
             ORDER BY d.ship_id, d.component",
            ['h' => $hours]
        );
        $fixed = 0;
        foreach ($rows as $row) {
            $fixed += $this->repair((int)$row['ship_id'], (string)$row['component'], 1);
        }
        return $fixed;
    }
}
