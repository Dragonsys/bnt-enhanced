<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\ProtectionService;
use BNT\Services\RumourService;

/** Web actions for newbie protection, interview preferences and rumours. */
class ContentWebController
{
    public function __construct(
        private Ship $shipModel,
        private ProtectionService $protection,
        private RumourService $rumours,
        private Session $session
    ) {}

    private function ship(string $back): array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header("Location: $back");
            exit;
        }
        $ship = $this->shipModel->find((int)$this->session->getUserId());
        if (!$ship) {
            header('Location: /');
            exit;
        }
        return $ship;
    }

    public function optOut(): void
    {
        $ship = $this->ship('/status');
        if ($this->protection->optOut((int)$ship['ship_id'])) {
            $this->session->set('message', 'You gave up newbie protection. You can now be attacked.');
        } else {
            $this->session->set('error', 'You are not protected.');
        }
        header('Location: /status');
        exit;
    }

    public function interviews(): void
    {
        $ship = $this->ship('/status');
        $optOut = ($_POST['opt_out'] ?? '') === '1';
        $this->shipModel->getDb()->getConnection()->prepare('UPDATE ships SET interview_opt_out = :v WHERE ship_id = :id')
            ->execute(['v' => $optOut ? 't' : 'f', 'id' => (int)$ship['ship_id']]);
        $this->session->set('message', $optOut ? 'The Courier will no longer ask you for interviews.' : 'The Courier may ask you for interviews again.');
        header('Location: /status');
        exit;
    }

    /** POST /settings/turn-reminder: the opt-in inbox message when stored turns are full (issue #91). */
    public function turnReminder(\BNT\Services\TurnCap $turnCap): void
    {
        $ship = $this->ship('/status');
        $on = ($_POST['on'] ?? '') === '1';
        $turnCap->setReminder((int)$ship['ship_id'], $on);
        $this->session->set('message', $on ? 'You will get an inbox message when your turns are full.' : 'The turns-full reminder is off.');
        header('Location: /status');
        exit;
    }

    /** POST /settings/alert-email: email me the alerts that come in while I am away (issue #317). */
    public function alertEmail(\BNT\Services\AlertEmail $alerts): void
    {
        $ship = $this->ship('/status');
        $on = ($_POST['on'] ?? '') === '1';
        if ($on && !$alerts->available()) {
            $this->session->set('error', 'This server does not send email, so alert emails are not available.');
        } elseif (!$alerts->setWanted((int)$ship['ship_id'], $on)) {
            $this->session->set('error', 'That setting is not available yet: the server needs its database updated.');
        } else {
            $this->session->set('message', $on ? 'You will get an email with the alerts that come in while you are away.' : 'Alert emails are off.');
        }
        header('Location: /status#alert-email');
        exit;
    }

    /** POST /settings/hazard-summary: show or hide the hazard banner before a jump (issue #92). */
    public function hazardSummary(\BNT\Services\HazardSummary $hazards): void
    {
        $ship = $this->ship('/status');
        $on = ($_POST['on'] ?? '') === '1';
        if (!$hazards->setShown((int)$ship['ship_id'], $on)) {
            $this->session->set('error', 'That setting is not available yet: the server needs its database updated.');
        } else {
            $this->session->set('message', $on ? 'The hazard summary is shown before a jump.' : 'The hazard summary is hidden.');
        }
        header('Location: /status');
        exit;
    }

    public function rumourBuy(): void
    {
        $ship = $this->ship('/port');
        $result = $this->rumours->buy((int)$ship['ship_id'], (string)($_POST['tier'] ?? ''));
        if ($result['success']) {
            $this->session->set('message', 'Rumour (' . $result['rumour']['tier'] . '): ' . $result['rumour']['text']);
        } else {
            $this->session->set('error', $result['error']);
        }
        header('Location: /port');
        exit;
    }
}
