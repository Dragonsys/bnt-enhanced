<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Services\ContactRequestService;

/**
 * The Contact the admin page (GitHub issue #266): a signed-in player sends the admin a request and reads the answers to
 * their earlier ones. The daily limit is ContactRequestService's. Linked from the Status page and the Player Guide page.
 */
class ContactRequestController
{
    use SignedInShip;

    public function __construct(
        private Ship $shipModel,
        private ContactRequestService $contact,
        private Session $session,
        private array $config
    ) {}

    /** GET /contact-admin */
    public function index(): void
    {
        $ship = $this->requireShip();
        $form = $this->session->get('contact_form');
        $this->session->remove('contact_form');
        $this->render($ship, is_array($form) ? $form : []);
    }

    /** POST /contact-admin  {category, subject, message} */
    public function send(): void
    {
        $ship = $this->requireShip();
        if (!$this->csrfValid()) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /contact-admin');
            exit;
        }
        $category = (string)($_POST['category'] ?? '');
        $subject = (string)($_POST['subject'] ?? '');
        $message = (string)($_POST['message'] ?? '');
        $result = $this->contact->submit($ship, $category, $subject, $message);
        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
            $this->session->set('contact_form', ['category' => $category, 'subject' => $subject, 'message' => $message]);   // what was typed is kept
        }
        header('Location: /contact-admin');
        exit;
    }

    private function render(array $ship, array $form): void
    {
        $shipId = (int)$ship['ship_id'];
        $enabled = $this->contact->enabled();
        $available = $this->contact->available();
        $limit = $this->contact->dailyLimit();
        $sent = $enabled && $available ? $this->contact->sentToday($shipId) : 0;
        $requests = $this->contact->forShip($shipId);
        $categories = ContactRequestService::CATEGORIES;
        $subjectMax = ContactRequestService::SUBJECT_MAX;
        $messageMax = ContactRequestService::MESSAGE_MAX;
        $isNpc = !empty($ship['is_npc']);
        $session = $this->session;
        $config = $this->config;
        $title = 'Contact the admin - BlackNova Traders';
        $showHeader = true;

        extract(compact('ship', 'form', 'enabled', 'available', 'limit', 'sent', 'requests', 'categories', 'subjectMax', 'messageMax', 'isNpc',
            'session', 'config', 'title', 'showHeader'));
        ob_start();
        include __DIR__ . '/../Views/contact_admin.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }
}
