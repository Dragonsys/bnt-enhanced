<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\Migrator;

/**
 * Database setup without a terminal: /setup installs database/schema.sql on an empty database (admin password
 * required, refused once any table exists), and Admin -> Database lists and applies the migrations.
 */
class DatabaseAdminController
{
    private string $connectError = '';

    public function __construct(
        private Migrator $migrator,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    // ------------------------------------------------------------------ /setup

    public function setup(): void
    {
        $state = $this->setupState();
        $this->render('setup', ['state' => $state, 'title' => 'Database setup - BlackNova Traders'], $state === 'error' ? 503 : 200);
    }

    public function install(): void
    {
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'Invalid request, please try again');
            header('Location: /setup');
            exit;
        }
        $state = $this->setupState();
        if ($state !== 'empty') {
            $this->render('setup', ['state' => $state, 'title' => 'Database setup - BlackNova Traders'], $state === 'error' ? 503 : 409);
            return;
        }
        if (!$this->adminAuth->authenticate((string)($_POST['password'] ?? ''))) {
            $this->session->set('error', 'Invalid admin password');
            header('Location: /setup');
            exit;
        }
        $result = $this->migrator->install();
        $this->render('setup', [
            'state' => $result['success'] ? 'installed' : 'empty', 'result' => $result, 'title' => 'Database setup - BlackNova Traders',
        ], $result['success'] ? 200 : 500);
    }

    /** empty (ready to install), installed (refuse), or error (cannot reach the database). */
    private function setupState(): string
    {
        try {
            return $this->migrator->schemaInstalled() ? 'installed' : 'empty';
        } catch (\Throwable $e) {
            $this->connectError = $e->getMessage();
            return 'error';
        }
    }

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
        $connectError = $this->connectError;
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        echo ob_get_clean();
    }
}
