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

    /** GET /game/traderoutes */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $out = [];
        foreach ($this->routes->listFor($ship) as $r) {
            $out[] = [
                'id' => (int)$r['traderoute_id'],
                'name' => $r['name'],
                'source' => ['sector' => (int)$r['source_sector'], 'port' => $r['source_port']],
                'destination' => ['sector' => (int)$r['dest_sector'], 'port' => $r['dest_port']],
                'hops_out' => $r['hops_out'], 'hops_back' => $r['hops_back'],
                'turns_out' => $r['turns_out'], 'turns_back' => $r['turns_back'],
                'at_endpoint' => $r['at_endpoint'],
                'times_run' => (int)$r['times_run'], 'total_profit' => (int)$r['total_profit'],
                'last_run_at' => $r['last_run_at'],
            ];
        }
        ApiResponse::success(['routes' => $out, 'max_routes' => $this->routes->maxRoutes(),
            'max_runs_per_request' => $this->routes->maxRunsPerRequest(), 'max_hops' => $this->routes->maxHops()]);
    }

    /** POST /game/traderoutes  {source, destination, name?} */
    public function create(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->routes->create($ship, $this->intParam($b, 'source'), $this->intParam($b, 'destination'), (string)($b['name'] ?? ''));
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
