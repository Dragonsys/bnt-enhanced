<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\ArtImages;
use BNT\Core\Session;
use BNT\Services\PerformanceMetrics;

/**
 * Admin -> Images (issue #166, part 2): replace the game's pictures with your own, one slot at a time, and restore the
 * shipped ones. The checking, re-encoding and storing is ArtImages; this is the page and its two actions.
 */
class ArtAdminController
{
    public function __construct(
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $art = ArtImages::default();
        $engine = ArtImages::engine();
        $this->render('admin_images', [
            'slots' => $art->describe(),
            'engine' => $engine,
            'dir' => $art->dir(),
            'dirError' => $engine === null ? null : $art->prepareDir(),
            'uploadLimit' => self::uploadLimit(),
            'title' => 'Images - Admin',
        ]);
    }

    public function upload(string $slot): void
    {
        $this->adminAuth->requireAuth();
        // A file larger than post_max_size arrives as an empty request, with no token to check.
        if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $this->back(false, 'The file is larger than this server accepts (' . self::uploadLimit() . ').', $slot);
        }
        $this->csrf($slot);
        if (!ArtImages::isSlot($slot)) {
            $this->back(false, 'There is no such picture slot.');
        }
        $file = $_FILES['picture'] ?? null;
        $code = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($code !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
            $this->back(false, match ($code) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than this server accepts (' . self::uploadLimit() . ').',
                UPLOAD_ERR_NO_FILE => 'Choose a picture file first.',
                default => 'The upload failed. Try again.',
            }, $slot);
        }
        $label = ArtImages::SLOTS[$slot]['label'];
        $result = ArtImages::default()->store($slot, (string)$file['tmp_name']);
        if (!$result['ok']) {
            $this->back(false, $label . ': ' . $result['error'], $slot);
        }
        error_log(sprintf('BNT admin image: uploaded %s (%s %dx%d, stored %d bytes) by admin from %s', $slot, $result['type'],
            $result['width'], $result['height'], $result['bytes'], $_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $this->back(true, sprintf('%s replaced (stored as a %d x %d WebP picture).', $label, $result['width'], $result['height']), $slot);
    }

    public function restore(string $slot): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf($slot);
        if (!ArtImages::isSlot($slot)) {
            $this->back(false, 'There is no such picture slot.');
        }
        $label = ArtImages::SLOTS[$slot]['label'];
        if (!ArtImages::default()->restore($slot)) {
            $this->back(false, $label . ' already shows the original picture.', $slot);
        }
        error_log(sprintf('BNT admin image: restored the original %s by admin from %s', $slot, $_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $this->back(true, $label . ': the original picture is back.', $slot);
    }

    /** The largest upload this server takes: the game's own limit or PHP's, whichever is smaller. */
    public static function uploadLimit(): string
    {
        $bytes = fn(string $v): int => (int)$v * match (strtolower(substr(trim($v), -1))) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
        $limits = array_filter([ArtImages::MAX_BYTES, $bytes((string)ini_get('upload_max_filesize')), $bytes((string)ini_get('post_max_size'))], fn($b) => $b > 0);
        return PerformanceMetrics::bytes(min($limits));
    }

    // ------------------------------------------------------------------ helpers

    private function back(bool $ok, string $text, string $slot = ''): never
    {
        $this->session->set($ok ? 'message' : 'error', $text);
        header('Location: /admin/images' . (ArtImages::isSlot($slot) ? '#slot-' . $slot : ''));
        exit;
    }

    private function csrf(string $slot): void
    {
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->back(false, 'That page had expired. Reload it and try again.', $slot);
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
