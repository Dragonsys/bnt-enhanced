<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\LotteryService;

/** The Lottery page (issue #137): both pots, the captain's ticket prices and tickets, a buy form for each draw and the latest winners. */
class LotteryController
{
    public function __construct(
        private Ship $shipModel,
        private LotteryService $lottery,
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
        $closedReason = $this->lottery->closedReason();
        $isNpc = !empty($ship['is_npc']);
        $overview = $closedReason === null ? $this->lottery->overview((int)$ship['ship_id'], (int)($ship['score'] ?? 0)) : null;
        $now = $this->lottery->now();
        $session = $this->session;
        $title = 'Lottery - BlackNova Traders';
        $showHeader = true;
        $config = $this->config;

        extract(compact('ship', 'closedReason', 'isNpc', 'overview', 'now', 'session', 'title', 'showHeader', 'config'));
        ob_start();
        include __DIR__ . '/../Views/lottery.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /lottery/buy  {kind, quantity} */
    public function buy(): void
    {
        $ship = $this->requireShip();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } else {
            $result = $this->lottery->buy((int)$ship['ship_id'], (string)($_POST['kind'] ?? ''), (int)($_POST['quantity'] ?? 0));
            $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        }
        header('Location: /lottery');
        exit;
    }
}
