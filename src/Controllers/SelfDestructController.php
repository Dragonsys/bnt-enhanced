<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\SelfDestructService;

/**
 * The Self-destruct page (GitHub issue #273), reached from Status: what scuttling the ship does, why it is refused right
 * now (if it is), and the form that asks for the ship's name. The rules are SelfDestructService's, shared with the API.
 */
class SelfDestructController
{
    use SignedInShip;

    public function __construct(
        private Ship $shipModel,
        private SelfDestructService $selfDestruct,
        private Session $session,
        private array $config
    ) {}

    /** GET /settings/self-destruct */
    public function index(): void
    {
        $ship = $this->requireShip();
        header('Cache-Control: no-store');
        $info = $this->selfDestruct->status($ship);
        $session = $this->session;
        $title = 'Self-destruct - BlackNova Traders';
        $showHeader = true;
        $config = $this->config;

        extract(compact('ship', 'info', 'session', 'title', 'showHeader', 'config'));
        ob_start();
        include __DIR__ . '/../Views/self_destruct.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /settings/self-destruct  {confirm} */
    public function scuttle(): void
    {
        $ship = $this->requireShip();
        if (!$this->csrfValid()) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /settings/self-destruct');
            exit;
        }
        $typed = is_string($_POST['confirm'] ?? null) ? $_POST['confirm'] : '';
        $result = $this->selfDestruct->scuttle((int)$ship['ship_id'], $typed);
        if ($result['success']) {
            $this->session->set('message', $result['message']);
            header('Location: /main');
            exit;
        }
        $this->session->set('error', $result['error']);
        header('Location: /settings/self-destruct');
        exit;
    }
}
