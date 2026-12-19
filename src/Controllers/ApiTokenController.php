<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiAuth;
use BNT\Core\Session;
use BNT\Models\Ship;

/**
 * The API token page (GitHub issue #270): a signed-in player makes named API tokens for their own apps and scripts,
 * sees when each was made and last used, and revokes one or all of them. A new token is shown once, on the page the
 * creating form returns; only its hash is stored. API rate limits are unchanged. Linked from the Status page.
 */
class ApiTokenController
{
    public function __construct(
        private Ship $shipModel,
        private ApiAuth $apiAuth,
        private Session $session,
        private array $config
    ) {}

    private function requireShip(): array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }
        $ship = $this->shipModel->find((int)$this->session->getUserId());
        if (!$ship) {
            header('Location: /');
            exit;
        }
        return $ship;
    }

    private function requirePost(): array
    {
        $ship = $this->requireShip();
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->back('error', 'Invalid request');
        }
        return $ship;
    }

    private function back(string $kind, string $text): never
    {
        $this->session->set($kind, $text);
        header('Location: /settings/api-tokens');
        exit;
    }

    /** The most unexpired tokens a player may hold (api.max_tokens_per_player). */
    public function cap(): int
    {
        return max(1, (int)($this->config['api']['max_tokens_per_player'] ?? 10));
    }

    /** GET /settings/api-tokens */
    public function index(): void
    {
        $this->render($this->requireShip(), null);
    }

    /** POST /settings/api-tokens: make a token and show it once (the response is not stored or cached). */
    public function create(): void
    {
        $ship = $this->requirePost();
        $result = $this->apiAuth->createNamedToken((int)$ship['ship_id'], (string)($_POST['name'] ?? ''), $this->cap());
        if (!$result['ok']) {
            $this->back('error', $result['error']);
        }
        $this->render($ship, $result);
    }

    /** POST /settings/api-tokens/:id/revoke */
    public function revoke(int $tokenId): void
    {
        $ship = $this->requirePost();
        if ($this->apiAuth->revokeTokenById((int)$ship['ship_id'], $tokenId)) {
            $this->back('message', 'The token was revoked. Anything still using it is signed out.');
        }
        $this->back('error', 'That token was not found.');
    }

    /** POST /settings/api-tokens/revoke-all */
    public function revokeAll(): void
    {
        $ship = $this->requirePost();
        $this->apiAuth->revokeAllTokens((int)$ship['ship_id']);
        $this->back('message', 'All your API tokens were revoked.');
    }

    private function render(array $ship, ?array $newToken): void
    {
        header('Cache-Control: no-store');
        $tokens = $this->apiAuth->getShipTokens((int)$ship['ship_id']);
        $cap = $this->cap();
        $session = $this->session;
        $title = 'API Tokens - BlackNova Traders';
        $showHeader = true;
        $nameMax = ApiAuth::NAME_MAX;

        extract(compact('ship', 'tokens', 'cap', 'newToken', 'nameMax', 'session', 'title', 'showHeader'));
        ob_start();
        include __DIR__ . '/../Views/api_tokens.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }
}
