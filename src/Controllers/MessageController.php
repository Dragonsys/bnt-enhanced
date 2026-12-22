<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\Message;
use BNT\Services\ContactService;
use BNT\Services\MessagingService;

class MessageController
{
    public function __construct(
        private Ship $shipModel,
        private Message $messageModel,
        private Session $session,
        private MessagingService $messaging,
        private array $config,
        private ?ContactService $contacts = null
    ) {}

    private function requireAuth(): ?array
    {
        if (!$this->session->isLoggedIn()) {
            header('Location: /');
            exit;
        }

        $shipId = $this->session->getUserId();
        $ship = $this->shipModel->find($shipId);

        if (!$ship) {
            $this->session->logout();
            header('Location: /');
            exit;
        }

        return $ship;
    }

    /**
     * Show inbox
     */
    public function inbox(): void
    {
        $ship = $this->requireAuth();

        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;
        $offset = ($page - 1) * $perPage;

        $messages = $this->messageModel->getInbox((int)$ship['ship_id'], $perPage, $offset);
        $stats = $this->messageModel->getStatistics((int)$ship['ship_id']);

        $session = $this->session;
        $data = compact('ship', 'messages', 'stats', 'page', 'session');

        ob_start();
        include __DIR__ . '/../Views/messages_inbox.php';
        echo ob_get_clean();
    }

    /**
     * Show sent messages
     */
    public function sent(): void
    {
        $ship = $this->requireAuth();

        $page = max(1, (int)($_GET['page'] ?? 1));
        $perPage = 25;
        $offset = ($page - 1) * $perPage;

        $messages = $this->messageModel->getSent((int)$ship['ship_id'], $perPage, $offset);
        $stats = $this->messageModel->getStatistics((int)$ship['ship_id']);

        $session = $this->session;
        $data = compact('ship', 'messages', 'stats', 'page', 'session');

        ob_start();
        include __DIR__ . '/../Views/messages_sent.php';
        echo ob_get_clean();
    }

    /**
     * Show compose form
     */
    public function compose(): void
    {
        $ship = $this->requireAuth();

        $replyTo = isset($_GET['reply']) ? (int)$_GET['reply'] : null;
        $recipientName = $_GET['to'] ?? $_GET['recipient'] ?? '';   // the profile's Send Message link uses "recipient"
        $recipientName = is_string($recipientName) ? $recipientName : '';

        $originalMessage = null;
        if ($replyTo) {
            $originalMessage = $this->messageModel->find($replyTo);
            if ($originalMessage && (int)$originalMessage['recipient_id'] === (int)$ship['ship_id'] && !$originalMessage['deleted_by_recipient']) {
                $recipientName = $originalMessage['sender_name'];
            } else {
                $originalMessage = null;   // only messages in your own inbox can be quoted
            }
        }

        $stats = $this->messageModel->getStatistics((int)$ship['ship_id']);

        $session = $this->session;
        $contacts = array_values(array_filter(
            $this->contacts ? $this->contacts->contacts((int)$ship['ship_id']) : [],
            static fn(array $c): bool => !$c['destroyed']
        ));
        $contactsAvailable = $this->contacts !== null && $this->contacts->available();
        $data = compact('ship', 'stats', 'recipientName', 'originalMessage', 'contacts', 'contactsAvailable', 'session');

        ob_start();
        include __DIR__ . '/../Views/messages_compose.php';
        echo ob_get_clean();
    }

    /**
     * Send message
     */
    public function send(): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /messages/compose');
            exit;
        }

        $recipientName = trim($_POST['recipient'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $body = trim($_POST['body'] ?? '');
        $back = '/messages/compose?to=' . urlencode($recipientName);

        if ($recipientName === '') {
            $this->session->set('error', 'Recipient is required');
            header('Location: /messages/compose');
            exit;
        }

        if ($subject === '') {
            $this->session->set('error', 'Subject is required');
            header('Location: ' . $back);
            exit;
        }

        $recipient = $this->shipModel->findByName($recipientName);
        if (!$recipient || !empty($recipient['ship_destroyed'])) {
            $this->session->set('error', 'Player not found');
            header('Location: ' . $back);
            exit;
        }

        // The same rules as the API: length limits, profanity filter, messages per hour, no messages to yourself.
        $result = $this->messaging->send($ship, (int)$recipient['ship_id'], $body, $subject);
        if (!$result['success']) {
            $this->session->set('error', $result['error']);
            header('Location: ' . $back);
            exit;
        }

        $this->session->set('message', "Message sent to {$recipient['character_name']}");
        header('Location: /messages/sent');
        exit;
    }

    /**
     * View message
     */
    public function view(int $messageId): void
    {
        $ship = $this->requireAuth();

        // Check if player can view this message
        if (!$this->messageModel->canView($messageId, (int)$ship['ship_id'])) {
            $this->session->set('error', 'Message not found');
            header('Location: /messages');
            exit;
        }

        $message = $this->messageModel->find($messageId);

        if (!$message) {
            $this->session->set('error', 'Message not found');
            header('Location: /messages');
            exit;
        }

        // Mark as read if recipient is viewing
        if ((int)$message['recipient_id'] === (int)$ship['ship_id'] && !$message['is_read']) {
            $this->messageModel->markAsRead($messageId, (int)$ship['ship_id']);
        }

        $stats = $this->messageModel->getStatistics((int)$ship['ship_id']);
        $isRecipient = (int)$message['recipient_id'] === (int)$ship['ship_id'];

        $session = $this->session;
        $data = compact('ship', 'message', 'stats', 'isRecipient', 'session');

        ob_start();
        include __DIR__ . '/../Views/messages_view.php';
        echo ob_get_clean();
    }

    /**
     * Delete message
     */
    public function delete(int $messageId): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /messages');
            exit;
        }

        if (!$this->messageModel->canView($messageId, (int)$ship['ship_id'])) {
            $this->session->set('error', 'Message not found');
            header('Location: /messages');
            exit;
        }

        $message = $this->messageModel->find($messageId);
        $isSender = $message && (int)$message['sender_id'] === (int)$ship['ship_id'];

        $this->messageModel->delete($messageId, (int)$ship['ship_id'], $isSender);

        $this->session->set('message', 'Message deleted');

        header('Location: ' . (($_POST['return_to'] ?? '') === 'sent' ? '/messages/sent' : '/messages'));
        exit;
    }

    /**
     * Delete the messages ticked on the Inbox or Sent page. Each side hides them for itself, like the single delete;
     * ids that are not in the signed-in player's list are ignored.
     */
    public function deleteSelected(): void
    {
        $ship = $this->requireAuth();

        $folder = ($_POST['return_to'] ?? '') === 'sent' ? 'sent' : 'inbox';
        $back = $folder === 'sent' ? '/messages/sent' : '/messages';

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: ' . $back);
            exit;
        }

        $ids = Message::cleanIds($_POST['ids'] ?? null);
        if ($ids === []) {
            $this->session->set('error', 'No messages selected');
            header('Location: ' . $back);
            exit;
        }
        if (count($ids) > Message::MAX_BULK_IDS) {
            $this->session->set('error', 'Too many messages selected (at most ' . Message::MAX_BULK_IDS . ' at a time)');
            header('Location: ' . $back);
            exit;
        }

        $deleted = $this->messageModel->deleteMany($ids, (int)$ship['ship_id'], $folder);
        if ($deleted === 0) {
            $this->session->set('error', 'No messages deleted');
        } else {
            $this->session->set('message', $deleted === 1 ? '1 message deleted' : "$deleted messages deleted");
        }

        header('Location: ' . $back);
        exit;
    }

    /**
     * Mark all as read
     */
    public function markAllRead(): void
    {
        $ship = $this->requireAuth();

        // Verify CSRF
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /messages');
            exit;
        }

        $this->messageModel->markAllAsRead((int)$ship['ship_id']);

        $this->session->set('message', 'All messages marked as read');
        header('Location: /messages');
        exit;
    }
}
