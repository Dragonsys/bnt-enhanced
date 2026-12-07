<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiResponse;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\GameRules;

/** The current round: its game mode, map, modifiers and settings (GET /round and GET /api/v1/game/round). */
class RoundController
{
    public function __construct(
        private Ship $shipModel,
        private GameRules $rules,
        private Session $session,
        private array $config
    ) {}

    /** GET /round: open to everyone, so a visitor can see what kind of round is running before signing up. */
    public function index(): void
    {
        $ship = $this->session->isLoggedIn() ? $this->shipModel->find((int)$this->session->getUserId()) : null;
        $round = $this->rules->summary();
        $session = $this->session;
        $title = 'This Round - BlackNova Traders';
        $showHeader = $ship !== null;
        ob_start();
        include __DIR__ . '/../Views/round.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** GET /api/v1/game/round: the same, as JSON (no token needed). */
    public function api(): void
    {
        ApiResponse::success($this->rules->summary());
    }
}
