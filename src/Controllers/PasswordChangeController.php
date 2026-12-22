<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\RateLimiter;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\ForcedPasswordReset;

/**
 * The change-password page (GitHub issue #269): a signed-in player sets a new password after giving the current one.
 * It is also the only page a player can open while an admin has made them change the password (AccessGate sends every
 * other request here). A change revokes the player's API tokens, so apps sign in again with the new password.
 */
class PasswordChangeController
{
    use SignedInShip;

    /** Wrong-password guesses allowed per minute and player. */
    private const ATTEMPTS_PER_MINUTE = 6;

    public function __construct(
        private Ship $shipModel,
        private ForcedPasswordReset $passwords,
        private RateLimiter $limiter,
        private Session $session,
        private array $config
    ) {}

    /** GET /settings/password */
    public function index(): void
    {
        $ship = $this->requireShip();
        header('Cache-Control: no-store');
        $forced = ForcedPasswordReset::required($this->shipModel->getDb(), (int)$ship['ship_id']);
        $minLength = (int)($this->config['security']['password_min_length'] ?? 8);
        $maxLength = (int)($this->config['security']['password_max_length'] ?? 72);
        $session = $this->session;
        $title = 'Change Password - BlackNova Traders';
        $showHeader = !$forced;

        extract(compact('ship', 'forced', 'minLength', 'maxLength', 'session', 'title', 'showHeader'));
        ob_start();
        include __DIR__ . '/../Views/password_change.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /settings/password */
    public function update(): void
    {
        $ship = $this->requireShip();
        if (!$this->csrfValid()) {
            $this->back('error', 'That page had expired. Reload it and try again.');
        }
        $id = (int)$ship['ship_id'];
        if (!$this->limiter->consume('pwchange:' . $id, self::ATTEMPTS_PER_MINUTE)['allowed']) {
            $this->back('error', 'Too many attempts. Wait a minute and try again.');
        }
        $text = static fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        $result = $this->passwords->change($id, $text('current_password'), $text('new_password'), $text('confirm_password'));
        if (!$result['ok']) {
            $this->back('error', $result['error']);
        }
        $this->session->set('message', 'Your password was changed. Any app signed in with the old one has to sign in again.');
        header('Location: /main');
        exit;
    }

    private function back(string $kind, string $text): never
    {
        $this->session->set($kind, $text);
        header('Location: /settings/password');
        exit;
    }
}
