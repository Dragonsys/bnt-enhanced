<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\ShipType;

class AuthController
{
    public function __construct(
        private Ship $shipModel,
        private Session $session,
        private array $config
    ) {}

    private ?\BNT\Services\BanService $bans = null;

    /** Asymmetric Factions: a new captain is put on a side. */
    private ?\BNT\Services\AsymmetricFactions $factions = null;

    public function setFactions(\BNT\Services\AsymmetricFactions $factions): void
    {
        $this->factions = $factions;
    }

    /** The front page's "From the Courier" box: the latest Courier headlines. */
    private ?\BNT\Models\News $news = null;

    public function setNews(\BNT\Models\News $news): void
    {
        $this->news = $news;
    }

    public function setBans(\BNT\Services\BanService $bans): void
    {
        $this->bans = $bans;
    }

    /** Wrong passwords are counted per address and per account (issue #336); without it sign-in is not limited. */
    private ?\BNT\Services\LoginThrottle $throttle = null;

    public function setLoginThrottle(\BNT\Services\LoginThrottle $throttle): void
    {
        $this->throttle = $throttle;
    }

    public function showLogin(): string
    {
        if ($this->session->isLoggedIn()) {
            header('Location: /main');
            exit;
        }

        $session = $this->session;
        $courierHeadlines = $this->news ? array_column($this->news->recent(3, 'journalist'), 'headline') : [];
        ob_start();
        include __DIR__ . '/../Views/login.php';
        return ob_get_clean();
    }

    public function login(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /');
            exit;
        }

        $email = filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL);
        $password = $_POST['password'] ?? '';

        if (!$email || !$password) {
            $this->session->set('error', 'Email and password are required');
            header('Location: /');
            exit;
        }

        // Used-up limit: refuse before the password is looked at, so more guessing gets nothing.
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $retry = $this->throttle ? $this->throttle->playerRetryAfter((string)$email, $ip) : 0;
        if ($retry > 0) {
            $this->session->set('error', \BNT\Services\LoginThrottle::message($retry));
            header('Location: /');
            exit;
        }

        $ship = $this->shipModel->authenticate($email, $password);

        if (!$ship) {
            $this->throttle?->playerFailed((string)$email, $ip);
            $this->session->set('error', 'Invalid email or password');
            header('Location: /');
            exit;
        }
        $this->throttle?->playerSucceeded((string)$email);

        if ($this->bans && ($ban = $this->bans->activeFor((int)$ship['ship_id'], $_SERVER['REMOTE_ADDR'] ?? null))) {
            $this->session->set('error', \BNT\Services\BanService::describe($ban));
            header('Location: /');
            exit;
        }

        // Ironman: an eliminated player signs in to the Fallen Commander page (start over, or watch the round).
        if ($ship['ship_destroyed'] && !empty($ship['eliminated_at'])) {
            $this->session->setUserId((int)$ship['ship_id']);
            header('Location: /fallen');
            exit;
        }

        if ($ship['ship_destroyed']) {
            // Escape pod, free rebuild for a small ship, or gone: Ship::restartAfterDestruction decides.
            $restart = $this->shipModel->restartAfterDestruction($ship, $this->config);
            if ($restart['outcome'] === 'gone') {
                // No pod and no free rebuild: the ship is gone, but the captain starts over on this account (issue #328).
                // The start-over page shows the message and the note about the free rebuild wait.
                $this->session->setUserId((int)$ship['ship_id']);
                header('Location: /start-over');
                exit;
            }
            $this->session->set('message', $restart['message']);
        }

        $this->session->setUserId((int)$ship['ship_id']);
        header('Location: /main');
        exit;
    }

    public function register(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /');
            exit;
        }

        $email = filter_input(INPUT_POST, 'email', FILTER_SANITIZE_EMAIL);
        $password = $_POST['password'] ?? '';
        $characterName = htmlspecialchars(trim($_POST['character_name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $shipType = $_POST['ship_type'] ?? ShipType::BALANCED;

        // Validation
        if (!ShipType::isValid($shipType)) {
            $shipType = ShipType::BALANCED;
        }

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->session->set('error', 'Valid email is required');
            header('Location: /');
            exit;
        }

        if (strlen($password) < $this->config['security']['password_min_length']) {
            $this->session->set('error', 'Password must be at least ' . $this->config['security']['password_min_length'] . ' characters');
            header('Location: /');
            exit;
        }

        if (!$characterName || strlen($characterName) < 3) {
            $this->session->set('error', 'Character name must be at least 3 characters');
            header('Location: /');
            exit;
        }

        // Check if email exists
        if ($this->shipModel->findByEmail($email)) {
            $this->session->set('error', 'Email already registered');
            header('Location: /');
            exit;
        }

        // Check if character name exists
        if ($this->shipModel->findByName($characterName)) {
            $this->session->set('error', 'Character name already taken');
            header('Location: /');
            exit;
        }

        try {
            $shipId = $this->shipModel->register(
                $email,
                $password,
                $characterName,
                $this->config['game'],
                $shipType
            );
            $this->shipModel->recordSignup($shipId, $_SERVER['REMOTE_ADDR'] ?? null, $_SERVER['HTTP_X_DEVICE_ID'] ?? ($_POST['device_id'] ?? null));
            $side = $this->factions?->assign($shipId);

            $shipTypeName = ShipType::getInfo($shipType)['name'];
            $this->session->setUserId($shipId);
            $this->session->set('message', "Welcome to BlackNova Traders! Your {$shipTypeName} is ready for launch."
                . ($side ? ' You fly for ' . \BNT\Services\AsymmetricFactions::SIDES[$side] . '.' : ''));
            header('Location: /main');
            exit;
        } catch (\Exception $e) {
            $this->session->set('error', 'Registration failed. Please try again.');
            header('Location: /');
            exit;
        }
    }

    public function logout(): void
    {
        $shipId = $this->session->getUserId();
        if ($shipId !== null) {
            \BNT\Services\Docking::undock($this->shipModel->getDb(), $shipId);   // a captain who logs out is no longer docked
        }
        $this->session->logout();
        header('Location: /');
        exit;
    }
}
