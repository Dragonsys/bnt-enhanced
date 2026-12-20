<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\Ship;
use BNT\Services\ContactService;

/**
 * Contacts and blocked players over REST (GitHub issue #274). Same account as the Contacts page. Every change names
 * the other player by `ship_id` or by exact `name` in the JSON body; each answers with the updated list.
 */
class ApiContactController extends ApiBaseController
{
    public function __construct(
        private Ship $shipModel,
        private ContactService $contacts,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /** GET /game/contacts */
    public function contacts(): void
    {
        $ship = $this->requireAuth();
        $this->requireTables();
        ApiResponse::success(['contacts' => $this->contacts->contacts((int)$ship['ship_id']), 'max' => ContactService::MAX_CONTACTS]);
    }

    /** POST /game/contacts  {ship_id | name}: save a contact */
    public function addContact(): void
    {
        $this->change(fn(int $me, int $target) => $this->contacts->addContact($me, $target), 'contacts');
    }

    /** POST /game/contacts/remove  {ship_id | name} */
    public function removeContact(): void
    {
        $this->change(fn(int $me, int $target) => $this->contacts->removeContact($me, $target), 'contacts');
    }

    /** GET /game/blocks */
    public function blocks(): void
    {
        $ship = $this->requireAuth();
        $this->requireTables();
        ApiResponse::success(['blocks' => $this->contacts->blocks((int)$ship['ship_id']), 'max' => ContactService::MAX_BLOCKS]);
    }

    /** POST /game/blocks  {ship_id | name}: block a player (also removes them from your contacts) */
    public function block(): void
    {
        $this->change(fn(int $me, int $target) => $this->contacts->block($me, $target), 'blocks');
    }

    /** POST /game/blocks/remove  {ship_id | name}: unblock a player */
    public function unblock(): void
    {
        $this->change(fn(int $me, int $target) => $this->contacts->unblock($me, $target), 'blocks');
    }

    /** UPDATE_NEEDED (409) until the database update add_contacts_blocks is applied. */
    private function requireTables(): void
    {
        if (!$this->contacts->available()) {
            $this->respond($this->contacts->updateNeeded());
        }
    }

    /** Find the player the body names, run the change and answer with the updated list ('contacts' or 'blocks'). */
    private function change(callable $change, string $list): void
    {
        $ship = $this->requireAuth();
        $this->requireTables();
        $me = (int)$ship['ship_id'];
        $b = $this->body();
        $target = 0;
        if (isset($b['ship_id']) && (is_int($b['ship_id']) || (is_string($b['ship_id']) && ctype_digit($b['ship_id'])))) {
            $target = (int)$b['ship_id'];
        } elseif (isset($b['name']) && is_string($b['name']) && trim($b['name']) !== '') {
            $found = $this->shipModel->findByName(trim($b['name']));
            $target = $found ? (int)$found['ship_id'] : 0;
            if ($target === 0) {
                ApiResponse::error('Player not found', 'TARGET_NOT_FOUND', 404);
            }
        } else {
            ApiResponse::error('Send "ship_id" (or "name") of the player', 'INVALID_REQUEST', 400);
        }
        $result = $change($me, $target);
        $data = [$list => $list === 'blocks' ? $this->contacts->blocks($me) : $this->contacts->contacts($me)];
        $this->respond($result, null, $data);
    }
}
