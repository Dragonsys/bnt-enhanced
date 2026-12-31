<?php

declare(strict_types=1);

namespace BNT\Core;

use BNT\Services\BanService;
use BNT\Services\ForcedPasswordReset;
use BNT\Services\MaintenanceMode;

/**
 * Runs before routing: maintenance mode, bans, eliminated Ironman players, destroyed ships and the round lock (a finished round).
 * Admin pages always pass, and a signed-in admin may play during maintenance. Account bans for API tokens are checked in ApiMiddleware, where the token's ship is known.
 */
class AccessGate
{
    public function __construct(
        private MaintenanceMode $maintenance,
        private BanService $bans,
        private Session $session,
        private AdminAuth $adminAuth,
        private ?\BNT\Services\IronmanService $ironman = null,
        private ?\BNT\Services\WinConditions $win = null,
        private ?Database $db = null
    ) {}

    /** What still works after the round is over: signing in and out, password resets and messages. */
    private const ROUND_OVER_OPEN = ['/login', '/register', '/forgot-password', '/reset-password', '/messages/send',
        '/messages/mark-all-read', '/settings/interviews', '/settings/password'];

    /** The only pages a player who has to change their password may open. */
    private const PASSWORD_CHANGE_PATHS = ['/settings/password', '/logout'];

    /** Pages an eliminated Ironman player may still open. */
    private const SPECTATOR_PATHS = ['/', '/fallen', '/fallen/restart', '/logout', '/news', '/ranking', '/ranking/teams', '/ranking/factions', '/help'];

    /** Pages a captain with a destroyed ship may open until they have started over (issue #328): the start-over page, logout, news, rankings and help. */
    private const DESTROYED_PATHS = ['/start-over', '/logout', '/news', '/ranking', '/ranking/teams', '/ranking/factions', '/help'];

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

        // Forced password change (issue #269): an admin made this player choose a new password, so until they have, the
        // change-password page and logout are the only pages that open.
        if ($shipId && $this->db && !in_array($path, self::PASSWORD_CHANGE_PATHS, true) && ForcedPasswordReset::required($this->db, $shipId)) {
            header('Location: /settings/password');
            exit;
        }

        // Round lock: once the round is won, every game action is refused until the admin starts the next round.
        // Reading (GET) still works, so players can see the results, the news and the Hall of Fame.
        if ($this->win && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !self::openAfterRound($path) && $this->win->isOver()) {
            $text = 'The round is over. No more moves, trades or fights until the next round starts.';
            if ($api) {
                ApiResponse::error($text, 'ROUND_OVER', 409);
            }
            $this->page(409, 'The round is over', $text, ['/round' => 'See the results', '/hall-of-fame' => 'Hall of Fame']);
        }

        // Ironman: a player knocked out of the game only sees the Fallen Commander page, the news and the rankings.
        if ($shipId && $this->ironman && !in_array($path, self::SPECTATOR_PATHS, true) && !str_starts_with($path, '/player/') && !str_starts_with($path, '/help/')
            && $this->ironman->state($shipId) !== null) {
            header('Location: /fallen');
            exit;
        }

        // A destroyed ship (an Ironman elimination is handled above) only sees the start-over page, where an escape pod or a
        // free rebuild is applied and anything else lets the captain pick a new ship (issue #328).
        if ($shipId && $this->db && !in_array($path, self::DESTROYED_PATHS, true) && !str_starts_with($path, '/player/') && !str_starts_with($path, '/help/')
            && $this->db->fetchOne('SELECT 1 AS d FROM ships WHERE ship_id = :id AND ship_destroyed = TRUE AND eliminated_at IS NULL AND is_npc = FALSE', ['id' => $shipId]) !== null) {
            header('Location: /start-over');
            exit;
        }
    }

    private static function openAfterRound(string $path): bool
    {
        return in_array($path, self::ROUND_OVER_OPEN, true) || str_starts_with($path, '/api/v1/auth/')
            || preg_match('#^/messages/\d+/delete$|^/messages/delete-selected$|^/teams/\d+/messages$|^/api/v1/game/messages|^/contacts(/|$)|^/api/v1/game/(contacts|blocks)#', $path) === 1;
    }

    /** @param array<string, string> $links path => text, shown under the message */
    private function page(int $status, string $heading, string $text, array $links = []): never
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
            . '<p style="margin-top: 15px; font-size: 1.1em;">' . htmlspecialchars($text) . '</p>'
            . ($links ? '<p style="margin-top: 15px;">' . implode(' ', array_map(fn($href, $t) => '<a class="btn" href="' . htmlspecialchars($href) . '">' . htmlspecialchars($t) . '</a>', array_keys($links), $links)) . '</p>' : '')
            . '</div>';
        include __DIR__ . '/../Views/layout.php';
        exit;
    }
}
