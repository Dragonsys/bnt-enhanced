<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiAuth;
use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Planet;
use BNT\Models\Combat;
use BNT\Models\ShipType;
use BNT\Services\AlignmentService;
use BNT\Services\MovementService;
use BNT\Services\TradeService;

class ApiGameController
{
    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private Planet $planetModel,
        private Combat $combatModel,
        private ApiAuth $apiAuth,
        private ApiMiddleware $middleware,
        private array $config,
        private ?MovementService $movement = null,
        private ?AlignmentService $alignment = null,
        private ?TradeService $trade = null,
        private ?\BNT\Services\DeviceService $devices = null
    ) {}

    private ?\BNT\Services\ComponentDamage $componentDamage = null;

    /** Damaged components in the ship data of GET /game/status and /game/main (issue #140). */
    public function setComponentDamage(\BNT\Services\ComponentDamage $damage): void
    {
        $this->componentDamage = $damage;
    }

    /** The ship with its component damage: {component: {level, damage, effective}} for the ten components. */
    private function withDamage(array $ship): array
    {
        if ($this->componentDamage !== null) {
            $ship['component_damage'] = $this->componentDamage->summary($ship);
        }
        return $ship;
    }

    private ?\BNT\Services\UpgradeTarget $upgradeTarget = null;

    public function setUpgradeTarget(\BNT\Services\UpgradeTarget $target): void
    {
        $this->upgradeTarget = $target;
    }

    /** GET /api/v1/game/upgrade-target (issue #94): the saved target with its price, or null. */
    public function upgradeTarget(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success(['upgrade_target' => $this->upgradeTarget?->forShip($this->shipModel->find((int)$ship['ship_id']))]);
    }

    /** POST /api/v1/game/upgrade-target  {component, level} sets it; {clear: true} clears it. */
    public function setUpgradeTargetFromApi(): void
    {
        $ship = $this->shipModel->find((int)$this->requireAuth()['ship_id']);
        $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
        if (filter_var($input['clear'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->upgradeTarget?->clear((int)$ship['ship_id']);
            ApiResponse::success(['upgrade_target' => null]);
        }
        $r = $this->upgradeTarget?->set($ship, (string)($input['component'] ?? ''), (int)($input['level'] ?? 0))
            ?? ['success' => false, 'error' => 'Not available', 'code' => 'UNAVAILABLE'];
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], 400);
        }
        ApiResponse::success(['upgrade_target' => $r['target']]);
    }

    private ?\BNT\Services\HazardSummary $hazards = null;
    private ?\BNT\Services\ExploredSectors $explored = null;

    /** The hazard summary setting and the memory a sector scan adds to (issue #92). */
    public function setHazards(\BNT\Services\HazardSummary $hazards, \BNT\Services\ExploredSectors $explored): void
    {
        $this->hazards = $hazards;
        $this->explored = $explored;
    }

    /** POST /api/v1/game/settings/hazard-summary  {on: bool}: show or hide the hazards field and the web banner (issue #92) */
    public function hazardSummary(): void
    {
        $ship = $this->requireAuth();
        $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
        $on = filter_var($input['on'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$this->hazards?->setShown((int)$ship['ship_id'], $on)) {
            ApiResponse::error('The hazard summary setting is not available on this server yet', 'UNAVAILABLE', 503);
        }
        ApiResponse::success(['hazard_summary' => $on]);
    }

    private ?\BNT\Services\TurnCap $turnCap = null;

    public function setTurnCap(\BNT\Services\TurnCap $turnCap): void
    {
        $this->turnCap = $turnCap;
    }

    /** POST /api/v1/game/settings/turn-reminder  {on: bool} (issue #91) */
    public function turnReminder(): void
    {
        $ship = $this->requireAuth();
        $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
        $on = filter_var($input['on'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->turnCap?->setReminder((int)$ship['ship_id'], $on);
        ApiResponse::success(['turns_full_reminder' => $on]);
    }

    private ?\BNT\Services\AlertEmail $alertEmail = null;

    public function setAlertEmail(\BNT\Services\AlertEmail $alertEmail): void
    {
        $this->alertEmail = $alertEmail;
    }

    /** POST /api/v1/game/settings/alert-email  {on: bool}: email me the alerts that come in while I am away (issue #317) */
    public function alertEmail(): void
    {
        $ship = $this->requireAuth();
        $input = json_decode((string)file_get_contents('php://input'), true) ?: $_POST;
        $on = filter_var($input['on'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($on && !($this->alertEmail?->available() ?? false)) {
            ApiResponse::error('This server does not send email, so alert emails are not available', 'UNAVAILABLE', 503);
        }
        if (!($this->alertEmail?->setWanted((int)$ship['ship_id'], $on) ?? false)) {
            ApiResponse::error('The alert email setting is not available on this server yet', 'UNAVAILABLE', 503);
        }
        ApiResponse::success(['alert_email' => $on]);
    }

    private ?\BNT\Services\SalvageService $salvage = null;

    public function setSalvage(\BNT\Services\SalvageService $salvage): void
    {
        $this->salvage = $salvage;
    }

    private ?\BNT\Services\DumpCargoService $dumpCargo = null;

    public function setDumpCargo(\BNT\Services\DumpCargoService $dumpCargo): void
    {
        $this->dumpCargo = $dumpCargo;
    }

    /**
     * POST /api/v1/game/dump  {ore?, organics?, goods?, energy?, colonists?}
     * Dump cargo into space (issue #264). Costs dump_cargo.turns (1 by default); not allowed in Federation space. What is
     * dumped becomes debris in the sector that any ship there can scoop up (POST /api/v1/salvage/:id/claim).
     */
    public function dumpCargo(): void
    {
        $ship = $this->requireAuth();
        if (!$this->dumpCargo) {
            ApiResponse::error('Dumping cargo is not available', 'UNAVAILABLE', 503);
        }
        $raw = file_get_contents('php://input');
        $b = $raw ? (json_decode($raw, true) ?: []) : $_POST;
        $b = is_array($b) ? $b : [];
        $unknown = array_diff_key($b, \BNT\Services\DumpCargoService::COMMODITIES);
        if ($unknown) {
            ApiResponse::error('You cannot dump ' . array_key_first($unknown) . '. Choose from: ' . implode(', ', array_keys(\BNT\Services\DumpCargoService::COMMODITIES)), 'INVALID_COMMODITY', 400);
        }
        $r = $this->dumpCargo->dump($ship, $b);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], $r['code'] === 'FEDERATION_SPACE' ? 403 : 400);
        }
        ApiResponse::success([
            'dumped' => $r['dumped'],
            'turns_spent' => $r['turns_spent'],
            'alignment_change' => $r['alignment_change'],
            'debris_id' => $r['debris_id'],
            'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
        ], $r['message']);
    }

    private ?\BNT\Services\ContrabandService $contraband = null;

    public function setContraband(\BNT\Services\ContrabandService $contraband): void
    {
        $this->contraband = $contraband;
    }

    /**
     * POST /api/v1/customs/:choice
     * Smuggling: answer a customs stop with submit, bribe or flee. Until then the ship cannot move or deal in contraband.
     * POST /api/v1/customs/dropoff {amount?}: hand in seized contraband at a starbase (all of it without an amount).
     */
    public function customs(string $choice): void
    {
        $ship = $this->requireAuth();
        if (!$this->contraband) {
            ApiResponse::error('Customs has not stopped your ship', 'NO_CUSTOMS_STOP', 404);
        }
        if ($choice === 'dropoff') {
            $raw = file_get_contents('php://input');
            $b = $raw ? (json_decode($raw, true) ?: []) : $_POST;
            $r = $this->contraband->dropOff((int)$ship['ship_id'], isset($b['amount']) ? (int)$b['amount'] : null);
            if (!$r['success']) {
                ApiResponse::error($r['error'], $r['code'], in_array($r['code'], ['NOT_LAWFUL', 'NOT_STARBASE', 'CUSTOMS_STOP'], true) ? 403 : 400);
            }
            ApiResponse::success(['units' => $r['units'], 'credits' => $r['credits'], 'alignment' => $r['alignment'],
                'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))], $r['message']);
        }
        $r = $this->contraband->resolve((int)$ship['ship_id'], $choice);
        if (!$r['success']) {
            $status = match ($r['code']) {
                'NO_CUSTOMS_STOP' => 404,
                default => 400,
            };
            ApiResponse::error($r['error'], $r['code'], $status);
        }
        ApiResponse::success([
            'choice' => $r['choice'],
            'units_confiscated' => $r['units'],
            'credits_paid' => $r['paid'],
            'escaped' => $r['escaped'],
            'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
        ], $r['message']);
    }

    /**
     * POST /api/v1/salvage/:id/claim
     * Ironman: scoop a wreck in the ship's sector (1 turn). Credits in full, cargo as far as free holds allow.
     */
    public function claimSalvage(int $salvageId): void
    {
        $ship = $this->requireAuth();
        if (!$this->salvage) {
            ApiResponse::error('There is no salvage in this game', 'SALVAGE_NOT_FOUND', 404);
        }
        $r = $this->salvage->claim($ship, $salvageId);
        if (!$r['success']) {
            $status = match ($r['code']) {
                'SALVAGE_NOT_FOUND' => 404,
                'SALVAGE_CLAIMED' => 403,
                default => 400,
            };
            ApiResponse::error($r['error'], $r['code'], $status);
        }
        ApiResponse::success([
            'scooped' => $r['scooped'],
            'left' => $r['left'],
            'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
        ], $r['message']);
    }

    /** Other ships as other players may see them: tier not number, Wanted badge, NPC faction. */
    private function publicShips(array $ships): array
    {
        return $this->alignment ? array_map(fn($s) => $this->alignment->publicView($s), $ships) : $ships;
    }

    private function cleanShip(array $ship): array
    {
        unset($ship['password_hash'], $ship['trade_credit_accum']);
        return $ship;
    }
    
    private function requireAuth(): array
    {
        $ship = $this->middleware->requireAuth();
        if (!$ship) {
            exit; // Response already sent
        }
        return $ship;
    }
    
    /**
     * GET /api/v1/game/main
     * Get main game screen data
     */
    public function main(): void
    {
        $ship = $this->requireAuth();
        
        // If on planet, leave it automatically
        if ($ship['on_planet']) {
            $this->shipModel->getDb()->execute(
                'UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :id',
                ['id' => (int)$ship['ship_id']]
            );
            $ship = $this->shipModel->find((int)$ship['ship_id']);
        }
        
        $sector = $this->universeModel->getSector((int)$ship['sector']);
        $links = $this->universeModel->getLinkedSectors((int)$ship['sector']);
        $planets = $this->planetModel->getPlanetsInSector((int)$ship['sector']);
        $planets = $this->planetScans ? $this->planetScans->maskRows($ship, $planets) : $planets;   // another player's planet: null until scanned (issue #159)
        $shipsInSector = $this->shipModel->getShipsInSector((int)$ship['sector'], (int)$ship['ship_id']);
        $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$ship['sector']);
        
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $usedHolds = $ship['ship_ore'] + $ship['ship_organics'] +
                     $ship['ship_goods'] + $ship['ship_energy'] +
                     $ship['ship_colonists'];
        
        $isStarbaseSector = $this->universeModel->isStarbase((int)$ship['sector']) && !((int)($this->config['citadel']['sector'] ?? 0) === (int)$ship['sector']);
        
        ApiResponse::success([
            'ship' => $this->withDamage($this->cleanShip($ship)),
            'sector' => $sector,
            'links' => $links,
            'planets' => $planets,
            'ships_in_sector' => $this->publicShips($shipsInSector),
            'holds' => [
                'max' => $maxHolds,
                'used' => $usedHolds,
                'available' => $maxHolds - $usedHolds
            ],
            'is_starbase_sector' => $isStarbaseSector
        ]);
    }
    
    /**
     * POST /api/v1/game/move/:sector
     * Move to a new sector
     */
    public function move(int $destinationSector): void
    {
        $ship = $this->requireAuth();

        $result = $this->movement->move($ship, $destinationSector);
        if (!$result['success']) {
            ApiResponse::error($result['error'], $result['code'], 400);
        }
        if ($result['destroyed']) {
            $msg = $result['destroyed_by'] === 'mines' ? 'Your ship was destroyed by mines!' : 'Your ship was destroyed by sector fighters!';
            ApiResponse::error($msg, 'SHIP_DESTROYED', 400, ['sector' => $destinationSector]);
        }

        ApiResponse::success([
            'ship' => $this->cleanShip($result['ship']),
            'movement' => [
                'sector' => $destinationSector,
                'turns_used' => $result['turns_used'],
                'mine_result' => $result['mine'],
                'fighter_result' => $result['fighter'],
                'contraband' => $result['contraband'] ?? null,
                'fuel_scooped' => $result['fuel_scooped'] ?? 0,
                'fuel_burned' => $result['fuel_burned'] ?? 0,
                'drifting' => $result['drifting'] ?? false,
            ],
        ]);
    }

    /**
     * GET /api/v1/game/scan
     * Get detailed sector scan
     */
    /** GET /api/v1/game/known-ports: the prices and stock this ship saw at each port, with timestamps (issue #88). */
    public function knownPorts(): void
    {
        $ship = $this->requireAuth();
        $known = $this->trade?->knownPorts();
        ApiResponse::success([
            'known_ports' => array_map([\BNT\Services\KnownPorts::class, 'forApi'], $this->trade?->knownPortsLive($ship) ?? []),
            'stale_hours' => $known?->staleHours() ?? 0,
            'current_sector' => (int)$ship['sector'],
        ]);
    }

    public function scan(): void
    {
        $ship = $this->requireAuth();
        
        $sector = $this->universeModel->getSector((int)$ship['sector']);
        $links = $this->universeModel->getLinkedSectors((int)$ship['sector']);
        $planets = $this->planetModel->getPlanetsInSector((int)$ship['sector']);
        $planets = $this->planetScans ? $this->planetScans->maskRows($ship, $planets) : $planets;   // another player's planet: null until scanned (issue #159)
        $shipsInSector = $this->shipModel->getShipsInSector((int)$ship['sector'], (int)$ship['ship_id']);
        
        $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$ship['sector']);
        $this->explored?->recordVisit((int)$ship['ship_id'], (int)$ship['sector']);   // this scan shows the defences and links here
        foreach ($links as $link) {
            if (($link['port_type'] ?? 'none') !== 'none') {
                $this->trade?->recordKnownPort((int)$ship['ship_id'], (int)$link['sector_id'], $link['port_type']);
            }
        }
        $this->alignment?->noteSightings($shipsInSector, (int)$ship['sector']);

        $sql = "SELECT sd.*, s.character_name, (sd.rogue_since IS NOT NULL) AS rogue
                FROM sector_defence sd
                JOIN ships s ON sd.ship_id = s.ship_id
                WHERE sd.sector_id = :sector_id";
        
        $defenses = $this->shipModel->getDb()->fetchAll($sql, ['sector_id' => $ship['sector']]);
        
        ApiResponse::success([
            'ship' => $this->withDamage($this->cleanShip($ship)),
            'sector' => $sector,
            'links' => $links,
            'planets' => $planets,
            'ships_in_sector' => $this->publicShips($shipsInSector),
            'defenses' => $defenses,
            'salvage' => $this->salvage?->inSector((int)$ship['sector'], (int)$ship['ship_id']) ?? [],
            'customs_stop' => $this->contraband?->pendingStop((int)$ship['ship_id']),
        ] + (!empty($ship['dev_lssd']) && $this->devices ? ['last_ship_seen' => (object)$this->devices->lastShipsSeen($ship,
            array_merge([(int)$ship['sector']], array_map(fn($l) => (int)$l['sector_id'], $links)))] : []));
    }
    
    /**
     * GET /api/v1/game/status
     * Get ship status
     */
    public function status(): void
    {
        $ship = $this->requireAuth();
        
        $score = $this->shipModel->calculateScore((int)$ship['ship_id']);
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        $planets = $this->planetModel->getPlayerPlanets((int)$ship['ship_id']);
        
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $maxEnergy = $this->calculateEnergy($ship['power']);
        $maxFighters = $this->calculateFighters($ship['computer']);
        $maxTorps = $this->calculateTorps($ship['torp_launchers']);
        
        ApiResponse::success([
            'ship' => $this->withDamage($this->cleanShip($ship)),
            'planets' => $planets,
            'capacities' => [
                'holds' => $maxHolds,
                'energy' => $maxEnergy,
                'fighters' => $maxFighters,
                'torps' => $maxTorps
            ],
            'score' => $score,
            'damage' => $this->damageRanking?->of((int)$ship['ship_id']),   // the round's damage totals and score; null while the ranking is hidden
            'turns' => ($this->turnCap?->status($ship) ?? []) + ['reminder' => (bool)($ship['turns_full_reminder'] ?? false)],
            'upgrade_target' => $this->upgradeTarget?->forShip($ship),
            'hazard_summary' => \BNT\Services\HazardSummary::enabled($ship),
            'alert_email' => ['available' => ($this->alertEmail?->available() ?? false) && $this->alertEmail->ready(), 'enabled' => \BNT\Services\AlertEmail::wanted($ship)],
        ]);
    }
    
    /**
     * GET /api/v1/game/planet/:id
     * Get planet information
     */
    public function planet(int $planetId): void
    {
        $ship = $this->requireAuth();
        
        $planet = $this->planetModel->find($planetId);
        
        if (!$planet) {
            ApiResponse::notFound('Planet not found');
        }
        
        if ($planet['sector_id'] != $ship['sector']) {
            ApiResponse::error('You must be in the same sector as the planet', 'WRONG_SECTOR', 400);
        }
        
        $ownerName = null;
        if ($planet['owner'] > 0) {
            $owner = $this->shipModel->find($planet['owner']);
            $ownerName = $owner ? $owner['character_name'] : 'Unknown';
        }
        
        $isOwner = $planet['owner'] == $ship['ship_id'];
        $isOnPlanet = $ship['on_planet'] && $ship['planet_id'] == $planetId;
        
        // The planet's market (issue #158), worked out from the real row before the scan hides anything: the owner's own
        // settings, or what this ship can buy there. Null while planet markets are off or not set up on this server.
        $market = null;
        if ($this->planetMarket && $this->planetMarket->active()) {
            $market = $isOwner ? $this->planetMarket->settings($planet)
                : ($this->planetMarket->offer($ship, $planet) ?? ['open' => false, 'goods' => []]);
        }

        // Another player's planet: every value is null until the ship has scanned it, then what the scan found (issue #159)
        $scan = null;
        if ($this->planetScans) {
            $planet = $this->planetScans->maskRows($ship, [$planet])[0];
            $scan = $planet['scan'] ?? null;
            unset($planet['scan']);
        }

        ApiResponse::success([
            'planet' => $planet,
            'owner_name' => $ownerName,
            'is_owner' => $isOwner,
            'is_on_planet' => $isOnPlanet,
            'scan' => $scan,
            'market' => $market,
        ]);
    }

    private ?\BNT\Services\DamageRanking $damageRanking = null;

    /** The captain's own damage totals in GET /game/status (issue #319). */
    public function setDamageRanking(\BNT\Services\DamageRanking $damageRanking): void
    {
        $this->damageRanking = $damageRanking;
    }

    private ?\BNT\Services\PlanetMarketService $planetMarket = null;

    public function setPlanetMarket(\BNT\Services\PlanetMarketService $planetMarket): void
    {
        $this->planetMarket = $planetMarket;
    }

    private ?\BNT\Services\PlanetScanService $planetScans = null;

    public function setPlanetScans(\BNT\Services\PlanetScanService $planetScans): void
    {
        $this->planetScans = $planetScans;
    }

    /**
     * POST /api/v1/game/planet/:id/scan
     * Scan another player's planet in your sector (costs planet_scan.turns, 1 by default). Every value is rolled on its own;
     * what the scan finds is saved and shown by GET /game/planet/:id. Errors: NOT_FOUND 404, WRONG_SECTOR 400,
     * SCAN_NOT_NEEDED 400 (your own, a teammate's or an unowned planet), INSUFFICIENT_TURNS 400, UNAVAILABLE 503
     * (the database update add_planet_scans is not applied).
     */
    public function scanPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();
        if (!$this->planetScans) {
            ApiResponse::error('Planet scans are not available', 'UNAVAILABLE', 503);
        }
        $r = $this->planetScans->scan($ship, $planetId);
        if (!$r['success']) {
            ApiResponse::error($r['error'], $r['code'], match ($r['code']) {
                'NOT_FOUND' => 404,
                'UNAVAILABLE' => 503,
                default => 400,
            });
        }
        $planet = $this->planetModel->find($planetId);
        $masked = $this->planetScans->maskRows($ship, [$planet])[0];
        unset($masked['scan']);
        ApiResponse::success($r['data'] + [
            'planet' => $masked,
            'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
        ], $r['message']);
    }
    
    /**
     * POST /api/v1/game/land/:id
     * Land on a planet
     */
    public function landOnPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();
        
        $planet = $this->planetModel->find($planetId);
        
        if (!$planet || $planet['sector_id'] != $ship['sector']) {
            ApiResponse::error('Cannot land on this planet', 'INVALID_PLANET', 400);
        }
        
        if ($planet['owner'] != 0 && $planet['owner'] != $ship['ship_id']) {
            ApiResponse::error('This planet is owned by another player', 'PLANET_OWNED', 403);
        }
        if (!empty($planet['derelict']) && (int)$planet['fighters'] > 0) {
            ApiResponse::error('This derelict planet\'s fighters still guard it: defeat them before landing', 'DERELICT_DEFENDED', 403);
        }
        
        $this->shipModel->getDb()->execute(
            'UPDATE ships SET on_planet = TRUE, planet_id = :planet_id WHERE ship_id = :id',
            ['planet_id' => $planetId, 'id' => (int)$ship['ship_id']]
        );
        \BNT\Services\Docking::undock($this->shipModel->getDb(), (int)$ship['ship_id']);   // landing undocks (issue #297)

        if ((int)$planet['owner'] === (int)$ship['ship_id']) {
            $this->planetModel->tend($planetId);   // landing on your own planet tends it (issue #149)
        }
        
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        
        ApiResponse::success([
            'ship' => $this->cleanShip($ship),
            'planet' => $planet
        ], 'Landed on planet successfully');
    }
    
    /**
     * POST /api/v1/game/leave
     * Leave current planet
     */
    public function leavePlanet(): void
    {
        $ship = $this->requireAuth();
        
        if (!$ship['on_planet']) {
            ApiResponse::error('You are not on a planet', 'NOT_ON_PLANET', 400);
        }
        
        $this->shipModel->getDb()->execute(
            'UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :id',
            ['id' => (int)$ship['ship_id']]
        );
        
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        
        ApiResponse::success([
            'ship' => $this->cleanShip($ship)
        ], 'Left planet successfully');
    }
    
    // Helper methods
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
