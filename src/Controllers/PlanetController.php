<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\GameArtwork;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Planet;
use BNT\Services\TradeService;

class PlanetController
{
    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private Planet $planetModel,
        private Session $session,
        private array $config,
        private ?\BNT\Services\ProtectionService $protection = null
    ) {}

    private function requireAuth(): ?array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }

        $shipId = $this->session->getUserId();
        $ship = $this->shipModel->find($shipId);

        if (!$ship) {
            $this->session->logout();
            header('Location: /');
            exit;
        }

        return $ship;
    }

    /**
     * View planet details
     */
    public function view(int $planetId): void
    {
        $ship = $this->requireAuth();

        $planet = $this->planetModel->find($planetId);

        if (!$planet) {
            $this->session->set('error', 'Planet not found');
            header('Location: /main');
            exit;
        }

        // Get owner name if owned
        $ownerName = null;
        if ($planet['owner'] > 0) {
            $owner = $this->shipModel->find($planet['owner']);
            $ownerName = $owner ? $owner['character_name'] : 'Unknown';
        }

        $planet['owner_faction'] = $this->planetModel->ownerFaction($planet);   // the banner picture follows the owner: an NPC faction or a player (issue #188)
        $isOwner = $planet['owner'] == $ship['ship_id'];
        $isOnPlanet = $ship['on_planet'] && $ship['planet_id'] == $planetId;

        $session = $this->session;
        $title = 'Planet - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'planet', 'ownerName', 'isOwner', 'isOnPlanet', 'session', 'title', 'showHeader'));

        ob_start();
        include __DIR__ . '/../Views/planet.php';
        echo ob_get_clean();
    }

    /**
     * Colonize an unowned planet
     */
    public function colonize(int $planetId): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'Invalid request');
            header('Location: /planet/' . $planetId);
            exit;
        }

        $planet = $this->planetModel->find($planetId);

        if (!$planet) {
            $this->session->set('error', 'Planet not found');
            header('Location: /main');
            exit;
        }

        // Check if planet is unowned
        if ($planet['owner'] != 0) {
            $this->session->set('error', 'Planet is already owned');
            header('Location: /planet/' . $planetId);
            exit;
        }

        // Check if player is in same sector
        if ($planet['sector_id'] != $ship['sector']) {
            $this->session->set('error', 'You must be in the same sector');
            header('Location: /planet/' . $planetId);
            exit;
        }

        // Ironman: a derelict planet is claimed by fighting through its defences first
        if (!empty($planet['derelict']) && (int)$planet['fighters'] > 0) {
            $this->session->set('error', 'This derelict planet still has ' . number_format((int)$planet['fighters']) . ' fighters: defeat them before claiming it');
            header('Location: /planet/' . $planetId);
            exit;
        }

        // Protected ships cannot claim a planet in a sector where another player has defences
        if ($this->protection && $this->protection->isProtected($ship) && $this->protection->hostileDefencesIn((int)$ship['sector'], $ship)) {
            $this->session->set('error', 'A protected ship cannot claim a planet in a sector where another player has defences');
            header('Location: /planet/' . $planetId);
            exit;
        }

        // Check if player has colonists
        if ($ship['ship_colonists'] < 100) {
            $this->session->set('error', 'You need at least 100 colonists to colonize a planet');
            header('Location: /planet/' . $planetId);
            exit;
        }

        // Transfer colonists to planet and claim it
        $colonistsToTransfer = min(100, $ship['ship_colonists']);

        $this->planetModel->update($planetId, [
            'owner' => $ship['ship_id'],
            'corp' => 0,
            'derelict' => false,
            'colonists' => $planet['colonists'] + $colonistsToTransfer
        ]);

        $this->shipModel->update((int)$ship['ship_id'], [
            'ship_colonists' => $ship['ship_colonists'] - $colonistsToTransfer
        ]);

        $this->session->set('message', "Planet colonized! Transferred $colonistsToTransfer colonists.");
        header('Location: /planet/' . $planetId);
        exit;
    }

    /**
     * Manage planet (transfer resources, set production, etc.)
     */
    public function manage(int $planetId): void
    {
        $ship = $this->requireAuth();

        $planet = $this->planetModel->find($planetId);

        if (!$planet || $planet['owner'] != $ship['ship_id']) {
            $this->session->set('error', 'You do not own this planet');
            header('Location: /main');
            exit;
        }

        $planet['owner_faction'] = GameArtwork::PLAYER;   // only the player who owns it gets here: the banner shows the player colony (issue #188)
        $isOnPlanet = $ship['on_planet'] && $ship['planet_id'] == $planetId;

        // Calculate ship capacity (same rule as port trading and the API: ship type changes cargo space)
        $maxHolds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
        $usedHolds = TradeService::usedHolds($ship);

        $session = $this->session;
        $title = 'Manage Planet - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        $teamName = (int)$ship['team'] > 0 ? ($this->planetModel->getDb()->fetchOne('SELECT team_name FROM teams WHERE id = :t', ['t' => (int)$ship['team']])['team_name'] ?? null) : null;
        $isShared = Planet::isShared($planet, $ship);
        $gate = $this->gate?->enabled() ? $this->gate->status($planet) : null;
        extract(compact('gate', 'ship', 'planet', 'isOnPlanet', 'maxHolds', 'usedHolds', 'session', 'title', 'showHeader', 'teamName', 'isShared'));

        ob_start();
        $config = $this->config;
        $onSurface = $isOnPlanet;
        $economy = new \BNT\Core\PlanetEconomy($this->config['planet_economy'] ?? []);
        $forecast = $economy->cycle($planet);
        $economyInterval = $this->config['scheduler']['planets'];
        include __DIR__ . '/../Views/planet_manage.php';
        echo ob_get_clean();
    }

    /** POST /planet/share/:id  {shared: 1|0}  - share the planet with your team for their trade routes */
    public function share(int $planetId): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'Invalid request');
        } else {
            $r = $this->planetModel->setShared($planetId, (int)$ship['ship_id'], !empty($_POST['shared']));
            $this->session->set($r['success'] ? 'message' : 'error', $r['success'] ? $r['message'] : $r['error']);
        }
        header('Location: /planet/manage/' . $planetId);
        exit;
    }

    /**
     * Transfer resources between ship and planet
     */
    public function transfer(int $planetId): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'Invalid request');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        $planet = $this->planetModel->find($planetId);

        if (!$planet || $planet['owner'] != $ship['ship_id']) {
            $this->session->set('error', 'You do not own this planet');
            header('Location: /main');
            exit;
        }

        // Must be on planet surface
        if (!$ship['on_planet'] || $ship['planet_id'] != $planetId) {
            $this->session->set('error', 'You must be on the planet surface to transfer resources');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        $direction = $_POST['direction'] ?? ''; // 'to_planet' or 'to_ship'
        $resourceType = $_POST['resource_type'] ?? '';
        $amount = max(0, (int)($_POST['amount'] ?? 0));

        $validResources = ['ore', 'organics', 'goods', 'energy', 'colonists', 'fighters', 'credits'];
        if (!in_array($resourceType, $validResources)) {
            $this->session->set('error', 'Invalid resource type');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        if ($direction === 'to_planet') {
            $this->transferToPlanet($ship, $planet, $resourceType, $amount, $planetId);
        } elseif ($direction === 'to_ship') {
            $this->transferToShip($ship, $planet, $resourceType, $amount, $planetId);
        } else {
            $this->session->set('error', 'Invalid transfer direction');
        }

        header('Location: /planet/manage/' . $planetId);
        exit;
    }

    private function transferToPlanet(array $ship, array $planet, string $resource, int $amount, int $planetId): void
    {
        $shipColumn = 'ship_' . $resource;
        if ($resource === 'credits' || $resource === 'fighters') {
            $shipColumn = $resource;
        }

        if ($ship[$shipColumn] < $amount) {
            $this->session->set('error', 'Not enough ' . $resource . ' on ship');
            return;
        }

        // Update planet
        $this->planetModel->update($planetId, [
            $resource => $planet[$resource] + $amount
        ]);

        // Update ship
        $this->shipModel->update((int)$ship['ship_id'], [
            $shipColumn => $ship[$shipColumn] - $amount
        ]);

        $this->session->set('message', "Transferred $amount $resource to planet");
    }

    private function transferToShip(array $ship, array $planet, string $resource, int $amount, int $planetId): void
    {
        if ($planet[$resource] < $amount) {
            $this->session->set('error', 'Not enough ' . $resource . ' on planet');
            return;
        }

        $shipColumn = 'ship_' . $resource;
        if ($resource === 'credits' || $resource === 'fighters') {
            $shipColumn = $resource;
        }

        // Check cargo space for non-credits/fighters
        if (!in_array($resource, ['credits', 'fighters'])) {
            $maxHolds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
            $usedHolds = TradeService::usedHolds($ship);

            if ($usedHolds + $amount > $maxHolds) {
                $this->session->set('error', 'Not enough cargo space on ship');
                return;
            }
        }

        // Update planet
        $this->planetModel->update($planetId, [
            $resource => $planet[$resource] - $amount
        ]);

        // Update ship
        $this->shipModel->update((int)$ship['ship_id'], [
            $shipColumn => $ship[$shipColumn] + $amount
        ]);

        $this->session->set('message', "Transferred $amount $resource to ship");
    }

    /**
     * Update production allocation
     */
    public function updateProduction(int $planetId): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'Invalid request');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        $planet = $this->planetModel->find($planetId);

        if (!$planet || $planet['owner'] != $ship['ship_id']) {
            $this->session->set('error', 'You do not own this planet');
            header('Location: /main');
            exit;
        }

        // Get production percentages
        $prodOre = max(0, min(100, (float)($_POST['prod_ore'] ?? 0)));
        $prodOrganics = max(0, min(100, (float)($_POST['prod_organics'] ?? 0)));
        $prodGoods = max(0, min(100, (float)($_POST['prod_goods'] ?? 0)));
        $prodEnergy = max(0, min(100, (float)($_POST['prod_energy'] ?? 0)));
        $prodFighters = max(0, min(100, (float)($_POST['prod_fighters'] ?? 0)));
        $prodTorp = max(0, min(100, (float)($_POST['prod_torp'] ?? 0)));

        // Check total is 100%
        $total = $prodOre + $prodOrganics + $prodGoods + $prodEnergy + $prodFighters + $prodTorp;
        if (abs($total - 100) > 0.1) {
            $this->session->set('error', 'Production allocation must total 100%');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        $this->planetModel->update($planetId, [
            'prod_ore' => $prodOre,
            'prod_organics' => $prodOrganics,
            'prod_goods' => $prodGoods,
            'prod_energy' => $prodEnergy,
            'prod_fighters' => $prodFighters,
            'prod_torp' => $prodTorp
        ]);

        $this->session->set('message', 'Production allocation updated');
        header('Location: /planet/manage/' . $planetId);
        exit;
    }

    /**
     * Build a base on the planet
     */
    private ?\BNT\Services\StellarGate $gate = null;

    public function setStellarGate(\BNT\Services\StellarGate $gate): void
    {
        $this->gate = $gate;
    }

    /** POST /planet/gate/:id - start the next tier of the planet's Stellar Gate (Cold War) */
    public function buildGate(int $planetId): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'Invalid request');
        } elseif ($this->gate) {
            $r = $this->gate->start($ship, $planetId);
            $this->session->set($r['success'] ? 'message' : 'error', $r['text']);
        }
        header('Location: /planet/manage/' . $planetId);
        exit;
    }

    public function buildBase(int $planetId): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'Invalid request');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        $planet = $this->planetModel->find($planetId);

        if (!$planet || $planet['owner'] != $ship['ship_id']) {
            $this->session->set('error', 'You do not own this planet');
            header('Location: /main');
            exit;
        }

        if ($planet['base']) {
            $this->session->set('error', 'Planet already has a base');
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        // Base costs from config
        $baseCost = $this->config['game']['base_credits'] ?? 10000000;
        $baseOre = $this->config['game']['base_ore'] ?? 10000;
        $baseOrganics = $this->config['game']['base_organics'] ?? 10000;
        $baseGoods = $this->config['game']['base_goods'] ?? 10000;

        // Check if planet has enough resources
        if ($planet['credits'] < $baseCost ||
            $planet['ore'] < $baseOre ||
            $planet['organics'] < $baseOrganics ||
            $planet['goods'] < $baseGoods) {
            $this->session->set('error', "Not enough resources. Need: $baseCost credits, $baseOre ore, $baseOrganics organics, $baseGoods goods");
            header('Location: /planet/manage/' . $planetId);
            exit;
        }

        // Build base
        $this->planetModel->update($planetId, [
            'base' => true,
            'credits' => $planet['credits'] - $baseCost,
            'ore' => $planet['ore'] - $baseOre,
            'organics' => $planet['organics'] - $baseOrganics,
            'goods' => $planet['goods'] - $baseGoods
        ]);

        // Update sector ownership
        $this->updateSectorOwnership($planet['sector_id']);

        $this->session->set('message', 'Base construction complete! This sector may now be under your control.');
        header('Location: /planet/manage/' . $planetId);
        exit;
    }

    /**
     * Update sector ownership based on bases
     */
    private function updateSectorOwnership(int $sectorId): void
    {
        // Count bases by owner in this sector
        $sql = "SELECT owner, COUNT(*) as base_count
                FROM planets
                WHERE sector_id = :sector AND base = TRUE AND owner > 0
                GROUP BY owner
                ORDER BY base_count DESC";

        $bases = $this->planetModel->getDb()->fetchAll($sql, ['sector' => $sectorId]);

        $minBases = $this->config['game']['min_bases_to_own'] ?? 3;

        if (empty($bases) || $bases[0]['base_count'] < $minBases) {
            // Not enough bases, set to neutral
            $this->universeModel->update($sectorId, ['zone_id' => 1]);
        } else {
            // Winner has enough bases
            // This is simplified - full implementation would check for conflicts
            // For now, just mark as player-controlled
        }
    }

    /**
     * View all player's planets
     */
    private ?\BNT\Services\PlanetTriageService $triage = null;

    public function setTriage(\BNT\Services\PlanetTriageService $triage): void
    {
        $this->triage = $triage;
    }

    public function listPlanets(): void
    {
        $ship = $this->requireAuth();

        $planets = $this->planetModel->getPlayerPlanets((int)$ship['ship_id']);
        // The triage table: what needs attention, filtered and sorted from the query string.
        $triage = $this->triage?->triage((int)$ship['ship_id'], isset($_GET['filter']) ? (string)$_GET['filter'] : null,
            (string)($_GET['sort'] ?? 'name'), (string)($_GET['dir'] ?? 'asc'));

        // Calculate totals
        $totals = [
            'colonists' => 0,
            'ore' => 0,
            'organics' => 0,
            'goods' => 0,
            'energy' => 0,
            'credits' => 0,
            'fighters' => 0,
            'bases' => 0
        ];

        foreach ($planets as $planet) {
            $totals['colonists'] += $planet['colonists'];
            $totals['ore'] += $planet['ore'];
            $totals['organics'] += $planet['organics'];
            $totals['goods'] += $planet['goods'];
            $totals['energy'] += $planet['energy'];
            $totals['credits'] += $planet['credits'];
            $totals['fighters'] += $planet['fighters'];
            if ($planet['base']) $totals['bases']++;
        }

        $session = $this->session;
        $title = 'My Planets - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'planets', 'triage', 'totals', 'session', 'title', 'showHeader'));

        ob_start();
        include __DIR__ . '/../Views/planets.php';
        echo ob_get_clean();
    }
}
