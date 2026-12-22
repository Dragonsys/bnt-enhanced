<?php
declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Models\Ship;
use BNT\Models\Upgrade;
use BNT\Models\Skill;
use BNT\Core\Session;
use BNT\Services\TradeService;

class UpgradeController
{
    public function __construct(
        private Ship $shipModel,
        private Upgrade $upgradeModel,
        private Skill $skillModel,
        private Session $session,
        private array $config,
        private ?TradeService $tradeService = null
    ) {}

    private ?\BNT\Services\UpgradeTarget $upgradeTarget = null;

    public function setUpgradeTarget(\BNT\Services\UpgradeTarget $target): void
    {
        $this->upgradeTarget = $target;
    }

    private ?\BNT\Services\RepairService $repairs = null;

    /** Armour and component repairs at a starbase (issue #140). */
    public function setRepairs(\BNT\Services\RepairService $repairs): void
    {
        $this->repairs = $repairs;
    }

    /**
     * POST /upgrades/repair-armour: buy armour points at the starbase. The Fill up button (fill=1) buys every point
     * the Armor level still has room for, or as many of them as the captain's credits cover.
     */
    public function repairArmour(): void
    {
        $this->repair(function (array $ship): array {
            $points = (int)trim(self::postString('points'));
            if (self::postString('fill') === '1') {
                $armour = $this->repairs->options($ship)['armour'];
                $points = $armour['affordable'] > 0 ? $armour['affordable'] : $armour['room'];
            }
            return $this->repairs->buyArmour($ship, $points);
        });
    }

    /** POST /upgrades/repair: repair damaged levels of one component at the starbase (levels blank or 0 = all of them). */
    public function repairComponent(): void
    {
        $this->repair(fn(array $ship) => $this->repairs->repairComponent($ship, self::postString('component'), (int)trim(self::postString('levels'))));
    }

    /** The shared steps of both repair forms: sign-in, CSRF, run it, say what happened, back to the page. */
    private function repair(callable $run): void
    {
        $playerId = $this->session->isLoggedIn() ? $this->session->getUserId() : null;
        if (!$playerId) {
            header('Location: /');
            exit;
        }
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '') || $this->repairs === null) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /upgrades#repairs');
            exit;
        }
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            header('Location: /');
            exit;
        }
        $result = $run($ship);
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /upgrades#repairs');
        exit;
    }

    /**
     * Display ship upgrades page
     */
    public function index(): void
    {
        // Require authentication
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }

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

        // Get upgrade information for all components
        // Prices with the engineering discount and this starbase's alignment prices, as the purchase charges them.
        [$discount, $factor] = $this->tradeService !== null ? $this->tradeService->upgradePriceTerms($ship, false) : [0.0, 1.0];
        $upgradeInfo = $this->upgradeModel->getUpgradeInfo($ship, $this->config, $discount, $factor);

        // Calculate total ship level
        $totalLevel = Upgrade::calculateShipLevel($ship);

        // Render view
        $this->render('upgrades', [
            'ship' => $ship,
            'atStarbase' => $this->tradeService === null || $this->tradeService->isAtStarbase($ship),
            'upgradeInfo' => $upgradeInfo,
            'refit' => $this->tradeService?->refitOptions($ship),
            'repairs' => $this->repairs?->options($ship),
            'target' => $this->upgradeTarget?->forShip($ship),
            'totalLevel' => $totalLevel,
            'session' => $this->session,
            'title' => 'Ship Upgrades',
            'showHeader' => true
        ]);
    }

    /**
     * Process component upgrade
     */
    public function upgrade(): void
    {
        // Require authentication
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }

        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /upgrades');
            exit;
        }

        // Get component from POST
        $component = self::postString('component');

        if (empty($component)) {
            $this->session->set('error', 'Component not specified');
            header('Location: /upgrades');
            exit;
        }

        // Upgrades are sold at starbases, as in the API, with the starbase's alignment prices.
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            header('Location: /');
            exit;
        }
        $outcome = $this->tradeService->buyUpgrade($ship, $component, true, self::levels());
        $result = $outcome['success'] ? $outcome['result'] : ($outcome['details'] ?? ['success' => false, 'error' => $outcome['error']]);
        $result['success'] = $outcome['success'];

        if ($result['success']) {
            $this->session->set('message', sprintf(
                '%s upgraded from level %d to level %d for %s credits!',
                $result['component'],
                $result['old_level'],
                $result['new_level'],
                number_format($result['cost'])
            ));

        } else {
            $this->session->set('error', $result['error'] ?? 'Upgrade failed');
        }

        header('Location: /upgrades');
        exit;
    }

    /** A text field from the form; anything else (an array, a missing field) is an empty string, not a TypeError. */
    private static function postString(string $name): string
    {
        $v = $_POST[$name] ?? '';
        return is_string($v) ? $v : '';
    }

    /** POST /upgrades/target: save the component level the captain is saving for, or clear it (issue #94). */
    public function target(): void
    {
        $playerId = $this->session->isLoggedIn() ? $this->session->getUserId() : null;
        if (!$playerId) {
            header('Location: /');
            exit;
        }
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '') || $this->upgradeTarget === null) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /upgrades');
            exit;
        }
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            header('Location: /');
            exit;
        }
        if (($_POST['clear'] ?? '') === '1') {
            $this->upgradeTarget->clear((int)$ship['ship_id']);
            $this->session->set('message', 'Upgrade target cleared.');
        } else {
            $r = $this->upgradeTarget->set($ship, self::postString('component'), (int)($_POST['level'] ?? 0));
            $this->session->set($r['success'] ? 'message' : 'error',
                $r['success'] ? 'Saving for ' . \BNT\Services\UpgradeTarget::describe($r['target']) : $r['error']);
        }
        header('Location: /upgrades');
        exit;
    }

    /**
     * Process component downgrade
     */
    public function downgrade(): void
    {
        // Require authentication
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }

        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /upgrades');
            exit;
        }

        // Get component from POST
        $component = self::postString('component');

        if (empty($component)) {
            $this->session->set('error', 'Component not specified');
            header('Location: /upgrades');
            exit;
        }

        // Selling a level back also happens at a starbase.
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            header('Location: /');
            exit;
        }
        if ($ship && $this->tradeService !== null && !$this->tradeService->isAtStarbase($ship)) {
            $this->session->set('error', 'Upgrades can only be sold back at a starbase');
            header('Location: /upgrades');
            exit;
        }
        $result = $this->upgradeModel->downgradeComponent($playerId, $component, $this->config, self::levels());

        if ($result['success']) {
            $this->session->set('message', sprintf(
                '%s downgraded from level %d to level %d. Refunded %s credits.',
                $result['component'],
                $result['old_level'],
                $result['new_level'],
                number_format($result['refund'])
            ));
        } else {
            $this->session->set('error', $result['error'] ?? 'Downgrade failed');
        }

        header('Location: /upgrades');
        exit;
    }

    /** Refit the ship as another ship type (at a starbase, for the refit price). */
    public function refit(): void
    {
        $playerId = $this->session->isLoggedIn() ? $this->session->getUserId() : null;
        if (!$playerId) {
            header('Location: /');
            exit;
        }
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /upgrades#refit');
            exit;
        }
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            header('Location: /');
            exit;
        }
        $result = $ship && $this->tradeService !== null
            ? $this->tradeService->refit($ship, self::postString('ship_type'))
            : ['success' => false, 'error' => 'Ship not found'];
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /upgrades#refit');
        exit;
    }

    /** The number of levels the form asks for; a blank field means one. */
    private static function levels(): int
    {
        $levels = trim(self::postString('levels'));
        return $levels === '' ? 1 : (int)$levels;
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
