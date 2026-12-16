<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipType;

/**
 * The player's navigation computer and long-range scanner.
 *
 * plot() finds the shortest warp route to a sector and prices it in turns; travel() flies it with
 * MovementService::goTo, which stops early on mines, sector fighters, a threatening ship or when turns run out.
 * longRangeScan() spends turns to look at every sector within a few jumps: port, planets, ships (cloaked ships
 * with a cloak above your sensors stay hidden) and whether defences are deployed there.
 * realspaceQuote() and jump() price and fly a realspace jump straight to any sector (RealspaceService).
 */
class NavigationService
{
    public function __construct(
        private Database $db,
        private SectorGraph $graph,
        private MovementService $movement,
        private Ship $ships,
        private array $config,
        private ?TradeService $trade = null,
        private ?RealspaceService $realspace = null
    ) {}

    private ?HazardSummary $hazards = null;
    private ?ExploredSectors $explored = null;

    /** The hazard banner for plotted courses and realspace quotes, and the memory a long-range scan adds to (issue #92). */
    public function setHazards(HazardSummary $hazards, ExploredSectors $explored): void
    {
        $this->hazards = $hazards;
        $this->explored = $explored;
    }

    private ?BlindNavigation $blind = null;

    /** Blind Navigation rounds (issue #79): courses use only the links a player knows, and scans are weaker. */
    public function setBlind(BlindNavigation $blind): void
    {
        $this->blind = $blind;
    }

    /** Whether Blind Navigation applies to this ship (a player's ship in a round with the modifier on). */
    private function blindFor(array $ship): bool
    {
        return $this->blind !== null && $this->blind->appliesTo($ship);
    }

    public function realspaceEnabled(): bool
    {
        return (bool)$this->realspace?->enabled();
    }

    /** What a realspace jump to $target would cost. Moves nothing. */
    public function realspaceQuote(array $ship, int $target): array
    {
        if (!$this->realspace) {
            return ['success' => false, 'error' => 'Realspace travel is switched off on this server', 'code' => 'REALSPACE_DISABLED'];
        }
        $quote = $this->realspace->quote($ship, $target);
        if ($quote['success'] && $this->hazards) {
            $quote['hazards'] = $this->hazards->forSector($ship, $target);   // null when the captain switched it off
        }
        return $quote;
    }

    /**
     * Realspace jump straight to $target (all turns paid up front; defences at the destination still apply).
     * @return array MovementService::realspace() result plus message and arrived
     */
    public function jump(array $ship, int $target): array
    {
        $r = $this->movement->realspace($ship, $target);
        if (!$r['success']) {
            return $r;
        }
        $r['sector'] = (int)$r['ship']['sector'];
        $r['arrived'] = !$r['destroyed'];
        $trip = number_format((float)$r['distance'], 1) . ' light-years, ' . number_format((int)$r['turns_used']) . ' turns';
        $r['message'] = $r['destroyed'] ? "Your ship was destroyed arriving in sector $target ($trip)"
            : "Realspace jump to sector $target ($trip)" . (!empty($r['fuel_scooped']) ? '; your fuel scoop gathered ' . number_format((int)$r['fuel_scooped']) . ' energy' : '')
                . (!empty($r['drifting']) ? '; out of fuel, so you drifted at extra turns' : (!empty($r['fuel_burned']) ? '; it burned ' . number_format((int)$r['fuel_burned']) . ' energy' : ''));
        return $r;
    }


    /** Longest course the computer will plot, in jumps. */
    public function maxHops(): int
    {
        return max(1, min((int)($this->config['navigation']['max_hops'] ?? 20), (int)($this->config['npc']['max_path_depth'] ?? 20)));
    }

    /**
     * Shortest route from the ship's sector to $target, with its turn cost.
     * @return array{success: bool, error?: string, code?: string, target?: int, path?: list<array>, hops?: int,
     *   turns_per_hop?: float, turns_first_hop?: int, turns_needed?: int, turns_available?: int, enough_turns?: bool}
     * turns_per_hop is the ship type's average (0.5 for a Scout); turns_needed counts carried-over credit.
     */
    public function plot(array $ship, int $target): array
    {
        $from = (int)$ship['sector'];
        if ($target < 1 || !$this->db->fetchOne('SELECT 1 AS x FROM universe WHERE sector_id = :s', ['s' => $target])) {
            return ['success' => false, 'error' => 'There is no sector ' . $target, 'code' => 'SECTOR_NOT_FOUND'];
        }
        $blind = $this->blindFor($ship);
        // Blind Navigation: only the links the player knows, so a course never reveals the way through unseen sectors.
        $path = ($blind ? $this->blind->graph($ship) : $this->graph)->path($from, $target, $this->maxHops());
        if ($path === null && $blind) {
            return ['success' => false, 'code' => 'NO_KNOWN_ROUTE',
                'error' => "You know no warp route to sector $target within " . $this->maxHops() . ' jumps. Explore towards it, '
                    . 'or launch a survey probe to chart the sectors around it'];
        }
        if ($path === null) {
            return ['success' => false, 'code' => 'NO_ROUTE',
                'error' => "No warp route to sector $target within " . $this->maxHops() . ' jumps'];
        }
        $type = (string)$ship['ship_type'];
        $credit = (int)($ship['turn_credit'] ?? 0);
        $hops = count($path) - 1;
        $needed = ShipType::jumpTurns($type, $hops, $credit);
        $steps = $this->describe($path, $blind ? $this->blind->charted($ship) : null);
        $extra = [];
        if ($blind) {
            $extra['blind'] = true;
        }
        if ($this->hazards) {
            // What the captain already knows about each sector on the way (null when switched off): never live data.
            $summaries = $hops > 0 ? $this->hazards->forPath($ship, $path) : null;
            foreach ($steps as $i => $step) {
                $steps[$i]['hazards'] = $i > 0 ? ($summaries[$step['sector_id']] ?? null) : null;
            }
            $extra['hazards'] = $summaries[$target] ?? null;
        }
        return [
            'success' => true,
            'target' => $target,
            'path' => $steps,
            'hops' => $hops,
            'turns_per_hop' => ShipType::turnsPerJump($type),
            'turns_first_hop' => ShipType::jumpTurns($type, 1, $credit),
            'turns_needed' => $needed,
            'turns_available' => (int)$ship['turns'],
            'enough_turns' => (int)$ship['turns'] >= $needed,
        ] + $extra;
    }

    /** Fly the plotted course. Stops early on hazards (see MovementService::goTo). */
    public function travel(array $ship, int $target): array
    {
        $plot = $this->plot($ship, $target);
        if (!$plot['success']) {
            return $plot;
        }
        if ($plot['hops'] > 0 && (int)$ship['turns'] < $plot['turns_first_hop']) {
            return ['success' => false, 'error' => 'Not enough turns for even one jump', 'code' => 'INSUFFICIENT_TURNS'];
        }
        // Blind Navigation: fly the course that was plotted from the known links, not the shortest real one.
        $route = $this->blindFor($ship) ? array_map(fn(array $s) => (int)$s['sector_id'], $plot['path']) : null;
        $r = $this->movement->goTo($ship, $target, $this->maxHops(), true, $route);
        if (!$r['success']) {
            return $r;
        }
        $r['message'] = $this->summary($r, $target);
        $r['arrived'] = (int)$r['sector'] === $target;
        return $r;
    }

    /** One line for the player about how the trip went. */
    public function summary(array $r, int $target): string
    {
        $jumps = count(array_filter($r['steps'], fn($s) => !isset($s['error'])));
        $trip = $jumps . ($jumps === 1 ? ' jump' : ' jumps') . ', ' . number_format((int)$r['turns_used']) . ' turns';
        return match ($r['stopped_because']) {
            'already_there' => "You are already in sector $target",
            'arrived' => "Arrived in sector $target ($trip)",
            'destroyed' => "Your ship was destroyed on the way, in sector {$r['sector']}",
            'defences' => "Sector defences stopped you in sector {$r['sector']} ($trip)",
            'customs' => "Customs stopped you in sector {$r['sector']} ($trip)",
            'customs_stop' => 'Customs has stopped your ship: submit, bribe or flee first',
            'hostile_ship' => "A hostile ship in sector {$r['sector']} made you drop out of warp ($trip)",
            'insufficient_turns' => "Out of turns in sector {$r['sector']} ($trip)",
            'defences_block_protected' => "Hostile defences ahead turned your protected ship back in sector {$r['sector']} ($trip)",
            default => "Stopped in sector {$r['sector']} ($trip)",
        };
    }

    public function scanTurns(): int
    {
        return max(0, (int)($this->config['navigation']['lrscan_turns'] ?? 1));
    }

    /** Jumps the long-range scanner reaches: base range plus one per lrscan_sensors_per_jump sensor levels, capped. */
    public function scanRange(array $ship): int
    {
        $nav = $this->config['navigation'] ?? [];
        $base = max(1, (int)($nav['lrscan_range'] ?? 2));
        $per = (int)($nav['lrscan_sensors_per_jump'] ?? 10);
        $bonus = $per > 0 ? intdiv(max(0, (int)($ship['sensors'] ?? 0)), $per) : 0;
        $range = min(max($base, (int)($nav['lrscan_max_range'] ?? 4)), $base + $bonus);
        return $this->blindFor($ship) ? $this->blind->reducedRange($range) : $range;
    }

    /**
     * Spend turns to scan every sector within range.
     * @return array{success: bool, error?: string, code?: string, range?: int, turns_used?: int, sectors?: list<array>, at?: string}
     */
    public function longRangeScan(array $ship): array
    {
        if (!(bool)($this->config['navigation']['lrscan_enabled'] ?? true)) {
            return ['success' => false, 'error' => 'Long-range scanning is switched off on this server', 'code' => 'LRSCAN_DISABLED'];
        }
        $shipId = (int)$ship['ship_id'];
        $cost = $this->scanTurns();
        if ($cost > 0 && !$this->ships->useTurns($shipId, $cost)) {
            return ['success' => false, 'error' => 'Not enough turns for a long-range scan (' . $cost . ' needed)', 'code' => 'INSUFFICIENT_TURNS'];
        }
        $range = $this->scanRange($ship);
        $dist = $this->graph->distances((int)$ship['sector'], $range);
        unset($dist[(int)$ship['sector']]);
        $limit = max(1, (int)($this->config['navigation']['lrscan_max_sectors'] ?? 150));
        $dist = array_slice($dist, 0, $limit, true);
        $sectors = [];
        if ($dist) {
            $ids = '{' . implode(',', array_keys($dist)) . '}';
            $sensors = \BNT\Models\ShipType::effectiveSensors($ship);   // a Seeker sees further into cloaks, a Phantom hides deeper
            $rows = $this->db->fetchAll(
                "SELECT u.sector_id, u.sector_name, u.port_type, u.is_starbase, u.beacon, u.zone_id,
                        COALESCE(z.is_federation, FALSE) AS federation,
                        (SELECT COUNT(*) FROM planets p WHERE p.sector_id = u.sector_id) AS planets,
                        (SELECT COUNT(*) FROM ships s WHERE s.sector = u.sector_id AND s.ship_destroyed = FALSE
                            AND s.on_planet = FALSE AND s.ship_id <> :me AND " . \BNT\Models\ShipType::effectiveCloakSql('s') . " <= :sensors) AS ships,
                        EXISTS (SELECT 1 FROM sector_defence d WHERE d.sector_id = u.sector_id AND d.quantity > 0) AS defended,
                        (SELECT COUNT(*) FROM links l WHERE l.link_start = u.sector_id) AS links
                 FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
                 WHERE u.sector_id = ANY(CAST(:ids AS INT[]))",
                ['ids' => $ids, 'me' => $shipId, 'sensors' => $sensors]
            );
            // Blind Navigation: a sector the player has not charted shows no port details (nor Federation space).
            $blind = $this->blindFor($ship);
            $charted = $blind ? $this->blind->charted($ship) : [];
            foreach ($rows as $r) {
                $id = (int)$r['sector_id'];
                $hidden = $blind && !isset($charted[$id]);
                $sectors[$id] = [
                    'sector_id' => $id,
                    'name' => (string)$r['sector_name'],
                    'jumps' => $dist[$id],
                    'port_type' => $hidden ? 'none' : (string)$r['port_type'],
                    'starbase' => !$hidden && (bool)$r['is_starbase'],
                    'federation' => !$hidden && (bool)$r['federation'],
                    'planets' => (int)$r['planets'],
                    'ships' => (int)$r['ships'],
                    'defended' => (bool)$r['defended'],
                    'links' => (int)$r['links'],
                    'beacon' => (string)($r['beacon'] ?? ''),
                ] + ($blind ? ['charted' => !$hidden] : []);
                if ($r['port_type'] !== 'none' && !$hidden) {
                    $this->trade?->recordKnownPort($shipId, $id, (string)$r['port_type']);
                }
            }
            // The scan shows port types; the prices are only what this ship saw when it last docked (issue #88).
            $known = $this->trade?->knownPorts()?->bySector($shipId, array_keys($sectors)) ?? [];
            foreach ($sectors as $id => $s) {
                $k = ($sectors[$id]['charted'] ?? true) ? ($known[$id] ?? null) : null;
                $sectors[$id]['prices_seen_at'] = $k && $k['priced_at'] !== null ? date('c', (int)strtotime($k['priced_at'])) : null;
                $sectors[$id]['prices_ago'] = $k && $k['priced_at'] !== null ? $k['priced_ago'] : null;
                $sectors[$id]['prices_stale'] = $k['stale'] ?? false;
            }
            uasort($sectors, fn($a, $b) => [$a['jumps'], $a['sector_id']] <=> [$b['jumps'], $b['sector_id']]);
            $this->explored?->recordScan($shipId, array_values($sectors));
        }
        return ['success' => true, 'origin' => (int)$ship['sector'], 'range' => $range, 'turns_used' => $cost,
            'sectors' => array_values($sectors), 'at' => date('c')] + ($this->blindFor($ship) ? ['blind' => true] : []);
    }

    /**
     * Sector details for each step of a path. With $charted (Blind Navigation: the sectors the player has charted),
     * a step on a sector they have not charted shows only its number.
     * @param ?array<int, true> $charted
     */
    private function describe(array $path, ?array $charted = null): array
    {
        $ids = '{' . implode(',', $path) . '}';
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT u.sector_id, u.sector_name, u.port_type, u.is_starbase, COALESCE(z.is_federation, FALSE) AS federation
             FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id WHERE u.sector_id = ANY(CAST(:ids AS INT[]))',
            ['ids' => $ids]
        ) as $r) {
            $rows[(int)$r['sector_id']] = $r;
        }
        return array_map(function (int $id) use ($rows, $charted): array {
            if ($charted !== null && !isset($charted[$id])) {
                return ['sector_id' => $id, 'name' => 'Sector ' . $id, 'port_type' => 'none', 'starbase' => false, 'federation' => false,
                    'unexplored' => true];
            }
            return [
                'sector_id' => $id,
                'name' => (string)($rows[$id]['sector_name'] ?? ''),
                'port_type' => (string)($rows[$id]['port_type'] ?? 'none'),
                'starbase' => (bool)($rows[$id]['is_starbase'] ?? false),
                'federation' => (bool)($rows[$id]['federation'] ?? false),
            ];
        }, $path);
    }
}
