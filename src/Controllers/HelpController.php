<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\MarkdownRenderer;

/**
 * /help: the Player Guide (docs/PLAYER_GUIDE.md), shown in the game's own style to visitors and players alike, so the
 * help players read is the same document the repository keeps up to date.
 */
class HelpController
{
    public function __construct(
        private Session $session,
        private Ship $shipModel,
        private array $config,
        private ?string $guidePath = null
    ) {}

    public function index(): void
    {
        $path = $this->guidePath ?? dirname(__DIR__, 2) . '/docs/PLAYER_GUIDE.md';
        $markdown = is_file($path) ? (string)file_get_contents($path) : '';
        if ($markdown === '') {
            http_response_code(404);
        }
        $ship = $this->session->isLoggedIn() ? ($this->shipModel->find((int)$this->session->getUserId()) ?: null) : null;
        $guide = (new MarkdownRenderer(fn(string $target) => $this->link($target)))->render($markdown);

        $session = $this->session;
        $config = $this->config;
        $title = 'Player Guide - BlackNova Traders';
        $showHeader = true;
        ob_start();
        include __DIR__ . '/../Views/help.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** Anchors stay on the page; other documents link to the published source; anything else is shown as text. */
    private function link(string $target): ?string
    {
        if (str_starts_with($target, '#') || preg_match('~^https?://~', $target)) {
            return $target;
        }
        if (preg_match('~^([A-Z0-9_]+\.md)(#[\w-]+)?$~i', $target, $m)) {
            $source = rtrim((string)($this->config['game']['source_url'] ?? ''), '/');
            return str_starts_with($source, 'https://github.com/') ? $source . '/blob/main/docs/' . $m[1] . ($m[2] ?? '') : null;
        }
        return null;
    }
}
