<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipType;

/**
 * Saved port-to-port trade routes. A route links two trading ports with different products; each run
 * trades at the end the ship is at (sell what it brought from the other end, buy this port's product),
 * flies to the other end along the shortest warp path, and sells there. Running again flies back.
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
        private array $config
    ) {}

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
            'SELECT r.*, a.sector_name AS source_name, a.port_type AS source_port, b.sector_name AS dest_name, b.port_type AS dest_port
             FROM traderoutes r
             JOIN universe a ON a.sector_id = r.source_sector
             JOIN universe b ON b.sector_id = r.dest_sector
             WHERE r.ship_id = :id ORDER BY r.traderoute_id',
            ['id' => (int)$ship['ship_id']]
        );
        $turnCost = ShipType::getTurnCost((string)$ship['ship_type']);
        foreach ($rows as &$r) {
            $out = $this->graph->path((int)$r['source_sector'], (int)$r['dest_sector'], $this->maxHops());
            $back = $this->graph->path((int)$r['dest_sector'], (int)$r['source_sector'], $this->maxHops());
            $r['hops_out'] = $out === null ? null : count($out) - 1;
            $r['hops_back'] = $back === null ? null : count($back) - 1;
            $r['turns_out'] = $r['hops_out'] === null ? null : $r['hops_out'] * $turnCost;
            $r['turns_back'] = $r['hops_back'] === null ? null : $r['hops_back'] * $turnCost;
            $r['at_endpoint'] = in_array((int)$ship['sector'], [(int)$r['source_sector'], (int)$r['dest_sector']], true);
        }
        unset($r);
        return $rows;
    }

    public function find(int $shipId, int $routeId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT r.*, a.port_type AS source_port, b.port_type AS dest_port
             FROM traderoutes r
             JOIN universe a ON a.sector_id = r.source_sector
             JOIN universe b ON b.sector_id = r.dest_sector
             WHERE r.traderoute_id = :r AND r.ship_id = :s',
            ['r' => $routeId, 's' => $shipId]
        );
        return $row ?: null;
    }

    // ------------------------------------------------------------ create / delete

    /** @return array{success: bool, error?: string, code?: string, route_id?: int, message?: string} */
    public function create(array $ship, int $source, int $dest, string $name = ''): array
    {
        $shipId = (int)$ship['ship_id'];
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
        if (mb_strlen($name) > 40) {
            return $this->fail('Route names are limited to 40 characters', 'INVALID_NAME');
        }
        if ($source === $dest) {
            return $this->fail('A route needs two different sectors', 'SAME_SECTOR');
        }
        $count = (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM traderoutes WHERE ship_id = :id', ['id' => $shipId])['c'];
        if ($count >= $this->maxRoutes()) {
            return $this->fail('You already have the maximum of ' . $this->maxRoutes() . ' trade routes', 'ROUTE_LIMIT');
        }
        $ports = [];
        foreach (['source' => $source, 'destination' => $dest] as $label => $sector) {
            $row = $this->db->fetchOne('SELECT sector_id, port_type FROM universe WHERE sector_id = :s', ['s' => $sector]);
            if (!$row) {
                return $this->fail("The $label sector does not exist", 'SECTOR_NOT_FOUND');
            }
            if (!in_array($row['port_type'], TradeService::COMMODITIES, true)) {
                return $this->fail("Sector $sector has no trading port", 'NO_TRADING_PORT');
            }
            $ports[$label] = (string)$row['port_type'];
        }
        if ($ports['source'] === $ports['destination']) {
            return $this->fail('Both ports sell ' . $ports['source'] . '; a route needs ports with different products', 'SAME_PRODUCT');
        }
        foreach ([[$source, $dest], [$dest, $source]] as [$from, $to]) {
            if ($this->graph->path($from, $to, $this->maxHops()) === null) {
                return $this->fail("No warp route from sector $from to sector $to within " . $this->maxHops() . ' jumps', 'NO_ROUTE');
            }
        }
        $dupe = $this->db->fetchOne(
            'SELECT traderoute_id FROM traderoutes WHERE ship_id = :id
             AND ((source_sector = :a AND dest_sector = :b) OR (source_sector = :b2 AND dest_sector = :a2))',
            ['id' => $shipId, 'a' => $source, 'b' => $dest, 'b2' => $dest, 'a2' => $source]
        );
        if ($dupe) {
            return $this->fail('You already have a route between these two ports', 'DUPLICATE_ROUTE');
        }
        $row = $this->db->fetchOne(
            "INSERT INTO traderoutes (ship_id, source_sector, dest_sector, source_type, dest_type, move_type, name)
             VALUES (:id, :a, :b, 'port', 'port', 'warp', :n) RETURNING traderoute_id",
            ['id' => $shipId, 'a' => $source, 'b' => $dest, 'n' => $name === '' ? null : $name]
        );
        return ['success' => true, 'route_id' => (int)$row['traderoute_id'],
            'message' => "Trade route created: {$ports['source']} at sector $source <-> {$ports['destination']} at sector $dest"];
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

    private function trip(array $ship, array $route): array
    {
        $shipId = (int)$ship['ship_id'];
        $here = (int)$ship['sector'];
        $atSource = $here === (int)$route['source_sector'];
        $there = $atSource ? (int)$route['dest_sector'] : (int)$route['source_sector'];
        $hereProduct = (string)($atSource ? $route['source_port'] : $route['dest_port']);
        $thereProduct = (string)($atSource ? $route['dest_port'] : $route['source_port']);
        $out = ['from' => $here, 'to' => $there, 'trades' => [], 'turns_used' => 0, 'profit' => 0,
            'completed' => false, 'stopped_because' => null, 'reason' => null, 'note' => null];

        if (!in_array($hereProduct, TradeService::COMMODITIES, true) || !in_array($thereProduct, TradeService::COMMODITIES, true)
            || $hereProduct === $thereProduct) {
            return $this->stop($out, 'port_changed', 'One of the route\'s ports no longer trades the route\'s goods');
        }
        $path = $this->graph->path($here, $there, $this->maxHops());
        if ($path === null) {
            return $this->stop($out, 'no_route', "No warp route to sector $there");
        }
        $need = (count($path) - 1) * ShipType::getTurnCost((string)$ship['ship_type']);
        if ((int)$ship['turns'] < $need) {
            return $this->stop($out, 'insufficient_turns', "Not enough turns for the trip ($need needed, " . (int)$ship['turns'] . ' left)');
        }

        // Here: sell what was brought from the other end, then load this port's product.
        $this->sellIfCarried($shipId, $thereProduct, $out);
        $bought = $this->buyProduct($shipId, $hereProduct, $there, $out);
        if ($bought === 0) {
            return $this->stop($out, 'nothing_to_carry', $out['note'] ?? "Could not load any $hereProduct");
        }

        $trip = $this->movement->goTo($this->ships->find($shipId), $there, $this->maxHops(), false); // no fuel scooping: it would fill the holds the route trades with
        $out['turns_used'] = (int)($trip['turns_used'] ?? 0);
        if (!$trip['success'] || ($trip['stopped_because'] ?? '') !== 'arrived') {
            $why = (string)($trip['stopped_because'] ?? strtolower((string)($trip['code'] ?? 'error')));
            $out['stopped_at'] = (int)($trip['sector'] ?? $here);
            return $this->stop($out, $why, $this->describeStop($why, $trip));
        }

        // There: sell the cargo. The next run starts here and loads this port's product.
        $this->sellIfCarried($shipId, $hereProduct, $out);
        $out['completed'] = true;
        return $out;
    }

    private function sellIfCarried(int $shipId, string $commodity, array &$out): void
    {
        $ship = $this->ships->find($shipId);
        $have = (int)$ship["ship_$commodity"];
        if ($have <= 0) {
            return;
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
        $amount = min($free, (int)$sector["port_$commodity"], intdiv((int)$ship['credits'], $unit));
        if ($amount <= 0) {
            $out['note'] = match (true) {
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
