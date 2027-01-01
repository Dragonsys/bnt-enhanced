<?php

declare(strict_types=1);

namespace BNT\Core;

use BNT\Models\AttackLog;
use BNT\Models\Combat;
use BNT\Models\Planet;
use BNT\Models\Ship;
use BNT\Models\Skill;
use BNT\Models\Universe;
use BNT\Services\AgentService;
use BNT\Services\AlignmentRules;
use BNT\Services\AlignmentService;
use BNT\Services\BountyService;
use BNT\Services\CombatRating;
use BNT\Services\ContentValidator;
use BNT\Services\ContrabandService;
use BNT\Services\DeviceService;
use BNT\Services\EventService;
use BNT\Services\GameSettings;
use BNT\Services\GameRules;
use BNT\Services\Mailer;
use BNT\Services\MilestoneService;
use BNT\Services\NavigationService;
use BNT\Services\TeamTreasuryService;
use BNT\Services\NewsService;
use BNT\Services\PasswordResetService;
use BNT\Services\RumourService;
use BNT\Services\CombatService;
use BNT\Services\MessagingService;
use BNT\Services\MovementService;
use BNT\Services\NpcControl;
use BNT\Services\NpcEvents;
use BNT\Services\NpcMonitor;
use BNT\Services\NpcScriptedBrain;
use BNT\Services\NpcService;
use BNT\Services\NpcSettings;
use BNT\Services\ObservationBuilder;
use BNT\Services\PlanetTransferService;
use BNT\Services\PoliceService;
use BNT\Services\PressService;
use BNT\Services\ProtectionRules;
use BNT\Services\ProtectionService;
use BNT\Services\SectorGraph;
use BNT\Services\SectorRules;
use BNT\Services\TextFilter;
use BNT\Services\TradeRouteService;
use BNT\Services\TradeService;

/**
 * Single place that wires the alignment/NPC services. The web front controller,
 * CLI scripts, the simulation harness and the tests all build their object
 * graph here so they cannot drift apart.
 */
class Services
{
    /** @return array<string,object> keyed by the variable names public/index.php uses */
    public static function create(array $config, Database $db): array
    {
        $config = GameSettings::apply($db, $config);   // changes an admin made on /admin/settings (and the feature switches)
        // The server's settings before this round's game mode is applied: a new round starts from these.
        $serverConfig = $config;
        $config = GameRules::apply($db, $config);       // the current round's game-mode settings
        $s = ['config' => $config];
        $s['gameRules'] = new GameRules($db, $config);
        $s['winConditions'] = new \BNT\Services\WinConditions($db, $config);
        $s['shipModel'] = $ship = new Ship($db);
        $s['universeModel'] = $universe = new Universe($db);
        $s['planetModel'] = $planet = new Planet($db);
        $s['skillModel'] = $skill = new Skill($db);

        $s['alignmentRules'] = $rules = new AlignmentRules($config);
        $s['badgeService'] = $badges = new \BNT\Services\BadgeService($db, $config);   // achievement badges (issue #267)
        $s['bountyService'] = $bounty = new BountyService($db, $rules);
        $bounty->setBadges($badges);
        $s['alignmentService'] = $alignment = new AlignmentService($db, $rules, $bounty, $config);
        $s['sectorRules'] = $sectors = new SectorRules($db, $config);
        $s['protectionRules'] = $protRules = new ProtectionRules($config);
        $s['combatModel'] = $combat = new Combat($db, $rules, $sectors, $bounty, $protRules);
        $s['componentDamage'] = $componentDamage = new \BNT\Services\ComponentDamage($db);   // damaged components (issue #140)
        $combat->setDamage($componentDamage);
        $s['damageRanking'] = $damageRanking = new \BNT\Services\DamageRanking($db, $config);   // the damage ranking (issue #319)
        $combat->setDamageRanking($damageRanking);
        $s['universeModifiers'] = $modifiers = new \BNT\Services\UniverseModifiers($db);
        $s['ironmanService'] = $ironman = new \BNT\Services\IronmanService($db, $modifiers, $config);
        $s['salvageService'] = $salvage = new \BNT\Services\SalvageService($db, $modifiers, $config);
        $ironman->setSalvage($salvage);
        $s['dumpCargoService'] = new \BNT\Services\DumpCargoService($db, $salvage, $sectors, $alignment, $config);
        // Ironman handles its own salvage; Wreck Fields (#77) drops salvage in any other round.
        $combat->setOnDestroyed(function (int $shipId, ?int $killerId) use ($ironman, $salvage): void {
            if ($ironman->enabled()) {
                $ironman->shipDestroyed($shipId, $killerId);
            } else {
                $salvage->drop($shipId, $killerId);
            }
        });
        $s['attackLogModel'] = $attackLog = new AttackLog($db, $rules);
        $s['npcSettings'] = $settings = new NpcSettings($db, $config);
        $s['npcEvents'] = $events = new NpcEvents($db);
        $s['sectorGraph'] = $graph = new SectorGraph($db, $config);
        $s['apiAuth'] = $apiAuth = new ApiAuth($db, $ship);
        $apiAuth->setNpcWorkerIps($config['npc']['worker_ips']);
        $s['npcService'] = $npcs = new NpcService($db, $alignment, $apiAuth, $sectors, $config);
        $s['xenobeSwarm'] = new \BNT\Services\XenobeSwarm($db, $config, $npcs);
        $s['winConditions']->setSwarm($s['xenobeSwarm']);
        $s['stellarGate'] = new \BNT\Services\StellarGate($db, $config);
        $s['winConditions']->setGate($s['stellarGate']);
        $npcs->setModifiers($modifiers);
        $s['pressService'] = $press = new PressService($db, $npcs, $config);
        $s['playerAlerts'] = $alerts = new \BNT\Services\PlayerAlerts($db, $config, $press);   // messages about attacks, bounties and scans (issue #276)
        $s['mailer'] = $mailer = new Mailer($config);
        $s['alertEmail'] = $alertEmail = new \BNT\Services\AlertEmail($db, $config, $mailer, function () use (&$s): string {
            return $s['passwordResetService']->baseUrl();   // the game's public address, as for the reset links
        });
        $alerts->setEmail($alertEmail);   // alerts for a captain who is away are also emailed (issue #317)
        $bounty->setAlerts($alerts);
        $s['shipClassCaps'] = new \BNT\Services\ShipClassCaps($db, $config, $press);
        $s['protectionService'] = $protection = new ProtectionService($db, $protRules, $ship, $press, $config);
        $s['eventService'] = $gameEvents = new EventService($db, $config, $press);
        $s['turnCap'] = new \BNT\Services\TurnCap($db, $config, $gameEvents, $press);
        $s['milestoneService'] = new MilestoneService($db, $config);
        $s['milestoneService']->setBadges($badges);
        $s['planetIndependence'] = new \BNT\Services\PlanetIndependenceService($db, $config, $press);
        $s['teamTreasuryService'] = new TeamTreasuryService($db, $config);
        $s['banService'] = new \BNT\Services\BanService($db);
        $s['announcementService'] = new \BNT\Services\AnnouncementService($db, $config);
        $s['maintenanceMode'] = new \BNT\Services\MaintenanceMode($db, $config);
        $s['performanceMetrics'] = new \BNT\Services\PerformanceMetrics($db, $config);
        $s['backupService'] = new \BNT\Services\BackupService($db, $config);
        $s['updateCheck'] = new \BNT\Services\UpdateCheck($db, $config);
        $alignment->setEvents($gameEvents);
        $s['textFilter'] = $filter = new TextFilter($config);
        $s['contrabandService'] = $contraband = new ContrabandService($db, $alignment, $sectors, $config);
        $s['tradeService'] = $trade = new TradeService($db, $ship, $universe, $skill, $alignment, $sectors, $config, $contraband);
        $s['quickTradeService'] = new \BNT\Services\QuickTradeService($db, $trade);
        $s['planetTriageService'] = new \BNT\Services\PlanetTriageService($db, $config);
        $s['planetScanService'] = new \BNT\Services\PlanetScanService($db, $ship, $planet, $config);
        $s['planetScanService']->setAlerts($alerts);
        $s['planetMarketService'] = new \BNT\Services\PlanetMarketService($db, $config, $bounty, $alerts);   // planets that sell goods to visitors (issue #158)
        $s['ruleNotices'] = new \BNT\Services\RuleNotices($db, $config, $s['gameRules'], $sectors, $contraband);
        $s['realspaceService'] = $realspace = new \BNT\Services\RealspaceService($db, $config);
        $realspace->setDamage($componentDamage);
        $s['repairService'] = new \BNT\Services\RepairService($db, $trade, $componentDamage, $config);   // armour and component repairs (issue #140)
        $s['universeGenerator'] = new \BNT\Services\UniverseGenerator($db, $serverConfig, $contraband, $graph, $sectors, $realspace);
        $s['universeGenerator']->setNpcSettings($settings);
        $s['universeGenerator']->setSwarm(new \BNT\Services\XenobeSwarm($db, $serverConfig, $npcs));
        $s['asymmetricFactions'] = $factions = new \BNT\Services\AsymmetricFactions($db, $npcs);
        $s['universeGenerator']->setFactions($factions);
        $s['npcStartingPlanets'] = new \BNT\Services\NpcStartingPlanets($db, $serverConfig, $npcs);
        $s['universeGenerator']->setNpcPlanets($s['npcStartingPlanets']);
        $s['winConditions']->setFactions($factions);
        $trade->setEvents($gameEvents);
        $s['knownPorts'] = $knownPorts = new \BNT\Services\KnownPorts($db, $config);
        $trade->setKnownPorts($knownPorts);
        $s['exploredSectors'] = $explored = new \BNT\Services\ExploredSectors($db, $skill);
        $s['playerCounters'] = $counters = new \BNT\Services\PlayerCounters($db);
        $s['missionService'] = new \BNT\Services\MissionService($db, $config, $counters);
        $s['lotteryService'] = new \BNT\Services\LotteryService($db, $config, $modifiers);   // the galaxy lottery (issue #137)
        $s['lotteryService']->setBadges($badges);
        $s['selfDestructService'] = new \BNT\Services\SelfDestructService($db, $config, $ship, $bounty, $s['planetIndependence'], $componentDamage, $modifiers);   // scuttle the ship and start over (issue #273)
        $s['startOverService'] = new \BNT\Services\StartOverService($db, $config, $ship, $bounty, $s['planetIndependence'], $s['banService'], $factions);   // a new captain after a lost ship (issue #328)
        $explored->setCounters($counters);
        $explored->setBadges($badges);
        $trade->setCounters($counters);
        $s['hazardSummary'] = $hazards = new \BNT\Services\HazardSummary($db, $explored, $sectors);
        $s['blindNavigation'] = $blind = new \BNT\Services\BlindNavigation($db, $modifiers, $explored, $config);
        $s['searchService'] = new \BNT\Services\SearchService($db, $blind);   // the one search box (issue #263)
        $s['upgradeTarget'] = new \BNT\Services\UpgradeTarget($db, $config, $trade);
        $s['npcControl'] = $control = new NpcControl($db, $settings, $config);
        $s['npcMonitor'] = $monitor = new NpcMonitor($db, $settings, $control, $config);
        $s['combatService'] = $combatService = new CombatService($db, $ship, $universe, $planet, $combat, $attackLog,
            $skill, $alignment, $sectors, $events, $config, $monitor, $contraband, $protection);
        $s['infamyService'] = new \BNT\Services\InfamyService($db, $config);
        $combatService->setInfamy($s['infamyService']);
        $combatService->setCounters($counters);
        $combatService->setBadges($badges);
        $combatService->setDamageRanking($damageRanking);
        $combatService->setAlerts($alerts);
        $s['combatChance'] = $combatChance = new \BNT\Services\CombatChance($config);   // chance in combat, off by default (issue #142)
        $combatService->setChance($combatChance, $componentDamage);
        $s['combatReplay'] = new \BNT\Services\CombatReplay($combat, $attackLog);
        $combatService->setFactions($factions);
        $s['winConditions']->setInfamy($s['infamyService']);
        $s['deviceService'] = $devices = new DeviceService($db, $sectors, $graph, $trade, $filter, $config);
        $devices->setModifiers($modifiers);
        $devices->setContraband($contraband);
        $devices->setExplored($explored, $blind);
        $s['movementService'] = $movement = new MovementService($db, $ship, $universe, $combat, $alignment,
            $sectors, $trade, $events, $graph, $config, $contraband, $protection, $devices);
        $movement->setRealspace($realspace);
        $s['fuelStarved'] = $fuel = new \BNT\Services\FuelStarved($db, $modifiers);
        $movement->setFuel($fuel);
        $movement->setExplored($explored);
        $s['navigationService'] = $navigation = new NavigationService($db, $graph, $movement, $ship, $config, $trade, $realspace);
        $navigation->setHazards($hazards, $explored);
        $navigation->setBlind($blind);
        $s['tradeRouteService'] = $routes = new TradeRouteService($db, $ship, $trade, $movement, $graph, $config, $realspace);
        $routes->setFuel($fuel);
        $s['policeService'] = $police = new PoliceService($db, $alignment, $npcs, $graph, $config);
        $s['combatRating'] = $rating = new CombatRating($combat);
        $s['npcBrain'] = $brain = new NpcScriptedBrain($db, $ship, $movement, $trade, $combatService,
            $alignment, $rating, $graph, $npcs, $police, $config, $contraband, $protRules);
        $brain->setRealspace($realspace);
        $brain->setFuel($fuel);
        $s['npcPlanetClaims'] = new \BNT\Services\NpcPlanetClaims($db, $config, $s['npcStartingPlanets']);   // NPCs claim planets during play (issue #218)
        $brain->setClaims($s['npcPlanetClaims']);
        $s['npcTasks'] = new NpcSchedulerTasks($db, $config, $settings, $npcs, $brain, $control, $monitor, $police, $alignment, $graph);
        $s['contactService'] = $contacts = new \BNT\Services\ContactService($db);   // contacts and blocks (issue #274)
        $s['messagingService'] = new MessagingService($db, $filter, $events, $config, $contacts);
        $s['planetTransferService'] = new PlanetTransferService($db);
        $s['planetCreditTransfer'] = new \BNT\Services\PlanetCreditTransfer($db, $config);
        $s['routeRanking'] = $ranking = new \BNT\Services\RouteRanking($config, $graph, $knownPorts, $ironman);
        $s['agentService'] = new AgentService($db, $trade, $graph, $config);
        $s['agentService']->setRanking($ranking);
        $s['contentValidator'] = $validator = new ContentValidator($filter, $config);
        $s['rumourService'] = $rumours = new RumourService($db, $graph, $protection, $validator, $config);
        $s['newsService'] = $news = new NewsService($db, $validator, $filter, $press, $protection, $config);
        $news->setNpcAnswerer([new \BNT\NpcAgent\NpcInterviewAnswerer($db, $config), 'answer']);
        $s['passwordResetService'] = new PasswordResetService($db, $ship, $mailer, new RateLimiter($db), $config);
        $s['loginThrottle'] = new \BNT\Services\LoginThrottle(new RateLimiter($db), $config);   // failed sign-ins (issue #336)
        $s['forcedPasswordReset'] = new \BNT\Services\ForcedPasswordReset($db, $apiAuth, $config);
        $s['contactRequestService'] = new \BNT\Services\ContactRequestService($db, $press, $mailer, $config);   // Contact the admin (issue #266)
        $s['contentTasks'] = new ContentSchedulerTasks($protection, $news, $rumours);
        $s['observationBuilder'] = new ObservationBuilder($db, $ship, $planet, $trade, $alignment, $rating, $events, $filter, $config, $contraband);
        return $s;
    }
}
