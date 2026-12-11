<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\Ship;
use BNT\Services\TradeRouteService;

/** Trade routes over REST: same rules as the web pages (TradeRouteService). */
class ApiTradeRouteController extends ApiBaseController
{
    public function __construct(
        private Ship $shipModel,
        private TradeRouteService $routes,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    private ?\BNT\Services\RouteRanking $ranking = null;

    public function setRanking(\BNT\Services\RouteRanking $ranking): void
    {
        $this->ranking = $ranking;
    }

    /** GET /game/traderoutes/ranking (issue #89): two-port loops by credits per turn, from this ship's saved prices. */
    public function ranking(): void
    {
        $ship = $this->requireAuth();
        $r = $this->ranking?->rank($ship, max(1, min(50, (int)($_GET['limit'] ?? 10))))
            ?? ['enabled' => false, 'off_reason' => 'Not available', 'routes' => []];
        $r['routes'] = array_map([\BNT\Services\RouteRanking::class, 'forApi'], $r['routes']);
        ApiResponse::success($r);
    }

    /** GET /game/traderoutes */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $out = [];
        foreach ($this->routes->listFor($ship) as $r) {
            $out[] = [
                'id' => (int)$r['traderoute_id'],
                'name' => $r['name'],
                'source' => $this->end($r, 'source'),
                'destination' => $this->end($r, 'dest'),
                'supply_planet' => (bool)$r['supply_planet'],
                'move_type' => $r['move_type'],
                'distance' => $r['distance'] ?? null,
                'hops_out' => $r['hops_out'], 'hops_back' => $r['hops_back'],
                'turns_out' => $r['turns_out'], 'turns_back' => $r['turns_back'],
                'at_endpoint' => $r['at_endpoint'],
                'times_run' => (int)$r['times_run'], 'total_profit' => (int)$r['total_profit'],
                'last_run_at' => $r['last_run_at'],
            ];
        }
        $planets = array_map(fn($p) => ['planet_id' => (int)$p['planet_id'], 'planet_name' => $p['planet_name'], 'sector' => (int)$p['sector_id'],
            'shared' => $p['shared'], 'owner_name' => $p['owner_name']], $this->routes->ownPlanets($ship));
        ApiResponse::success(['routes' => $out, 'planets' => $planets, 'max_routes' => $this->routes->maxRoutes(),
            'max_runs_per_request' => $this->routes->maxRunsPerRequest(), 'max_hops' => $this->routes->maxHops()]);
    }

    /** One end: a port ({type: port, sector, port}) or a planet (yours or team-shared) ({type: planet, sector, planet_id, planet_name}). */
    private function end(array $r, string $p): array
    {
        if (!empty($r[$p . '_planet_id'])) {
            return ['type' => 'planet', 'sector' => (int)$r[$p . '_sector'], 'planet_id' => (int)$r[$p . '_planet_id'],
                'planet_name' => $r[$p . '_planet_name']];
        }
        return ['type' => 'port', 'sector' => (int)$r[$p . '_sector'], 'port' => $r[$p . '_port']];
    }

    /** POST /game/traderoutes  {source, destination, name?, source_planet?, destination_planet?, supply?, move_type? (warp|realspace)} */
    public function create(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->routes->create($ship, $this->intParam($b, 'source'), $this->intParam($b, 'destination'), (string)($b['name'] ?? ''),
            $this->intParam($b, 'source_planet') ?: null, $this->intParam($b, 'destination_planet') ?: null, $this->flag('supply'),
            (string)($b['move_type'] ?? 'warp'));
        $this->respond($result, null, $result['success'] ? ['route_id' => $result['route_id']] : []);
    }

    /** POST /game/traderoutes/:id/delete */
    public function delete(int $routeId): void
    {
        $ship = $this->requireAuth();
        $this->respond($this->routes->delete((int)$ship['ship_id'], $routeId));
    }

    /** POST /game/traderoutes/:id/run  {times?: n} */
    public function run(int $routeId): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->routes->run((int)$ship['ship_id'], $routeId, isset($b['times']) ? (int)$b['times'] : 1);
        if ($result['success']) {
            $result['data'] = [
                'completed' => $result['completed'], 'stopped_because' => $result['stopped_because'],
                'profit' => $result['profit'], 'turns_used' => $result['turns_used'], 'runs' => $result['runs'],
                'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
            ];
        }
        $this->respond($result);
    }
}
