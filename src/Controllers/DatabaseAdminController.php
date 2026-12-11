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
            'title' => 'Database - Admin',
        ]);
    }

    public function migrate(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'Invalid request');
            header('Location: /admin/database');
            exit;
        }
        $only = trim((string)($_POST['name'] ?? ''));
        $result = $this->migrator->migrate($only !== '' ? $only : null);
        $this->session->set('migration_results', $result['results']);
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
