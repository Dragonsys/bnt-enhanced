<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipType;

/**
 * Saved trade routes. A route links two trading ports with different products, or a trading port and one of
 * the ship's own planets. Each run trades at the end the ship is at, flies to the other end along the shortest
 * warp path (or, for a realspace route, straight there: RealspaceService), and trades there. Running again flies back.
 *
 * Port <-> port: buy this port's product, sell it at the other port.
 * Planet -> port: load the planet's ore, organics, goods and energy (whatever the port buys, best price first)
 * and sell it at the port. Port -> planet: fly back empty, or, when the route supplies the planet, buy the
 * port's product and unload it at the planet.
 *
 * Every trade and every hop goes through TradeService and MovementService, so routes follow exactly the
 * same prices, alignment, protection, mine and fighter rules as flying and trading by hand. A route only
 * ever trades its two products; other cargo is left alone.
 */
class TradeRouteService
{
    public function __construct(
        private Database $db,
        private Ship $ships,
        private TradeService $trade,
        private MovementService $movement,
        private SectorGraph $graph,
        private array $config,
        private ?RealspaceService $realspace = null
    ) {}

    public const MOVE_TYPES = ['warp', 'realspace'];

    public function realspaceEnabled(): bool
    {
        return (bool)$this->realspace?->enabled();
    }

    private function isRealspace(array $route): bool
    {
        return ($route['move_type'] ?? 'warp') === 'realspace';
    }

    private function cfg(string $key, int $default): int
    {
        return (int)($this->config['trade_routes'][$key] ?? $default);
    }

    public function maxRoutes(): int
    {
        return $this->cfg('max_routes', 10);
    }

    public function maxRunsPerRequest(): int
    {
        return $this->cfg('max_runs_per_request', 10);
    }

    /** Longest route allowed, in hops; never more than movement's own path search depth. */
    public function maxHops(): int
    {
        return min($this->cfg('max_hops', 20), (int)($this->config['npc']['max_path_depth'] ?? 20));
    }

    // ------------------------------------------------------------ queries

    /** The ship's routes with port details, hop counts each way and turns per run. */
    public function listFor(array $ship): array
    {
        $rows = $this->db->fetchAll(
            'SELECT r.*, a.sector_name AS source_name, a.port_type AS source_port, b.sector_name AS dest_name, b.port_type AS dest_port,
                    sp.planet_name AS source_planet_name, dp.planet_name AS dest_planet_name
             FROM traderoutes r
             JOIN universe a ON a.sector_id = r.source_sector
             JOIN universe b ON b.sector_id = r.dest_sector
             LEFT JOIN planets sp ON sp.planet_id = r.source_planet_id
             LEFT JOIN planets dp ON dp.planet_id = r.dest_planet_id
             WHERE r.ship_id = :id ORDER BY r.traderoute_id',
            ['id' => (int)$ship['ship_id']]
        );
        $type = (string)$ship['ship_type'];
        $credit = (int)($ship['turn_credit'] ?? 0);
        $known = $this->trade->knownPorts()?->bySector((int)$ship['ship_id'],
            array_merge(array_column($rows, 'source_sector'), array_column($rows, 'dest_sector'))) ?? [];
        foreach ($rows as &$r) {
            foreach (['source', 'dest'] as $end) {   // how old this ship's prices are at each port end (issue #88)
                $k = $known[(int)$r[$end . '_sector']] ?? null;
                $r[$end . '_prices_ago'] = $k && $k['priced_at'] !== null && empty($r[$end . '_planet_id']) ? $k['priced_ago'] : null;
                $r[$end . '_prices_stale'] = $k['stale'] ?? false;
            }
            $r['move_type'] = $this->isRealspace($r) ? 'realspace' : 'warp';
            $r['at_endpoint'] = in_array((int)$ship['sector'], [(int)$r['source_sector'], (int)$r['dest_sector']], true);
            if ($r['move_type'] === 'realspace') {
                $d = !$this->realspaceEnabled() ? null : $this->realspace->distance((int)$r['source_sector'], (int)$r['dest_sector']);
                $r['distance'] = $d === null ? null : round($d, 1);
                $r['hops_out'] = $r['hops_back'] = null;
                $r['turns_out'] = $r['turns_back'] = $d === null ? null : $this->realspace->turnsFor($ship, $d);
                continue;
            }
            $out = $this->graph->path((int)$r['source_sector'], (int)$r['dest_sector'], $this->maxHops());
            $back = $this->graph->path((int)$r['dest_sector'], (int)$r['source_sector'], $this->maxHops());
            $r['hops_out'] = $out === null ? null : count($out) - 1;
            $r['hops_back'] = $back === null ? null : count($back) - 1;
            $r['turns_out'] = $r['hops_out'] === null ? null : ShipType::jumpTurns($type, $r['hops_out'], $credit);
            $r['turns_back'] = $r['hops_back'] === null ? null : ShipType::jumpTurns($type, $r['hops_back'], $credit);
            $r['at_endpoint'] = in_array((int)$ship['sector'], [(int)$r['source_sector'], (int)$r['dest_sector']], true);
        }
        unset($r);
        return $rows;
    }

    public function find(int $shipId, int $routeId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT r.*, a.port_type AS source_port, b.port_type AS dest_port,
                    sp.planet_name AS source_planet_name, dp.planet_name AS dest_planet_name
             FROM traderoutes r
             JOIN universe a ON a.sector_id = r.source_sector
             JOIN universe b ON b.sector_id = r.dest_sector
             LEFT JOIN planets sp ON sp.planet_id = r.source_planet_id
             LEFT JOIN planets dp ON dp.planet_id = r.dest_planet_id
             WHERE r.traderoute_id = :r AND r.ship_id = :s',
            ['r' => $routeId, 's' => $shipId]
        );
        return $row ?: null;
    }

    /** The ship's planets, then planets teammates share with the team (planets.corp), for choosing a planet end. */
    public function ownPlanets(array $ship): array
    {
        return array_map(function ($p) {
            $p['shared'] = (bool)$p['shared'];
            return $p;
        }, $this->db->fetchAll(
            'SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, o.character_name AS owner_name, (p.owner <> :me) AS shared
             FROM planets p JOIN ships o ON o.ship_id = p.owner
             WHERE ' . $this->usableSql('p', 'o') . '
             ORDER BY (p.owner <> :me2), p.planet_name, p.planet_id',
            ['me' => (int)$ship['ship_id'], 'me2' => (int)$ship['ship_id']] + $this->usableParams((int)$ship['ship_id'])
        ));
    }

    /** Whether team-shared planets may be route ends (config trade_routes.team_planets). */
    public function teamPlanetsAllowed(): bool
    {
        return (bool)($this->config['trade_routes']['team_planets'] ?? true);
    }

    /**
     * A planet a route may use: the ship's own, or one whose owner shares it with the team the ship is in
     * (planets.corp = that team, and the owner is still a member).
     */
    private function usableSql(string $p, string $o): string
    {
        $own = "$p.owner = :u_me";
        if (!$this->teamPlanetsAllowed()) {
            return "($own)";
        }
        return "($own OR ($p.corp > 0 AND $p.corp = $o.team AND $p.corp = (SELECT team FROM ships WHERE ship_id = :u_me2)))";
    }

    private function usableParams(int $shipId): array
    {
        return $this->teamPlanetsAllowed() ? ['u_me' => $shipId, 'u_me2' => $shipId] : ['u_me' => $shipId];
    }

    /** The planet row if the ship may use it as a route end (optionally locked), else null. */
    private function usablePlanet(int $shipId, int $planetId, bool $lock = false): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT p.* FROM planets p JOIN ships o ON o.ship_id = p.owner WHERE p.planet_id = :p AND ' . $this->usableSql('p', 'o')
            . ($lock ? ' FOR UPDATE OF p' : ''),
            ['p' => $planetId] + $this->usableParams($shipId)
        );
        return $row ?: null;
    }

    /** A trade run that loads or unloads at a planet its owner owns tends it (issue #149); a teammate using a shared planet does not. */
    private function tendOwn(int $shipId, int $planetId): void
    {
        if ($this->db->fetchOne('SELECT 1 AS own FROM planets WHERE planet_id = :p AND owner = :s', ['p' => $planetId, 's' => $shipId])) {
            PlanetIndependenceService::tend($this->db, $planetId);
        }
    }

    // ------------------------------------------------------------ create / delete

    /**
     * Create a route. Each end is a trading port in a sector, or, when a planet id is given, one of the ship's
     * own planets or a planet a teammate shares with the team (the sector is then taken from the planet).
     * At least one end must be a port.
     * $supply: on the way to a planet, buy the port's product and unload it there.
     *
     * @return array{success: bool, error?: string, code?: string, route_id?: int, message?: string}
     */
    public function create(array $ship, int $source, int $dest, string $name = '', ?int $sourcePlanet = null,
        ?int $destPlanet = null, bool $supply = false, string $moveType = 'warp'): array
    {
        $shipId = (int)$ship['ship_id'];
        if (!in_array($moveType, self::MOVE_TYPES, true)) {
            return $this->fail('A route travels by warp or realspace', 'INVALID_MOVE_TYPE');
        }
        if ($moveType === 'realspace' && !$this->realspaceEnabled()) {
            return $this->fail('Realspace travel is switched off on this server', 'REALSPACE_DISABLED');
        }
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if (mb_strlen($name) > 40) {
            return $this->fail('Route names are limited to 40 characters', 'INVALID_NAME');
        }
        $count = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM traderoutes WHERE ship_id = :id', ['id' => $shipId])['c'];
        if ($count >= $this->maxRoutes()) {
            return $this->fail('You already have the maximum of ' . $this->maxRoutes() . ' trade routes', 'ROUTE_LIMIT');
        }
        $ends = [];
        foreach (['source' => [$source, $sourcePlanet], 'destination' => [$dest, $destPlanet]] as $label => [$sector, $planetId]) {
            if ($planetId) {
                $planet = $this->usablePlanet($shipId, (int)$planetId);
                if (!$planet) {
                    return $this->fail("The $label planet is not one of yours or shared with your team", 'NOT_OWNER');
                }
                $ends[$label] = ['type' => 'planet', 'sector' => (int)$planet['sector_id'], 'planet_id' => (int)$planet['planet_id'],
                    'label' => 'planet ' . $planet['planet_name']];
                continue;
            }
            $row = $this->db->fetchOne('SELECT sector_id, port_type FROM universe WHERE sector_id = :s', ['s' => $sector]);
            if (!$row) {
                return $this->fail("The $label sector does not exist", 'SECTOR_NOT_FOUND');
            }
            if (!in_array($row['port_type'], TradeService::COMMODITIES, true)) {
                return $this->fail("Sector $sector has no trading port", 'NO_TRADING_PORT');
            }
            $ends[$label] = ['type' => 'port', 'sector' => $sector, 'planet_id' => null, 'product' => (string)$row['port_type'],
                'label' => $row['port_type'] . ' port'];
        }
        [$a, $b] = [$ends['source'], $ends['destination']];
        if ($a['type'] === 'planet' && $b['type'] === 'planet') {
            return $this->fail('A route needs at least one trading port', 'NO_TRADING_PORT');
        }
        if ($a['sector'] === $b['sector']) {
            return $this->fail('A route needs two different sectors', 'SAME_SECTOR');
        }
        if ($a['type'] === 'port' && $b['type'] === 'port' && $a['product'] === $b['product']) {
            return $this->fail('Both ports sell ' . $a['product'] . '; a route needs ports with different products', 'SAME_PRODUCT');
        }
        foreach ($moveType === 'warp' ? [[$a['sector'], $b['sector']], [$b['sector'], $a['sector']]] : [] as [$from, $to]) {
            if ($this->graph->path($from, $to, $this->maxHops()) === null) {
                return $this->fail("No warp route from sector $from to sector $to within " . $this->maxHops() . ' jumps', 'NO_ROUTE');
            }
        }
        $key = fn(array $e) => $e['type'] === 'planet' ? 'p' . $e['planet_id'] : 's' . $e['sector'];
        foreach ($this->db->fetchAll('SELECT source_sector, dest_sector, source_planet_id, dest_planet_id FROM traderoutes WHERE ship_id = :id', ['id' => $shipId]) as $r) {
            $x = $r['source_planet_id'] ? 'p' . $r['source_planet_id'] : 's' . $r['source_sector'];
            $y = $r['dest_planet_id'] ? 'p' . $r['dest_planet_id'] : 's' . $r['dest_sector'];
            if ([$x, $y] === [$key($a), $key($b)] || [$y, $x] === [$key($a), $key($b)]) {
                return $this->fail('You already have a route between these two ends', 'DUPLICATE_ROUTE');
            }
        }
        $hasPlanet = $a['type'] === 'planet' || $b['type'] === 'planet';
        $row = $this->db->fetchOne(
            "INSERT INTO traderoutes (ship_id, source_sector, dest_sector, source_type, dest_type, move_type, name,
                                      source_planet_id, dest_planet_id, supply_planet)
             VALUES (:id, :a, :b, :at, :bt, :mt, :n, :ap, :bp, :sup) RETURNING traderoute_id",
            ['id' => $shipId, 'a' => $a['sector'], 'b' => $b['sector'], 'at' => $a['type'], 'bt' => $b['type'], 'mt' => $moveType,
             'n' => $name === '' ? null : $name, 'ap' => $a['planet_id'], 'bp' => $b['planet_id'], 'sup' => $hasPlanet && $supply]
        );
        return ['success' => true, 'route_id' => (int)$row['traderoute_id'],
            'message' => "Trade route created: {$a['label']} at sector {$a['sector']} <-> {$b['label']} at sector {$b['sector']}"
                . ($moveType === 'realspace' ? ', by realspace' : '')];
    }
    public function delete(int $shipId, int $routeId): array
    {
        $deleted = $this->db->execute('DELETE FROM traderoutes WHERE traderoute_id = :r AND ship_id = :s', ['r' => $routeId, 's' => $shipId]);
        if (!$deleted) {
            return $this->fail('Trade route not found', 'NOT_FOUND');
        }
        return ['success' => true, 'message' => 'Trade route deleted'];
    }

    // ------------------------------------------------------------ running

    /**
     * Run a route up to $times times, stopping at the first thing that goes wrong.
     *
     * @return array{success: bool, error?: string, code?: string, runs?: array, completed?: int,
     *   stopped_because?: ?string, profit?: int, turns_used?: int, sector?: int, message?: string}
     */
    public function run(int $shipId, int $routeId, int $times = 1): array
    {
        $route = $this->find($shipId, $routeId);
        if (!$route) {
            return $this->fail('Trade route not found', 'NOT_FOUND');
        }
        if ($times < 1 || $times > $this->maxRunsPerRequest()) {
            return $this->fail('Runs must be between 1 and ' . $this->maxRunsPerRequest(), 'INVALID_RUNS');
        }
        $ship = $this->ships->find($shipId);
        if (!$ship || !empty($ship['ship_destroyed'])) {
            return $this->fail('Your ship has been destroyed', 'SHIP_DESTROYED');
        }
        $a = (int)$route['source_sector'];
        $b = (int)$route['dest_sector'];
        if (!in_array((int)$ship['sector'], [$a, $b], true)) {
            return $this->fail("Fly to sector $a or sector $b to start this route", 'NOT_AT_ENDPOINT');
        }

        $runs = [];
        $stopped = null;
        $profit = 0;
        $turns = 0;
        for ($i = 0; $i < $times; $i++) {
            $leg = $this->leg($ship, $route);
            $runs[] = $leg;
            $profit += $leg['profit'];
            $turns += $leg['turns_used'];
            if ($leg['completed']) {
                $this->db->execute(
                    'UPDATE traderoutes SET times_run = times_run + 1, total_profit = total_profit + :p, last_run_at = now() WHERE traderoute_id = :r',
                    ['p' => $leg['profit'], 'r' => $routeId]
                );
            }
            $ship = $this->ships->find($shipId);
            if (!$leg['completed']) {
                $stopped = $leg['stopped_because'];
                break;
            }
        }
        $completed = count(array_filter($runs, fn($r) => $r['completed']));
        if ($completed === 0 && $stopped !== null && $runs[0]['turns_used'] === 0 && $runs[0]['trades'] === []) {
            // Nothing happened at all: report it as a failure so the caller shows the reason.
            return $this->fail($runs[0]['reason'], strtoupper($stopped));
        }
        $message = sprintf('%d of %d run%s completed, %s%s credits, %d turns used.', $completed, $times, $times === 1 ? '' : 's',
            $profit >= 0 ? '+' : '-', number_format(abs($profit)), $turns);
        if ($stopped !== null) {
            $message .= ' Stopped: ' . end($runs)['reason'];
        }
        return ['success' => true, 'runs' => $runs, 'completed' => $completed, 'stopped_because' => $stopped,
            'profit' => $profit, 'turns_used' => $turns, 'sector' => (int)($ship['sector'] ?? 0), 'message' => $message];
    }

    /** One trip from the end the ship is at to the other end; profit is the change in credits. */
    private function leg(array $ship, array $route): array
    {
        $out = $this->trip($ship, $route);
        $out['profit'] = (int)($this->ships->find((int)$ship['ship_id'])['credits'] ?? 0) - (int)$ship['credits'];
        return $out;
    }

    /** One end of a route as the run sees it. */
    private function end(array $route, string $side): array
    {
        $prefix = $side === 'source' ? 'source' : 'dest';
        $planetId = $route[$prefix . '_planet_id'] ?? null;
        return [
            'type' => $planetId ? 'planet' : 'port',
            'sector' => (int)$route[$prefix . '_sector'],
            'planet_id' => $planetId ? (int)$planetId : null,
            'product' => (string)$route[$prefix . '_port'],
        ];
    }

    /** What a planet end sends to a port: every commodity that port buys (all but its own product). */
    private function planetGoods(string $portProduct): array
    {
        return array_values(array_filter(TradeService::COMMODITIES, fn($c) => $c !== $portProduct));
    }

    private function trip(array $ship, array $route): array
    {
        $shipId = (int)$ship['ship_id'];
        $here = (int)$ship['sector'];
        $atSource = $here === (int)$route['source_sector'];
        $h = $this->end($route, $atSource ? 'source' : 'dest');
        $t = $this->end($route, $atSource ? 'dest' : 'source');
        $there = $t['sector'];
        $supply = !empty($route['supply_planet']) && $route['supply_planet'] !== 'f';
        $out = ['from' => $here, 'to' => $there, 'trades' => [], 'turns_used' => 0, 'profit' => 0,
            'completed' => false, 'stopped_because' => null, 'reason' => null, 'note' => null];

        foreach ([$h, $t] as $e) {
            if ($e['type'] === 'port' && !in_array($e['product'], TradeService::COMMODITIES, true)) {
                return $this->stop($out, 'port_changed', "The port in sector {$e['sector']} no longer trades");
            }
            if ($e['type'] === 'planet' && !$this->usablePlanet($shipId, (int)$e['planet_id'])) {
                return $this->stop($out, 'planet_lost', "The planet in sector {$e['sector']} is no longer yours or shared with your team");
            }
        }
        if ($h['type'] === 'port' && $t['type'] === 'port' && $h['product'] === $t['product']) {
            return $this->stop($out, 'port_changed', 'One of the route\'s ports no longer trades the route\'s goods');
        }
        $realspace = $this->isRealspace($route);
        if ($realspace) {
            $quote = $this->realspace ? $this->realspace->quote($ship, $there)
                : ['success' => false, 'error' => 'Realspace travel is switched off on this server', 'code' => 'REALSPACE_DISABLED'];
            if (!$quote['success']) {
                return $this->stop($out, strtolower($quote['code']), $quote['error']);
            }
            $need = $quote['turns_needed'];
        } else {
            $path = $this->graph->path($here, $there, $this->maxHops());
            if ($path === null) {
                return $this->stop($out, 'no_route', "No warp route to sector $there");
            }
            $need = ShipType::jumpTurns((string)$ship['ship_type'], count($path) - 1, (int)($ship['turn_credit'] ?? 0));
        }
        if ((int)$ship['turns'] < $need) {
            return $this->stop($out, 'insufficient_turns', "Not enough turns for the trip ($need needed, " . (int)$ship['turns'] . ' left)');
        }

        // Here: hand over what was brought from the other end, then load for the trip.
        if ($h['type'] === 'port') {
            foreach ($t['type'] === 'port' ? [$t['product']] : $this->planetGoods($h['product']) as $c) {
                $this->sellIfCarried($shipId, $c, $out);
            }
            $this->refuel($shipId, $out);   // Fuel-Starved: fuel first, then the cargo
            if ($t['type'] === 'port') {
                if ($this->buyProduct($shipId, $h['product'], $there, $out) === 0) {
                    return $this->stop($out, 'nothing_to_carry', $out['note'] ?? "Could not load any {$h['product']}");
                }
            } elseif ($supply) {
                $this->buyForPlanet($shipId, $h['product'], $out);   // an empty supply load is fine: the run still flies back
            }
        } else {
            if ($supply) {
                $this->unloadToPlanet($shipId, (int)$h['planet_id'], $t['product'], $out);
            }
            if ($this->loadFromPlanet($shipId, (int)$h['planet_id'], $this->planetGoods($t['product']), $t['sector'], $out) === 0) {
                return $this->stop($out, 'nothing_to_carry', $out['note'] ?? 'The planet has nothing the port buys');
            }
        }

        // No fuel scooping on either kind of trip: it would fill the holds the route trades with.
        if ($realspace) {
            $jump = $this->movement->realspace($this->ships->find($shipId), $there, false);
            $trip = !$jump['success'] ? $jump : [
                'success' => true, 'turns_used' => $jump['turns_used'], 'sector' => (int)$jump['ship']['sector'],
                'stopped_because' => $jump['destroyed'] ? 'destroyed' : ($jump['hazard'] ? 'defences' : 'arrived'),
            ];
        } else {
            $trip = $this->movement->goTo($this->ships->find($shipId), $there, $this->maxHops(), false);
        }
        $out['turns_used'] = (int)($trip['turns_used'] ?? 0);
        if (!$trip['success'] || ($trip['stopped_because'] ?? '') !== 'arrived') {
            $why = (string)($trip['stopped_because'] ?? strtolower((string)($trip['code'] ?? 'error')));
            $out['stopped_at'] = (int)($trip['sector'] ?? $here);
            return $this->stop($out, $why, $this->describeStop($why, $trip));
        }

        // There: deliver the cargo. The next run starts here.
        if ($t['type'] === 'port') {
            foreach ($h['type'] === 'port' ? [$h['product']] : $this->planetGoods($t['product']) as $c) {
                $this->sellIfCarried($shipId, $c, $out);
            }
            $this->refuel($shipId, $out);
        } elseif ($supply) {
            if (!$this->usablePlanet($shipId, (int)$t['planet_id'])) {
                return $this->stop($out, 'planet_lost', "The planet in sector $there is no longer yours or shared with your team");
            }
            $this->unloadToPlanet($shipId, (int)$t['planet_id'], $h['product'], $out);
        }
        $out['completed'] = true;
        return $out;
    }

    /** Port -> planet supply run: fill free holds with this port's product (no profit check: it is for the planet). */
    private function buyForPlanet(int $shipId, string $commodity, array &$out): void
    {
        $ship = $this->ships->find($shipId);
        $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => (int)$ship['sector']]);
        $unit = (int)$this->trade->prices($sector, $this->trade->bonusFor($ship))[$commodity]['buy'];
        $free = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
        $amount = $unit > 0 ? min($free, (int)$sector["port_$commodity"], intdiv((int)$ship['credits'], $unit),
            TradeService::quotaLeft($sector) ?? PHP_INT_MAX) : 0;
        for ($try = 0; $try < 3 && $amount > 0; $try++) {
            $r = $this->trade->trade($shipId, $commodity, 'buy', $amount);
            if ($r['success']) {
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'buy', 'commodity' => $commodity,
                    'amount' => $amount, 'credits' => $r['credits_delta'], 'error' => null];
                return;
            }
            if (($r['code'] ?? '') !== 'INSUFFICIENT_CREDITS') {
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'buy', 'commodity' => $commodity,
                    'amount' => 0, 'credits' => 0, 'error' => $r['error']];
                return;
            }
            $amount = (int)floor($amount * 0.85);
        }
    }

    /** Move all carried $commodity into the planet. */
    private function unloadToPlanet(int $shipId, int $planetId, string $commodity, array &$out): void
    {
        $this->db->beginTransaction();
        try {
            $ship = $this->db->fetchOne('SELECT sector, ship_' . $commodity . ' AS n FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $have = (int)($ship['n'] ?? 0) - $this->keepFor($commodity);
            if ($have > 0 && $this->usablePlanet($shipId, $planetId, true)) {
                $this->db->execute("UPDATE planets SET $commodity = $commodity + :n WHERE planet_id = :p", ['n' => $have, 'p' => $planetId]);
                $this->db->execute("UPDATE ships SET ship_$commodity = ship_$commodity - :n WHERE ship_id = :id", ['n' => $have, 'id' => $shipId]);
                $this->tendOwn($shipId, $planetId);
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'unload', 'commodity' => $commodity,
                    'amount' => $have, 'credits' => 0, 'error' => null];
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    /**
     * Load the planet's $commodities into free holds, best price at the destination port first. Returns units loaded.
     * @param string[] $commodities
     */
    private function loadFromPlanet(int $shipId, int $planetId, array $commodities, int $portSector, array &$out): int
    {
        $port = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => $portSector]);
        $ship = $this->ships->find($shipId);
        $prices = $this->trade->prices($port, $this->trade->bonusFor($ship));
        usort($commodities, fn($x, $y) => (int)$prices[$y]['sell'] <=> (int)$prices[$x]['sell']);

        $loaded = 0;
        $this->db->beginTransaction();
        try {
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $planet = $this->usablePlanet($shipId, $planetId, true);
            $free = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
            foreach ($planet ? $commodities : [] as $c) {
                $n = min($free, (int)$planet[$c]);
                if ($n <= 0) {
                    continue;
                }
                $this->db->execute("UPDATE planets SET $c = $c - :n WHERE planet_id = :p", ['n' => $n, 'p' => $planetId]);
                $this->db->execute("UPDATE ships SET ship_$c = ship_$c + :n WHERE ship_id = :id", ['n' => $n, 'id' => $shipId]);
                $this->tendOwn($shipId, $planetId);
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'load', 'commodity' => $c,
                    'amount' => $n, 'credits' => 0, 'error' => null];
                $free -= $n;
                $loaded += $n;
            }
            $this->db->commit();
            if ($loaded === 0) {
                $out['note'] = $free <= 0 ? 'Your cargo holds are full' : 'The planet has nothing the port buys';
            }
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return $loaded;
    }
    private ?FuelStarved $fuel = null;

    /** Fuel-Starved rounds: routes keep a fuel reserve and top it up at ports that sell energy (issue #83). */
    public function setFuel(FuelStarved $fuel): void
    {
        $this->fuel = $fuel;
    }

    /** Energy the route keeps aboard as fuel: never sold or unloaded (0 outside Fuel-Starved rounds). */
    private function keepFor(string $commodity): int
    {
        return $commodity === 'energy' ? ($this->fuel?->reserve() ?? 0) : 0;
    }

    /** Top up the fuel reserve at a port that sells energy, and note the purchase. */
    private function refuel(int $shipId, array &$out): void
    {
        $before = (int)($this->ships->find($shipId)['credits'] ?? 0);
        $bought = $this->fuel?->topUp($this->trade, $shipId) ?? 0;
        if ($bought > 0) {
            $ship = $this->ships->find($shipId);
            $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'refuel', 'commodity' => 'energy',
                'amount' => $bought, 'credits' => (int)$ship['credits'] - $before, 'error' => null];
        }
    }

    private function sellIfCarried(int $shipId, string $commodity, array &$out): void
    {
        $ship = $this->ships->find($shipId);
        $have = (int)$ship["ship_$commodity"] - $this->keepFor($commodity);
        if ($have <= 0) {
            return;
        }
        // Scarcity: sell what the port can still take this round.
        $sector = $this->db->fetchOne('SELECT trade_quota, trade_used FROM universe WHERE sector_id = :s', ['s' => (int)$ship['sector']]);
        $left = $sector ? TradeService::quotaLeft($sector) : null;
        if ($left !== null) {
            $have = min($have, max(1, $left));
        }
        $r = $this->trade->trade($shipId, $commodity, 'sell', $have);
        $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'sell', 'commodity' => $commodity,
            'amount' => $r['success'] ? $have : 0, 'credits' => $r['credits_delta'] ?? 0, 'error' => $r['success'] ? null : $r['error']];
    }

    /** Fill free holds with this port's product if the other end pays more for it. Returns units carried. */
    private function buyProduct(int $shipId, string $commodity, int $otherSector, array &$out): int
    {
        $ship = $this->ships->find($shipId);
        $carried = (int)$ship["ship_$commodity"];
        $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => (int)$ship['sector']]);
        $other = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => $otherSector]);
        $bonus = $this->trade->bonusFor($ship);
        $unit = (int)$this->trade->prices($sector, $bonus)[$commodity]['buy'];
        $sellThere = (int)$this->trade->prices($other, $bonus)[$commodity]['sell'];
        if ($unit <= 0 || $sellThere <= $unit) {
            $out['note'] = "Buying $commodity here ($unit) and selling at sector $otherSector ($sellThere) would not make a profit";
            return $carried;
        }
        $free = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship);
        $quotaLeft = TradeService::quotaLeft($sector);
        $amount = min($free, (int)$sector["port_$commodity"], intdiv((int)$ship['credits'], $unit), $quotaLeft ?? PHP_INT_MAX);
        if ($amount <= 0) {
            $out['note'] = match (true) {
                $quotaLeft === 0 => TradeService::quotaRefusal(0),
                $free <= 0 => 'Your cargo holds are full',
                (int)$sector["port_$commodity"] <= 0 => "The port is out of $commodity",
                default => "Not enough credits to buy $commodity",
            };
            return $carried;
        }
        // Starbase alignment surcharges can make the bill a little higher than units x price; trim and retry.
        for ($try = 0; $try < 3 && $amount > 0; $try++) {
            $r = $this->trade->trade($shipId, $commodity, 'buy', $amount);
            if ($r['success']) {
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'buy', 'commodity' => $commodity,
                    'amount' => $amount, 'credits' => $r['credits_delta'], 'error' => null];
                return $carried + $amount;
            }
            if (($r['code'] ?? '') !== 'INSUFFICIENT_CREDITS') {
                $out['note'] = $r['error'];
                $out['trades'][] = ['sector' => (int)$ship['sector'], 'action' => 'buy', 'commodity' => $commodity,
                    'amount' => 0, 'credits' => 0, 'error' => $r['error']];
                return $carried;
            }
            $amount = (int)floor($amount * 0.85);
        }
        $out['note'] = "Not enough credits to buy $commodity";
        return $carried;
    }

    private function describeStop(string $why, array $trip): string
    {
        $at = isset($trip['sector']) ? ' in sector ' . (int)$trip['sector'] : '';
        return match ($why) {
            'destroyed' => 'Your ship was destroyed' . $at,
            'defences' => 'Sector defences hit your ship' . $at,
            'hostile_ship' => 'A hostile ship blocks the way' . $at,
            'insufficient_turns' => 'You ran out of turns' . $at,
            'defences_block_protected' => 'Hostile defences block your protected ship' . $at,
            'no_route' => 'No warp route to the other end',
            'planet_lost' => 'The route\'s planet is no longer yours or shared with your team',
            default => ($trip['error'] ?? 'Travel stopped') . $at,
        };
    }

    private function stop(array $out, string $code, string $reason): array
    {
        $out['stopped_because'] = $code;
        $out['reason'] = $reason;
        return $out;
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
