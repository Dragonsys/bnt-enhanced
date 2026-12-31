<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\ShipType;
use BNT\Services\StartOverService;

/**
 * The start-over page (GitHub issue #328): a captain whose ship was destroyed, with no escape pod and no free rebuild due,
 * signs in to this page instead of the game, chooses a new name and ship, and plays on as a brand-new player (a new ship
 * on the same login). The rules are StartOverService, shared with POST /api/v1/auth/start-over. An Ironman elimination has
 * its own page (/fallen).
 */
class StartOverController
{
    use RequiresAuth;

    public function __construct(
        private Ship $shipModel,
        private StartOverService $service,
        private Session $session,
        private array $config
    ) {}

    /** GET /start-over */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $this->sendHomeUnlessDestroyed($ship);
        // An escape pod or a free rebuild that is due still comes first, also for a captain who stayed signed in.
        $restart = $this->shipModel->restartAfterDestruction($ship, $this->config);
        if ($restart['outcome'] !== 'gone') {
            $this->session->set('message', $restart['message']);
            header('Location: /main');
            exit;
        }
        $name = (string)$ship['character_name'];
        $note = (string)($restart['note'] ?? '');
        unset($ship);   // no game menu: the game's pages are closed until the captain has started over
        $session = $this->session;
        $title = 'Start over - BlackNova Traders';
        $showHeader = true;
        include __DIR__ . '/../Views/start_over.php';
    }

    /** POST /start-over  {character_name, ship_type} */
    public function start(): void
    {
        $ship = $this->requireAuth();
        $this->sendHomeUnlessDestroyed($ship);
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /start-over');
            exit;
        }
        $type = is_string($_POST['ship_type'] ?? null) ? $_POST['ship_type'] : ShipType::BALANCED;
        // The name is prepared as the registration form prepares it.
        $name = htmlspecialchars(trim(is_string($_POST['character_name'] ?? null) ? $_POST['character_name'] : ''), ENT_QUOTES, 'UTF-8');
        $result = $this->service->startOver((int)$ship['ship_id'], $name, $type, $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_X_DEVICE_ID'] ?? (is_string($_POST['device_id'] ?? null) ? $_POST['device_id'] : null));
        if (!$result['success']) {
            $this->session->set('error', $result['error']);
            header('Location: /start-over');
            exit;
        }
        // A new captain gets a new ship, so the session follows to it; after a pod or a free rebuild it stays on the same ship.
        $this->session->setUserId((int)$result['ship_id']);
        $this->session->set('message', $result['message']);
        header('Location: /main');
        exit;
    }

    /** Only a destroyed ship starts over here: a ship in play goes to the game, an Ironman elimination to its own page. */
    private function sendHomeUnlessDestroyed(array $ship): void
    {
        $destroyed = $ship['ship_destroyed'] === true || $ship['ship_destroyed'] === 't' || $ship['ship_destroyed'] === 1 || $ship['ship_destroyed'] === '1';
        if (!$destroyed) {
            header('Location: /main');
            exit;
        }
        if (!empty($ship['eliminated_at'])) {
            header('Location: /fallen');
            exit;
        }
    }
}
