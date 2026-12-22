<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\Migrator;

/**
 * Admin -> Database lists and applies the migrations. A new install loads database/schema.sql through the web
 * installer instead (public/setup/, SetupController).
 */
class DatabaseAdminController
{
    public function __construct(
        private Migrator $migrator,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    // ------------------------------------------------------------------ Admin -> Database

    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $status = $this->migrator->status();
        $results = $this->session->get('migration_results') ?? [];
        $this->session->remove('migration_results');
        $this->render('admin_database', [
            'status' => $status,
            'pending' => count(array_filter($status, fn($m) => !$m['applied'])),
            'untracked' => $this->migrator->untracked(),
            'results' => $results,
            'serverVersion' => $this->migrator->serverVersion(),
            'serverTooOld' => $this->migrator->serverTooOld(),
            'openTransactions' => $this->migrator->openTransactions(),
            'title' => 'Database - Admin',
        ]);
    }

    public function migrate(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/database');
            exit;
        }
        // A slow migration (or one waiting for a lock) may outlast the default 30 seconds.
        @set_time_limit(300);
        $only = trim((string)($_POST['name'] ?? ''));
        $result = $this->migrator->migrate($only !== '' ? $only : null);
        $this->session->set('migration_results', $result['results']);
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /admin/database');
        exit;
    }

    /** POST /admin/database/terminate: end one long-open connection that is listed on the page, so a migration can get its lock. */
    public function terminate(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/database');
            exit;
        }
        $result = $this->migrator->terminate((int)($_POST['pid'] ?? 0));
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /admin/database');
        exit;
    }

    // ------------------------------------------------------------------ helpers

    private function render(string $view, array $data, int $status = 200): void
    {
        http_response_code($status);
        $session = $this->session;
        $config = $this->config;
        $showHeader = false;
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        echo ob_get_clean();
    }
}
