<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\GameList;
use BNT\Services\GameListing;
use BNT\Services\GameListRegistrar;

/**
 * Admin -> Game list (GitHub issue #164): the opt-in to the public game list, the description, whether the player counts
 * are shown, the list's address and the game's own public address. Saving registers the game with the list (or removes it)
 * after the save has committed, and Register again tries once more. A request that fails never blocks a save: the page shows
 * what the list said. The protocol is RealmForge's docs/GAME_LIST.md; the listing file itself is GameListing.
 */
class GameListAdminController
{
    public function __construct(
        private GameList $list,
        private GameListing $listing,
        private GameListRegistrar $registrar,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    /** GET /admin/game-list */
    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $this->page($this->list->settings());
    }

    /** POST /admin/game-list  {enabled, description, show_players, show_active, list_url, app_url} */
    public function save(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        $check = $this->list->validate($_POST);
        if (!$check['ok']) {
            // Nothing is stored; the form comes back with what was typed.
            http_response_code(422);
            $this->page($check['values'] + ['saved_at' => null], 'Nothing saved. ' . implode(' ', $check['errors']));
            return;
        }
        $old = $this->list->settings();
        $oldAddress = $this->list->address($old);
        $this->list->save($check['values']);   // committed before anything is sent: the list reads the game's own listing
        $new = $this->list->settings();
        $this->log($old, $new);

        // After the save: on or saved while on registers (the list refreshes its entry); turned off tells the list it was on.
        $result = null;
        if ($new['enabled']) {
            $address = $this->list->address($new);
            $result = $this->registrar->send('register', $this->list->listUrl($new), $address['url'], $address['reason']);
        } elseif ($old['enabled']) {
            $result = $this->registrar->send('unregister', $this->list->listUrl($old), $oldAddress['url'], $oldAddress['reason']);
        }
        $this->flash(true, 'Saved.' . ($result !== null ? ' ' . GameList::describe($result) : ''));
    }

    /** POST /admin/game-list/register: try the list again; refused with a note while the game is not listed. */
    public function registerAgain(): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf();
        $s = $this->list->settings();
        if (!$this->list->isListed($s)) {
            $this->flash(false, 'The game is not listed, so there is nothing to register. Turn "List this game" on and save first.');
        }
        $address = $this->list->address($s);
        $result = $this->registrar->send('register', $this->list->listUrl($s), $address['url'], $address['reason']);
        $this->flash($result['kind'] === 'answered', GameList::describe($result));
    }

    /** @param array<string, mixed> $values the settings to show (the saved ones, or what a refused form held) */
    private function page(array $values, ?string $error = null): void
    {
        $saved = $this->list->settings();
        $listed = $this->list->isListed($saved);
        $address = $this->list->address($saved);
        $listingUrl = $this->list->listingUrl($saved, $_SERVER);
        $listing = $listed ? $this->listing->build($_SERVER) : null;
        $game = $this->listing->game();
        $result = $this->list->result();
        $listUrl = $this->list->listUrl($saved);
        $this->render('admin_game_list', [
            'values' => $values, 'error' => $error, 'listed' => $listed, 'address' => $address, 'listingUrl' => $listingUrl,
            'listingJson' => $listing !== null ? json_encode($listing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'listingBlocked' => $listed ? $this->listing->why($_SERVER) : null,
            'result' => $result, 'resultText' => $result !== null ? GameList::describe($result) : null,
            'resultLink' => $result !== null && GameList::isListedOnList($result) && $result['list'] === $listUrl
                ? $listUrl . '/' . GameList::ENGINE_KEY . ($game !== null ? '/' . $game['key'] : '') : null,
            'listUrl' => $listUrl, 'defaultList' => GameList::DEFAULT_LIST,
            'configAddress' => (string)($this->config['app_url'] ?? ''),
            'limits' => ['description' => GameList::DESCRIPTION_MAX],
            'title' => 'Game list - Admin',
        ]);
    }

    /** One line in the PHP error log per saved change, like the other admin pages; control characters cannot forge extra lines. */
    private function log(array $old, array $new): void
    {
        $changes = [];
        foreach (['enabled', 'show_players', 'show_active', 'list_url', 'app_url'] as $key) {
            if ($old[$key] !== $new[$key]) {
                $changes[] = $key . ': ' . var_export($old[$key], true) . ' -> ' . var_export($new[$key], true);
            }
        }
        if ($old['description'] !== $new['description']) {
            $changes[] = 'description changed';
        }
        if ($changes) {
            $line = sprintf('BNT admin edit: game list by admin from %s: %s', $_SERVER['REMOTE_ADDR'] ?? 'unknown', implode('; ', $changes));
            error_log((string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $line));
        }
    }

    private function flash(bool $ok, string $text): never
    {
        $this->session->set($ok ? 'message' : 'error', $text);
        header('Location: /admin/game-list');
        exit;
    }

    private function csrf(): void
    {
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/game-list');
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
