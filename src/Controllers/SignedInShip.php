<?php

declare(strict_types=1);

namespace BNT\Controllers;

/**
 * The checks every signed-in player page makes before it acts: a logged-in player with a ship, and for forms a valid
 * CSRF token. The using controller has $session and $shipModel properties.
 */
trait SignedInShip
{
    /** The signed-in player's ship; anyone else goes back to the front page. */
    private function requireShip(): array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }
        $ship = $this->shipModel->find((int)$this->session->getUserId());
        if (!$ship) {
            header('Location: /');
            exit;
        }
        return $ship;
    }

    /** Whether the posted form carries this session's CSRF token. */
    private function csrfValid(): bool
    {
        return $this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''));
    }
}
