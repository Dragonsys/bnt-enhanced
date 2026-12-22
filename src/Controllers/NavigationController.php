<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\NavigationService;

/** Navigation computer (plot a course and fly it, or jump there through realspace) and the long-range scanner, on the web. */
class NavigationController
{
    public function __construct(
        private Ship $ships,
        private Session $session,
        private NavigationService $nav
    ) {}

    private function requireAuth(): array
    {
        $ship = $this->session->isLoggedIn() ? $this->ships->find((int)$this->session->getUserId()) : null;
        if (!$ship) {
            header('Location: /');
            exit;
        }
        return $ship;
    }

    private function redirect(string $to, ?string $error = null, ?string $message = null): never
    {
        if ($error !== null) {
            $this->session->set('error', $error);
        }
        if ($message !== null) {
            $this->session->set('message', $message);
        }
        header('Location: ' . $to);
        exit;
    }

    /** GET /navigation?to=N  - plot a course and show its route and turn cost */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $target = isset($_GET['to']) && $_GET['to'] !== '' ? (int)$_GET['to'] : null;
        $plot = $target !== null ? $this->nav->plot($ship, $target) : null;
        $realspaceOn = $this->nav->realspaceEnabled();
        $jump = $target !== null && $realspaceOn && $target !== (int)$ship['sector']
            && ($plot['code'] ?? '') !== 'SECTOR_NOT_FOUND' ? $this->nav->realspaceQuote($ship, $target) : null;
        $maxHops = $this->nav->maxHops();
        $session = $this->session;
        $title = 'Navigation Computer - BlackNova Traders';
        $showHeader = true;
        include __DIR__ . '/../Views/navigation.php';
    }

    /** POST /navigation/go  {target} */
    public function go(): void
    {
        $ship = $this->requireAuth();
        $target = (int)($_POST['target'] ?? 0);
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->redirect('/navigation?to=' . $target, 'That page had expired. Reload it and try again.');
        }
        $r = $this->nav->travel($ship, $target);
        if (!$r['success']) {
            $this->redirect('/navigation?to=' . $target, $r['error']);
        }
        if ($r['stopped_because'] === 'destroyed') {
            $this->redirect('/', $r['message']);
        }
        $hazards = [];
        foreach ($r['steps'] as $step) {
            foreach (['mine', 'fighter'] as $k) {
                if (!empty($step[$k]['message'])) {
                    $hazards[] = $step[$k]['message'];
                }
            }
        }
        $text = implode(' | ', array_merge([$r['message']], $hazards));
        $this->redirect('/main', $r['arrived'] ? null : $text, $r['arrived'] ? $text : null);
    }

    /** POST /navigation/realspace  {target} */
    public function realspace(): void
    {
        $ship = $this->requireAuth();
        $target = (int)($_POST['target'] ?? 0);
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->redirect('/navigation?to=' . $target, 'That page had expired. Reload it and try again.');
        }
        $r = $this->nav->jump($ship, $target);
        if (!$r['success']) {
            $this->redirect('/navigation?to=' . $target, $r['error']);
        }
        if ($r['destroyed']) {
            $this->redirect('/', $r['message']);
        }
        $hazards = array_values(array_filter([$r['mine']['message'] ?? null, $r['fighter']['message'] ?? null]));
        $text = implode(' | ', array_merge([$r['message']], $hazards, array_filter([$r['contraband']['message'] ?? null])));
        $this->redirect('/main', $hazards ? $text : null, $hazards ? null : $text);
    }

    /** GET /scan/long-range  - the last long-range scan, and the button to run one */
    public function longRange(): void
    {
        $ship = $this->requireAuth();
        $scan = $this->session->get('lrscan');
        if (!is_array($scan) || (int)($scan['ship_id'] ?? 0) !== (int)$ship['ship_id']) {
            $scan = null;
        }
        $range = $this->nav->scanRange($ship);
        $cost = $this->nav->scanTurns();
        $session = $this->session;
        $title = 'Long-Range Scan - BlackNova Traders';
        $showHeader = true;
        include __DIR__ . '/../Views/long_range_scan.php';
    }

    /** POST /scan/long-range */
    public function runLongRange(): void
    {
        $ship = $this->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->redirect('/scan/long-range', 'That page had expired. Reload it and try again.');
        }
        $r = $this->nav->longRangeScan($ship);
        if (!$r['success']) {
            $this->redirect('/scan/long-range', $r['error']);
        }
        $this->session->set('lrscan', $r + ['ship_id' => (int)$ship['ship_id']]);
        $this->redirect('/scan/long-range');
    }
}
