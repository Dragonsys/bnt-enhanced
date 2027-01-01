<?php

declare(strict_types=1);

// Autoloader
require_once __DIR__ . '/../src/autoload.php';

$requestStarted = microtime(true);   // Admin -> Performance: the request's time is recorded when it ends

use BNT\Core\Database;
use BNT\Core\Router;
use BNT\Core\Session;
use BNT\Core\AdminAuth;
use BNT\Core\ApiAuth;
use BNT\Core\ApiMiddleware;
use BNT\Core\RateLimiter;
use BNT\Core\NpcSchedulerTasks;
use BNT\Core\Services;
use BNT\Services\AgentService;
use BNT\Services\AlignmentRules;
use BNT\Services\AlignmentService;
use BNT\Services\BountyService;
use BNT\Services\CombatRating;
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
use BNT\Services\SectorGraph;
use BNT\Services\SectorRules;
use BNT\Services\TextFilter;
use BNT\Services\TransferLimits;
use BNT\Services\TradeService;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Planet;
use BNT\Models\Combat;
use BNT\Models\Bounty;
use BNT\Models\Team;
use BNT\Models\Message;
use BNT\Models\Ranking;
use BNT\Models\Upgrade;
use BNT\Models\PlayerInfo;
use BNT\Models\IBank;
use BNT\Models\AttackLog;
use BNT\Models\Skill;
use BNT\Models\News;
use BNT\Controllers\AuthController;
use BNT\Controllers\GameController;
use BNT\Controllers\PortController;
use BNT\Controllers\CombatController;
use BNT\Controllers\PlanetController;
use BNT\Controllers\TeamController;
use BNT\Controllers\MessageController;
use BNT\Controllers\RankingController;
use BNT\Controllers\UpgradeController;
use BNT\Controllers\PlayerInfoController;
use BNT\Controllers\IBankController;
use BNT\Controllers\AttackLogController;
use BNT\Controllers\SkillController;
use BNT\Controllers\NewsController;
use BNT\Controllers\AdminController;
use BNT\Controllers\ApiAuthController;
use BNT\Controllers\ApiGameController;
use BNT\Controllers\ApiActionController;
use BNT\Controllers\ApiAgentController;
use BNT\Controllers\AlignmentController;
use BNT\Controllers\NpcAdminController;
use BNT\Controllers\ApiContentController;
use BNT\Controllers\ContentWebController;
use BNT\Controllers\ContentAdminController;
use BNT\Controllers\PasswordResetController;
use BNT\Controllers\ApiPasswordController;
use BNT\Controllers\TradeRouteController;
use BNT\Controllers\ApiTradeRouteController;
use BNT\Controllers\MissionController;
use BNT\Controllers\ApiMissionController;
use BNT\Controllers\DeviceController;
use BNT\Controllers\ApiTokenController;
use BNT\Controllers\ContactController;
use BNT\Controllers\ApiContactController;
use BNT\Controllers\ApiDeviceController;
use BNT\Controllers\EventController;
use BNT\Controllers\ApiEventController;
use BNT\Controllers\ApiTeamController;
use BNT\Controllers\ApiNavigationController;
use BNT\Controllers\NavigationController;
use BNT\Controllers\ArtAdminController;

// Load configuration
$config = require __DIR__ . '/../config/config.php';

// The admin's own pictures (Admin -> Images): /art/<slot>.webp is answered here, before the database and the session, so a
// page's pictures cost no more than a file would. The folder comes from config art.dir.
\BNT\Core\ArtImages::$dir = (string)($config['art']['dir'] ?? '') ?: null;
if (\BNT\Core\ArtImages::serve($_SERVER['REQUEST_URI'] ?? '/', $_SERVER['REQUEST_METHOD'] ?? 'GET')) {
    exit;
}

// Initialize core components
$db = new Database($config);

// The game list's listing file (issue #164): /.well-known/game-listing.json is built from the live state and answered here, before
// the session starts, so it sets no cookie, never waits on the admin's session and never redirects.
if (\BNT\Services\GameListing::serve($db, $config, $_SERVER)) {
    exit;
}

$session = new Session();
$router = new Router();
$adminAuth = new AdminAuth($session, $config);

// A new install goes to the web installer (public/setup/, which deletes itself when done). Admin -> Database applies
// migrations later. Checked before anything else touches the game's tables.
$migrator = new \BNT\Services\Migrator($db, null, $config['database']);
$databaseAdminController = new \BNT\Controllers\DatabaseAdminController($migrator, $session, $adminAuth, $config);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
try {
    $needsSetup = $migrator->gameTablesMissing();
} catch (\Throwable) {
    // Cannot connect. With no database settings yet this is a new install; otherwise leave the error to the page.
    $needsSetup = !($config['database']['configured'] ?? false);
}
if ($needsSetup) {
    if (str_starts_with($requestPath, '/api/')) {
        \BNT\Core\ApiResponse::error('The game database has not been set up yet', 'NOT_INSTALLED', 503);
        exit;
    }
    if (is_file(__DIR__ . '/setup/index.php')) {
        header('Location: /setup/');
        exit;
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "BlackNova Traders is not installed yet.

Upload the public/setup/ folder again and open /setup/, or install from a terminal (docs/INSTALL.md).
";
    exit;
}

// Initialize models
extract(Services::create($config, $db));
$bountyModel = new Bounty($db);
$teamModel = new Team($db);
$messageModel = new Message($db);
$rankingModel = new Ranking($db);
$upgradeModel = new Upgrade($db);
$playerInfoModel = new PlayerInfo($db);
$ibankModel = new IBank($db);
$ibankModel->setProtection($protectionService);
$ibankModel->setTransferLimits(new TransferLimits($db, $config));
$teamModel->setProtection($protectionService);
$teamModel->setTreasury($teamTreasuryService);
$teamModel->setFactions($asymmetricFactions);
$teamModel->setBadges($badgeService);

// Admin -> Performance: add this request to its route's hourly total once it has finished (also after an exit or error).
register_shutdown_function(static function () use ($performanceMetrics, $requestStarted): void {
    $error = error_get_last();
    $status = in_array($error['type'] ?? 0, [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? 500 : (int)(http_response_code() ?: 200);
    $performanceMetrics->record($_SERVER['REQUEST_METHOD'] ?? 'GET', Router::$matched, $status, (microtime(true) - $requestStarted) * 1000, memory_get_peak_usage(true));
});

// The services the timed tasks use (page loads below, and /cron).
$scheduleServices = compact('eventService', 'npcTasks', 'contentTasks', 'milestoneService', 'lotteryService', 'ironmanService', 'salvageService', 'winConditions', 'performanceMetrics', 'backupService',
    'npcService', 'pressService', 'updateCheck');   // npcService, pressService: webcron's llm_worker task

// /cron (also /webcron.php): the Task Scheduler or cron runs the due tasks over HTTP with a secret key (CronController).
// Answered before the access checks: it is not a player's request, and maintenance mode pauses it there.
if (in_array(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', ['/cron', '/webcron.php'], true)) {
    (new \BNT\Controllers\CronController($db, $config, $maintenanceMode, $scheduleServices))->handle();
}

// Maintenance mode and bans: blocked requests stop here (admin pages always pass).
(new \BNT\Core\AccessGate($maintenanceMode, $banService, $session, $adminAuth, $ironmanService, $winConditions, $db))->check($_SERVER['REQUEST_URI'] ?? '/');

// Run the game's timed tasks that are due (the same list bin/scheduler.php runs from cron). Paused during maintenance;
// skipped when cron runs them (see GameSchedule::runOnPageLoad).
if (!$maintenanceMode->enabled() && \BNT\Core\GameSchedule::runOnPageLoad($db, $config)) {
    \BNT\Core\GameSchedule::build($db, $config, $scheduleServices)->run();
}
\BNT\Services\EventService::$banner = $eventService->active();
\BNT\Services\AnnouncementService::$banner = $announcementService->active();
\BNT\Services\WinConditions::$banner = $gameRules->summary();
\BNT\Services\RuleNotices::$current = $ruleNotices;
\BNT\Services\UniverseClock::$current = new \BNT\Services\UniverseClock($db);   // Universe Time in the page header and on the news (issue #226)
\BNT\Services\PageStyle::$deepSpace = !empty($config['ui']['deep_space']);
\BNT\Services\PageStyle::$maxWidth = (int)($config['ui']['max_width'] ?? 0);
\BNT\Services\PageStyle::$lottery = $session->isLoggedIn() && $lotteryService->active();   // the menu links to the lottery only while it is open (issue #137)

// Keep "Online" accurate: a logged-in player counts as active on every page load (written at most once a minute).
if ($session->isLoggedIn() && $session->getUserId()) {
    $shipModel->touchLastSeen((int)$session->getUserId());
    // The menu's Messages link stands out while there are unread messages.
    $navPlayer = (int)$session->getUserId();
    \BNT\Models\Message::$navUnreadCounter = fn(): int => $messageModel->getUnreadCount($navPlayer);
}

// Initialize controllers
$authController = new AuthController($shipModel, $session, $config);
$authController->setBans($banService);
$authController->setLoginThrottle($loginThrottle);
$authController->setFactions($asymmetricFactions);
$serverAdminController = new \BNT\Controllers\ServerAdminController($session, $adminAuth, $performanceMetrics, $backupService, $config);
$adminToolsController = new \BNT\Controllers\AdminToolsController($db, $session, $adminAuth, $banService, $announcementService, $maintenanceMode, $config);
$gameController = new GameController($shipModel, $universeModel, $planetModel, $combatModel, $session, $config, $movementService, $alignmentService, $tradeService, $protectionService, $rumourService, $deviceService);
$gameController->setIronman($ironmanService);
$gameController->setSalvage($salvageService);
$gameController->setDumpCargo($dumpCargoService);
$gameController->setTurnCap($turnCap);
$gameController->setAlertEmail($alertEmail);
$gameController->setHazards($hazardSummary, $exploredSectors);
$gameController->setBlind($blindNavigation);
$gameController->setUpgradeTarget($upgradeTarget);
$gameController->setContraband($contrabandService);
$gameController->setPlanetScans($planetScanService);
$gameController->setPlanetMarket($planetMarketService);
$gameController->setGameRules($gameRules);
$roundController = new \BNT\Controllers\RoundController($shipModel, $gameRules, $session, $config, $winConditions, $ruleNotices);
$gameController->setRealspace($realspaceService);
$portController = new PortController($shipModel, $universeModel, $skillModel, $session, $config, $tradeService, $alignmentService, $contrabandService, $rumourService, $deviceService);
$tradeRouteController = new TradeRouteController($shipModel, $tradeRouteService, $session, $config);
$tradeRouteController->setRanking($routeRanking);
$missionController = new MissionController($shipModel, $missionService, $session, $config);
$lotteryController = new \BNT\Controllers\LotteryController($shipModel, $lotteryService, $session, $config);
$selfDestructController = new \BNT\Controllers\SelfDestructController($shipModel, $selfDestructService, $session, $config);
$startOverController = new \BNT\Controllers\StartOverController($shipModel, $startOverService, $session, $config);
$contactRequestController = new \BNT\Controllers\ContactRequestController($shipModel, $contactRequestService, $session, $config);
$contactAdminController = new \BNT\Controllers\ContactAdminController($contactRequestService, $session, $adminAuth, $config);
$missionAdminController = new \BNT\Controllers\MissionAdminController($missionService, $db, $session, $adminAuth, $config);
$gameList = new \BNT\Services\GameList($db, $config);   // Admin -> Game list (issue #164)
$gameListAdminController = new \BNT\Controllers\GameListAdminController($gameList, new \BNT\Services\GameListing($db, $config, $gameList),
    new \BNT\Services\GameListRegistrar($gameList), $session, $adminAuth, $config);
try {
    \BNT\Services\GameList::$footerLink = $gameList->footerLink();   // the page footer's "Find other games" link while the game is listed
} catch (\Throwable) {
}
$combatReplayController = new \BNT\Controllers\CombatReplayController($combatReplay, $session, $adminAuth, $config);
$deviceController = new DeviceController($shipModel, $universeModel, $deviceService, $session, $config);
$apiTokenController = new ApiTokenController($shipModel, $apiAuth, $session, $config);
$passwordChangeController = new \BNT\Controllers\PasswordChangeController($shipModel, $forcedPasswordReset, new RateLimiter($db), $session, $config);
$combatController = new CombatController($shipModel, $universeModel, $planetModel, $combatModel, $attackLogModel, $skillModel, $session, $config, $combatService, $alignmentService);
$planetController = new PlanetController($shipModel, $universeModel, $planetModel, $session, $config, $protectionService);
$planetController->setPlanetTransfers($planetTransferService);
$teamController = new TeamController($shipModel, $teamModel, $session, $config, $teamTreasuryService);
$messageController = new MessageController($shipModel, $messageModel, $session, $messagingService, $config, $contactService);
$contactController = new ContactController($shipModel, $contactService, $session, $config);
$rankingController = new RankingController($rankingModel, $shipModel, $session, $config, $alignmentService);
$rankingController->setDamageRanking($damageRanking);
$helpController = new \BNT\Controllers\HelpController($session, $shipModel, $config);
$upgradeController = new UpgradeController($shipModel, $upgradeModel, $skillModel, $session, $config, $tradeService);
$upgradeController->setUpgradeTarget($upgradeTarget);
$upgradeController->setRepairs($repairService);
$gameController->setComponentDamage($componentDamage);
$playerInfoController = new PlayerInfoController($shipModel, $playerInfoModel, $session, $config, $alignmentService, $bountyService, $milestoneService, $searchService, $contactService);
$playerInfoController->setDamageRanking($damageRanking);
$playerInfoController->setBadges($badgeService);
$ibankController = new IBankController($shipModel, $ibankModel, $session, $config);
$ibankController->setPlanetCredits($planetCreditTransfer);
$attackLogController = new AttackLogController($shipModel, $attackLogModel, $session, $config);
$newsController = new NewsController(new News($db), $shipModel, $session);
$newsController->setGameRules($gameRules);
$authController->setNews(new News($db));
$skillController = new SkillController($shipModel, $skillModel, $session, $config);
$adminController = new AdminController($shipModel, $universeModel, $planetModel, $teamModel, $session, $adminAuth, $config, $planetIndependence);
$adminController->setLoginThrottle($loginThrottle);
$adminController->setUniverseGenerator($universeGenerator);
$artAdminController = new ArtAdminController($session, $adminAuth, $config);

// Initialize API components
$apiMiddleware = new ApiMiddleware($apiAuth, !empty($config['api']['rate_limit_enabled']) ? new RateLimiter($db) : null, $config);
$apiMiddleware->setBans($banService);

// Initialize API controllers
$apiAuthController = new ApiAuthController($shipModel, $apiAuth, $session, $config);
$apiAuthController->setBans($banService);
$apiAuthController->setLoginThrottle($loginThrottle);
$apiAuthController->setMiddleware($apiMiddleware);
$apiAuthController->setFactions($asymmetricFactions);
$apiAuthController->setStartOver($startOverService);
$apiGameController = new ApiGameController($shipModel, $universeModel, $planetModel, $combatModel, $apiAuth, $apiMiddleware, $config,
    $movementService, $alignmentService, $tradeService, $deviceService);
$apiGameController->setSalvage($salvageService);
$apiGameController->setDumpCargo($dumpCargoService);
$apiGameController->setTurnCap($turnCap);
$apiGameController->setAlertEmail($alertEmail);
$apiGameController->setHazards($hazardSummary, $exploredSectors);
$apiGameController->setUpgradeTarget($upgradeTarget);
$apiGameController->setContraband($contrabandService);
$apiActionController = new ApiActionController($db, $shipModel, $tradeService, $combatService, $planetTransferService,
    $messagingService, $alignmentService, $bountyService, $apiMiddleware, $config);
$apiActionController->setStellarGate($stellarGate);
$apiActionController->setRepairs($repairService);
$apiGameController->setComponentDamage($componentDamage);
$apiActionController->setQuickTrade($quickTradeService);
$portController->setQuickTrade($quickTradeService);
$planetController->setTriage($planetTriageService);
$planetController->setPlanetMarket($planetMarketService);
$planetController->setCounters($playerCounters);
$combatController->setPlanetScans($planetScanService);
$apiGameController->setPlanetScans($planetScanService);
$apiGameController->setPlanetMarket($planetMarketService);
$apiGameController->setDamageRanking($damageRanking);
$apiActionController->setPlanetMarket($planetMarketService);
$apiActionController->setPlanetTriage($planetTriageService);
$apiActionController->setPlanetCredits($planetCreditTransfer);
$planetController->setStellarGate($stellarGate);
$apiAgentController = new ApiAgentController($shipModel, $observationBuilder, $movementService, $agentService, $apiMiddleware, $config,
    $db, $newsService, $rumourService);
$apiContentController = new ApiContentController($db, $shipModel, $protectionService, $rumourService, $apiMiddleware, $config);
$contentAdminController = new ContentAdminController($db, $newsService, $rumourService, $protectionService, $session, $adminAuth, $config);
$passwordResetController = new PasswordResetController($passwordResetService, $session, $adminAuth);
$apiPasswordController = new ApiPasswordController($passwordResetService);
$apiTradeRouteController = new ApiTradeRouteController($shipModel, $tradeRouteService, $apiMiddleware);
$apiTradeRouteController->setRanking($routeRanking);
$apiMissionController = new ApiMissionController($missionService, $playerCounters, $apiMiddleware);
$apiLotteryController = new \BNT\Controllers\ApiLotteryController($lotteryService, $apiMiddleware);
$apiSelfDestructController = new \BNT\Controllers\ApiSelfDestructController($selfDestructService, $apiMiddleware);
$apiRankingController = new \BNT\Controllers\ApiRankingController($rankingModel, $playerInfoModel, $damageRanking, $config, $apiMiddleware);
$apiRankingController->setBadges($badgeService);
$apiDeviceController = new ApiDeviceController($shipModel, $deviceService, $apiMiddleware);
$eventController = new EventController($shipModel, $eventService, $session, $adminAuth, $config);
$apiEventController = new ApiEventController($eventService, $apiMiddleware);
$navigationController = new NavigationController($shipModel, $session, $navigationService);
$apiNavigationController = new ApiNavigationController($navigationService, $apiMiddleware);
$apiTeamController = new ApiTeamController($teamModel, $teamTreasuryService, $apiMiddleware);
$apiContactController = new ApiContactController($shipModel, $contactService, $apiMiddleware);
$contentWebController = new ContentWebController($shipModel, $protectionService, $rumourService, $session);
$alignmentController = new AlignmentController($shipModel, $alignmentService, $bountyService, $session, $config);
$npcAdminController = new NpcAdminController($db, $npcService, $npcSettings, $npcControl, $npcMonitor, $npcEvents,
    $alignmentService, $session, $adminAuth, $config);

// Define routes
$router->get('/', fn() => $authController->showLogin());
$router->post('/login', fn() => $authController->login());
$router->post('/register', fn() => $authController->register());
$router->get('/forgot-password', fn() => $passwordResetController->showForgot());
$router->post('/forgot-password', fn() => $passwordResetController->sendForgot());
$router->get('/reset-password', fn() => $passwordResetController->showReset());
$router->post('/reset-password', fn() => $passwordResetController->doReset());
$router->post('/admin/players/:id/reset-link', fn($id) => $passwordResetController->adminIssue((int)$id));
$router->get('/logout', fn() => $authController->logout());

$router->get('/news', fn() => $newsController->index());

$router->get('/main', fn() => $gameController->main());
$router->get('/fallen', fn() => $gameController->fallen());
$router->post('/fallen/restart', fn() => $gameController->restartAfterFall());
$router->get('/start-over', fn() => $startOverController->index());   // a destroyed ship that cannot be rebuilt (issue #328)
$router->post('/start-over', fn() => $startOverController->start());
$router->post('/move/:sector', fn($sector) => $gameController->move((int)$sector));
$router->get('/galaxy', fn() => $gameController->galaxy());
$router->get('/scan', fn() => $gameController->scan());
$router->get('/known-ports', fn() => $gameController->knownPorts());
$router->get('/scan/long-range', fn() => $navigationController->longRange());
$router->post('/scan/long-range', fn() => $navigationController->runLongRange());
$router->get('/navigation', fn() => $navigationController->index());
$router->post('/navigation/go', fn() => $navigationController->go());
$router->post('/navigation/realspace', fn() => $navigationController->realspace());
$router->get('/status', fn() => $gameController->status());
$router->get('/planet/:id', fn($id) => $gameController->planet((int)$id));
$router->post('/planet/:id/scan', fn($id) => $gameController->scanPlanet((int)$id));
$router->post('/planet/:id/buy', fn($id) => $gameController->buyFromPlanet((int)$id));
$router->post('/land/:id', fn($id) => $gameController->landOnPlanet((int)$id));
$router->post('/salvage/:id/claim', fn($id) => $gameController->claimSalvage((int)$id));
$router->post('/dump', fn() => $gameController->dumpCargo());
$router->post('/customs/:choice', fn($choice) => $gameController->customs((string)$choice));
$router->post('/leave', fn() => $gameController->leavePlanet());

$router->get('/port', fn() => $portController->show());
$router->post('/port/trade', fn() => $portController->trade());
$router->post('/port/refill', fn() => $portController->refill());
$router->post('/port/refill-keep', fn() => $portController->refillKeep());
$router->post('/port/colonists', fn() => $portController->colonists());
$router->post('/port/purchase', fn() => $portController->purchase());
$router->post('/port/purchase-device', fn() => $portController->purchaseDevice());
$router->post('/port/fine', fn() => $portController->payFine());
$router->post('/port/exit', fn() => $portController->exitPort());

$router->get('/traderoutes', fn() => $tradeRouteController->index());
$router->post('/traderoutes', fn() => $tradeRouteController->create());
$router->post('/traderoutes/:id/run', fn($id) => $tradeRouteController->run((int)$id));
$router->post('/traderoutes/:id/delete', fn($id) => $tradeRouteController->delete((int)$id));

$router->get('/devices', fn() => $deviceController->index());
$router->get('/events', fn() => $eventController->index());
$router->get('/round', fn() => $roundController->index());
$router->get('/hall-of-fame', fn() => $roundController->hallOfFame());
$router->post('/devices/beacon', fn() => $deviceController->beacon());
$router->post('/devices/warp-edit', fn() => $deviceController->warpEdit());
$router->post('/devices/genesis', fn() => $deviceController->genesis());
$router->post('/devices/survey', fn() => $deviceController->survey());

$router->post('/protection/opt-out', fn() => $contentWebController->optOut());
$router->post('/settings/interviews', fn() => $contentWebController->interviews());
$router->get('/settings/self-destruct', fn() => $selfDestructController->index());
$router->post('/settings/self-destruct', fn() => $selfDestructController->scuttle());
$router->post('/settings/turn-reminder', fn() => $contentWebController->turnReminder($turnCap));
$router->post('/settings/hazard-summary', fn() => $contentWebController->hazardSummary($hazardSummary));
$router->post('/settings/alert-email', fn() => $contentWebController->alertEmail($alertEmail));
$router->get('/settings/api-tokens', fn() => $apiTokenController->index());
$router->post('/settings/api-tokens', fn() => $apiTokenController->create());
$router->post('/settings/api-tokens/revoke-all', fn() => $apiTokenController->revokeAll());
$router->post('/settings/api-tokens/:id/revoke', fn($id) => $apiTokenController->revoke((int)$id));
$router->get('/settings/password', fn() => $passwordChangeController->index());
$router->post('/settings/password', fn() => $passwordChangeController->update());
$router->post('/rumours/buy', fn() => $contentWebController->rumourBuy());

$router->get('/alignment', fn() => $alignmentController->show());
$router->post('/alignment/bounty', fn() => $alignmentController->placeBounty());
$router->get('/bounties', fn() => $alignmentController->board());
$router->post('/bounties', fn() => $alignmentController->placeBounty());

$router->get('/combat', fn() => $combatController->show());
$router->post('/combat/attack/ship/:id', fn($id) => $combatController->attackShip((int)$id));
$router->post('/combat/attack/planet/:id', fn($id) => $combatController->attackPlanet((int)$id));
$router->post('/combat/bomb/planet/:id', fn($id) => $combatController->bombPlanet((int)$id));
$router->post('/combat/deploy', fn() => $combatController->deployDefense());

$router->get('/defenses', fn() => $combatController->viewDefenses());
$router->post('/defenses/retrieve', fn() => $combatController->retrieveDefense());

$router->get('/planets', fn() => $planetController->listPlanets());
$router->get('/planet/manage/:id', fn($id) => $planetController->manage((int)$id));
$router->post('/planet/colonize/:id', fn($id) => $planetController->colonize((int)$id));
$router->post('/planet/transfer/:id', fn($id) => $planetController->transfer((int)$id));
$router->post('/planet/production/:id', fn($id) => $planetController->updateProduction((int)$id));
$router->post('/planet/base/:id', fn($id) => $planetController->buildBase((int)$id));
$router->post('/planet/gate/:id', fn($id) => $planetController->buildGate((int)$id));
$router->post('/planet/share/:id', fn($id) => $planetController->share((int)$id));
$router->post('/planet/market/:id', fn($id) => $planetController->saveMarket((int)$id));

$router->get('/teams', fn() => $teamController->index());
$router->get('/teams/create', fn() => $teamController->create());
$router->post('/teams/store', fn() => $teamController->store());
$router->get('/teams/:id', fn($id) => $teamController->show((int)$id));
$router->post('/teams/leave', fn() => $teamController->leave());
$router->post('/teams/treasury/deposit', fn() => $teamController->treasuryDeposit());
$router->post('/teams/treasury/withdraw', fn() => $teamController->treasuryWithdraw());
$router->post('/teams/treasury/limit', fn() => $teamController->treasuryLimit());
$router->post('/teams/members/:id/kick', fn($id) => $teamController->kick((int)$id));
$router->post('/teams/:id/invite', fn($id) => $teamController->invite());
$router->post('/teams/invitations/:id/accept', fn($id) => $teamController->acceptInvitation((int)$id));
$router->post('/teams/invitations/:id/decline', fn($id) => $teamController->declineInvitation((int)$id));
$router->post('/teams/:id/messages', fn($id) => $teamController->postMessage((int)$id));
$router->post('/teams/:id/update', fn($id) => $teamController->update((int)$id));
$router->post('/teams/:id/disband', fn($id) => $teamController->disband((int)$id));

$router->get('/messages', fn() => $messageController->inbox());
$router->get('/messages/sent', fn() => $messageController->sent());
$router->get('/messages/compose', fn() => $messageController->compose());
$router->post('/messages/send', fn() => $messageController->send());
$router->get('/messages/view/:id', fn($id) => $messageController->view((int)$id));
$router->post('/messages/:id/delete', fn($id) => $messageController->delete((int)$id));
$router->post('/messages/delete-selected', fn() => $messageController->deleteSelected());
$router->post('/messages/mark-all-read', fn() => $messageController->markAllRead());
$router->get('/contacts', fn() => $contactController->index());
$router->post('/contacts/add', fn() => $contactController->add());
$router->post('/contacts/remove', fn() => $contactController->remove());
$router->post('/contacts/block', fn() => $contactController->block());
$router->post('/contacts/unblock', fn() => $contactController->unblock());

$router->get('/ranking', fn() => $rankingController->index());
$router->get('/help', fn() => $helpController->index());
$router->get('/help/:name', fn($name) => $helpController->show((string)$name));
$router->get('/ranking/teams', fn() => $rankingController->teams());
$router->get('/ranking/factions', fn() => $rankingController->factions());

$router->get('/upgrades', fn() => $upgradeController->index());
$router->post('/upgrades/upgrade', fn() => $upgradeController->upgrade());
$router->post('/upgrades/downgrade', fn() => $upgradeController->downgrade());
$router->post('/upgrades/refit', fn() => $upgradeController->refit());
$router->post('/upgrades/repair-armour', fn() => $upgradeController->repairArmour());
$router->post('/upgrades/repair', fn() => $upgradeController->repairComponent());
$router->post('/upgrades/target', fn() => $upgradeController->target());

$router->get('/player/search', fn() => $playerInfoController->search());
$router->get('/player/:id', fn($id) => $playerInfoController->show((int)$id));

$router->get('/ibank', fn() => $ibankController->index());
$router->post('/ibank/deposit', fn() => $ibankController->deposit());
$router->post('/ibank/withdraw', fn() => $ibankController->withdraw());
$router->post('/ibank/transfer', fn() => $ibankController->transfer());
$router->post('/ibank/loan', fn() => $ibankController->loan());
$router->post('/ibank/repay', fn() => $ibankController->repay());
$router->post('/ibank/planet-move', fn() => $ibankController->planetMove());
$router->post('/ibank/planet-sweep', fn() => $ibankController->planetSweep());

$router->get('/logs', fn() => $attackLogController->index());
$router->get('/logs/made', fn() => $attackLogController->attacksMade());
$router->get('/logs/received', fn() => $attackLogController->attacksReceived());

$router->get('/skills', fn() => $skillController->index());
$router->get('/missions', fn() => $missionController->index());
$router->post('/missions/claim', fn() => $missionController->claim());
$router->get('/lottery', fn() => $lotteryController->index());
$router->post('/lottery/buy', fn() => $lotteryController->buy());
$router->get('/contact-admin', fn() => $contactRequestController->index());
$router->post('/contact-admin', fn() => $contactRequestController->send());
$router->post('/skills/allocate', fn() => $skillController->allocate());

$router->get('/admin/login', fn() => $adminController->showLogin());
$router->post('/admin/login', fn() => $adminController->login());
$router->get('/admin/logout', fn() => $adminController->logout());
$router->get('/admin', fn() => $adminController->dashboard());
$router->post('/admin/update-check', fn() => $adminController->checkForUpdate());
$router->get('/admin/players', fn() => $adminController->players());
$router->get('/admin/players/:id/edit', fn($id) => $adminController->editPlayer((int)$id));
$router->post('/admin/players/:id/update', fn($id) => $adminController->updatePlayer((int)$id));
$router->post('/admin/players/:id/ship', fn($id) => $adminController->updateShip((int)$id));
$router->post('/admin/players/:id/damage', fn($id) => $adminController->clearDamage((int)$id));
$router->post('/admin/players/:id/delete', fn($id) => $adminController->deletePlayer((int)$id));
$router->get('/admin/planets', fn() => $adminController->planets());
$router->get('/admin/planets/:id/edit', fn($id) => $adminController->editPlanet((int)$id));
$router->post('/admin/planets/:id/update', fn($id) => $adminController->updatePlanet((int)$id));
$router->get('/admin/teams', fn() => $adminController->teams());
$router->post('/admin/teams/:id/delete', fn($id) => $adminController->deleteTeam((int)$id));
$router->get('/admin/universe', fn() => $adminController->universe());
$router->get('/admin/universe/sector/:id', fn($id) => $adminController->viewSector((int)$id));
$router->post('/admin/universe/sector/:id/update', fn($id) => $adminController->updateSector((int)$id));
$router->post('/admin/universe/sector/:id/link/create', fn($id) => $adminController->createLink((int)$id));
$router->post('/admin/universe/sector/:id/link/delete', fn($id) => $adminController->deleteLink((int)$id));
$router->post('/admin/universe/sector/:id/planet/create', fn($id) => $adminController->createPlanet((int)$id));
$router->post('/admin/universe/sector/:sid/planet/:pid/delete', fn($sid, $pid) => $adminController->deletePlanet((int)$sid, (int)$pid));
$router->post('/admin/universe/regenerate', fn() => $adminController->regenerateUniverse());
$router->post('/admin/universe/end-round', fn() => $adminController->endRound());
$router->post('/admin/universe/create', fn() => $adminController->createUniverse());
$router->get('/admin/players/:id/alignment', fn($id) => $npcAdminController->alignmentPage((int)$id));
$router->post('/admin/players/:id/alignment', fn($id) => $npcAdminController->adjustAlignment((int)$id));
$router->post('/admin/players/:id/clear-wanted', fn($id) => $npcAdminController->clearWanted((int)$id));
$router->get('/admin/news', fn() => $contentAdminController->newsQueue());
$router->post('/admin/news/:id/:action', fn($id, $action) => $contentAdminController->newsAction((int)$id, $action));
$router->get('/admin/rumours', fn() => $contentAdminController->rumours());
$router->post('/admin/rumours/lines/bulk', fn() => $contentAdminController->bulkLineAction());
$router->post('/admin/rumours/lines/:id/:action', fn($id, $action) => $contentAdminController->lineAction((int)$id, $action));
$router->post('/admin/content/toggle', fn() => $contentAdminController->toggle());
$router->get('/admin/protection', fn() => $contentAdminController->protection());
$router->get('/admin/events', fn() => $eventController->admin());
$router->post('/admin/events/:action', fn($action) => $eventController->adminAction($action));
$router->post('/admin/protection/:id/:action', fn($id, $action) => $contentAdminController->protectionAction((int)$id, $action));
$router->get('/admin/replays', fn() => $combatReplayController->index());
$router->get('/admin/replays/:id', fn($id) => $combatReplayController->show((int)$id));
$router->get('/admin/missions', fn() => $missionAdminController->index());
$router->post('/admin/missions/settings', fn() => $missionAdminController->saveSettings());
$router->post('/admin/missions/:key', fn($key) => $missionAdminController->save((string)$key));
$router->post('/admin/missions/:key/reset', fn($key) => $missionAdminController->reset((string)$key));
$router->get('/admin/game-list', fn() => $gameListAdminController->index());
$router->post('/admin/game-list', fn() => $gameListAdminController->save());
$router->post('/admin/game-list/register', fn() => $gameListAdminController->registerAgain());
$router->get('/admin/contact', fn() => $contactAdminController->index());
$router->get('/admin/contact/:id', fn($id) => $contactAdminController->show((int)$id));
$router->post('/admin/contact/:id/reply', fn($id) => $contactAdminController->reply((int)$id));
$router->post('/admin/contact/:id/:action', fn($id, $action) => $contactAdminController->status((int)$id, (string)$action));
$router->get('/admin/npcs', fn() => $npcAdminController->index());
$router->get('/admin/npcs/global', fn() => $npcAdminController->global());
$router->post('/admin/npcs/global', fn() => $npcAdminController->updateGlobal());
$router->post('/admin/npcs/spawn', fn() => $npcAdminController->spawn());
$router->get('/admin/npcs/:id', fn($id) => $npcAdminController->show((int)$id));
$router->post('/admin/npcs/:id/update', fn($id) => $npcAdminController->update((int)$id));
$router->post('/admin/npcs/:id/wake', fn($id) => $npcAdminController->wake((int)$id));
$router->get('/admin/npcs/:id/wakes/:wake', fn($id, $wake) => $npcAdminController->replay((int)$id, $wake));
$router->get('/admin/bans', fn() => $adminToolsController->bans());
$router->post('/admin/bans', fn() => $adminToolsController->createBan());
$router->post('/admin/bans/:id/lift', fn($id) => $adminToolsController->liftBan((int)$id));
$router->get('/admin/announcements', fn() => $adminToolsController->announcements());
$router->post('/admin/announcements', fn() => $adminToolsController->createAnnouncement());
$router->post('/admin/announcements/:id/end', fn($id) => $adminToolsController->endAnnouncement((int)$id));
$router->get('/admin/maintenance', fn() => $adminToolsController->maintenance());
$router->post('/admin/maintenance', fn() => $adminToolsController->setMaintenance());
$router->get('/admin/settings', fn() => $adminToolsController->settings());
$router->post('/admin/settings', fn() => $adminToolsController->saveSettings());
$router->post('/admin/settings/reset', fn() => $adminToolsController->resetSetting());
$router->post('/admin/settings/password', fn() => $adminToolsController->changePassword());
$router->get('/admin/logs', fn() => $adminController->logs());
$router->get('/admin/statistics', fn() => $adminController->statistics());
$router->get('/admin/database', fn() => $databaseAdminController->index());
$router->post('/admin/database/migrate', fn() => $databaseAdminController->migrate());
$router->post('/admin/database/terminate', fn() => $databaseAdminController->terminate());
$router->get('/admin/performance', fn() => $serverAdminController->performance());
$router->get('/admin/backups', fn() => $serverAdminController->backups());
$router->post('/admin/backups', fn() => $serverAdminController->create());
$router->post('/admin/backups/upload', fn() => $serverAdminController->upload());
$router->get('/admin/backups/:name/download', fn($name) => $serverAdminController->download(rawurldecode($name)));
$router->post('/admin/backups/:name/restore', fn($name) => $serverAdminController->restore(rawurldecode($name)));
$router->post('/admin/backups/:name/delete', fn($name) => $serverAdminController->delete(rawurldecode($name)));
$router->get('/admin/images', fn() => $artAdminController->index());
$router->post('/admin/images/:slot/upload', fn($slot) => $artAdminController->upload((string)$slot));
$router->post('/admin/images/:slot/restore', fn($slot) => $artAdminController->restore((string)$slot));

// Add CORS middleware for API routes
$router->addMiddleware(function() use ($apiMiddleware) {
    if (strpos($_SERVER['REQUEST_URI'] ?? '', '/api/') === 0) {
        $apiMiddleware->handleCors();
    }
});

// API Routes - Authentication
$router->post('/api/v1/auth/login', fn() => $apiAuthController->login());
$router->post('/api/v1/auth/register', fn() => $apiAuthController->register());
$router->post('/api/v1/auth/start-over', fn() => $apiAuthController->startOver());   // a destroyed ship that cannot be rebuilt (issue #328)
$router->post('/api/v1/auth/forgot-password', fn() => $apiPasswordController->forgot());
$router->post('/api/v1/auth/reset-password', fn() => $apiPasswordController->reset());
$router->post('/api/v1/auth/logout', fn() => $apiAuthController->logout());
$router->get('/api/v1/auth/me', fn() => $apiAuthController->me());
$router->get('/api/v1/announcements', fn() => \BNT\Core\ApiResponse::success(['announcements' => $announcementService->active(10)]));

// API Routes - Game
$router->get('/api/v1/game/main', fn() => $apiGameController->main());
$router->post('/api/v1/game/move/:sector', fn($sector) => $apiGameController->move((int)$sector));
$router->get('/api/v1/game/scan', fn() => $apiGameController->scan());
$router->get('/api/v1/game/known-ports', fn() => $apiGameController->knownPorts());
$router->get('/api/v1/game/status', fn() => $apiGameController->status());
$router->get('/api/v1/game/round', fn() => $roundController->api());
$router->get('/api/v1/game/hall-of-fame', fn() => $roundController->hallOfFameApi());
$router->get('/api/v1/game/rankings', fn() => $apiRankingController->rankings());
$router->get('/api/v1/game/player/:id', fn($id) => $apiRankingController->player((int)$id));
$router->get('/api/v1/game/planet/:id', fn($id) => $apiGameController->planet((int)$id));
$router->post('/api/v1/game/land/:id', fn($id) => $apiGameController->landOnPlanet((int)$id));
$router->post('/api/v1/game/planet/:id/scan', fn($id) => $apiGameController->scanPlanet((int)$id));
$router->post('/api/v1/game/leave', fn() => $apiGameController->leavePlanet());
$router->post('/api/v1/salvage/:id/claim', fn($id) => $apiGameController->claimSalvage((int)$id));
$router->post('/api/v1/game/dump', fn() => $apiGameController->dumpCargo());
$router->post('/api/v1/customs/:choice', fn($choice) => $apiGameController->customs((string)$choice));
if (!empty($config['api']['extended_enabled'])) {
    $router->post('/api/v1/game/port/trade', fn() => $apiActionController->trade());
    $router->get('/api/v1/game/port/refill', fn() => $apiActionController->refillPlan());
    $router->post('/api/v1/game/port/refill', fn() => $apiActionController->refill());
    $router->get('/api/v1/game/missions', fn() => $apiMissionController->index());
    $router->post('/api/v1/game/missions/:key/claim', fn($key) => $apiMissionController->claim((string)$key));
    $router->get('/api/v1/game/lottery', fn() => $apiLotteryController->index());
    $router->post('/api/v1/game/lottery/buy', fn() => $apiLotteryController->buy());
    $router->get('/api/v1/game/self-destruct', fn() => $apiSelfDestructController->show());
    $router->post('/api/v1/game/self-destruct', fn() => $apiSelfDestructController->scuttle());
    $router->get('/api/v1/game/traderoutes', fn() => $apiTradeRouteController->index());
    $router->get('/api/v1/game/traderoutes/ranking', fn() => $apiTradeRouteController->ranking());
    $router->post('/api/v1/game/traderoutes', fn() => $apiTradeRouteController->create());
    $router->post('/api/v1/game/traderoutes/:id/run', fn($id) => $apiTradeRouteController->run((int)$id));
    $router->post('/api/v1/game/traderoutes/:id/delete', fn($id) => $apiTradeRouteController->delete((int)$id));
    $router->get('/api/v1/game/devices', fn() => $apiDeviceController->index());
    $router->get('/api/v1/game/events', fn() => $apiEventController->index());
    $router->get('/api/v1/game/team', fn() => $apiTeamController->show());
    $router->get('/api/v1/game/navigation/plot/:sector', fn($sector) => $apiNavigationController->plot((int)$sector));
    $router->post('/api/v1/game/navigation/go/:sector', fn($sector) => $apiNavigationController->go((int)$sector));
    $router->get('/api/v1/game/navigation/realspace/:sector', fn($sector) => $apiNavigationController->realspaceQuote((int)$sector));
    $router->post('/api/v1/game/navigation/realspace/:sector', fn($sector) => $apiNavigationController->realspace((int)$sector));
    $router->post('/api/v1/game/scan/long-range', fn() => $apiNavigationController->longRange());
    $router->post('/api/v1/game/team/treasury/deposit', fn() => $apiTeamController->deposit());
    $router->post('/api/v1/game/team/treasury/withdraw', fn() => $apiTeamController->withdraw());
    $router->post('/api/v1/game/team/treasury/limit', fn() => $apiTeamController->limit());
    $router->post('/api/v1/game/devices/buy', fn() => $apiDeviceController->buy());
    $router->post('/api/v1/game/devices/beacon', fn() => $apiDeviceController->beacon());
    $router->post('/api/v1/game/devices/warp-edit', fn() => $apiDeviceController->warpEdit());
    $router->post('/api/v1/game/devices/genesis', fn() => $apiDeviceController->genesis());
    $router->post('/api/v1/game/devices/survey', fn() => $apiDeviceController->survey());
    $router->post('/api/v1/game/attack/ship/:id', fn($id) => $apiActionController->attackShip((int)$id));
    $router->post('/api/v1/game/attack/planet/:id', fn($id) => $apiActionController->attackPlanet((int)$id));
    $router->post('/api/v1/game/bomb/planet/:id', fn($id) => $apiActionController->bombPlanet((int)$id));
    $router->post('/api/v1/game/defences', fn() => $apiActionController->defences());
    $router->get('/api/v1/game/planets', fn() => $apiActionController->planets());
    $router->get('/api/v1/game/planets/credits', fn() => $apiActionController->planetCredits());
    $router->post('/api/v1/game/planets/credits/move', fn() => $apiActionController->planetCreditsMove());
    $router->post('/api/v1/game/planets/credits/sweep', fn() => $apiActionController->planetCreditsSweep());
    $router->post('/api/v1/game/planet/:id/transfer', fn($id) => $apiActionController->planetTransfer((int)$id));
    $router->post('/api/v1/game/planet/:id/share', fn($id) => $apiActionController->planetShare((int)$id));
    $router->post('/api/v1/game/planet/:id/buy', fn($id) => $apiActionController->planetBuy((int)$id));
    $router->post('/api/v1/game/planet/:id/market', fn($id) => $apiActionController->planetMarketSave((int)$id));
    $router->post('/api/v1/game/planet/:id/gate', fn($id) => $apiActionController->planetGate((int)$id));
    $router->post('/api/v1/game/upgrade/:component', fn($component) => $apiActionController->upgrade($component));
    $router->get('/api/v1/game/upgrade-target', fn() => $apiGameController->upgradeTarget());
    $router->post('/api/v1/game/upgrade-target', fn() => $apiGameController->setUpgradeTargetFromApi());
    $router->get('/api/v1/game/refit', fn() => $apiActionController->refitOptions());
    $router->post('/api/v1/game/refit', fn() => $apiActionController->refit());
    $router->get('/api/v1/game/repair', fn() => $apiActionController->repairOptions());
    $router->post('/api/v1/game/repair/armour', fn() => $apiActionController->repairArmour());
    $router->post('/api/v1/game/repair/component', fn() => $apiActionController->repairComponent());
    $router->get('/api/v1/game/messages', fn() => $apiActionController->messagesIndex());
    $router->post('/api/v1/game/messages', fn() => $apiActionController->messagesSend());
    $router->post('/api/v1/game/messages/delete', fn() => $apiActionController->messagesDelete());
    $router->get('/api/v1/game/contacts', fn() => $apiContactController->contacts());
    $router->post('/api/v1/game/contacts', fn() => $apiContactController->addContact());
    $router->post('/api/v1/game/contacts/remove', fn() => $apiContactController->removeContact());
    $router->get('/api/v1/game/blocks', fn() => $apiContactController->blocks());
    $router->post('/api/v1/game/blocks', fn() => $apiContactController->block());
    $router->post('/api/v1/game/blocks/remove', fn() => $apiContactController->unblock());
    $router->get('/api/v1/game/alignment', fn() => $apiActionController->alignment());
    $router->post('/api/v1/game/bounty', fn() => $apiActionController->placeBounty());
    $router->get('/api/v1/game/bounties', fn() => $apiActionController->bounties());
    $router->post('/api/v1/game/fine', fn() => $apiActionController->payFine());
    $router->get('/api/v1/game/protection', fn() => $apiContentController->protection());
    $router->post('/api/v1/game/protection/opt-out', fn() => $apiContentController->optOut());
    $router->get('/api/v1/game/news', fn() => $apiContentController->news());
    $router->get('/api/v1/game/rumours', fn() => $apiContentController->rumourOffers());
    $router->post('/api/v1/game/rumours/buy', fn() => $apiContentController->rumourBuy());
    $router->get('/api/v1/game/rumours/log', fn() => $apiContentController->rumourLog());
    $router->post('/api/v1/game/settings/interviews', fn() => $apiContentController->interviews());
    $router->post('/api/v1/game/settings/turn-reminder', fn() => $apiGameController->turnReminder());
    $router->post('/api/v1/game/settings/hazard-summary', fn() => $apiGameController->hazardSummary());
    $router->post('/api/v1/game/settings/alert-email', fn() => $apiGameController->alertEmail());

    // API Routes - NPC agent (NPC accounts only)
    $router->get('/api/v1/agent/observation', fn() => $apiAgentController->observation());
    $router->post('/api/v1/agent/go_to/:sector', fn($sector) => $apiAgentController->goTo((int)$sector));
    $router->get('/api/v1/agent/trades', fn() => $apiAgentController->trades());
    $router->post('/api/v1/agent/notebook', fn() => $apiAgentController->notebook());
    $router->get('/api/v1/agent/news/candidates', fn() => $apiAgentController->newsCandidates());
    $router->post('/api/v1/agent/news/stories', fn() => $apiAgentController->newsStory());
    $router->get('/api/v1/agent/rumours/pool-status', fn() => $apiAgentController->rumourPoolStatus());
    $router->post('/api/v1/agent/rumours/lines', fn() => $apiAgentController->rumourLines());
}

// Dispatch request
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';

try {
    $router->dispatch($method, $uri);
} catch (Exception $e) {
    http_response_code(500);
    echo '<h1>Error</h1><p>An error occurred: ' . htmlspecialchars($e->getMessage()) . '</p>';
    if (ini_get('display_errors')) {
        echo '<pre>' . htmlspecialchars($e->getTraceAsString()) . '</pre>';
    }
}
