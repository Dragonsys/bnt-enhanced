<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\EventService;

/** Galactic events: the players' page and the admin page (switch, start/end server-wide events, fire a random one). */
class EventController
{
    public function __construct(
        private Ship $shipModel,
        private EventService $events,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    /** GET /events */
    public function index(): void
    {
        $ship = $this->session->isLoggedIn() ? $this->shipModel->find((int)$this->session->getUserId()) : null;
        if (!$ship) {
            header('Location: /');
            exit;
        }
        $enabled = $this->events->enabled();
        $active = $this->events->active();
        $recent = $enabled ? $this->events->recent(30) : [];
        $catalogue = $this->events->catalogue();
        $session = $this->session;
        $title = 'Galactic Events - BlackNova Traders';
        $showHeader = true;
        extract(compact('ship', 'enabled', 'active', 'recent', 'catalogue', 'session', 'title', 'showHeader'));
        ob_start();
        include __DIR__ . '/../Views/events.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** GET /admin/events */
    public function admin(): void
    {
        $this->adminAuth->requireAuth();
        $session = $this->session;
        $config = $this->config;
        $showHeader = false;
        $title = 'Events - Admin';
        $active = $this->events->active();
        $recent = $this->events->recent(50, 30);
        $catalogue = $this->events->catalogue();
        $switches = ['events.enabled' => $this->events->enabled()];
        ob_start();
        include __DIR__ . '/../Views/admin_events.php';
        echo ob_get_clean();
    }

    /** POST /admin/events/:action  (start, end, random) */
    public function adminAction(string $action): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/events');
            exit;
        }
        $kind = trim((string)($_POST['kind'] ?? ''));
        $kind = $kind === '' ? null : $kind;
        switch ($action) {
            case 'start':
                $hours = (int)($_POST['hours'] ?? 0);
                $r = $this->events->startGlobal($kind, $hours > 0 ? $hours : null, 'admin');
                $this->flash($r, fn($e) => 'Started: ' . $e['headline']);
                break;
            case 'end':
                $ok = $this->events->endGlobal();
                $this->session->set($ok ? 'message' : 'error', $ok ? 'Server-wide event ended' : 'No server-wide event is running');
                break;
            case 'random':
                $r = $this->events->triggerRandom($kind, 'admin');
                $this->flash($r, fn($e) => 'Fired: ' . $e['headline']);
                break;
            default:
                $this->session->set('error', 'Unknown action');
        }
        header('Location: /admin/events');
        exit;
    }

    private function flash(array $r, callable $ok): void
    {
        $this->session->set($r['success'] ? 'message' : 'error', $r['success'] ? $ok($r['event']) : $r['error']);
    }
}
