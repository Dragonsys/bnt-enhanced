<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\AdminAuth;
use BNT\Core\Session;
use BNT\Services\ContactRequestService;

/** Admin -> Contact (GitHub issue #266): the inbox of player requests, to read, answer, mark done or open again. */
class ContactAdminController
{
    public function __construct(
        private ContactRequestService $contact,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config
    ) {}

    /** GET /admin/contact?show=open|done|all */
    public function index(): void
    {
        $this->adminAuth->requireAuth();
        $show = in_array($_GET['show'] ?? 'open', ['open', 'done', 'all'], true) ? (string)($_GET['show'] ?? 'open') : 'open';
        $this->render('admin_contact', [
            'available' => $this->contact->available(), 'show' => $show, 'requests' => $this->contact->inbox($show),
            'counts' => $this->contact->counts(), 'categories' => ContactRequestService::CATEGORIES, 'title' => 'Contact - Admin',
        ]);
    }

    /** GET /admin/contact/:id (opening a request marks it read) */
    public function show(int $id): void
    {
        $this->adminAuth->requireAuth();
        $request = $this->contact->find($id);
        if (!$request) {
            $this->back('/admin/contact', ['success' => false, 'error' => 'That request was not found.']);
        }
        $this->contact->markRead($id);
        $this->render('admin_contact_view', [
            'request' => $request, 'categories' => ContactRequestService::CATEGORIES, 'messageMax' => ContactRequestService::MESSAGE_MAX,
            'title' => 'Contact request - Admin',
        ]);
    }

    /** POST /admin/contact/:id/reply  {reply, close} */
    public function reply(int $id): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf("/admin/contact/$id");
        $result = $this->contact->reply($id, (string)($_POST['reply'] ?? ''), !empty($_POST['close']));
        $this->back($result['success'] && !empty($_POST['close']) ? '/admin/contact' : "/admin/contact/$id", $result);
    }

    /** POST /admin/contact/:id/:action  (done | reopen) */
    public function status(int $id, string $action): void
    {
        $this->adminAuth->requireAuth();
        $this->csrf("/admin/contact/$id");
        if (!in_array($action, ['done', 'reopen'], true) || !$this->contact->setStatus($id, $action === 'done')) {
            $this->back('/admin/contact', ['success' => false, 'error' => 'That request was not found.']);
        }
        $this->back($action === 'done' ? '/admin/contact' : "/admin/contact/$id", ['success' => true, 'message' => $action === 'done' ? 'Marked done.' : 'Opened again.']);
    }

    private function back(string $to, array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? ($result['message'] ?? 'Done') : ($result['error'] ?? 'Failed'));
        header("Location: $to");
        exit;
    }

    private function csrf(string $back): void
    {
        if (!$this->session->validateCsrfToken((string)($_POST['csrf_token'] ?? ''))) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header("Location: $back");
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
