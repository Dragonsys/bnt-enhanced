<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\ShipCapacity;
use BNT\Models\Upgrade;

/**
 * Repairs (GitHub issue #140). Armour points, which only the sign-up, an escape-pod rebuild or the admin ever set, can be
 * bought at a starbase, and damaged components (ComponentDamage) are repaired there or, slowly and for free, on the
 * captain's own planet. The web (Upgrades page), the API and the scheduler all come through here.
 *
 * Starbase prices (config section 'repairs', Admin -> Settings -> Repairs):
 *   armor_price     credits per armour point (default 5), at the starbase's alignment prices like fighters and torpedoes;
 *                   a ship holds at most the armour points its Armor level allows (ShipCapacity::armorPoints)
 *   component_pct   what repairing a damaged level costs, as a share of what that level costs to buy at the Upgrades page
 *                   (default 60), with the same engineering discount and alignment prices
 * Own planet (the planet_repair task, every 2 minutes): a ship that is in a sector holding one of its own planets, landed
 * on it or not, gets
 *   planet_armor_pct       of its armour maximum back per tick (default 0.5%, at least 1 point), and
 *   planet_component_hours one damaged level of each damaged component back per this many hours (default 6; 0 = off).
 * It costs nothing; NPC ships never use it (they restock armour themselves).
 */
final class RepairService
{
    public const DEFAULT_ARMOR_PRICE = 5;
    public const DEFAULT_COMPONENT_PCT = 60;
    public const DEFAULT_PLANET_ARMOR_PCT = 0.005;
    public const DEFAULT_PLANET_COMPONENT_HOURS = 6;

    public function __construct(
        private Database $db,
        private TradeService $trade,
        private ComponentDamage $damage,
        private array $config
    ) {}

    private function cfg(string $key, int|float|bool $default): int|float|bool
    {
        return $this->config['repairs'][$key] ?? $default;
    }

    public function armorPrice(): int
    {
        return max(0, (int)$this->cfg('armor_price', self::DEFAULT_ARMOR_PRICE));
    }

    public function componentPct(): int
    {
        return max(0, (int)$this->cfg('component_pct', self::DEFAULT_COMPONENT_PCT));
    }

    public function planetEnabled(): bool
    {
        return (bool)$this->cfg('planet_enabled', true);
    }

    public function damage(): ComponentDamage
    {
        return $this->damage;
    }

    // ------------------------------------------------------------------ prices

    /** What $points armour points cost this ship here, with the starbase's alignment prices. */
    public function armourCost(array $ship, int $points): int
    {
        return $this->trade->adjustPurchase(max(0, $points) * $this->armorPrice(), $ship);
    }

    /** The armour points this ship can still take: its armour maximum less what it has. */
    public static function armourRoom(array $ship): int
    {
        return max(0, ShipCapacity::armorPoints((int)$ship['armor']) - (int)$ship['armor_pts']);
    }

    /**
     * What repairing $levels damaged levels of $component costs: the price of buying those levels, from the working level
     * up, at the engineering discount and the starbase's alignment prices, times component_pct.
     */
    public function componentCost(array $ship, string $component, int $levels, int $damaged): int
    {
        $working = ComponentDamage::level((int)$ship[$component], $damaged);
        [$discount, $factor] = $this->trade->upgradePriceTerms($ship, true);
        $full = Upgrade::upgradeLevelsCost($working, max(0, $levels), $this->config, $discount, $factor);
        return (int)ceil($full * $this->componentPct() / 100);
    }

    // ------------------------------------------------------------------ what the page and the API show

    /**
     * The armour and every damaged component of this ship, with prices, and why a repair cannot be bought now (null when
     * it can). Used by the Upgrades page and GET /api/v1/game/repair.
     */
    public function options(array $ship): array
    {
        $atStarbase = $this->trade->isAtStarbase($ship);
        $refused = $atStarbase ? $this->trade->starbaseRefusal($ship) : null;
        $blocked = !$atStarbase ? 'Repairs are bought at a starbase' : $refused;
        $credits = (int)$ship['credits'];

        $room = self::armourRoom($ship);
        $each = $this->armourCost($ship, 1);
        $affordable = $each > 0 ? min($room, intdiv($credits, $each)) : $room;
        $armour = [
            'points' => (int)$ship['armor_pts'], 'max' => ShipCapacity::armorPoints((int)$ship['armor']), 'room' => $room,
            'price_each' => $each, 'cost_full' => $this->armourCost($ship, $room), 'affordable' => $affordable,
            'blocked' => $blocked ?? ($room === 0 ? 'Your armour is full' : null),
        ];

        $components = [];
        foreach ($this->damage->forShip((int)$ship['ship_id']) as $component => $levels) {
            $levels = min($levels, (int)$ship[$component]);
            if ($levels < 1) {
                continue;
            }
            $one = $this->componentCost($ship, $component, 1, $levels);
            $all = $this->componentCost($ship, $component, $levels, $levels);
            $components[$component] = [
                'component' => $component, 'name' => Upgrade::getComponentInfo($component)['name'], 'level' => (int)$ship[$component],
                'damage' => $levels, 'effective' => ComponentDamage::level((int)$ship[$component], $levels),
                'cost_one' => $one, 'cost_all' => $all,
                'blocked' => $blocked ?? ($credits < $one ? sprintf('A repair costs %s credits; you have %s', number_format($one), number_format($credits)) : null),
            ];
        }

        $planet = ['enabled' => $this->planetEnabled(), 'armor_pct' => (float)$this->cfg('planet_armor_pct', self::DEFAULT_PLANET_ARMOR_PCT),
            'component_hours' => max(0, (int)$this->cfg('planet_component_hours', self::DEFAULT_PLANET_COMPONENT_HOURS)),
            'at_own_planet' => $this->atOwnPlanet((int)$ship['ship_id'], (int)$ship['sector'])];

        return ['at_starbase' => $atStarbase, 'update_applied' => $this->damage->available(), 'component_pct' => $this->componentPct(),
            'armour' => $armour, 'components' => $components, 'planet' => $planet];
    }

    /** Whether the ship is in a sector that holds one of its own planets (landed or not). */
    public function atOwnPlanet(int $shipId, int $sector): bool
    {
        return $this->db->fetchOne('SELECT 1 AS x FROM planets WHERE owner = :s AND sector_id = :sec LIMIT 1', ['s' => $shipId, 'sec' => $sector]) !== null;
    }

    // ------------------------------------------------------------------ buying

    /** Buy armour points at a starbase, all or nothing, up to what the ship's Armor level holds. */
    public function buyArmour(array $ship, int $points): array
    {
        if ($why = $this->starbaseBlock($ship)) {
            return $why;
        }
        if ($points < 1) {
            return $this->fail('Choose at least 1 armour point', 'INVALID_AMOUNT');
        }
        $ship = $this->fresh($ship);
        if ($ship === null) {
            return $this->fail('Ship not found', 'NOT_FOUND');
        }
        $room = self::armourRoom($ship);
        if ($room === 0) {
            return $this->fail('Your armour is already full (' . number_format(ShipCapacity::armorPoints((int)$ship['armor'])) . ' points)', 'ARMOUR_FULL');
        }
        if ($points > $room) {
            return $this->fail('Your ship has room for only ' . number_format($room) . ' more armour points', 'ARMOUR_ROOM');
        }
        $cost = $this->armourCost($ship, $points);
        if ((int)$ship['credits'] < $cost) {
            return $this->fail('Not enough credits. Need ' . number_format($cost) . ' credits.', 'INSUFFICIENT_CREDITS');
        }
        // One guarded UPDATE, so a double click cannot overspend or overfill the ship.
        $done = $this->db->execute(
            'UPDATE ships SET credits = credits - :cost, armor_pts = armor_pts + :n
             WHERE ship_id = :id AND ship_destroyed = FALSE AND armor = :lvl AND credits >= :cost2
               AND armor_pts <= CAST(:cap AS BIGINT) - CAST(:n2 AS BIGINT)',
            ['cost' => $cost, 'cost2' => $cost, 'n' => $points, 'n2' => $points, 'lvl' => (int)$ship['armor'],
                'cap' => ShipCapacity::armorPoints((int)$ship['armor']), 'id' => (int)$ship['ship_id']]
        );
        if (!$done) {
            return $this->fail('Your ship changed while buying; please try again', 'REPAIR_CHANGED');
        }
        return ['success' => true, 'points' => $points, 'cost' => $cost, 'armour' => (int)$ship['armor_pts'] + $points,
            'message' => sprintf('Bought %s armour points for %s credits', number_format($points), number_format($cost))];
    }

    /** Repair $levels damaged levels of a component at a starbase (0 = all of its damage), all or nothing. */
    public function repairComponent(array $ship, string $component, int $levels = 0): array
    {
        if ($why = $this->starbaseBlock($ship)) {
            return $why;
        }
        if (!Upgrade::isValidComponent($component)) {
            return $this->fail('Invalid component', 'INVALID_COMPONENT');
        }
        if (!$this->damage->available()) {
            return $this->fail('Repairs are not ready yet: the server admin has to apply the database update add_component_damage.', 'UPDATE_NEEDED');
        }
        $id = (int)$ship['ship_id'];
        $name = Upgrade::getComponentInfo($component)['name'];
        $this->db->beginTransaction();
        try {
            $row = $this->db->fetchOne("SELECT * FROM ships WHERE ship_id = :id AND ship_destroyed = FALSE FOR UPDATE", ['id' => $id]);
            $have = $row ? min((int)$row[$component], $this->damage->forShip($id)[$component] ?? 0) : 0;
            if ($have < 1) {
                $this->db->rollback();
                return $this->fail("$name is not damaged", 'NOT_DAMAGED');
            }
            $fix = $levels < 1 ? $have : $levels;
            if ($fix > $have) {
                $this->db->rollback();
                return $this->fail(sprintf('%s has only %d damaged level%s', $name, $have, $have === 1 ? '' : 's'), 'TOO_MANY_LEVELS');
            }
            $cost = $this->componentCost($row, $component, $fix, $have);
            if ((int)$row['credits'] < $cost) {
                $this->db->rollback();
                return $this->fail(sprintf('Repairing %s costs %s credits; you have %s', $name, number_format($cost), number_format((int)$row['credits'])), 'INSUFFICIENT_CREDITS');
            }
            $this->db->execute('UPDATE ships SET credits = credits - :c WHERE ship_id = :id', ['c' => $cost, 'id' => $id]);
            $this->damage->repair($id, $component, $fix);
            $this->damage->clamp($id, $component, (int)$row[$component]);   // a left-over row bigger than the level goes too
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return ['success' => true, 'component' => $component, 'levels' => $fix, 'cost' => $cost, 'remaining_damage' => $have - $fix,
            'message' => sprintf('%s repaired by %d level%s for %s credits', $name, $fix, $fix === 1 ? '' : 's', number_format($cost))];
    }

    // ------------------------------------------------------------------ own planets (scheduler task planet_repair)

    /**
     * The scheduler task: every ship that is in a sector with one of its own planets gets armour points back and, once its
     * clock has run, one level of each damaged component. $cycles are the ticks that have passed since the last run.
     */
    public function planetTick(int $cycles = 1): string
    {
        if (!$this->planetEnabled()) {
            return 'Own-planet repairs are turned off';
        }
        $cycles = max(1, min($cycles, 720));
        $rate = max(0.0, (float)$this->cfg('planet_armor_pct', self::DEFAULT_PLANET_ARMOR_PCT));
        $ships = 0;
        if ($rate > 0) {
            $ships = $this->db->query(
                'UPDATE ships SET armor_pts = LEAST(m.mx, armor_pts + GREATEST(1, CEIL(m.mx * CAST(:rate AS NUMERIC) * CAST(:cycles AS INTEGER))))
                 FROM (SELECT s.ship_id, LEAST(2147483647, ROUND(POWER(1.5::numeric, s.armor) * 100)) AS mx FROM ships s
                       WHERE s.ship_destroyed = FALSE AND s.is_npc = FALSE
                         AND EXISTS (SELECT 1 FROM planets p WHERE p.owner = s.ship_id AND p.sector_id = s.sector)) m
                 WHERE ships.ship_id = m.ship_id AND ships.armor_pts < m.mx',
                ['rate' => sprintf('%.12F', $rate), 'cycles' => $cycles]
            )->rowCount();
        }
        $levels = $this->damage->repairAtOwnPlanets(max(0, (int)$this->cfg('planet_component_hours', self::DEFAULT_PLANET_COMPONENT_HOURS)));
        return sprintf('Repaired armour on %d ships and %d damaged component levels at own planets', $ships, $levels);
    }

    // ------------------------------------------------------------------ helpers

    /** Why starbase repairs are not available to this ship here, as a failure result, or null when they are. */
    private function starbaseBlock(array $ship): ?array
    {
        if (!$this->trade->isAtStarbase($ship)) {
            return $this->fail('Repairs are bought at a starbase', 'NOT_STARBASE');
        }
        if ($refusal = $this->trade->starbaseRefusal($ship)) {
            return $this->fail($refusal, 'SERVICE_REFUSED');
        }
        return null;
    }

    private function fresh(array $ship): ?array
    {
        return $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id AND ship_destroyed = FALSE', ['id' => (int)$ship['ship_id']]);
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
