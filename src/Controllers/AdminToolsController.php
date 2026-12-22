<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Database;
use BNT\Core\LocalConfig;
use BNT\Core\Session;
use BNT\Services\AnnouncementService;
use BNT\Services\BanService;
use BNT\Services\GameSettings;
use BNT\Services\MaintenanceMode;

/** Admin pages for bans, announcements, maintenance mode and game settings. */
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
            'recent' => $this->announcements->recent(), 'levels' => AnnouncementService::LEVELS, 'durations' => AnnouncementService::DURATIONS,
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

    // ------------------------------------------------------------------ settings

    public function settings(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_settings', [
            'groups' => GameSettings::GROUPS, 'overrides' => GameSettings::overrides($this->db),
            'defaults' => $this->defaults(), 'title' => 'Settings - Admin',
        ]);
    }

    /** Save one group of settings. A value equal to the config file's default removes the change. */
    public function saveSettings(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/settings');
        $group = (string)($_POST['group'] ?? '');
        $posted = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
        $back = '/admin/settings#' . rawurlencode($group);
        $specs = GameSettings::specs();
        $defaults = $this->defaults();
        $values = [];
        $errors = [];
        foreach ($posted as $key => $input) {
            if (!isset($specs[$key]) || $specs[$key]['group'] !== $group) {
                continue;
            }
            $check = GameSettings::validate((string)$key, $input);
            if ($check['ok']) {
                $values[$key] = $check['value'];
            } else {
                $errors[] = $check['error'];
            }
        }
        if ($errors) {
            $this->back($back, ['success' => false, 'error' => 'Nothing saved. ' . implode('. ', $errors) . '.']);
        }
        $changed = [];
        foreach ($values as $key => $value) {
            if (GameSettings::display($key, $value) === GameSettings::display($key, GameSettings::get($this->config, $key))) {
                continue;   // unchanged
            }
            if (GameSettings::display($key, $value) === GameSettings::display($key, GameSettings::get($defaults, $key))) {
                GameSettings::reset($this->db, $key);
            } else {
                GameSettings::set($this->db, $key, $value);
            }
            $changed[] = $specs[$key]['label'] . ' = ' . GameSettings::display($key, $value) . ($specs[$key]['type'] === 'pct' ? '%' : '');
        }
        $this->back($back, $changed
            ? ['success' => true, 'message' => 'Saved: ' . implode('; ', $changed)]
            : ['success' => true, 'message' => 'No changes']);
    }

    public function resetSetting(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/settings');
        $key = (string)($_POST['reset'] ?? '');
        $spec = GameSettings::specs()[$key] ?? null;
        if ($spec === null) {
            $this->back('/admin/settings', ['success' => false, 'error' => 'Unknown setting']);
        }
        GameSettings::reset($this->db, $key);
        $this->back('/admin/settings#' . rawurlencode($spec['group']), ['success' => true, 'message' => "{$spec['label']} is back to its default"]);
    }

    /** The config file's values, before any change made here. */
    /**
     * Admin -> Settings -> Admin password: what scripts/set_admin_password.php does, without a shell. Needs the current
     * password; saves the new hash in config/local.php. Refused while ADMIN_PASSWORD_HASH is set, which would win.
     */
    public function changePassword(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/settings');
        $back = '/admin/settings#admin-password';
        $min = (int)($this->config['security']['password_min_length'] ?? 8);
        $max = (int)($this->config['security']['password_max_length'] ?? 72);
        $new = (string)($_POST['new_password'] ?? '');
        if (self::passwordFromEnvironment()) {
            $this->back($back, ['success' => false, 'error' => 'The admin password comes from the ADMIN_PASSWORD_HASH environment variable on this server, so it can only be changed there.']);
        }
        if (!$this->adminAuth->verifyPassword((string)($_POST['current_password'] ?? ''))) {
            $this->back($back, ['success' => false, 'error' => 'The current admin password is wrong: nothing was changed.']);
        }
        if (strlen($new) < $min || strlen($new) > $max) {
            $this->back($back, ['success' => false, 'error' => "The new admin password must be $min to $max characters."]);
        }
        if ($new !== (string)($_POST['confirm_password'] ?? '')) {
            $this->back($back, ['success' => false, 'error' => 'The two new passwords do not match.']);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $saved = LocalConfig::save(['security' => ['admin_password' => $hash]]);
        if (!$saved['ok']) {
            // Only the line to add, not the whole file (it holds the database password).
            $this->back($back, ['success' => false, 'error' => $saved['error'] . ' Nothing was changed. To set it by hand, put this in the '
                . "'security' section of config/local.php: 'admin_password' => '$hash',"]);
        }
        $this->back($back, ['success' => true, 'message' => 'Admin password changed. Use the new one next time you sign in.']);
    }

    /** True while ADMIN_PASSWORD_HASH is set, which overrides the password saved in config/local.php. */
    public static function passwordFromEnvironment(): bool
    {
        return (string)getenv('ADMIN_PASSWORD_HASH') !== '';
    }

    private function defaults(): array
    {
        return require dirname(__DIR__, 2) . '/config/config.php';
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
            $this->session->set('error', 'That page had expired. Reload it and try again.');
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
