<?php
declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Models\Ranking;
use BNT\Models\Ship;
use BNT\Core\Session;

class RankingController
{
    public function __construct(
        private Ranking $rankingModel,
        private Ship $shipModel,
        private Session $session,
        private array $config,
        private ?\BNT\Services\AlignmentService $alignment = null
    ) {}

    private ?\BNT\Services\DamageRanking $damage = null;

    /** The damage ranking tab (issue #319). */
    public function setDamageRanking(\BNT\Services\DamageRanking $damage): void
    {
        $this->damage = $damage;
    }

    /**
     * The signed-in player's ship, or null for a visitor. The rankings are public, as in the original game; a
     * signed-in player also gets the game menu and their own row highlighted.
     */
    private function viewer(): ?array
    {
        if (!$this->session->isLoggedIn() || !($id = $this->session->getUserId())) {
            return null;
        }
        return $this->shipModel->find($id) ?: null;
    }

    /**
     * Display player rankings
     */
    public function index(): void
    {
        $ship = $this->viewer();
        $playerId = $ship ? (int)$ship['ship_id'] : null;

        // Get sort parameter from query string
        $sortBy = $_GET['sort'] ?? 'score';
        $validSorts = ['score', 'turns', 'login', 'good', 'bad', 'alignment', 'alliance', 'efficiency'];
        // The damage ranking (issue #319) is there while it is switched on and its database update is applied.
        $damage = $this->damage !== null && $this->damage->enabled() ? $this->damage : null;
        if ($damage !== null) {
            $validSorts[] = 'damage';
        }

        if (!is_string($sortBy) || !in_array($sortBy, $validSorts, true)) {
            $sortBy = 'score';
        }

        // Get max rank from config
        $maxRank = $this->config['max_rank'] ?? 100;

        // Fetch rankings
        $includeNpcs = (bool)($this->config['npc']['show_in_rankings'] ?? false);
        $rankings = $this->rankingModel->getRankings($sortBy, $maxRank, $includeNpcs, $damage);
        $playerCount = $this->rankingModel->getPlayerCount($includeNpcs);
        $currentPlayerRank = $playerId ? $this->rankingModel->getPlayerRank($playerId, $includeNpcs) : null;

        // Add rank numbers to results
        foreach ($rankings as $index => &$player) {
            $player['rank'] = $index + 1;
            $player['formatted_rating'] = Ranking::formatRating((float)$player['rating']);
        }
        unset($player);

        // Render view
        $this->render('ranking', [
            'ship' => $ship,
            'rankings' => $rankings,
            'playerCount' => $playerCount,
            'currentPlayerRank' => $currentPlayerRank,
            'sortBy' => $sortBy,
            'damageRanking' => $damage,
            'maxRank' => $maxRank,
            'alignmentService' => $this->alignment,
            'session' => $this->session,
            'title' => 'Player Rankings',
            'showHeader' => true
        ]);
    }

    /**
     * Display team rankings
     */
    public function teams(): void
    {
        $ship = $this->viewer();

        // Fetch team rankings
        $teamRankings = $this->rankingModel->getTeamRankings(20);

        // Add rank numbers
        foreach ($teamRankings as $index => &$team) {
            $team['rank'] = $index + 1;
        }
        unset($team);

        // Render view
        $this->render('ranking_teams', [
            'ship' => $ship,
            'teamRankings' => $teamRankings,
            'session' => $this->session,
            'title' => 'Team Rankings',
            'showHeader' => true
        ]);
    }

    /**
     * NPC faction leaderboard
     */
    public function factions(): void
    {
        $ship = $this->viewer();
        $this->render('ranking_factions', [
            'ship' => $ship,
            'factions' => $this->rankingModel->getFactionLeaderboard(),
            'factionLabels' => array_map(static fn($f) => $f['label'], $this->config['npc']['factions'] ?? []),
            'session' => $this->session,
            'title' => 'Faction Rankings',
            'showHeader' => true,
        ]);
    }

    /**
     * Render a view
     */
    private function render(string $view, array $data = []): void
    {
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }
}
