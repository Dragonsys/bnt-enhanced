<?php

declare(strict_types=1);

namespace BNT\Controllers;

/**
 * The login check the game pages share: a signed-in player whose ship still exists, otherwise a trip to the front
 * page (and a logout if the ship is gone). The using controller has $session and $shipModel properties.
 */
trait RequiresAuth
{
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
}
