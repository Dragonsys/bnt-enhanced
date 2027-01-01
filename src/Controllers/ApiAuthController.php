<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiAuth;
use BNT\Core\ApiResponse;
use BNT\Core\Session;
use BNT\Models\Ship;
use BNT\Models\ShipType;

class ApiAuthController
{
    public function __construct(
        private Ship $shipModel,
        private ApiAuth $apiAuth,
        private Session $session,
        private array $config
    ) {}

    private ?\BNT\Services\BanService $bans = null;
    private ?\BNT\Core\ApiMiddleware $middleware = null;

    /** /auth/me goes through the same checks as every other authenticated call: account bans and the rate limit. */
    public function setMiddleware(\BNT\Core\ApiMiddleware $middleware): void
    {
        $this->middleware = $middleware;
    }

    /** Asymmetric Factions: a new captain is put on a side. */
    private ?\BNT\Services\AsymmetricFactions $factions = null;

    public function setFactions(\BNT\Services\AsymmetricFactions $factions): void
    {
        $this->factions = $factions;
    }

    public function setBans(\BNT\Services\BanService $bans): void
    {
        $this->bans = $bans;
    }

    /** Wrong passwords are counted per address and per account, as on the website (issue #336). */
    private ?\BNT\Services\LoginThrottle $throttle = null;

    public function setLoginThrottle(\BNT\Services\LoginThrottle $throttle): void
    {
        $this->throttle = $throttle;
    }

    /** POST /auth/start-over: a captain whose ship is gone starts over as a new captain on the same login (issue #328). */
    private ?\BNT\Services\StartOverService $startOver = null;

    public function setStartOver(\BNT\Services\StartOverService $startOver): void
    {
        $this->startOver = $startOver;
    }

    /**
     * The checks login and start-over share: email and password in the JSON body, the account not banned, no forced
     * password change. Answers the error itself (and stops) when one fails.
     */
    private function signedInShip(): array
    {
        $data = json_decode(file_get_contents('php://input'), true);
        $email = $data['email'] ?? null;
        $password = $data['password'] ?? null;

        if (!$email || !$password) {
            ApiResponse::validationError([
                'email' => 'Email is required',
                'password' => 'Password is required'
            ]);
        }

        // Used-up limit: answer 429 before the password is looked at, so more guessing gets nothing.
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $who = is_string($email) ? $email : '';
        if ($this->throttle && ($retry = $this->throttle->playerRetryAfter($who, $ip)) > 0) {
            ApiResponse::tooManyRequests($retry, $this->throttle->playerLimit());
        }

        $ship = $this->shipModel->authenticate($email, $password);

        if (!$ship) {
            $this->throttle?->playerFailed($who, $ip);
            ApiResponse::error('Invalid email or password', 'INVALID_CREDENTIALS', 401);
        }
        $this->throttle?->playerSucceeded($who);

        if ($this->bans && ($ban = $this->bans->activeFor((int)$ship['ship_id'], $_SERVER['REMOTE_ADDR'] ?? null))) {
            ApiResponse::error(\BNT\Services\BanService::describe($ban), 'BANNED', 403);
        }

        // An admin made this player choose a new password (issue #269): no token is issued until it has been changed.
        if (!empty($ship['must_change_password'])) {
            ApiResponse::error('The game administrator requires a new password for this account. Change it on the website first.', 'PASSWORD_CHANGE_REQUIRED', 403);
        }
        return $ship;
    }

    /**
     * POST /api/v1/auth/login
     * Login and get API token
     */
    public function login(): void
    {
        $ship = $this->signedInShip();

        $restart = null;
        if ($ship['ship_destroyed']) {
            // Escape pod, free rebuild for a small ship, or gone: Ship::restartAfterDestruction decides.
            $restart = $this->shipModel->restartAfterDestruction($ship, $this->config);
            if ($restart['outcome'] === 'gone') {
                if (!empty($ship['eliminated_at'])) {
                    // Sudden Death / Ironman: the website's Fallen Commander page has the cooldown and the restart.
                    ApiResponse::error('Your ship was destroyed in a Sudden Death round. Sign in on the website to see when you can start over.', 'SHIP_DESTROYED', 403);
                }
                // No escape pod and no free rebuild: the captain starts over on this account with POST /auth/start-over (issue #328).
                ApiResponse::error(trim($restart['message'] . ' ' . $restart['note']), 'SHIP_DESTROYED', 403, ['start_over' => '/api/v1/auth/start-over']);
            }

            // Reload ship after respawn
            $ship = $this->shipModel->find((int)$ship['ship_id']);
        }
        
        // Generate API token
        $tokenData = $this->apiAuth->generateToken((int)$ship['ship_id'], 'iPhone App');
        
        // Remove sensitive data
        unset($ship['password_hash']);
        
        $response = [
            'token' => $tokenData['token'],
            'expires_at' => $tokenData['expires_at'],
            'ship' => $ship
        ];
        // A ship that was destroyed started over at this sign-in: 'pod' (escape pod) or 'rebuild' (free rebuild of a small ship).
        if ($restart !== null) {
            $response['restart'] = ['type' => $restart['outcome'], 'message' => $restart['message']];
        }
        ApiResponse::success($response);
    }
    
    /**
     * POST /api/v1/auth/start-over
     * Start over as a brand-new captain after the ship was destroyed with no escape pod and no free rebuild (login answers
     * SHIP_DESTROYED with this path). Takes the sign-in credentials, a new character_name and a ship_type, and answers like
     * login, with a token for the new ship. A destroyed ship has no token, so the credentials are what proves who is asking.
     */
    public function startOver(): void
    {
        $ship = $this->signedInShip();
        $data = json_decode(file_get_contents('php://input'), true);
        $shipType = is_string($data['ship_type'] ?? null) ? $data['ship_type'] : ShipType::BALANCED;
        $characterName = is_string($data['character_name'] ?? null) ? $data['character_name'] : null;
        if ($this->startOver === null) {
            ApiResponse::error('Starting over is not available', 'NOT_AVAILABLE', 503);
        }
        if (!$characterName || strlen($characterName) < 3) {
            ApiResponse::validationError(['character_name' => 'Character name must be at least 3 characters']);
        }

        $result = $this->startOver->startOver((int)$ship['ship_id'], $characterName, $shipType, $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_X_DEVICE_ID'] ?? null);
        if (!$result['success']) {
            $code = $result['code'] ?? 'START_OVER_REFUSED';
            if ($code === 'INVALID_NAME') {
                ApiResponse::validationError(['character_name' => $result['error']]);
            }
            ApiResponse::error($result['error'], $code, $code === 'BANNED' ? 403 : 409);
        }

        $ship = $this->shipModel->find((int)$result['ship_id']);
        $tokenData = $this->apiAuth->generateToken((int)$ship['ship_id'], 'iPhone App');
        unset($ship['password_hash']);
        ApiResponse::success([
            'token' => $tokenData['token'],
            'expires_at' => $tokenData['expires_at'],
            'ship' => $ship,
            'restart' => ['type' => $result['outcome'], 'message' => $result['message']],
        ]);
    }

    /**
     * POST /api/v1/auth/register
     * Register new account and get API token
     */
    public function register(): void
    {
        $data = json_decode(file_get_contents('php://input'), true);
        
        $email = $data['email'] ?? null;
        $password = $data['password'] ?? null;
        $characterName = $data['character_name'] ?? null;
        $shipType = $data['ship_type'] ?? ShipType::BALANCED;
        
        // Validation
        $errors = [];
        
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Valid email is required';
        }
        
        if (!$password || strlen($password) < $this->config['security']['password_min_length']) {
            $errors['password'] = 'Password must be at least ' . $this->config['security']['password_min_length'] . ' characters';
        }
        
        if (!$characterName || strlen($characterName) < 3) {
            $errors['character_name'] = 'Character name must be at least 3 characters';
        }
        
        if (!ShipType::isValid($shipType)) {
            $shipType = ShipType::BALANCED;
        }
        
        if (!empty($errors)) {
            ApiResponse::validationError($errors);
        }
        
        // Check duplicates
        if ($this->shipModel->findByEmail($email)) {
            ApiResponse::error('Email already registered', 'EMAIL_EXISTS', 409);
        }
        
        if ($this->shipModel->findByName($characterName)) {
            ApiResponse::error('Character name already taken', 'NAME_EXISTS', 409);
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
            $this->factions?->assign($shipId);
            
            $ship = $this->shipModel->find($shipId);
            $tokenData = $this->apiAuth->generateToken($shipId, 'iPhone App');
            
            unset($ship['password_hash']);
            
            ApiResponse::success([
                'token' => $tokenData['token'],
                'expires_at' => $tokenData['expires_at'],
                'ship' => $ship
            ], 'Registration successful', 201);
        } catch (\Exception $e) {
            ApiResponse::error('Registration failed', 'REGISTRATION_ERROR', 500);
        }
    }
    
    /**
     * POST /api/v1/auth/logout
     * Revoke current API token
     */
    public function logout(): void
    {
        $token = $this->apiAuth->getTokenFromRequest();
        
        if ($token) {
            $owner = $this->shipModel->getDb()->fetchOne('SELECT ship_id FROM api_tokens WHERE token_hash = :hash', ['hash' => hash('sha256', $token)]);
            if ($owner) {
                \BNT\Services\Docking::undock($this->shipModel->getDb(), (int)$owner['ship_id']);   // logged out: no longer docked
            }
            $this->apiAuth->revokeToken($token);
        }

        ApiResponse::success(null, 'Logged out successfully');
    }
    
    /**
     * GET /api/v1/auth/me
     * Get current authenticated user
     */
    public function me(): void
    {
        if ($this->middleware !== null) {
            $ship = $this->middleware->requireAuth();
            if (!$ship) {
                return;
            }
            unset($ship['password_hash']);
            ApiResponse::success(['ship' => $ship]);
        }

        $token = $this->apiAuth->getTokenFromRequest();
        
        if (!$token) {
            ApiResponse::unauthorized();
        }
        
        $ship = $this->apiAuth->validateToken($token);
        
        if (!$ship) {
            ApiResponse::unauthorized();
        }
        
        unset($ship['password_hash']);
        
        ApiResponse::success(['ship' => $ship]);
    }
}

