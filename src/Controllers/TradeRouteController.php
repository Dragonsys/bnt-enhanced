<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\ShipType;
use BNT\Services\TradeRouteService;
use BNT\Services\TradeService;

/** Web pages for saved trade routes: list, create, delete and run. */
class TradeRouteController
{
    public function __construct(
        private Ship $shipModel,
        private TradeRouteService $routes,
        private Session $session,
        private array $config
    ) {}

    private function requireShip(): array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }
        $ship = $this->shipModel->find((int)$this->session->getUserId());
        if (!$ship) {
            header('Location: /');
            exit;
        }
        return $ship;
    }

    /** POST handlers: logged in, valid CSRF token; otherwise back to the list with an error. */
    private function requirePost(): array
    {
        $ship = $this->requireShip();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->back('error', 'Invalid request');
        }
        return $ship;
    }

    private function back(string $kind, string $text): never
    {
        $this->session->set($kind, $text);
        header('Location: /traderoutes');
        exit;
    }

    private ?\BNT\Services\RouteRanking $ranking = null;

    public function setRanking(\BNT\Services\RouteRanking $ranking): void
    {
        $this->ranking = $ranking;
    }

    public function index(): void
    {
        $ship = $this->requireShip();
        $routes = $this->routes->listFor($ship);
        $lastRun = $this->session->get('traderoute_report');
        $this->session->remove('traderoute_report');
        $turnCost = ShipType::turnsPerJump((string)$ship['ship_type']);
        $holds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
        $maxRoutes = $this->routes->maxRoutes();
        $maxRuns = $this->routes->maxRunsPerRequest();
        $maxHops = $this->routes->maxHops();
        $planets = $this->routes->ownPlanets($ship);
        $realspaceOn = $this->routes->realspaceEnabled();
        $session = $this->session;
        $title = 'Trade Routes - BlackNova Traders';
        $showHeader = true;
        $config = $this->config;
        $ranking = $this->ranking?->rank($ship);

        extract(compact('ship', 'routes', 'lastRun', 'turnCost', 'holds', 'maxRoutes', 'maxRuns', 'maxHops', 'planets', 'session', 'title', 'showHeader', 'config', 'ranking'));
        ob_start();
        include __DIR__ . '/../Views/traderoutes.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    public function create(): void
    {
        $ship = $this->requirePost();
        $result = $this->routes->create($ship, (int)($_POST['source'] ?? 0), (int)($_POST['destination'] ?? 0), (string)($_POST['name'] ?? ''),
            (int)($_POST['source_planet'] ?? 0) ?: null, (int)($_POST['destination_planet'] ?? 0) ?: null, !empty($_POST['supply']),
            (string)($_POST['move_type'] ?? 'warp'));
        $result['success'] ? $this->back('message', $result['message']) : $this->back('error', $result['error']);
    }

    public function delete(int $routeId): void
    {
        $ship = $this->requirePost();
        $result = $this->routes->delete((int)$ship['ship_id'], $routeId);
        $result['success'] ? $this->back('message', $result['message']) : $this->back('error', $result['error']);
    }

    public function run(int $routeId): void
    {
        $ship = $this->requirePost();
        $result = $this->routes->run((int)$ship['ship_id'], $routeId, (int)($_POST['times'] ?? 1));
        if (!$result['success']) {
            $this->back('error', $result['error']);
        }
        $this->session->set('traderoute_report', ['route_id' => $routeId, 'runs' => $result['runs']]);
        $this->back($result['completed'] > 0 ? 'message' : 'error', $result['message']);
    }
}
