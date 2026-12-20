<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\MissionService;

/** The Missions page (issue #268): progress bars for the goal missions and a Claim button for the open tier. */
class MissionController
{
    public function __construct(
        private Ship $shipModel,
        private MissionService $missions,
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

    public function index(): void
    {
        $ship = $this->requireShip();
        $enabled = $this->missions->enabled();
        $available = $this->missions->available();
        $missions = $enabled && $available ? $this->missions->forShip((int)$ship['ship_id']) : [];
        $isNpc = !empty($ship['is_npc']);
        $multipliers = MissionService::TIER_MULTIPLIERS;
        $session = $this->session;
        $title = 'Missions - BlackNova Traders';
        $showHeader = true;
        $config = $this->config;

        extract(compact('ship', 'enabled', 'available', 'missions', 'isNpc', 'multipliers', 'session', 'title', 'showHeader', 'config'));
        ob_start();
        include __DIR__ . '/../Views/missions.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /missions/claim  {mission} */
    public function claim(): void
    {
        $ship = $this->requireShip();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'Invalid request');
        } else {
            $result = $this->missions->claim((int)$ship['ship_id'], (string)($_POST['mission'] ?? ''));
            $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        }
        header('Location: /missions');
        exit;
    }
}
