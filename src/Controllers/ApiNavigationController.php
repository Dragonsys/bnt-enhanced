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

    private function realspaceStatus(string $code): int
    {
        return match ($code) {
            'SECTOR_NOT_FOUND' => 404,
            'REALSPACE_DISABLED' => 403,
            default => 400,
        };
    }

    /** GET /game/navigation/realspace/:sector  - distance and turn cost of a realspace jump; moves nothing */
    public function realspaceQuote(int $sector): void
    {
        $ship = $this->requireAuth();
        $r = $this->nav->realspaceQuote($ship, $sector);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $this->realspaceStatus($r['code']));
        }
        unset($r['success']);
        ApiResponse::success(['jump' => $r]);
    }

    /** POST /game/navigation/realspace/:sector  - jump straight there; all turns paid up front, defences there still apply */
    public function realspace(int $sector): void
    {
        $ship = $this->requireAuth();
        $r = $this->nav->jump($ship, $sector);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $this->realspaceStatus($r['code']));
        }
        ApiResponse::success([
            'arrived' => $r['arrived'],
            'destroyed' => $r['destroyed'],
            'destroyed_by' => $r['destroyed_by'],
            'sector' => $r['sector'],
            'distance' => $r['distance'],
            'turns_used' => $r['turns_used'],
            'mine' => $r['mine'],
            'fighter' => $r['fighter'],
            'fuel_scooped' => $r['fuel_scooped'] ?? 0,
            'fuel_burned' => $r['fuel_burned'] ?? 0,
            'drifting' => $r['drifting'] ?? false,
            'contraband' => $r['contraband'] ?? null,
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
