<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\BackupService;
use BNT\Services\PerformanceMetrics;

/** Admin -> Performance (server metrics) and Admin -> Backups (back up, download, upload and restore the game). */
class ServerAdminController
{
    /** What an admin types to confirm a restore. */
    public const CONFIRM = 'RESTORE';

    public function __construct(
        private Session $session,
        private AdminAuth $adminAuth,
        private PerformanceMetrics $metrics,
        private BackupService $backups,
        private array $config
    ) {}

    public function performance(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_performance', ['report' => $this->metrics->report(), 'title' => 'Performance - Admin']);
    }

    // ------------------------------------------------------------------ backups

    public function backups(): void
    {
        $this->adminAuth->requireAuth();
        $this->render('admin_backups', [
            'backups' => $this->backups->list(), 'dir' => $this->backups->dir(), 'dirError' => $this->backups->prepareDir(),
            'autoHours' => (int)($this->config['backup']['auto_hours'] ?? 24), 'keep' => (int)($this->config['backup']['keep'] ?? 7),
            'uploadLimit' => self::uploadLimit(), 'confirmWord' => self::CONFIRM, 'title' => 'Backups - Admin',
        ]);
    }

    public function create(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        @set_time_limit(0);
        $this->back($this->backups->create('manual', (string)($_POST['note'] ?? '')));
    }

    public function download(string $name): void
    {
        $this->adminAuth->requireAuth();
        $path = $this->backups->path($name);
        if ($path === null) {
            $this->back(['success' => false, 'error' => 'No such backup']);
        }
        @set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        readfile($path);
        exit;
    }

    public function upload(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        $file = $_FILES['backup'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $why = match ($file['error'] ?? UPLOAD_ERR_NO_FILE) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts (' . self::uploadLimit() . ')',
                UPLOAD_ERR_NO_FILE => 'Choose a backup file first',
                default => 'The upload failed',
            };
            $this->back(['success' => false, 'error' => $why]);
        }
        @set_time_limit(0);
        $this->back($this->backups->import((string)$file['tmp_name']));
    }

    public function restore(string $name): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        if (trim((string)($_POST['confirm'] ?? '')) !== self::CONFIRM) {
            $this->back(['success' => false, 'error' => 'Nothing restored: type ' . self::CONFIRM . ' to confirm']);
        }
        @set_time_limit(0);
        $this->back($this->backups->restore($name));
    }

    public function delete(string $name): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        $this->back($this->backups->delete($name));
    }

    /** The largest upload PHP accepts here (the smaller of upload_max_filesize and post_max_size). */
    public static function uploadLimit(): string
    {
        $bytes = fn(string $v): int => (int)$v * match (strtolower(substr(trim($v), -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
        $limits = array_filter([$bytes((string)ini_get('upload_max_filesize')), $bytes((string)ini_get('post_max_size'))], fn($b) => $b > 0);
        return $limits ? PerformanceMetrics::bytes(min($limits)) : 'no limit';
    }

    // ------------------------------------------------------------------ helpers

    private function back(array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? ($result['message'] ?? 'Done') : ($result['error'] ?? 'Failed'));
        header('Location: /admin/backups');
        exit;
    }

    private function csrf(): void
    {
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->back(['success' => false, 'error' => 'That page had expired. Reload it and try again.']);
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
