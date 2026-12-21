<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\CombatReplay;

/**
 * Admin -> Replays (GitHub issue #142): the fights that used chance in combat, and each one played again from its stored
 * seed, roll for roll. Read only: nothing in the game changes.
 */
class CombatReplayController
{
    public function __construct(
        private CombatReplay $replays,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    /** GET /admin/replays */
    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_replays', [
            'available' => $this->replays->available(), 'fights' => $this->replays->recent(50),
            'chanceOn' => !empty($this->config['combat_chance']['enabled']), 'title' => 'Replays - Admin',
        ]);
    }

    /** GET /admin/replays/:id */
    public function show(int $logId): void
    {
        $this->adminAuth->requireAuth();
        $replay = $this->replays->replay($logId);
        if ($replay === null) {
            $this->session->set('error', $this->replays->available()
                ? 'That fight has no stored replay (only fights with chance in combat on keep one).'
                : 'The database update add_combat_replay is not applied yet.');
            header('Location: /admin/replays');
            exit;
        }
        $this->render('admin_replay', ['replay' => $replay, 'title' => 'Replay of fight #' . $logId . ' - Admin']);
    }

    private function render(string $view, array $data): void
    {
        $session = $this->session;
        $config = $this->config;
        $showHeader = false;
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        echo ob_get_clean();
    }
}
