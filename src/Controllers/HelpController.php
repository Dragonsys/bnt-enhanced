<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\MarkdownRenderer;

/**
 * /help: the Player Guide (docs/PLAYER_GUIDE.md), and /help/<name>: the other documents in docs/ (rounds-and-modes is
 * docs/ROUNDS_AND_MODES.md), shown in the game's own style to visitors and players alike. Links between the documents
 * stay on the site, so the help players read is the same text the repository keeps up to date.
 */
class HelpController
{
    private string $docsDir;

    public function __construct(
        private Session $session,
        private Ship $shipModel,
        private array $config,
        ?string $docsDir = null
    ) {
        $this->docsDir = $docsDir ?? dirname(__DIR__, 2) . '/docs';
    }

    public function index(): void
    {
        $this->show('player-guide');
    }

    public function show(string $name): void
    {
        $file = self::fileFor($name);
        $path = $file !== null ? $this->docsDir . '/' . $file : null;
        $markdown = $path !== null && is_file($path) ? (string)file_get_contents($path) : '';
        if ($markdown === '') {
            http_response_code(404);
        }
        $docTitle = preg_match('/^#\s+(.+?)\s*$/m', $markdown, $m) ? trim(str_replace(['`', '*'], '', $m[1])) : 'Player Guide';
        $isGuide = $file === 'PLAYER_GUIDE.md';
        $ship = $this->session->isLoggedIn() ? ($this->shipModel->find((int)$this->session->getUserId()) ?: null) : null;
        $guide = (new MarkdownRenderer(fn(string $target) => $this->link($target)))->render($markdown);

        $session = $this->session;
        $config = $this->config;
        $title = $docTitle . ' - BlackNova Traders';
        $showHeader = true;
        ob_start();
        include __DIR__ . '/../Views/help.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** docs/ file for a /help/<name> page: lower case and hyphens only, so nothing outside docs/ can be named. */
    public static function fileFor(string $name): ?string
    {
        return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) ? strtoupper(str_replace('-', '_', $name)) . '.md' : null;
    }

    /** The /help page for a docs/ file name (PLAYER_GUIDE.md is /help itself). */
    public static function pathFor(string $file): string
    {
        return $file === 'PLAYER_GUIDE.md' ? '/help' : '/help/' . strtolower(str_replace('_', '-', substr($file, 0, -3)));
    }

    /**
     * Where a link in a document goes: anchors and web links as written; other documents in docs/ to their /help page;
     * any other file in the repository to the published source, if there is one; anything else is shown as text.
     */
    private function link(string $target): ?string
    {
        if (str_starts_with($target, '#') || preg_match('~^https?://~', $target)) {
            return $target;
        }
        if (!preg_match('~^(?:\./)?((?:\.\./)?[\w./-]+?)(#[\w-]+)?$~', $target, $m) || str_contains(substr($m[1], 3), '..')) {
            return null;
        }
        // Targets are relative to docs/: "X.md", "../README.md".
        $path = str_starts_with($m[1], '../') ? substr($m[1], 3) : 'docs/' . $m[1];
        $anchor = $m[2] ?? '';
        if (preg_match('~^docs/([A-Z0-9_]+\.md)$~', $path, $d) && is_file($this->docsDir . '/' . $d[1])) {
            return self::pathFor($d[1]) . $anchor;
        }
        $source = rtrim((string)($this->config['game']['source_url'] ?? ''), '/');
        return str_starts_with($source, 'https://github.com/') ? $source . '/blob/main/' . $path . $anchor : null;
    }
}
