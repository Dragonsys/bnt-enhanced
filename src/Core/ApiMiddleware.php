<?php

declare(strict_types=1);

namespace BNT\Core;

class ApiMiddleware
{
    public function __construct(
        private ApiAuth $apiAuth,
        private ?RateLimiter $rateLimiter = null,
        private array $config = []
    ) {}

    private ?\BNT\Services\BanService $bans = null;

    /** Banned accounts are refused even with a valid token. */
    public function setBans(\BNT\Services\BanService $bans): void
    {
        $this->bans = $bans;
    }
    
    /**
     * Middleware to require API authentication
     */
    public function requireAuth(): ?array
    {
        $token = $this->apiAuth->getTokenFromRequest();
        
        if (!$token) {
            ApiResponse::unauthorized('API token required');
            return null;
        }
        
        $ship = $this->apiAuth->validateToken($token);
        
        if (!$ship && $this->apiAuth->lastFailure() === 'password_change') {
            ApiResponse::error('The game administrator requires a new password for this account. Change it on the website first.', 'PASSWORD_CHANGE_REQUIRED', 403);
            return null;
        }
        if (!$ship) {
            ApiResponse::unauthorized($this->apiAuth->lastFailure() === 'npc_source'
                ? 'NPC token refused: this call did not come from the game\'s LLM worker (no valid worker key, and '
                    . 'the address ' . (string)($_SERVER['REMOTE_ADDR'] ?? '?') . ' is not in npc.worker_ips)'
                : 'Invalid or expired API token');
            return null;
        }

        if ($this->bans && ($ban = $this->bans->activeFor((int)$ship['ship_id'], null))) {
            ApiResponse::error(\BNT\Services\BanService::describe($ban), 'BANNED', 403);
            return null;
        }
        
        // Token bucket per API token: 60/min for players, 30/min for NPCs by default.
        if ($this->rateLimiter !== null) {
            $limit = !empty($ship['is_npc'])
                ? (int)($this->config['api']['rate_limit_npc_per_min'] ?? 30)
                : (int)($this->config['api']['rate_limit_player_per_min'] ?? 60);
            $key = $this->apiAuth->currentTokenHash() ?? ('ship:' . $ship['ship_id']);
            $decision = $this->rateLimiter->consume($key, $limit);
            header('X-RateLimit-Limit: ' . $decision['limit']);
            if (!$decision['allowed']) {
                ApiResponse::tooManyRequests($decision['retry_after'], $decision['limit']);
                return null;
            }
            header('X-RateLimit-Remaining: ' . $decision['remaining']);
        }

        return $ship;
    }
    
    /**
     * Middleware to handle CORS
     */
    public function handleCors(): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '*';
        
        // In production, specify allowed origins
        // $allowedOrigins = ['https://yourdomain.com'];
        // if (in_array($origin, $allowedOrigins)) {
        //     header("Access-Control-Allow-Origin: $origin");
        // }
        
        header("Access-Control-Allow-Origin: $origin");
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Max-Age: 86400');
        
        // Handle preflight requests
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(200);
            exit;
        }
    }
}

