<?php

declare(strict_types=1);

namespace BNT\Core;

use BNT\Services\BanService;
use BNT\Services\MaintenanceMode;

/**
 * Runs before routing: maintenance mode and bans. Admin pages always pass, and a signed-in admin may play during
 * maintenance. Account bans for API tokens are checked in ApiMiddleware, where the token's ship is known.
 */
class AccessGate
{
    public function __construct(
        private MaintenanceMode $maintenance,
        private BanService $bans,
        private Session $session,
        private AdminAuth $adminAuth
    ) {}

    public function check(string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        if ($path === '/admin' || str_starts_with($path, '/admin/')) {
            return;
        }
        $api = str_starts_with($path, '/api/');
        if ($this->adminAuth->isAuthenticated()) {
            MaintenanceMode::$on = $this->maintenance->enabled();
            return;
        }

        $state = $this->maintenance->state();
        if ($state['enabled']) {
            $text = $state['message'] . ($state['until'] !== '' ? ' Expected back: ' . $state['until'] . '.' : '');
            if ($api) {
                header('Retry-After: 300');
                ApiResponse::error($text, 'MAINTENANCE', 503, ['until' => $state['until'] ?: null]);
            }
            $this->page(503, 'Down for maintenance', $text);
        }

        $shipId = !$api && $this->session->isLoggedIn() ? (int)$this->session->getUserId() : null;
        $ban = $this->bans->activeFor($shipId ?: null, $_SERVER['REMOTE_ADDR'] ?? null);
        if ($ban) {
            if ($api) {
                ApiResponse::error(BanService::describe($ban), 'BANNED', 403);
            }
            if ($shipId) {
                $this->session->logout();
            }
            $this->page(403, 'Access suspended', BanService::describe($ban));
        }
    }

    private function page(int $status, string $heading, string $text): never
    {
        http_response_code($status);
        if ($status === 503) {
            header('Retry-After: 300');
        }
        $title = "$heading - BlackNova Traders";
        $showHeader = false;
        $session = $this->session;   // footer link to the admin login
        $content = '<div style="max-width: 640px; margin: 40px auto; text-align: center;">'
            . '<h2>' . htmlspecialchars($heading) . '</h2>'
            . '<p style="margin-top: 15px; font-size: 1.1em;">' . htmlspecialchars($text) . '</p></div>';
        include __DIR__ . '/../Views/layout.php';
        exit;
    }
}
