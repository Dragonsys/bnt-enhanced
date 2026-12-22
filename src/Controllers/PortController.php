<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Skill;
use BNT\Models\ShipCapacity;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;
use BNT\Services\AlignmentService;
use BNT\Services\TradeService;

class PortController
{
    /** Session key: the sector whose port the player is docked at. Main brings them back here until they exit. */
    public const DOCKED_KEY = 'docked_port';

    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private Skill $skillModel,
        private Session $session,
        private array $config,
        private ?TradeService $tradeService = null,
        private ?AlignmentService $alignment = null,
        private ?\BNT\Services\ContrabandService $contraband = null,
        private ?\BNT\Services\RumourService $rumours = null,
        private ?\BNT\Services\DeviceService $devices = null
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
     * Whether the sector has a port to deal with: a trade port, or a starbase (which always has one, even where
     * port_type is 'none', as in Sector 1). Every port action uses this, so the page and its forms agree.
     */
    private function hasPort(?array $sector): bool
    {
        return $sector !== null && ($sector['port_type'] !== 'none' || !empty($sector['is_starbase']));
    }

    private const REFILL_KEY = 'refill_keep';

    private ?\BNT\Services\QuickTradeService $quickTrade = null;

    public function setQuickTrade(\BNT\Services\QuickTradeService $quickTrade): void
    {
        $this->quickTrade = $quickTrade;
    }

    /** The keep amounts and refill choice this player last set (session), with the defaults filled in. */
    private function refillSettings(array $ship): array
    {
        $saved = $this->session->get(self::REFILL_KEY);
        $saved = is_array($saved) ? $saved : [];
        return [\BNT\Services\QuickTradeService::keepFrom($ship, $saved['keep'] ?? null), $saved['buy'] ?? null];
    }

    /** POST /port/refill-keep: remember what to keep and what to refill with, then show the new preview. */
    public function refillKeep(): void
    {
        $ship = $this->requireAuth();
        if ($this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set(self::REFILL_KEY, [
                'keep' => \BNT\Services\QuickTradeService::keepFrom($ship, $_POST['keep'] ?? null),
                'buy' => isset($_POST['buy']) && $_POST['buy'] !== '' ? (string)$_POST['buy'] : null,
            ]);
        } else {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        }
        header('Location: /port#refill');
        exit;
    }

    /** POST /port/refill: carry out the preview the player confirmed (refused if anything changed since). */
    public function refill(): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '') || $this->quickTrade === null) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        [$keep, $buy] = $this->refillSettings($ship);
        $result = $this->quickTrade->execute((int)$ship['ship_id'], $keep, $buy, (string)($_POST['expect'] ?? ''));
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /port' . ($result['success'] ? '' : '#refill'));
        exit;
    }

    public function show(): void
    {
        $ship = $this->requireAuth();
        
        // Ensure we have the latest ship data (refresh from database)
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /main');
            exit;
        }

        $sector = $this->universeModel->getSector((int)$ship['sector']);

        if (!$this->hasPort($sector)) {
            $this->session->remove(self::DOCKED_KEY);   // or Main would send the player straight back here
            $this->session->set('error', 'No port in this sector');
            header('Location: /main');
            exit;
        }
        $this->session->set(self::DOCKED_KEY, (int)$ship['sector']);

        $portType = $sector['port_type'];
        $tradingConfig = $this->config['trading'];
        $isStarbase = $this->universeModel->isStarbase((int)$ship['sector']);

        // Trading skill bonus, plus a teammate's Leadership in this sector (the same rule TradeService uses)
        $tradingBonus = $this->skillModel->tradeBonusFor($ship);

        // Calculate port prices based on inventory
        $prices = $this->calculatePrices($sector, $tradingConfig, $tradingBonus, $portType);

        // Starbase alignment modifiers (Paragon discount / Outlaw surcharge / Pirate refusal)
        $refusal = null;
        $fineQuote = null;
        if ($this->tradeService) {
            foreach ($prices as $commodity => $p) {
                if ($p['buy'] > 0) {
                    $prices[$commodity]['buy'] = $this->tradeService->adjustPurchase($p['buy'], $ship);
                }
            }
            $refusal = $this->tradeService->starbaseRefusal($ship);
            $this->tradeService->snapshotPort($ship, (int)$ship['sector']);   // remember these prices (issue #88)
            if ($isStarbase && $this->alignment && $this->alignment->enabled()) {
                $fineQuote = $this->alignment->quoteFine($ship);
            }
        }

        // Calculate ship capacity
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $usedHolds = TradeService::usedHolds($ship);
        $freeHolds = max(0, $maxHolds - $usedHolds);
        $maxFighters = ShipCapacity::fighters((int)$ship['computer']);
        $maxTorps = ShipCapacity::torps((int)$ship['torp_launchers']);

        // Get upgrade info if starbase
        $upgradeInfo = null;
        if ($isStarbase) {
            $upgradeModel = new Upgrade($this->universeModel->getDb());
            $upgradeInfo = $upgradeModel->getUpgradeInfo($ship, $this->config);
        }

        // Customs drop-off: seized contraband (from kills and wrecks) handed in at a starbase.
        $dropOff = null;
        if ($isStarbase && $this->contraband && $this->contraband->enabled() && \BNT\Services\ContrabandService::seized($ship) > 0) {
            $held = \BNT\Services\ContrabandService::seized($ship);
            $dropOff = $this->contraband->dropOffQuote($held) + ['name' => $this->contraband->name(),
                'refusal' => $this->contraband->dropOffRefusal($ship)];
        }
        $blackMarket = null;
        if ($this->contraband && $this->contraband->enabled() && !empty($sector['is_blackmarket'])) {
            $blackMarket = $this->contraband->prices($sector) + [
                'name' => $this->contraband->name(),
                'carried' => (int)$ship['ship_contraband'],
                'cap' => (int)$this->config['contraband']['carry_cap'],
                'delta' => $this->alignment ? $this->alignment->rules()->delta('contraband_trade') : 0,
            ];
        }

        $refill = null;
        if ($this->quickTrade !== null && $refusal === null) {
            [$keep, $buy] = $this->refillSettings($ship);
            $refill = $this->quickTrade->plan($ship, $keep, $buy);
            $refill = $refill['success'] ? $refill : null;
        }

        $rumourOffers = $this->rumours && $this->rumours->enabled() ? $this->rumours->offers($ship) : null;
        $devices = $isStarbase && $this->devices ? $this->devices->catalogue($ship) : [];

        $session = $this->session;
        $config = $this->config;
        $title = 'Port - BlackNova Traders';
        $showHeader = true;
        
        // Extract variables to make them available to the view
        extract(compact('ship', 'sector', 'portType', 'prices', 'maxHolds', 'usedHolds', 'freeHolds', 'maxFighters', 'maxTorps', 'isStarbase', 'upgradeInfo', 'refusal', 'fineQuote', 'dropOff', 'blackMarket', 'refill', 'rumourOffers', 'devices', 'session', 'title', 'showHeader', 'config'));

        ob_start();
        include __DIR__ . '/../Views/port.php';
        echo ob_get_clean();
    }

    public function trade(): void
    {
        $ship = $this->requireAuth();
        
        // Refresh ship data to ensure we have the latest cargo values
        $ship = $this->shipModel->find((int)$ship['ship_id']);

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /port');
            exit;
        }

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }

        $result = $this->tradeService->trade(
            (int)$ship['ship_id'],
            (string)($_POST['commodity'] ?? ''),
            (string)($_POST['action'] ?? ''),
            max(0, (int)($_POST['amount'] ?? 0))
        );
        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /port');
        exit;
    }

    private function calculatePrices(array $sector, array $tradingConfig, float $tradingBonus = 0.0, string $portType = 'none'): array
    {
        $prices = [];
        $allCommodities = ['ore', 'organics', 'goods', 'energy'];

        // Get commodities this port can trade
        $canSell = $this->getPortSellCommodities($portType);
        $canBuy = $this->getPortBuyCommodities($portType);

        foreach ($allCommodities as $commodity) {
            $config = $tradingConfig[$commodity];
            $portAmount = $sector["port_$commodity"];
            $maxCapacity = $config['limit'];
            $basePrice = $config['price'];
            $priceFactor = $config['delta'];

            // Supply & Demand Formula:
            // Price = Base_Price + (Price_Factor × (Max_Capacity - Current_Stock) / Max_Capacity)
            // When stock is low (high demand): price increases
            // When stock is high (high supply): price decreases to base price
            
            $demandRatio = max(0.0, ($maxCapacity - $portAmount) / $maxCapacity);
            $priceAdjustment = $priceFactor * $demandRatio;
            $calculatedPrice = $basePrice + $priceAdjustment;

            // For commodities the port SELLS (user buys):
            // - High supply (full stock) = low price (good for buyer)
            // - Low supply (empty stock) = high price (bad for buyer)
            if (in_array($commodity, $canSell)) {
                $buyPrice = (int)$calculatedPrice;
                
                // Apply trading skill bonus (reduces buy price for user)
                if ($tradingBonus > 0) {
                    $buyPrice = (int)($buyPrice * (1.0 - $tradingBonus / 100));
                }
                $buyPrice = max(1, $buyPrice);
            } else {
                $buyPrice = 0;
            }

            // For commodities the port BUYS (user sells):
            // - High supply (full stock) = low price (bad for seller)
            // - Low supply (empty stock) = high price (good for seller)
            if (in_array($commodity, $canBuy)) {
                $sellPrice = (int)$calculatedPrice;
                
                // Apply trading skill bonus (increases sell price for user)
                if ($tradingBonus > 0) {
                    $sellPrice = (int)($sellPrice * (1.0 + $tradingBonus / 100));
                }
                $sellPrice = max(1, $sellPrice);
            } else {
                $sellPrice = 0;
            }

            $prices[$commodity] = [
                'buy' => $buyPrice,
                'sell' => $sellPrice,
                'stock' => $portAmount,
                'canBuy' => in_array($commodity, $canBuy),
                'canSell' => in_array($commodity, $canSell)
            ];
        }

        return $prices;
    }

    private function calculateHolds(int $level, string $shipType): int
    {
        $baseCapacity = (int)round(pow(1.5, $level) * 100);
        return ShipType::getCargoCapacity($shipType, $baseCapacity);
    }

    /**
     * Get commodities that a port can sell (the port's product type)
     */
    private function getPortSellCommodities(string $portType): array
    {
        return TradeService::portSells($portType);
    }

    /**
     * Get commodities that a port can buy (all other types except its own)
     */
    private function getPortBuyCommodities(string $portType): array
    {
        return TradeService::portBuys($portType);
    }

    /**
     * Check if a port can sell a specific commodity
     */
    private function canPortSell(string $portType, string $commodity): bool
    {
        return in_array($commodity, $this->getPortSellCommodities($portType));
    }

    /**
     * Check if a port can buy a specific commodity
     */
    private function canPortBuy(string $portType, string $commodity): bool
    {
        return in_array($commodity, $this->getPortBuyCommodities($portType));
    }

    /**
     * Handle colonists loading/unloading at port
     */
    public function colonists(): void
    {
        $ship = $this->requireAuth();
        
        // Refresh ship data
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /main');
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /port');
            exit;
        }

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }

        $sector = $this->universeModel->getSector((int)$ship['sector']);
        if (!$this->hasPort($sector)) {
            $this->session->set('error', 'No port in this sector');
            header('Location: /main');
            exit;
        }

        $action = $_POST['action'] ?? '';
        $amount = max(0, (int)($_POST['amount'] ?? 0));

        if (!in_array($action, ['load', 'unload']) || $amount <= 0) {
            $this->session->set('error', 'Invalid parameters');
            header('Location: /port');
            exit;
        }

        if ($action === 'load') {
            $this->loadColonists($ship, $sector, $amount);
        } else {
            $this->unloadColonists($ship, $sector, $amount);
        }

        header('Location: /port');
        exit;
    }

    /**
     * Load colonists from port onto ship
     */
    private function loadColonists(array $ship, array $sector, int $amount): void
    {
        $portColonists = (int)($sector['port_colonists'] ?? 0);

        if ($portColonists < $amount) {
            $this->session->set('error', 'Port does not have enough colonists');
            return;
        }

        // Check cargo space
        $maxHolds = $this->calculateHolds($ship['hull'], $ship['ship_type']);
        $usedHolds = $ship['ship_ore'] + $ship['ship_organics'] +
                     $ship['ship_goods'] + $ship['ship_energy'] +
                     $ship['ship_colonists'];

        if ($usedHolds + $amount > $maxHolds) {
            $this->session->set('error', 'Not enough cargo space');
            return;
        }

        // Execute transfer
        $this->universeModel->update((int)$sector['sector_id'], [
            'port_colonists' => $portColonists - $amount
        ]);

        $this->shipModel->update((int)$ship['ship_id'], [
            'ship_colonists' => $ship['ship_colonists'] + $amount
        ]);

        $this->session->set('message', "Loaded $amount colonists from port");
    }

    /**
     * Unload colonists from ship to port
     */
    private function unloadColonists(array $ship, array $sector, int $amount): void
    {
        if ($ship['ship_colonists'] < $amount) {
            $this->session->set('error', 'You do not have enough colonists');
            return;
        }

        $portColonists = (int)($sector['port_colonists'] ?? 0);

        // Execute transfer
        $this->universeModel->update((int)$sector['sector_id'], [
            'port_colonists' => $portColonists + $amount
        ]);

        $this->shipModel->update((int)$ship['ship_id'], [
            'ship_colonists' => $ship['ship_colonists'] - $amount
        ]);

        $this->session->set('message', "Unloaded $amount colonists to port");
    }

    /**
     * Purchase fighters or torpedoes at starbase
     */
    public function purchase(): void
    {
        $ship = $this->requireAuth();
        
        // Refresh ship data
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /main');
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /port');
            exit;
        }

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }

        $sector = $this->universeModel->getSector((int)$ship['sector']);
        if (!$this->hasPort($sector)) {
            $this->session->set('error', 'No port in this sector');
            header('Location: /main');
            exit;
        }

        // Check if this is a starbase
        if (!$this->universeModel->isStarbase((int)$ship['sector'])) {
            $this->session->set('error', 'Equipment can only be purchased at starbases');
            header('Location: /port');
            exit;
        }

        $item = $_POST['item'] ?? '';
        $amount = max(0, (int)($_POST['amount'] ?? 0));

        if (!in_array($item, ['fighters', 'torpedoes']) || $amount <= 0) {
            $this->session->set('error', 'Invalid purchase parameters');
            header('Location: /port');
            exit;
        }

        if ($refusal = $this->tradeService?->starbaseRefusal($ship)) {
            $this->session->set('error', $refusal);
            header('Location: /port');
            exit;
        }

        $this->purchaseEquipment($ship, $item, $amount);
        header('Location: /port');
        exit;
    }

    /**
     * Purchase fighters or torpedoes
     */
    private function purchaseEquipment(array $ship, string $item, int $amount): void
    {
        $starbaseConfig = $this->config['starbase'] ?? [];
        $pricePerUnit = $item === 'fighters' 
            ? ($starbaseConfig['fighter_price'] ?? 50)
            : ($starbaseConfig['torpedo_price'] ?? 100);
        
        // The ship holds as many fighters as its computer allows and torpedoes as its launchers allow.
        [$col, $capacity, $label] = $item === 'fighters'
            ? ['ship_fighters', ShipCapacity::fighters((int)$ship['computer']), 'fighters']
            : ['torps', ShipCapacity::torps((int)$ship['torp_launchers']), 'torpedoes'];
        $room = max(0, $capacity - (int)$ship[$col]);
        if ($room === 0) {
            $this->session->set('error', 'Your ship already carries all the ' . $label . ' it can hold (' . number_format($capacity) . ')');
            return;
        }
        if ($amount > $room) {
            $this->session->set('error', 'Your ship has room for only ' . number_format($room) . " more $label");
            return;
        }

        $totalCost = $this->tradeService ? $this->tradeService->adjustPurchase($amount * $pricePerUnit, $ship) : $amount * $pricePerUnit;

        if ($ship['credits'] < $totalCost) {
            $this->session->set('error', 'You need ' . number_format($totalCost) . ' credits for that.');
            return;
        }

        // One guarded UPDATE, so a double click cannot overspend or overfill the ship.
        $ok = $this->shipModel->getDb()->execute(
            $col === 'ship_fighters'
                ? 'UPDATE ships SET credits = credits - :cost, ship_fighters = ship_fighters + :n
                   WHERE ship_id = :id AND credits >= :cost2 AND ship_fighters <= CAST(:cap AS BIGINT) - CAST(:n2 AS BIGINT)'
                : 'UPDATE ships SET credits = credits - :cost, torps = torps + :n
                   WHERE ship_id = :id AND credits >= :cost2 AND torps <= CAST(:cap AS BIGINT) - CAST(:n2 AS BIGINT)',
            ['cost' => $totalCost, 'cost2' => $totalCost, 'n' => $amount, 'n2' => $amount, 'cap' => $capacity, 'id' => (int)$ship['ship_id']]
        );
        if (!$ok) {
            $this->session->set('error', 'Your ship changed while buying; please try again');
            return;
        }

        $itemName = $item === 'fighters' ? 'fighters' : 'torpedoes';
        $this->session->set('message', "Purchased $amount $itemName for " . number_format($totalCost) . " credits");
    }

    /**
     * Purchase Emergency Warp Drive device at starbase
     */
    public function purchaseDevice(): void
    {
        $ship = $this->requireAuth();
        
        // Refresh ship data
        $ship = $this->shipModel->find((int)$ship['ship_id']);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /main');
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /port');
            exit;
        }

        // Verify CSRF token
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }

        $sector = $this->universeModel->getSector((int)$ship['sector']);
        if (!$this->hasPort($sector)) {
            $this->session->set('error', 'No port in this sector');
            header('Location: /main');
            exit;
        }

        // Starbase, refusal, price, limit and credit checks live in DeviceService (shared with the API).
        $result = $this->devices
            ? $this->devices->purchase($ship, (string)($_POST['device'] ?? ''))
            : ['success' => false, 'error' => 'Devices are not available'];
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /port');
        exit;
    }

    /** "Exit Port": undock, back to the sector screen. */
    public function exitPort(): void
    {
        $this->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }
        $this->session->remove(self::DOCKED_KEY);
        header('Location: /main');
        exit;
    }

    /**
     * Pay the Federation fine (starbase only): restores alignment to the floor and clears Wanted.
     */
    public function payFine(): void
    {
        $ship = $this->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /port');
            exit;
        }

        $result = $this->alignment->payFine((int)$ship['ship_id']);
        if ($result['success']) {
            $this->session->set('message', 'Fine of ' . number_format($result['fine']) . ' credits paid. Your record has been cleared.');
        } else {
            $this->session->set('error', $result['error']);
        }
        header('Location: /port');
        exit;
    }
}
