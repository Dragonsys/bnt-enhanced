<?php
declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Models\Ship;
use BNT\Models\PlayerInfo;
use BNT\Core\Session;

class PlayerInfoController
{
    public function __construct(
        private Ship $shipModel,
        private PlayerInfo $playerInfoModel,
        private Session $session,
        private array $config,
        private ?\BNT\Services\AlignmentService $alignment = null,
        private ?\BNT\Services\BountyService $bounties = null,
        private ?\BNT\Services\MilestoneService $milestones = null,
        private ?\BNT\Services\SearchService $search = null,
        private ?\BNT\Services\ContactService $contacts = null
    ) {}

    private ?\BNT\Services\DamageRanking $damage = null;

    /** The damage score and totals on the profile (issue #319). */
    public function setDamageRanking(\BNT\Services\DamageRanking $damage): void
    {
        $this->damage = $damage;
    }

    private ?\BNT\Services\BadgeService $badges = null;

    /** The badge case on the profile (issue #267). */
    public function setBadges(\BNT\Services\BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    /**
     * Display player information page
     */
    public function show(int $targetPlayerId): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Get current player's ship
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /');
            exit;
        }

        // Get target player information
        $targetPlayer = $this->playerInfoModel->getPlayerInfo($targetPlayerId);
        if (!$targetPlayer) {
            $this->session->set('error', 'Player not found');
            header('Location: /ranking');
            exit;
        }

        // Get additional information
        $rank = $this->playerInfoModel->getPlayerRank($targetPlayerId);
        $planetCount = $this->playerInfoModel->getPlanetCount($targetPlayerId);
        $shipLevel = PlayerInfo::calculateShipLevel($targetPlayer);
        $formattedRating = PlayerInfo::formatRating((float)$targetPlayer['rating']);
        $activitySummary = $this->playerInfoModel->getActivitySummary($targetPlayerId);

        // Get team members if player is in a team
        $teamMembers = [];
        if ($targetPlayer['team_id']) {
            $teamMembers = $this->playerInfoModel->getTeamMembers(
                (int)$targetPlayer['team_id'],
                $targetPlayerId
            );
        }

        // Calculate efficiency
        $efficiency = 0;
        if ($targetPlayer['turns_used'] >= 150) {
            $efficiency = (int)round($targetPlayer['score'] / max(1, $targetPlayer['turns_used']));
        }

        // Determine if viewing own profile
        $isOwnProfile = ($targetPlayerId === $playerId);

        // Render view
        $this->render('player_info', [
            'ship' => $ship,
            'targetPlayer' => $targetPlayer,
            'rank' => $rank,
            'planetCount' => $planetCount,
            'shipLevel' => $shipLevel,
            'formattedRating' => $formattedRating,
            'efficiency' => $efficiency,
            'activitySummary' => $activitySummary,
            'teamMembers' => $teamMembers,
            'isOwnProfile' => $isOwnProfile,
            'contactsAvailable' => $this->contacts !== null && $this->contacts->available(),
            'isContact' => !$isOwnProfile && $this->contacts && $this->contacts->isContact($playerId, $targetPlayerId),
            'isBlocked' => !$isOwnProfile && $this->contacts && $this->contacts->isBlocked($playerId, $targetPlayerId),
            'damage' => $this->damage?->of($targetPlayerId),   // null while the damage ranking is switched off or not installed
            'badges' => $this->badges !== null && $this->badges->visible() && empty($targetPlayer['is_npc']) ? $this->badges->caseOf($targetPlayerId) : null,   // null while badges are off or not installed
            'alignmentService' => $this->alignment,
            'openBounty' => $this->bounties ? $this->bounties->openTotal($targetPlayerId) : 0,
            'canMessage' => $this->playerInfoModel->canMessage($targetPlayerId),
            'milestones' => $this->milestones ? $this->milestones->of('ship', $targetPlayerId) : [],
            'teamMilestones' => $this->milestones && !empty($targetPlayer['team_id']) ? $this->milestones->of('team', (int)$targetPlayer['team_id']) : [],
            'milestoneService' => $this->milestones,
            'config' => $this->config,
            'session' => $this->session,
            'title' => 'Player Info: ' . htmlspecialchars($targetPlayer['character_name']),
            'showHeader' => true
        ]);
    }

    /**
     * The one search box (issue #263): players, planets, sectors and the captain's own messages, grouped by kind
     */
    public function search(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Get current player's ship
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /');
            exit;
        }

        // Get search query (an array or other junk in q counts as no query)
        $raw = $_GET['q'] ?? '';
        $search = $this->search ?? new \BNT\Services\SearchService($this->shipModel->getDb());
        $results = $search->search($ship, is_string($raw) ? $raw : '');
        $searchQuery = $results['query'];

        // Render view
        $this->render('player_search', [
            'ship' => $ship,
            'searchQuery' => $searchQuery,
            'results' => $results,
            'session' => $this->session,
            'title' => 'Search',
            'showHeader' => true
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
