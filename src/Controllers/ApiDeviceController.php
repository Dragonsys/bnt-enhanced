<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\Ship;
use BNT\Services\DeviceService;

/** Special devices over REST: same rules as the web pages (DeviceService). */
class ApiDeviceController extends ApiBaseController
{
    public function __construct(
        private Ship $shipModel,
        private DeviceService $devices,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /** GET /game/devices */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $sector = (int)$ship['sector'];
        ApiResponse::success([
            'devices' => array_values($this->devices->catalogue($ship)),
            'sector' => $sector,
            'usable_here' => $this->devices->restricted($sector) === null,
            'beacon_max_length' => $this->devices->beaconMaxLength(),
            'genesis_blocked' => ($b = $this->devices->genesisBlocked($ship)) ? ['error' => $b[0], 'code' => $b[1]] : null,
            'max_planets_per_sector' => $this->devices->maxPlanetsPerSector(),
            'planet_name_max_length' => $this->devices->planetNameMaxLength(),
            'survey_probe_range' => $this->devices->surveyRange(),
        ]);
    }

    /** POST /game/devices/buy  {device} (at a starbase) */
    public function buy(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->shipModel->getDb(), $ship);
        $result = $this->devices->purchase($ship, (string)($this->body()['device'] ?? ''));
        $this->respondWithShip($result, (int)$ship['ship_id']);
    }

    /** POST /game/devices/beacon  {text} */
    public function beacon(): void
    {
        $ship = $this->requireAuth();
        $result = $this->devices->setBeacon($ship, (string)($this->body()['text'] ?? ''));
        $this->respondWithShip($result, (int)$ship['ship_id'], ['sector' => $result['sector'] ?? null, 'beacon' => $result['beacon'] ?? null]);
    }

    /** POST /game/devices/genesis  {name} */
    public function genesis(): void
    {
        $ship = $this->requireAuth();
        $result = $this->devices->launchGenesis($ship, (string)($this->body()['name'] ?? ''));
        $this->respondWithShip($result, (int)$ship['ship_id'], ['planet_id' => $result['planet_id'] ?? null,
            'sector' => $result['sector'] ?? null, 'name' => $result['name'] ?? null]);
    }

    /** POST /game/devices/survey  {sector}: launch a survey probe at a sector you know (issue #79) */
    public function survey(): void
    {
        $ship = $this->requireAuth();
        $result = $this->devices->launchSurvey($ship, $this->intParam($this->body(), 'sector'));
        $this->respondWithShip($result, (int)$ship['ship_id'], ['sector' => $result['sector'] ?? null, 'range' => $result['range'] ?? null,
            'revealed' => $result['revealed'] ?? null, 'newly_charted' => $result['newly_charted'] ?? null, 'sectors' => $result['sectors'] ?? null]);
    }

    /** POST /game/devices/warp-edit  {target, action: create|destroy, both_ways?} */
    public function warpEdit(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->devices->warpEdit($ship, $this->intParam($b, 'target'), (string)($b['action'] ?? ''), $this->flag('both_ways'));
        $this->respondWithShip($result, (int)$ship['ship_id'], ['action' => $result['action'] ?? null,
            'from' => $result['from'] ?? null, 'to' => $result['to'] ?? null, 'both_ways' => $result['both_ways'] ?? null]);
    }

    private function respondWithShip(array $result, int $shipId, array $data = []): void
    {
        if ($result['success']) {
            $data['ship'] = $this->cleanShip($this->shipModel->find($shipId));
        }
        $this->respond($result, null, $result['success'] ? $data : []);
    }
}
