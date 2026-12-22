<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Database;
use BNT\Core\Session;
use BNT\Services\GameSettings;
use BNT\Services\MissionService;

/**
 * Admin -> Missions (GitHub issue #292): switch each goal mission on or off, set the goal and the reward of its three
 * tiers, change its name and text, and set the smallest trade that counts for the Trader mission. Every saved change goes
 * to the admin log (the PHP error log, the same "BNT admin edit" lines as the player editor).
 */
class MissionAdminController
{
    private const SETTING = 'missions.trader_min_value';

    public function __construct(
        private MissionService $missions,
        private Database $db,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    /** GET /admin/missions */
    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $effective = $this->missions->effective();
        $defaults = [];
        foreach (array_keys($effective) as $key) {
            $defaults[$key] = $this->missions->defaults($key);
        }
        $this->render('admin_missions', [
            'effective' => $effective, 'defaults' => $defaults, 'available' => $this->missions->available(),
            'settingsAvailable' => $this->missions->settingsAvailable(), 'missionsOn' => $this->missions->enabled(),
            'traderMinimum' => $this->missions->traderMinimum(), 'traderMinimumDefault' => (int)($this->fileDefaults()['missions']['trader_min_value'] ?? 1000),
            'limits' => ['name' => MissionService::NAME_MAX, 'text' => MissionService::TEXT_MAX],
            'title' => 'Missions - Admin',
        ]);
    }

    /** POST /admin/missions/settings  {trader_min_value} */
    public function saveSettings(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/missions');
        $check = GameSettings::validate(self::SETTING, $_POST['trader_min_value'] ?? '');
        if (!$check['ok']) {
            $this->back('/admin/missions', ['success' => false, 'error' => 'Nothing saved. ' . $check['error'] . '.']);
        }
        $old = $this->missions->traderMinimum();
        $new = (int)$check['value'];
        if ($new === $old) {
            $this->back('/admin/missions', ['success' => true, 'message' => 'No changes']);
        }
        if ($new === (int)($this->fileDefaults()['missions']['trader_min_value'] ?? 1000)) {
            GameSettings::reset($this->db, self::SETTING);   // the config file's value again
        } else {
            GameSettings::set($this->db, self::SETTING, $new);
        }
        $this->log('missions', ["trader_min_value: $old -> $new"]);
        $this->back('/admin/missions', ['success' => true, 'message' => 'A trade now has to move at least ' . number_format($new) . ' credits to count for the Trader mission.']);
    }

    /** POST /admin/missions/:key  {enabled, name, text, goals[], rewards[]} */
    public function save(string $key): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/missions');
        $result = $this->missions->save($key, [
            'enabled' => $_POST['enabled'] ?? '', 'name' => $_POST['name'] ?? '', 'text' => $_POST['text'] ?? '',
            'goals' => $_POST['goals'] ?? [], 'rewards' => $_POST['rewards'] ?? [],
        ]);
        if ($result['success']) {
            $this->log("mission $key", $result['changes'] ?? []);
        }
        $this->back('/admin/missions#mission-' . rawurlencode($key), $result);
    }

    /** POST /admin/missions/:key/reset */
    public function reset(string $key): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf('/admin/missions');
        $result = $this->missions->reset($key);
        if ($result['success']) {
            $this->log("mission $key", $result['changes'] ?? []);
        }
        $this->back('/admin/missions#mission-' . rawurlencode($key), $result);
    }

    /** One line in the PHP error log per saved change, like the player editor's; control characters cannot forge extra lines. */
    private function log(string $what, array $changes): void
    {
        if (!$changes) {
            return;
        }
        $line = sprintf('BNT admin edit: %s by admin from %s: %s', $what, $_SERVER['REMOTE_ADDR'] ?? 'unknown', implode('; ', $changes));
        error_log((string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $line));
    }

    /** The config file's values, before any change made on Admin -> Settings. */
    private function fileDefaults(): array
    {
        return require dirname(__DIR__, 2) . '/config/config.php';
    }

    private function back(string $to, array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? ($result['message'] ?? 'Done') : ($result['error'] ?? 'Failed'));
        header("Location: $to");
        exit;
    }

    private function csrf(string $back): void
    {
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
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
