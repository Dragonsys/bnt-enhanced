<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Core\Database;
use BNT\Models\Message;
use BNT\Models\Ship;
use BNT\Services\AlignmentService;
use BNT\Services\BountyService;
use BNT\Services\CombatService;
use BNT\Services\MessagingService;
use BNT\Services\PlanetMarketService;
use BNT\Services\PlanetTransferService;
use BNT\Services\TradeService;

/**
 * Trading, combat, defences, planets, upgrades, messaging and alignment over REST.
 * Human API clients and NPCs use exactly the same endpoints and rule checks.
 */
class ApiActionController extends ApiBaseController
{
    public function __construct(
        private Database $db,
        private Ship $shipModel,
        private TradeService $trade,
        private CombatService $combat,
        private PlanetTransferService $planets,
        private MessagingService $messages,
        private AlignmentService $alignment,
        private BountyService $bounties,
        ApiMiddleware $middleware,
        private array $config
    ) {
        $this->middleware = $middleware;
    }

    private ?\BNT\Services\StellarGate $gate = null;

    public function setStellarGate(\BNT\Services\StellarGate $gate): void
    {
        $this->gate = $gate;
    }

    private ?\BNT\Services\PlanetTriageService $planetTriage = null;

    public function setPlanetTriage(\BNT\Services\PlanetTriageService $triage): void
    {
        $this->planetTriage = $triage;
    }

    /** GET /game/planets?filter=idle&sort=storage&dir=desc: the planet triage table (own and team-shared planets). */
    public function planets(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success($this->planetTriage->triage((int)$ship['ship_id'], isset($_GET['filter']) ? (string)$_GET['filter'] : null,
            (string)($_GET['sort'] ?? 'name'), (string)($_GET['dir'] ?? 'asc')));
    }

    private ?\BNT\Services\PlanetCreditTransfer $planetCredits = null;

    public function setPlanetCredits(\BNT\Services\PlanetCreditTransfer $planetCredits): void
    {
        $this->planetCredits = $planetCredits;
    }

    /** GET /game/planets/credits: your planets with base and credits, the fee, the turn costs and what is left of the daily cap. */
    public function planetCredits(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success($this->planetCredits->overview((int)$ship['ship_id']));
    }

    /** POST /game/planets/credits/move  {from_planet, to_planet, amount}: credits from one of your planets to another, through the bank. */
    public function planetCreditsMove(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $this->respond($this->planetCredits->move((int)$ship['ship_id'], $this->intParam($b, 'from_planet'), $this->intParam($b, 'to_planet'), $this->intParam($b, 'amount')));
    }

    /** POST /game/planets/credits/sweep  {to_planet, min?, max?}: credits from all your planets with a base into one planet. */
    public function planetCreditsSweep(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $this->respond($this->planetCredits->sweep((int)$ship['ship_id'], $this->intParam($b, 'to_planet'),
            isset($b['min']) && $b['min'] !== '' ? (int)$b['min'] : null, isset($b['max']) && $b['max'] !== '' ? (int)$b['max'] : null));
    }

    private ?\BNT\Services\QuickTradeService $quickTrade = null;

    public function setQuickTrade(\BNT\Services\QuickTradeService $quickTrade): void
    {
        $this->quickTrade = $quickTrade;
    }

    /** GET /game/port/refill?keep[energy]=500&buy=ore: what "sell all and refill" would do here, without trading. */
    public function refillPlan(): void
    {
        $ship = $this->requireAuth();
        $keep = \BNT\Services\QuickTradeService::keepFrom($ship, $_GET['keep'] ?? null);
        $plan = $this->quickTrade->plan($ship, $keep, isset($_GET['buy']) ? (string)$_GET['buy'] : null);
        if (!$plan['success']) {
            $this->respond($plan);
            return;
        }
        ApiResponse::success(['plan' => $plan]);
    }

    /** POST /game/port/refill {keep?, buy?, expect?}: sell everything the port buys and refill, all or nothing. */
    public function refill(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $b = $this->body();
        $keep = \BNT\Services\QuickTradeService::keepFrom($ship, $b['keep'] ?? null);
        $result = $this->quickTrade->execute((int)$ship['ship_id'], $keep, isset($b['buy']) ? (string)$b['buy'] : null,
            isset($b['expect']) ? (string)$b['expect'] : null);
        if ($result['success']) {
            $result['data'] = ['plan' => $result['plan'], 'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))];
        }
        $this->respond($result);
    }

    /** POST /game/planet/:id/gate - start the next tier of the planet's Stellar Gate (Cold War) */
    public function planetGate(int $planetId): void
    {
        $ship = $this->requireAuth();
        $this->respond($this->gate ? $this->gate->start($ship, $planetId) : ['success' => false, 'code' => 'GATE_NOT_THIS_ROUND', 'text' => 'Stellar Gates are only built in Cold War rounds']);
    }

    /** POST /game/port/trade  {commodity, action, amount} */
    public function trade(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $b = $this->body();
        $result = $this->trade->trade((int)$ship['ship_id'], (string)($b['commodity'] ?? ''), (string)($b['action'] ?? ''), $this->intParam($b, 'amount'));
        if ($result['success']) {
            $result['data'] = [
                'amount' => $result['amount'], 'unit_price' => $result['unit_price'], 'credits_delta' => $result['credits_delta'],
                'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id'])),
            ];
        }
        $this->respond($result);
    }

    /** POST /game/attack/ship/:id */
    public function attackShip(int $targetId): void
    {
        $ship = $this->requireAuth();
        $result = $this->combat->attackShip($ship, $targetId, $this->flag('confirm_end_protection'));
        $this->respond($result, null, $result['success'] ? ['ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))] : []);
    }

    /** POST /game/attack/planet/:id */
    public function attackPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();
        $result = $this->combat->attackPlanet($ship, $planetId, $this->flag('confirm_end_protection'));
        $this->respond($result, null, $result['success'] ? ['ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))] : []);
    }

    /** POST /game/bomb/planet/:id  {fighters?: n, confirm_end_protection?} - SOFA run; 0 or no fighters launches them all */
    public function bombPlanet(int $planetId): void
    {
        $ship = $this->requireAuth();
        $result = $this->combat->bombPlanet($ship, $planetId, $this->intParam($this->body(), 'fighters'), $this->flag('confirm_end_protection'));
        $this->respond($result, null, $result['success'] ? ['ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))] : []);
    }

    /** POST /game/defences  {fighters?: n, mines?: n}  (or {type: F|M, quantity: n}) */
    public function defences(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $jobs = [];
        if (isset($b['type'])) {
            $jobs[] = [substr(strtoupper((string)$b['type']), 0, 1), $this->intParam($b, 'quantity')];
        }
        if (!empty($b['fighters'])) {
            $jobs[] = ['F', (int)$b['fighters']];
        }
        if (!empty($b['mines'])) {
            $jobs[] = ['M', (int)$b['mines']];
        }
        if (!$jobs) {
            ApiResponse::validationError(['fighters' => 'Provide fighters and/or mines to deploy']);
        }
        $texts = [];
        $confirm = !empty($b['confirm_end_protection']);
        $last = ['success' => true];
        foreach ($jobs as [$type, $qty]) {
            $ship = $this->shipModel->find((int)$ship['ship_id']);
            $last = $this->combat->deployDefence($ship, $type, $qty, $confirm);
            if (!$last['success']) {
                $this->respond($last);
            }
            $texts[] = $last['text'];
        }
        ApiResponse::success(['ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))], implode(' ', $texts));
    }

    /** POST /game/planet/:id/transfer  {commodity, amount, direction: to_planet|to_ship} */
    public function planetTransfer(int $planetId): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->planets->transfer($ship, $planetId, (string)($b['commodity'] ?? $b['resource'] ?? ''),
            $this->intParam($b, 'amount'), (string)($b['direction'] ?? ''));
        $this->respond($result);
    }

    /** POST /game/planet/:id/share  {shared: true|false} - share your planet with your team for their trade routes */
    public function planetShare(int $planetId): void
    {
        $ship = $this->requireAuth();
        $this->respond((new \BNT\Models\Planet($this->db))->setShared($planetId, (int)$ship['ship_id'], $this->flag('shared')));
    }

    private ?\BNT\Services\PlanetMarketService $planetMarket = null;

    /** Planet markets (issue #158). */
    public function setPlanetMarket(\BNT\Services\PlanetMarketService $planetMarket): void
    {
        $this->planetMarket = $planetMarket;
    }

    /**
     * POST /game/planet/:id/buy  {commodity, amount}: buy ore, organics, goods or energy at the market of a planet in your sector.
     * Errors: PLANET_NOT_FOUND 404, WRONG_SECTOR, MARKET_CLOSED 409 (no market open, or an unowned planet), OWN_PLANET, TEAM_ONLY 403,
     * BOUNTY_REFUSED 403, NOT_FOR_SALE, PLANET_STOCK (more than the planet holds above its reserve), NO_CARGO_SPACE, INSUFFICIENT_CREDITS,
     * MARKET_OFF 403 (switched off) and UPDATE_NEEDED 409 (the database update add_planet_markets is not applied).
     */
    public function planetBuy(int $planetId): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->planetMarket
            ? $this->planetMarket->buy((int)$ship['ship_id'], $planetId, (string)($b['commodity'] ?? $b['resource'] ?? ''), $this->intParam($b, 'amount'))
            : ['success' => false, 'error' => 'Planet markets are not available', 'code' => 'MARKET_OFF'];
        if ($result['success']) {
            $result['data']['ship'] = $this->cleanShip($this->shipModel->find((int)$ship['ship_id']));
        }
        $this->respond($result);
    }

    /**
     * POST /game/planet/:id/market  {open, access: "all"|"team", refuse_bounty, goods: {ore: {price, reserve}, ...}}: set your planet's
     * market. A price of 0 or a blank price means the good is not for sale; a blank reserve is 0. Errors: NOT_OWNER 403, INVALID 400
     * (a price or reserve is not allowed; nothing is saved), MARKET_OFF 403 and UPDATE_NEEDED 409.
     */
    public function planetMarketSave(int $planetId): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->planetMarket
            ? $this->planetMarket->save((int)$ship['ship_id'], $planetId, [
                'open' => $this->flag('open'), 'access' => (string)($b['access'] ?? PlanetMarketService::ACCESS_ALL),
                'refuse_bounty' => $this->flag('refuse_bounty'), 'goods' => is_array($b['goods'] ?? null) ? $b['goods'] : [],
            ])
            : ['success' => false, 'error' => 'Planet markets are not available', 'code' => 'MARKET_OFF'];
        $this->respond($result);
    }

    /** POST /game/upgrade/:component  {levels?} (1-100, default 1) */
    public function upgrade(string $component): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $levels = $this->body()['levels'] ?? 1;
        $result = $this->trade->buyUpgrade($ship, $component, true, is_numeric($levels) ? (int)$levels : 0);
        if ($result['success']) {
            $result['data'] = ['upgrade' => $result['result'], 'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))];
        }
        $this->respond($result);
    }

    private ?\BNT\Services\RepairService $repairs = null;

    /** Armour and component repairs (issue #140). */
    public function setRepairs(\BNT\Services\RepairService $repairs): void
    {
        $this->repairs = $repairs;
    }

    /** GET /game/repair: armour points and damaged components with their prices, and why a repair cannot be bought now. */
    public function repairOptions(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success(['repair' => $this->repairs?->options($ship)]);
    }

    /** POST /game/repair/armour  {points}: buy armour points at a starbase, up to what the Armor level holds. */
    public function repairArmour(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $this->repairResult($ship, $this->repairs?->buyArmour($ship, (int)($this->body()['points'] ?? 0)));
    }

    /** POST /game/repair/component  {component, levels?}: repair damaged levels of a component at a starbase (levels omitted = all). */
    public function repairComponent(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $b = $this->body();
        $this->repairResult($ship, $this->repairs?->repairComponent($ship, (string)($b['component'] ?? ''), (int)($b['levels'] ?? 0)));
    }

    private function repairResult(array $ship, ?array $result): void
    {
        $result ??= ['success' => false, 'error' => 'Repairs are not available', 'code' => 'UNAVAILABLE'];
        if ($result['success']) {
            $fresh = $this->shipModel->find((int)$ship['ship_id']);
            $result['data'] = ['repair' => array_diff_key($result, ['success' => 1, 'message' => 1]), 'ship' => $this->cleanShip($fresh),
                'component_damage' => $this->repairs->damage()->summary($fresh)];
        }
        $this->respond($result);
    }

    /** GET /game/refit: the ship types this ship can be refitted as, with the price and why each cannot be bought now. */
    public function refitOptions(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success(['refit' => $this->trade->refitOptions($ship)]);
    }

    /** POST /game/refit  {ship_type}: refit the ship as another ship type at a starbase. */
    public function refit(): void
    {
        $ship = $this->requireAuth();
        $this->dockAtStarbase($this->db, $ship);
        $result = $this->trade->refit($ship, (string)($this->body()['ship_type'] ?? ''));
        if ($result['success']) {
            $result['data'] = ['refit' => $result['refit'], 'ship' => $this->cleanShip($this->shipModel->find((int)$ship['ship_id']))];
        }
        $this->respond($result);
    }

    /** GET /game/messages */
    public function messagesIndex(): void
    {
        $ship = $this->requireAuth();
        $limit = (int)($_GET['limit'] ?? 20);
        ApiResponse::success(['messages' => $this->messages->inbox((int)$ship['ship_id'], $limit)]);
    }

    /** POST /game/messages  {ship_id, text, subject?} */
    public function messagesSend(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->messages->send($ship, $this->intParam($b, 'ship_id'), (string)($b['text'] ?? $b['message'] ?? ''), $b['subject'] ?? null);
        $this->respond($result, 'Message sent', ['message_id' => $result['message_id'] ?? null]);
    }

    /**
     * POST /game/messages/delete  {ids: [12, 13]}: delete messages from your own lists, whichever side you are on
     * (inbox as recipient, sent as sender). The other side keeps its copy. Ids that are not yours are ignored;
     * `deleted` says how many were.
     */
    public function messagesDelete(): void
    {
        $ship = $this->requireAuth();
        $raw = $this->body()['ids'] ?? null;
        if (!is_array($raw) || $raw === []) {
            ApiResponse::error('Send "ids": a list of message ids to delete', 'INVALID_REQUEST', 400);
        }
        if (count($raw) > Message::MAX_BULK_IDS) {
            ApiResponse::error('At most ' . Message::MAX_BULK_IDS . ' message ids per request', 'INVALID_REQUEST', 400);
        }
        foreach ($raw as $value) {
            if (Message::cleanIds([$value]) === []) {
                ApiResponse::error('"ids" must be positive whole numbers', 'INVALID_REQUEST', 400);
            }
        }
        $deleted = (new Message($this->db))->deleteMany($raw, (int)$ship['ship_id'], 'any');
        ApiResponse::success(['deleted' => $deleted], $deleted === 1 ? '1 message deleted' : "$deleted messages deleted");
    }

    /** GET /game/alignment */
    public function alignment(): void
    {
        $ship = $this->requireAuth();
        $rules = $this->alignment->rules();
        $id = (int)$ship['ship_id'];
        $recent = $this->db->fetchAll(
            'SELECT delta, new_value, reason, related_ship_id, created_at FROM alignment_log
             WHERE ship_id = :id ORDER BY created_at DESC, id DESC LIMIT 20',
            ['id' => $id]
        );
        ApiResponse::success([
            'alignment' => (int)$ship['alignment'],
            'tier' => $rules->label((int)$ship['alignment']),
            'wanted' => $this->alignment->isWanted($ship),
            'wanted_until' => $ship['wanted_until'],
            'open_bounty_on_you' => $this->bounties->openTotal($id),
            'fine' => $this->alignment->quoteFine($ship),
            'recent_changes' => $recent,
        ]);
    }

    /** POST /game/bounty  {target_id, amount, anonymous?}  (paid from the IGB balance; partly refunded if it expires) */
    public function placeBounty(): void
    {
        $ship = $this->requireAuth();
        $b = $this->body();
        $result = $this->bounties->place((int)$ship['ship_id'], $this->intParam($b, 'target_id'), $this->intParam($b, 'amount'), $this->flag('anonymous'));
        $this->respond($result, 'Bounty placed', ['amount' => $result['amount'] ?? null, 'fee' => $result['fee'] ?? 0,
            'anonymous' => $result['anonymous'] ?? false, 'expires_at' => $result['expires_at'] ?? null]);
    }

    /** GET /game/bounties  - the public board, open bounties on you and the bounties you placed */
    public function bounties(): void
    {
        $ship = $this->requireAuth();
        $id = (int)$ship['ship_id'];
        ApiResponse::success([
            'board' => $this->bounties->board(),
            'on_you' => $this->bounties->openOn($id),
            'placed_by_you' => $this->bounties->placedBy($id),
            'rules' => [
                'minimum' => (int)$this->alignment->rules()->config('player_bounty_minimum', 10000),
                'lifetime_days' => $this->bounties->lifetimeDays(),
                'expiry_refund_pct' => $this->bounties->refundPct(),
                'anonymous_fee_pct' => $this->bounties->anonymousFeePct(),
            ],
        ]);
    }

    /** POST /game/fine  (pay the Federation fine at a starbase) */
    public function payFine(): void
    {
        $ship = $this->requireAuth();
        $result = $this->alignment->payFine((int)$ship['ship_id']);
        $this->respond($result, 'Fine paid', ['fine' => $result['fine'] ?? null, 'alignment' => $result['alignment'] ?? null]);
    }
}
