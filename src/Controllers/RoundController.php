<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiResponse;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;

/**
 * The current round (GET /round and GET /api/v1/game/round) and the Hall of Fame (GET /hall-of-fame and
 * GET /api/v1/game/hall-of-fame). All public: a visitor can see what kind of round is running and who won before.
 */
class RoundController
{
    public function __construct(
        private Ship $shipModel,
        private GameRules $rules,
        private Session $session,
        private array $config,
        private ?WinConditions $win = null,
        private ?\BNT\Services\RuleNotices $notices = null
    ) {}

    /** GET /round: the round, its countdown, and its results once it is over (live standings for signed-in players). */
    public function index(): void
    {
        $ship = $this->session->isLoggedIn() ? $this->shipModel->find((int)$this->session->getUserId()) : null;
        $round = $this->rules->summary();
        $results = $round['over'] && $round['round_id'] !== null ? $this->win?->results($round['round_id']) : null;
        $standings = $ship && !$round['over'] && $round['round_id'] !== null && $this->win ? $this->win->standings(WinConditions::TOP) : [];
        $round['rules'] = $this->notices?->all() ?? [];
        $this->render('round', 'This Round', compact('ship', 'round', 'results', 'standings'));
    }

    /** GET /api/v1/game/round: the same, as JSON (no token needed); `results` holds the final top 10 once the round is over. */
    public function api(): void
    {
        $round = $this->rules->summary();
        $round['results'] = $round['over'] && $round['round_id'] !== null ? $this->win?->results($round['round_id']) : null;
        // The mode and modifier rules in force, each with the pages it is shown on (RuleNotices::PAGES).
        $round['rules'] = $this->notices?->all() ?? [];
        ApiResponse::success($round);
    }

    /** GET /hall-of-fame: every finished round's winner and final top 10. */
    public function hallOfFame(): void
    {
        $ship = $this->session->isLoggedIn() ? $this->shipModel->find((int)$this->session->getUserId()) : null;
        $entries = $this->win?->hallOfFame() ?? [];
        $this->render('hall_of_fame', 'Hall of Fame', compact('ship', 'entries'));
    }

    /** GET /api/v1/game/hall-of-fame (no token needed). */
    public function hallOfFameApi(): void
    {
        ApiResponse::success(['entries' => $this->win?->hallOfFame() ?? []]);
    }

    private function render(string $view, string $heading, array $vars): void
    {
        extract($vars);
        $session = $this->session;
        $title = "$heading - BlackNova Traders";
        $showHeader = $vars['ship'] !== null;
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }
}
