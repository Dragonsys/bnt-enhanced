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
    
    /**
     * POST /api/v1/auth/login
     * Login and get API token
     */
    public function login(): void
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
        
        $ship = $this->shipModel->authenticate($email, $password);
        
        if (!$ship) {
            ApiResponse::error('Invalid email or password', 'INVALID_CREDENTIALS', 401);
        }

        if ($this->bans && ($ban = $this->bans->activeFor((int)$ship['ship_id'], $_SERVER['REMOTE_ADDR'] ?? null))) {
            ApiResponse::error(\BNT\Services\BanService::describe($ban), 'BANNED', 403);
        }
        
        // An admin made this player choose a new password (issue #269): no token is issued until it has been changed.
        if (!empty($ship['must_change_password'])) {
            ApiResponse::error('The game administrator requires a new password for this account. Change it on the website first.', 'PASSWORD_CHANGE_REQUIRED', 403);
        }

        $restart = null;
        if ($ship['ship_destroyed']) {
            // Escape pod, free rebuild for a small ship, or gone: Ship::restartAfterDestruction decides.
            $restart = $this->shipModel->restartAfterDestruction($ship, $this->config);
            if ($restart['outcome'] === 'gone') {
                ApiResponse::error(trim('Ship destroyed. Please create a new account. ' . $restart['note']), 'SHIP_DESTROYED', 403);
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

