<?php
declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Models\Ship;
use BNT\Models\IBank;
use BNT\Core\Session;

class IBankController
{
    public function __construct(
        private Ship $shipModel,
        private IBank $ibankModel,
        private Session $session,
        private array $config
    ) {}

    private ?\BNT\Services\PlanetCreditTransfer $planetCredits = null;

    public function setPlanetCredits(\BNT\Services\PlanetCreditTransfer $planetCredits): void
    {
        $this->planetCredits = $planetCredits;
    }

    /**
     * Display IGB main page
     */
    public function index(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Get current player's ship
        $ship = $this->shipModel->find($playerId);
        if (!$ship) {
            $this->session->set('error', 'Ship not found');
            header('Location: /');
            exit;
        }

        // Get bank account
        $account = $this->ibankModel->getAccount($playerId);
        if (!$account) {
            $this->session->set('error', 'Bank account not found');
            header('Location: /main');
            exit;
        }

        // Calculate loan limit
        $bank = IBank::settings($this->config);
        $netWorth = IBank::netWorth((int)$ship['score'], $bank['min_net_worth']);
        $loanLimit = IBank::calculateLoanLimit($netWorth, $bank['loan_limit']);
        $availableLoan = max(0, $loanLimit - (int)$account['loan']);

        // Render view
        $this->render('ibank', [
            'ship' => $ship,
            'account' => $account,
            'netWorth' => $netWorth,
            'loanLimit' => $loanLimit,
            'availableLoan' => $availableLoan,
            'bank' => $bank,
            'planetCredits' => $this->planetCredits?->overview((int)$playerId),
            'config' => $this->config,
            'session' => $this->session,
            'title' => 'Intergalactic Bank',
            'showHeader' => true
        ]);
    }

    /**
     * Process deposit
     */
    public function deposit(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }

        // Get amount
        $amount = (int)($_POST['amount'] ?? 0);

        // Process deposit
        $result = $this->ibankModel->deposit($playerId, $amount);

        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /ibank');
        exit;
    }

    /**
     * Process withdrawal
     */
    public function withdraw(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }

        // Get amount
        $amount = (int)($_POST['amount'] ?? 0);

        // Process withdrawal
        $result = $this->ibankModel->withdraw($playerId, $amount);

        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /ibank');
        exit;
    }

    /**
     * Process transfer
     */
    public function transfer(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }

        // Get recipient and amount
        $recipientName = trim($_POST['recipient'] ?? '');
        $amount = (int)($_POST['amount'] ?? 0);

        if (empty($recipientName)) {
            $this->session->set('error', 'Recipient name required');
            header('Location: /ibank');
            exit;
        }

        // Find recipient
        $recipient = $this->shipModel->findByName($recipientName);
        if (!$recipient) {
            $this->session->set('error', 'Player not found');
            header('Location: /ibank');
            exit;
        }

        // Process transfer
        $result = $this->ibankModel->transfer(
            $playerId,
            (int)$recipient['ship_id'],
            $amount,
            IBank::settings($this->config)['transfer_fee']
        );

        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /ibank');
        exit;
    }

    /**
     * Process loan
     */
    public function loan(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }

        // Get amount
        $amount = (int)($_POST['amount'] ?? 0);

        // Process loan
        $bank = IBank::settings($this->config);
        $result = $this->ibankModel->takeLoan(
            $playerId,
            $amount,
            $bank['loan_fee'],
            $bank['loan_limit'],
            $bank['min_net_worth']
        );

        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /ibank');
        exit;
    }

    /**
     * Process loan repayment
     */
    public function repay(): void
    {
        // Require authentication
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }

        // Validate CSRF token
        $submittedToken = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($submittedToken)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }

        // Get amount
        $amount = (int)($_POST['amount'] ?? 0);

        // Process repayment
        $result = $this->ibankModel->repayLoan($playerId, $amount);

        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }

        header('Location: /ibank');
        exit;
    }

    /**
     * Move credits from one of your planets to another (issue #157)
     */
    public function planetMove(): void
    {
        $playerId = $this->planetCreditsGuard();
        $result = $this->planetCredits->move(
            $playerId,
            (int)($_POST['from_planet'] ?? 0),
            (int)($_POST['to_planet'] ?? 0),
            (int)($_POST['amount'] ?? 0)
        );
        $this->finish($result);
    }

    /**
     * Sweep credits from all your planets with a base into one planet (issue #157)
     */
    public function planetSweep(): void
    {
        $playerId = $this->planetCreditsGuard();
        $min = trim((string)($_POST['min'] ?? ''));
        $max = trim((string)($_POST['max'] ?? ''));
        $result = $this->planetCredits->sweep(
            $playerId,
            (int)($_POST['to_planet'] ?? 0),
            $min !== '' ? (int)$min : null,
            $max !== '' ? (int)$max : null
        );
        $this->finish($result);
    }

    /** Sign-in and CSRF checks for the planet credit forms; returns the ship id. */
    private function planetCreditsGuard(): int
    {
        $playerId = $this->session->getUserId();
        if (!$playerId) {
            header('Location: /');
            exit;
        }
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '') || $this->planetCredits === null) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /ibank');
            exit;
        }
        return (int)$playerId;
    }

    private function finish(array $result): void
    {
        if ($result['success']) {
            $this->session->set('message', $result['message']);
        } else {
            $this->session->set('error', $result['error']);
        }
        header('Location: /ibank');
        exit;
    }

    /**
     * Render a view
     */
    private function render(string $view, array $data = []): void
    {
        extract($data);
        ob_start();
        include __DIR__ . '/../Views/' . $view . '.php';
        $content = ob_get_clean();
        include __DIR__ . '/../Views/layout.php';
    }
}
