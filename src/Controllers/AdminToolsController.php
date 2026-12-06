<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Database;
use BNT\Core\Session;
use BNT\Services\AnnouncementService;
use BNT\Services\BanService;
use BNT\Services\MaintenanceMode;

/** Admin pages for bans, announcements and maintenance mode. */
class AdminToolsController
{
    public function __construct(
        private Database $db,
        private Session $session,
        private AdminAuth $adminAuth,
        private BanService $bans,
        private AnnouncementService $announcements,
        private MaintenanceMode $maintenance,
        private array $config
    ) {}

    // ------------------------------------------------------------------ bans

    public function bans(): void
    {
        $this->adminAuth->requireAuth();
        $prefill = null;
        if (!empty($_GET['ship'])) {
            $prefill = $this->db->fetchOne('SELECT ship_id, character_name, signup_ip FROM ships WHERE ship_id = :id', ['id' => (int)$_GET['ship']]) ?: null;
        }
        $this->render('admin_bans', [
            'active' => $this->bans->active(), 'history' => $this->bans->history(), 'prefill' => $prefill,
            'durations' => BanService::DURATIONS, 'title' => 'Bans - Admin',
        ]);
    }

    public function createBan(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/bans');
        $player = trim((string)($_POST['player'] ?? ''));
        $shipId = null;
        if ($player !== '') {
            $row = ctype_digit($player)
                ? $this->db->fetchOne('SELECT ship_id FROM ships WHERE ship_id = :id', ['id' => (int)$player])
                : $this->db->fetchOne('SELECT ship_id FROM ships WHERE LOWER(character_name) = LOWER(:n)', ['n' => $player]);
            if (!$row) {
                $this->back('/admin/bans', ['success' => false, 'error' => "No player called \"$player\""]);
            }
            $shipId = (int)$row['ship_id'];
        }
        $duration = (string)($_POST['duration'] ?? 'permanent');
        $hours = $duration === 'permanent' || !isset(BanService::DURATIONS[$duration]) ? null : (int)$duration;
        $this->back('/admin/bans', $this->bans->ban($shipId, (string)($_POST['ip'] ?? ''), (string)($_POST['reason'] ?? ''), $hours));
    }

    public function liftBan(int $banId): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/bans');
        $this->back('/admin/bans', $this->bans->lift($banId, (string)($_POST['note'] ?? '')));
    }

    // ------------------------------------------------------------------ announcements

    public function announcements(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_announcements', [
            'recent' => $this->announcements->recent(), 'levels' => AnnouncementService::LEVELS,
            'maxLength' => (int)($this->config['admin_tools']['announcement_max_length'] ?? 500), 'title' => 'Announcements - Admin',
        ]);
    }

    public function createAnnouncement(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/announcements');
        $hours = (int)($_POST['hours'] ?? 0);
        $this->back('/admin/announcements', $this->announcements->create(
            (string)($_POST['message'] ?? ''), (string)($_POST['level'] ?? 'info'), $hours > 0 ? $hours : null, !empty($_POST['post_news'])
        ));
    }

    public function endAnnouncement(int $id): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/announcements');
        $this->back('/admin/announcements', $this->announcements->end($id));
    }

    // ------------------------------------------------------------------ maintenance

    public function maintenance(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_maintenance', ['state' => $this->maintenance->state(), 'title' => 'Maintenance - Admin']);
    }

    public function setMaintenance(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/maintenance');
        $result = ($_POST['enabled'] ?? '') === '1'
            ? $this->maintenance->enable((string)($_POST['message'] ?? ''), (string)($_POST['until'] ?? ''))
            : $this->maintenance->disable();
        $this->back('/admin/maintenance', $result);
    }

    // ------------------------------------------------------------------ helpers

    private function back(string $to, array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? ($result['message'] ?? 'Done') : ($result['error'] ?? 'Failed'));
        header("Location: $to");
        exit;
    }

    private function csrf(string $back): void
    {
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'Invalid request');
            header("Location: $back");
            exit;
        }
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
