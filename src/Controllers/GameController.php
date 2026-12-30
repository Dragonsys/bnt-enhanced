<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Planet;
use BNT\Models\Combat;
use BNT\Models\ShipType;
use BNT\Services\AlignmentService;
use BNT\Services\HazardSummary;
use BNT\Services\MovementService;
use BNT\Services\TradeService;

class GameController
{
    use RequiresAuth;

    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private Planet $planetModel,
        private Combat $combatModel,
        private Session $session,
        private array $config,
        private ?MovementService $movement = null,
        private ?AlignmentService $alignment = null,
        private ?TradeService $trade = null,
        private ?\BNT\Services\ProtectionService $protection = null,
        private ?\BNT\Services\RumourService $rumours = null,
        private ?\BNT\Services\DeviceService $devices = null
    ) {}

    private ?\BNT\Services\IronmanService $ironman = null;

    public function setIronman(\BNT\Services\IronmanService $ironman): void
    {
        $this->ironman = $ironman;
    }

    private ?\BNT\Services\SalvageService $salvage = null;

    public function setSalvage(\BNT\Services\SalvageService $salvage): void
    {
        $this->salvage = $salvage;
    }

    private ?\BNT\Services\UpgradeTarget $upgradeTarget = null;

    public function setUpgradeTarget(\BNT\Services\UpgradeTarget $target): void
    {
        $this->upgradeTarget = $target;
    }

    private ?\BNT\Services\HazardSummary $hazards = null;
    private ?\BNT\Services\ExploredSectors $explored = null;

    /** The hazard banner on Main and the memory a sector scan adds to (issue #92). */
    public function setHazards(\BNT\Services\HazardSummary $hazards, \BNT\Services\ExploredSectors $explored): void
    {
        $this->hazards = $hazards;
        $this->explored = $explored;
    }

    private ?\BNT\Services\AlertEmail $alertEmail = null;

    public function setAlertEmail(\BNT\Services\AlertEmail $alertEmail): void
    {
        $this->alertEmail = $alertEmail;
    }

    private ?\BNT\Services\TurnCap $turnCap = null;

    public function setTurnCap(\BNT\Services\TurnCap $turnCap): void
    {
        $this->turnCap = $turnCap;
    }

    private ?\BNT\Services\GameRules $gameRules = null;

    public function setGameRules(\BNT\Services\GameRules $rules): void
    {
        $this->gameRules = $rules;
    }

    private ?\BNT\Services\ContrabandService $contraband = null;

    public function setContraband(\BNT\Services\ContrabandService $contraband): void
    {
        $this->contraband = $contraband;
    }

    /** POST /customs/:choice: Smuggling, answer a customs stop (submit, bribe or flee), or hand in seized cargo (dropoff). */
    public function customs(string $choice): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->contraband) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } elseif ($choice === 'dropoff') {
            $amount = trim((string)($_POST['amount'] ?? ''));
            $r = $this->contraband->dropOff((int)$ship['ship_id'], $amount === '' ? null : (int)$amount);
            $this->session->set($r['success'] ? 'message' : 'error', $r['success'] ? $r['message'] : $r['error']);
            header('Location: /port');
            exit;
        } else {
            $r = $this->contraband->resolve((int)$ship['ship_id'], $choice);
            $bad = !$r['success'] || $r['escaped'] === false || $r['choice'] === 'submit';
            $this->session->set($bad ? 'error' : 'message', $r['success'] ? $r['message'] : $r['error']);
        }
        header('Location: /main');
        exit;
    }

    /** POST /salvage/:id/claim: scoop a wreck in this sector (1 turn; Ironman or Wreck Fields). */
    public function claimSalvage(int $salvageId): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->salvage) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } else {
            $r = $this->salvage->claim($ship, $salvageId);
            $this->session->set($r['success'] ? 'message' : 'error', $r['success'] ? $r['message'] : $r['error']);
        }
        header('Location: /main');
        exit;
    }

    private ?\BNT\Services\ComponentDamage $componentDamage = null;

    /** Damaged components shown on the status page (issue #140). */
    public function setComponentDamage(\BNT\Services\ComponentDamage $damage): void
    {
        $this->componentDamage = $damage;
    }

    private ?\BNT\Services\DumpCargoService $dumpCargo = null;

    public function setDumpCargo(\BNT\Services\DumpCargoService $dumpCargo): void
    {
        $this->dumpCargo = $dumpCargo;
    }

    /** POST /dump: dump cargo into space (issue #264); costs dump_cargo.turns, not in Federation space, becomes debris */
    public function dumpCargo(): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->dumpCargo) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } else {
            $amounts = [];
            foreach (array_keys(\BNT\Services\DumpCargoService::COMMODITIES) as $key) {
                if (isset($_POST[$key]) && is_scalar($_POST[$key])) {
                    $amounts[$key] = $_POST[$key];
                }
            }
            $r = $this->dumpCargo->dump($ship, $amounts);
            $this->session->set($r['success'] ? 'message' : 'error', $r['success'] ? $r['message'] : $r['error']);
        }
        header('Location: /status');
        exit;
    }

    /** GET /fallen: Ironman, the page an eliminated player sees instead of the game. */
    public function fallen(): void
    {
        $ship = $this->requireAuth();
        $state = $this->ironman?->state((int)$ship['ship_id']);
        if ($state === null) {
            header('Location: /main');
            exit;
        }
        $name = (string)$ship['character_name'];
        unset($ship);   // no game menu: its pages are closed to a fallen commander
        $session = $this->session;
        $title = 'Fallen Commander - BlackNova Traders';
        $showHeader = true;
        include __DIR__ . '/../Views/fallen.php';
    }

    /** POST /fallen/restart: start over with a new ship once the Ironman cooldown is up. */
    public function restartAfterFall(): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->ironman) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /fallen');
            exit;
        }
        $result = $this->ironman->restart((int)$ship['ship_id']);
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: ' . ($result['success'] ? '/main' : '/fallen'));
        exit;
    }

    public function main(): void
    {
        $ship = $this->requireAuth();
        if (($ship['protection_state'] ?? 'none') !== 'none') {
            $this->shipModel->markActive((int)$ship['ship_id']);
        }

        // Main takes a player who is landed on a planet, or docked at a port, back there: they leave with "Leave
        // Planet" or "Exit Port". Opening Main used to launch the ship from the planet, which also gave up the
        // landed ship's cover from attack.
        if ($ship['on_planet']) {
            $landed = $ship['planet_id'] ? $this->planetModel->find((int)$ship['planet_id']) : null;
            if ($landed && (int)$landed['sector_id'] === (int)$ship['sector']) {
                header('Location: /planet/' . (int)$landed['planet_id']);
                exit;
            }
        }
        $docked = $this->session->get(PortController::DOCKED_KEY);
        if ($docked !== null) {
            if ((int)$docked === (int)$ship['sector']) {
                header('Location: /port');
                exit;
            }
            $this->session->remove(PortController::DOCKED_KEY);   // moved on since: no longer docked
            \BNT\Services\Docking::undock($this->shipModel->getDb(), (int)$ship['ship_id']);
        }

        // Marked as landed on a planet that is gone or in another sector: clear it
        if ($ship['on_planet']) {
            // Use raw SQL with boolean literal to avoid PDO binding issues
            $this->shipModel->getDb()->execute(
                'UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :id',
                ['id' => (int)$ship['ship_id']]
            );
            // Reload ship data after update
            $ship = $this->shipModel->find((int)$ship['ship_id']);
        }

        // Get sector information
        $sector = $this->universeModel->getSector((int)$ship['sector']);
        $links = $this->universeModel->getLinkedSectors((int)$ship['sector']);
        $planets = $this->planetModel->getPlanetsInSector((int)$ship['sector']);
        $shipsInSector = $this->shipModel->getShipsInSector((int)$ship['sector'], (int)$ship['ship_id']);

        // Calculate ship capacity
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $usedHolds = $ship['ship_ore'] + $ship['ship_organics'] +
                     $ship['ship_goods'] + $ship['ship_energy'] +
                     $ship['ship_colonists'];

        // Check if in starbase sector
        // Citadel Control: sector 1's starbase still trades but is no safe zone.
        $contestedSector = $this->universeModel->isStarbase((int)$ship['sector']) && (int)($this->config['citadel']['sector'] ?? 0) === (int)$ship['sector'];
        $isStarbaseSector = $this->universeModel->isStarbase((int)$ship['sector']) && !$contestedSector;
        $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$ship['sector']);
        $alignmentService = $this->alignment;
        $salvage = $this->salvage?->inSector((int)$ship['sector'], (int)$ship['ship_id']) ?? [];
        $contrabandName = (string)($this->config['contraband']['name'] ?? 'Void Relics');
        $customs = $this->contraband?->pendingStop((int)$ship['ship_id']);
        $round = $this->gameRules?->summary();
        // What the captain already knows about the sectors linked from here: only the ones with something to warn about.
        $hazardBanner = HazardSummary::banner($this->hazards?->forSectors($ship, array_fill_keys(array_map(fn($l) => (int)$l['sector_id'], $links), (int)$ship['sector'])) ?? []);
        
        $session = $this->session;
        $title = 'Main - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'sector', 'links', 'planets', 'shipsInSector', 'maxHolds', 'usedHolds', 'isStarbaseSector', 'contestedSector', 'alignmentService', 'salvage', 'contrabandName', 'customs', 'round', 'hazardBanner', 'session', 'title', 'showHeader') + ['turnCap' => $this->turnCap?->status($ship), 'towNote' => (int)$ship['sector'] === 1 ? \BNT\Core\SchedulerTasks::towRuleText($this->config) : '', 'upgradeTarget' => $this->upgradeTarget?->forShip($ship)]);
        
        ob_start();
        include __DIR__ . '/../Views/main.php';
        echo ob_get_clean();
    }

    public function move(int $destinationSector): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /main');
            exit;
        }

        $result = $this->movement->move($ship, $destinationSector);
        if (!$result['success']) {
            $this->session->set('error', $result['error']);
            header('Location: /main');
            exit;
        }

        if ($result['destroyed']) {
            $this->session->set('error', $result['destroyed_by'] === 'mines'
                ? 'Your ship was destroyed by mines!'
                : 'Your ship was destroyed by sector fighters!');
            header('Location: /');
            exit;
        }

        $messages = array_filter([$result['mine']['message'] ?? null, $result['fighter']['message'] ?? null, $result['contraband']['message'] ?? null]);
        if ($messages) {
            $hit = !empty($result['mine']['hit']) || !empty($result['fighter']['attacked']) || in_array($result['contraband']['type'] ?? null, ['stopped', 'confiscated'], true);
            $this->session->set($hit ? 'error' : 'message', implode(' | ', $messages));
        } elseif (!empty($result['drifting'])) {
            $this->session->set('error', 'Out of fuel: your ship drifted here for ' . number_format((int)$result['turns_used']) . ' turns. Buy energy at a port to jump at full speed.');
        } elseif (!empty($result['fuel_burned'])) {
            $this->session->set('message', 'The jump burned ' . number_format((int)$result['fuel_burned']) . ' energy; '
                . number_format((int)($result['ship']['ship_energy'] ?? 0)) . ' left in the hold');
        } elseif (!empty($result['fuel_scooped'])) {
            $this->session->set('message', 'Your fuel scoop gathered ' . number_format((int)$result['fuel_scooped']) . ' energy');
        }

        header('Location: /main');
        exit;
    }

    private ?\BNT\Services\BlindNavigation $blind = null;

    /** Blind Navigation rounds: the galaxy map shows only what the player has charted (issue #79). */
    public function setBlind(\BNT\Services\BlindNavigation $blind): void
    {
        $this->blind = $blind;
    }

    private ?\BNT\Services\RealspaceService $realspace = null;

    public function setRealspace(\BNT\Services\RealspaceService $realspace): void
    {
        $this->realspace = $realspace;
    }

    public function galaxy(): void
    {
        $ship = $this->requireAuth();
        $this->realspace?->ensureCoordinates();
        $galaxy = $this->universeModel->getGalaxyMap();
        $blind = $this->blind?->appliesTo($ship) ?? false;
        if ($blind) {
            $galaxy = $this->blind->galaxyMap($galaxy, $ship);
        }
        // What the map needs to price a realspace jump to the selected sector (RealspaceService::turnsFor).
        $galaxy['realspace'] = $this->realspace?->enabled() ? [
            'speed' => $this->realspace->speed($ship),
            'cost_multiplier' => (float)($this->config['realspace']['cost_multiplier'] ?? 1.0),
            'type_multiplier' => (float)\BNT\Models\ShipType::getInfo((string)$ship['ship_type'])['turn_cost_multiplier'],
            'turns' => (int)$ship['turns'],
        ] : null;
        // How old this ship's saved prices are for each port it knows (issue #88); the map shows them per sector.
        $galaxy['known'] = [];
        foreach ($this->trade?->knownPorts()?->forShip((int)$ship['ship_id']) ?? [] as $k) {
            $galaxy['known'][$k['sector_id']] = ['priced' => $k['priced_at'] !== null ? $k['priced_ago'] : null,
                'seen' => $k['seen_ago'], 'stale' => $k['stale']];
        }
        $currentSector = (int)$ship['sector'];
        $selectedId = max(1, (int)($_GET['sector'] ?? $currentSector));
        $sectorsById = array_column($galaxy['sectors'], null, 'id');
        $selected = $sectorsById[$selectedId] ?? $sectorsById[$currentSector] ?? null;
        $links = $this->universeModel->getLinkedSectors($currentSector);
        $linkedIds = array_map(static fn(array $link): int => (int)$link['sector_id'], $links);
        $session = $this->session;
        include __DIR__ . '/../Views/galaxy.php';
    }

    /** Known ports: the prices and stock this ship saw at each port, with their age (issue #88). */
    public function knownPorts(): void
    {
        $ship = $this->requireAuth();
        $known = $this->trade?->knownPorts();
        $ports = $this->trade?->knownPortsLive($ship) ?? [];   // your own sector's port shows live prices
        $staleHours = $known?->staleHours() ?? 0;
        $session = $this->session;
        $title = 'Known Ports - BlackNova Traders';
        $showHeader = true;
        extract(compact('ship', 'ports', 'staleHours', 'session', 'title', 'showHeader'));
        include __DIR__ . '/../Views/known_ports.php';
    }

    public function scan(): void
    {
        $ship = $this->requireAuth();

        $sector = $this->universeModel->getSector((int)$ship['sector']);
        $links = $this->universeModel->getLinkedSectors((int)$ship['sector']);
        $planets = $this->planetModel->getPlanetsInSector((int)$ship['sector']);
        foreach ($planets as &$pl) {   // colonists of another player's planet are unknown until scanned (issue #159); the defence band below stays
            $known = $this->planetScans ? $this->planetScans->shown($ship, $pl, 'colonists') : (int)$pl['colonists'];
            $pl['colonists_display'] = $known === null ? '???' : number_format($known);
        }
        unset($pl);
        $shipsInSector = $this->shipModel->getShipsInSector((int)$ship['sector'], (int)$ship['ship_id']);

        // Get detailed sector defense info
        $sql = "SELECT sd.*, s.character_name, s.team, CASE WHEN sd.rogue_since IS NULL THEN 0 ELSE 1 END AS rogue
                FROM sector_defence sd
                JOIN ships s ON sd.ship_id = s.ship_id
                WHERE sd.sector_id = :sector_id";

        $defenses = $this->shipModel->getDb()->fetchAll($sql, ['sector_id' => $ship['sector']]);

        $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$ship['sector']);
        $this->explored?->recordVisit((int)$ship['ship_id'], (int)$ship['sector']);   // this scan shows the defences and links here
        foreach ($links as $link) {
            if (($link['port_type'] ?? 'none') !== 'none') {
                $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$link['sector_id'], $link['port_type']);
            }
        }
        $this->alignment?->noteSightings($shipsInSector, (int)$ship['sector']);
        $alignmentService = $this->alignment;
        $lastSeen = $this->devices?->lastShipsSeen($ship, array_merge([(int)$ship['sector']], array_map(fn($l) => (int)$l['sector_id'], $links))) ?? [];

        $session = $this->session;
        $title = 'Scan - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'sector', 'links', 'planets', 'shipsInSector', 'defenses', 'alignmentService', 'lastSeen', 'session', 'title', 'showHeader'));

        ob_start();
        include __DIR__ . '/../Views/scan.php';
        echo ob_get_clean();
    }

    private ?\BNT\Services\PlanetScanService $planetScans = null;

    public function setPlanetScans(\BNT\Services\PlanetScanService $planetScans): void
    {
        $this->planetScans = $planetScans;
    }

    private ?\BNT\Services\PlanetMarketService $planetMarket = null;

    public function setPlanetMarket(\BNT\Services\PlanetMarketService $planetMarket): void
    {
        $this->planetMarket = $planetMarket;
    }

    /** POST /planet/:id/buy  {commodity, amount}: buy goods at a planet's market in this sector (issue #158) */
    public function buyFromPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();

        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->planetMarket) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } else {
            $result = $this->planetMarket->buy((int)$ship['ship_id'], $planetId, (string)($_POST['commodity'] ?? ''), (int)($_POST['amount'] ?? 0));
            $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        }
        header('Location: /planet/' . $planetId);
        exit;
    }

    /** POST /planet/:id/scan: scan another player's planet (issue #159); costs planet_scan.turns and can miss values */
    public function scanPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();

        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? '')) || !$this->planetScans) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /planet/' . $planetId);
            exit;
        }

        $result = $this->planetScans->scan($ship, $planetId);
        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }
        header('Location: ' . (($result['code'] ?? '') === 'NOT_FOUND' ? '/main' : '/planet/' . $planetId));
        exit;
    }

    public function planet(int $planetId): void
    {
        $ship = $this->requireAuth();

        $planet = $this->planetModel->find($planetId);

        if (!$planet) {
            $this->session->set('error', 'Planet not found');
            header('Location: /main');
            exit;
        }

        // Check if player is in the same sector
        if ($planet['sector_id'] != $ship['sector']) {
            $this->session->set('error', 'You must be in the same sector as the planet');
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
        $scanView = $this->planetScans?->view($ship, $planet);   // what this ship may see of another player's planet (issue #159)
        $marketOffer = $this->planetMarket?->offer($ship, $planet);   // what this ship can buy here, null without an open market (issue #158)

        $session = $this->session;
        $title = 'Planet - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'planet', 'ownerName', 'isOwner', 'isOnPlanet', 'scanView', 'marketOffer', 'session', 'title', 'showHeader'));

        ob_start();
        include __DIR__ . '/../Views/planet.php';
        echo ob_get_clean();
    }

    public function landOnPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();

        $planet = $this->planetModel->find($planetId);

        if (!$planet || $planet['sector_id'] != $ship['sector']) {
            $this->session->set('error', 'Cannot land on this planet');
            header('Location: /main');
            exit;
        }

        // Check if player owns the planet or it's unowned
        if ($planet['owner'] != 0 && $planet['owner'] != $ship['ship_id']) {
            $this->session->set('error', 'This planet is owned by another player');
            header('Location: /main');
            exit;
        }
        if (!empty($planet['derelict']) && (int)$planet['fighters'] > 0) {
            $this->session->set('error', 'This derelict planet\'s fighters still guard it: defeat them before landing');
            header('Location: /main');
            exit;
        }

        // Land on planet - use raw SQL with boolean literal to avoid PDO binding issues
        $this->shipModel->getDb()->execute(
            'UPDATE ships SET on_planet = TRUE, planet_id = :planet_id WHERE ship_id = :id',
            ['planet_id' => $planetId, 'id' => (int)$ship['ship_id']]
        );
        $this->session->remove(PortController::DOCKED_KEY);   // landing undocks: leaving the planet goes to the sector
        \BNT\Services\Docking::undock($this->shipModel->getDb(), (int)$ship['ship_id']);
        if ((int)$planet['owner'] === (int)$ship['ship_id']) {
            $this->planetModel->tend($planetId);   // landing on your own planet tends it (issue #149)
        }

        header('Location: /planet/' . $planetId);
        exit;
    }

    public function leavePlanet(): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /main');
            exit;
        }

        // Check if player is actually on a planet
        if (!$ship['on_planet']) {
            $this->session->set('error', 'You are not on a planet');
            header('Location: /main');
            exit;
        }

        // Leave planet - use raw SQL with boolean literal to avoid PDO binding issues
        $this->shipModel->getDb()->execute(
            'UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :id',
            ['id' => (int)$ship['ship_id']]
        );

        $this->session->set('message', 'You have left the planet');
        header('Location: /main');
        exit;
    }

    public function status(): void
    {
        $ship = $this->requireAuth();

        // Recalculate score
        $score = $this->shipModel->calculateScore((int)$ship['ship_id']);

        // Get updated ship data
        $ship = $this->shipModel->find((int)$ship['ship_id']);

        // Get planets
        $planets = $this->planetModel->getPlayerPlanets((int)$ship['ship_id']);

        // Calculate capacities
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $maxEnergy = $this->calculateEnergy($ship['power']);
        $maxFighters = $this->calculateFighters($ship['computer']);
        $maxTorps = $this->calculateTorps($ship['torp_launchers']);

        $protectionProgress = $this->protection && $this->protection->enabled() ? $this->protection->progress($ship) : null;
        $rumourLog = $this->rumours && $this->rumours->enabled() ? $this->rumours->log((int)$ship['ship_id'], 20) : [];
        $session = $this->session;
        $turnCap = $this->turnCap?->status($ship);
        $dump = $this->dumpCargo?->view($ship);   // the Dump cargo form (issue #264)
        $damageSummary = $this->componentDamage?->summary($ship) ?? [];   // damaged components (issue #140)
        $alertEmailOffered = ($this->alertEmail?->available() ?? false) && $this->alertEmail->ready();   // the alert-email choice on the Status page (issue #317)
        $data = compact('ship', 'planets', 'maxHolds', 'maxEnergy', 'maxFighters', 'maxTorps', 'score', 'protectionProgress', 'rumourLog', 'session', 'turnCap', 'dump', 'damageSummary', 'alertEmailOffered');

        ob_start();
        include __DIR__ . '/../Views/status.php';
        echo ob_get_clean();
    }

    private function calculateHolds(int $level, string $shipType): int
    {
        $baseCapacity = (int)round(pow(1.5, $level) * 100);
        return ShipType::getCargoCapacity($shipType, $baseCapacity);
    }

    private function calculateEnergy(int $level): int
    {
        return (int)round(pow(1.5, $level) * 500);
    }

    private function calculateFighters(int $level): int
    {
        return (int)round(pow(1.5, $level) * 100);
    }

    private function calculateTorps(int $level): int
    {
        return (int)round(pow(1.5, $level) * 100);
    }
}
