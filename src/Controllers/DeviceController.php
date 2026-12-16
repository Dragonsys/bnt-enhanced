<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Services\DeviceService;

/** Web page for the special devices a ship carries: space beacons and warp editors are used here. */
class DeviceController
{
    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private DeviceService $devices,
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

    private function requirePost(): array
    {
        $ship = $this->requireShip();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->back(['success' => false, 'error' => 'Invalid request']);
        }
        return $ship;
    }

    private function back(array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /devices');
        exit;
    }

    /** GET /devices */
    public function index(): void
    {
        $ship = $this->requireShip();
        $here = (int)$ship['sector'];
        $sector = $this->universeModel->getSector($here);
        $catalogue = $this->devices->catalogue($ship);
        $restriction = $this->devices->restricted($here);
        $links = $this->universeModel->getLinkedSectors($here);
        $maxLinks = (int)($this->config['game']['max_links'] ?? 10);
        $beaconMax = $this->devices->beaconMaxLength();
        $genesisBlocked = $this->devices->genesisBlocked($ship);
        $planetNameMax = $this->devices->planetNameMaxLength();
        $surveyRange = $this->devices->surveyRange();
        $planetsHere = (int)($this->shipModel->getDb()->fetchOne('SELECT COUNT(*) AS n FROM planets WHERE sector_id = :s', ['s' => $here])['n'] ?? 0);
        $maxPlanets = $this->devices->maxPlanetsPerSector();
        $lastSeen = $this->devices->lastShipsSeen($ship, array_merge([$here], array_map(fn($l) => (int)$l['sector_id'], $links)));
        $session = $this->session;
        $title = 'Devices - BlackNova Traders';
        $showHeader = true;
        $config = $this->config;

        extract(compact('ship', 'sector', 'catalogue', 'restriction', 'links', 'maxLinks', 'beaconMax', 'genesisBlocked', 'planetNameMax', 'surveyRange', 'planetsHere', 'maxPlanets', 'lastSeen', 'session', 'title', 'showHeader', 'config'));
        ob_start();
        include __DIR__ . '/../Views/devices.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /devices/beacon  text */
    public function beacon(): void
    {
        $ship = $this->requirePost();
        $this->back($this->devices->setBeacon($ship, (string)($_POST['text'] ?? '')));
    }

    /** POST /devices/genesis  name: creates a planet and opens it */
    public function genesis(): void
    {
        $ship = $this->requirePost();
        $result = $this->devices->launchGenesis($ship, (string)($_POST['name'] ?? ''));
        if (!$result['success']) {
            $this->back($result);
        }
        $this->session->set('message', $result['message']);
        header('Location: /planet/' . (int)$result['planet_id']);
        exit;
    }

    /** POST /devices/survey  sector: launch a survey probe (issue #79) */
    public function survey(): void
    {
        $ship = $this->requirePost();
        $this->back($this->devices->launchSurvey($ship, (int)($_POST['sector'] ?? 0)));
    }

    /** POST /devices/warp-edit  target, action (create|destroy), both_ways */
    public function warpEdit(): void
    {
        $ship = $this->requirePost();
        $this->back($this->devices->warpEdit($ship, (int)($_POST['target'] ?? 0), (string)($_POST['action'] ?? ''), !empty($_POST['both_ways'])));
    }
}
