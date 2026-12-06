<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Services\NavigationService;

/** Navigation computer and long-range scanner over REST. */
class ApiNavigationController extends ApiBaseController
{
    public function __construct(
        private NavigationService $nav,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /** GET /game/navigation/plot/:sector  - shortest route and its turn cost; moves nothing */
    public function plot(int $sector): void
    {
        $ship = $this->requireAuth();
        $r = $this->nav->plot($ship, $sector);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $r['code'] === 'SECTOR_NOT_FOUND' ? 404 : 400);
        }
        unset($r['success']);
        ApiResponse::success(['course' => $r]);
    }

    /** POST /game/navigation/go/:sector  - fly the course; stops early on defences, hostile ships or no turns */
    public function go(int $sector): void
    {
        $ship = $this->requireAuth();
        $r = $this->nav->travel($ship, $sector);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $r['code'] === 'SECTOR_NOT_FOUND' ? 404 : 400);
        }
        ApiResponse::success([
            'arrived' => $r['arrived'],
            'stopped_because' => $r['stopped_because'],
            'sector' => $r['sector'],
            'turns_used' => $r['turns_used'],
            'path' => $r['path'],
            'steps' => $r['steps'],
            'ship' => $this->cleanShip($r['ship']),
        ], $r['message']);
    }

    /** POST /game/scan/long-range  - spends navigation.lrscan_turns; sectors within range with what they hold */
    public function longRange(): void
    {
        $ship = $this->requireAuth();
        $r = $this->nav->longRangeScan($ship);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $r['code'] === 'LRSCAN_DISABLED' ? 403 : 400);
        }
        unset($r['success']);
        ApiResponse::success(['scan' => $r]);
    }
}
