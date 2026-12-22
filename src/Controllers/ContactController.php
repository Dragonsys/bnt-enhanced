<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\ContactService;

/**
 * The Contacts page (GitHub issue #274): the captains a player saved to pick from when sending a message, and the
 * captains they blocked. Adding, removing, blocking and unblocking are POST forms behind the usual CSRF token; the
 * player profile has the same buttons and sends the player back to the profile afterwards.
 */
class ContactController
{
    use SignedInShip;

    public function __construct(
        private Ship $shipModel,
        private ContactService $contacts,
        private Session $session,
        private array $config
    ) {}

    /** GET /contacts */
    public function index(): void
    {
        $ship = $this->requireShip();
        $contacts = $this->contacts->contacts((int)$ship['ship_id']);
        $blocks = $this->contacts->blocks((int)$ship['ship_id']);
        $available = $this->contacts->available();
        $maxContacts = ContactService::MAX_CONTACTS;
        $maxBlocks = ContactService::MAX_BLOCKS;
        $session = $this->session;
        $title = 'Contacts - BlackNova Traders';
        $showHeader = true;

        extract(compact('ship', 'available', 'contacts', 'blocks', 'maxContacts', 'maxBlocks', 'session', 'title', 'showHeader'));
        ob_start();
        include __DIR__ . '/../Views/contacts.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }

    /** POST /contacts/add  {ship_id | name} */
    public function add(): void
    {
        $this->act(fn(int $me, int $target) => $this->contacts->addContact($me, $target));
    }

    /** POST /contacts/remove  {ship_id} */
    public function remove(): void
    {
        $this->act(fn(int $me, int $target) => $this->contacts->removeContact($me, $target));
    }

    /** POST /contacts/block  {ship_id | name} */
    public function block(): void
    {
        $this->act(fn(int $me, int $target) => $this->contacts->block($me, $target));
    }

    /** POST /contacts/unblock  {ship_id} */
    public function unblock(): void
    {
        $this->act(fn(int $me, int $target) => $this->contacts->unblock($me, $target));
    }

    /** Check CSRF, find the player named by ship_id or name, run the change and go back with a notice. */
    private function act(callable $change): never
    {
        $ship = $this->requireShip();
        if (!$this->csrfValid()) {
            $this->done('/contacts', 'error', 'That page had expired. Reload it and try again.');
        }
        $target = $this->targetId();
        $back = $this->backTo($target);
        if ($target <= 0) {
            $this->done($back, 'error', 'Player not found');
        }
        $result = $change((int)$ship['ship_id'], $target);
        if (!$result['success']) {
            $this->done($back, 'error', (string)$result['error']);
        }
        $this->done($back, 'message', (string)($result['message'] ?? 'Done'));
    }

    /** The posted ship_id, or the id of the player with the posted name (0 when there is none). */
    private function targetId(): int
    {
        $id = $_POST['ship_id'] ?? null;
        if (is_string($id) && ctype_digit($id)) {
            return (int)$id;
        }
        $name = $_POST['name'] ?? '';
        if (is_string($name) && trim($name) !== '') {
            $found = $this->shipModel->findByName(trim($name));
            return $found ? (int)$found['ship_id'] : 0;
        }
        return 0;
    }

    /** The profile the form was used on, when it asked to return there; otherwise the Contacts page. */
    private function backTo(int $target): string
    {
        return ($_POST['return_to'] ?? '') === 'profile' && $target > 0 ? '/player/' . $target : '/contacts';
    }

    private function done(string $to, string $kind, string $text): never
    {
        $this->session->set($kind, $text);
        header('Location: ' . $to);
        exit;
    }
}
