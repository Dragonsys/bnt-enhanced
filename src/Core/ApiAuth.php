<?php

declare(strict_types=1);

namespace BNT\Core;

use BNT\Models\Ship;

class ApiAuth
{
    private const TOKEN_LENGTH = 64;
    private const TOKEN_EXPIRY_DAYS = 90; // 90 days expiry
    
    public function __construct(
        private Database $db,
        private Ship $shipModel
    ) {}
    
    /**
     * Generate a new API token for a user
     */
    public function generateToken(int $shipId, string $tokenName = 'Mobile App', ?int $expiryDays = null): array
    {
        // Generate secure random token
        $token = bin2hex(random_bytes(self::TOKEN_LENGTH));
        $tokenHash = hash('sha256', $token);
        
        // Calculate expiry
        $expiresAt = date('Y-m-d H:i:s', strtotime('+' . ($expiryDays ?? self::TOKEN_EXPIRY_DAYS) . ' days'));
        
        // Store token hash in database
        $this->db->execute(
            'INSERT INTO api_tokens (ship_id, token_hash, token_name, expires_at) 
             VALUES (:ship_id, :token_hash, :token_name, :expires_at)',
            [
                'ship_id' => $shipId,
                'token_hash' => $tokenHash,
                'token_name' => $tokenName,
                'expires_at' => $expiresAt
            ]
        );
        
        return [
            'token' => $token,
            'expires_at' => $expiresAt,
            'token_name' => $tokenName
        ];
    }
    
    /**
     * Validate API token and return ship data
     */
    public function validateToken(string $token): ?array
    {
        $tokenHash = hash('sha256', $token);
        
        $tokenData = $this->db->fetchOne(
            'SELECT *, (last_used_at IS NULL OR last_used_at < NOW() - INTERVAL \'1 minute\') AS last_used_stale
             FROM api_tokens WHERE token_hash = :hash AND expires_at > NOW()',
            ['hash' => $tokenHash]
        );
        
        $this->lastFailure = null;
        if (!$tokenData) {
            $this->lastFailure = 'unknown';
            return null;
        }
        
        // Update the last-used time, at most once a minute per token (the token page shows it; no write on every call).
        if (filter_var($tokenData['last_used_stale'], FILTER_VALIDATE_BOOLEAN)) {
            $this->db->execute(
                'UPDATE api_tokens SET last_used_at = NOW() WHERE token_id = :id',
                ['id' => $tokenData['token_id']]
            );
        }
        
        // Get ship data
        $ship = $this->shipModel->find((int)$tokenData['ship_id']);
        
        if (!$ship || $ship['ship_destroyed']) {
            $this->lastFailure = 'destroyed';
            return null;
        }

        // An admin made this player choose a new password (issue #269): their tokens were revoked, and none counts until
        // the password has been changed.
        if (!empty($ship['must_change_password'])) {
            $this->lastFailure = 'password_change';
            return null;
        }

        // NPC tokens are only honoured from the worker's source addresses.
        if (!empty($ship['is_npc']) && !$this->npcSourceAllowed()) {
            $this->lastFailure = 'npc_source';
            return null;
        }

        if (($ship['protection_state'] ?? 'none') !== 'none') {
            $this->shipModel->markActive((int)$ship['ship_id']);
        }
        $this->shipModel->touchLastSeen((int)$ship['ship_id']);
        $this->currentTokenHash = $tokenHash;
        return $ship;
    }
    
    /**
     * May an NPC token be used from here? Yes when the call carries the worker key (X-NPC-Worker-Key, kept in
     * npc_settings and sent by the game's own LLM worker), which works through proxies such as Cloudflare and on shared
     * hosts; or when it comes from npc.worker_ips (default loopback) or the server's own address. An empty
     * npc.worker_ips turns NPC tokens off altogether.
     */
    private function npcSourceAllowed(): bool
    {
        $allowed = $this->allowedNpcIps ?? ['127.0.0.1', '::1'];
        if ($allowed === []) {
            return false;
        }
        $given = (string)($_SERVER['HTTP_X_NPC_WORKER_KEY'] ?? '');
        if (strlen($given) >= 32) {
            $key = (string)(($this->db->fetchOne("SELECT value FROM npc_settings WHERE key = 'worker_key'") ?: [])['value'] ?? '');
            if (strlen($key) >= 32 && hash_equals($key, $given)) {
                return true;
            }
        }
        $from = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return in_array($from, $allowed, true) || ($from !== '' && $from === (string)($_SERVER['SERVER_ADDR'] ?? ''));
    }

    public function setNpcWorkerIps(array $ips): void
    {
        $this->allowedNpcIps = array_values($ips);
    }

    private ?array $allowedNpcIps = null;
    private ?string $lastFailure = null;

    /** Why the last validateToken() call refused: unknown, destroyed, password_change or npc_source (null when it passed). */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }
    private ?string $currentTokenHash = null;

    /** Hash of the token that authenticated this request (rate-limit bucket key). */
    public function currentTokenHash(): ?string
    {
        return $this->currentTokenHash;
    }

    /**
     * Get token from request headers
     */
    public function getTokenFromRequest(): ?string
    {
        // Check Authorization header: "Bearer <token>"
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        
        if (preg_match('/Bearer\s+(.*)$/i', $authHeader, $matches)) {
            return $matches[1];
        }
        
        // Fallback: check X-API-Token header
        return $_SERVER['HTTP_X_API_TOKEN'] ?? null;
    }
    
    /**
     * Revoke a token
     */
    public function revokeToken(string $token): bool
    {
        $tokenHash = hash('sha256', $token);
        
        return $this->db->execute(
            'DELETE FROM api_tokens WHERE token_hash = :hash',
            ['hash' => $tokenHash]
        );
    }
    
    /**
     * Revoke all tokens for a ship
     */
    public function revokeAllTokens(int $shipId): bool
    {
        return $this->db->execute(
            'DELETE FROM api_tokens WHERE ship_id = :ship_id',
            ['ship_id' => $shipId]
        );
    }
    
    /** Longest token name the token page accepts. */
    public const NAME_MAX = 60;

    /** A token name as the token page stores it: trimmed, control characters and runs of spaces removed, cut to NAME_MAX. */
    public static function cleanName(string $name): string
    {
        $name = (string)preg_replace('/[\\x00-\\x1F\\x7F]+/u', ' ', $name);
        $name = trim((string)preg_replace('/\\s+/u', ' ', $name));
        return mb_substr($name, 0, self::NAME_MAX);
    }

    /** How many unexpired tokens a ship has (every kind: the page, the login API and NPC tokens count the same). */
    public function activeTokenCount(int $shipId): int
    {
        return (int)($this->db->fetchOne(
            'SELECT COUNT(*) AS n FROM api_tokens WHERE ship_id = :ship_id AND expires_at > NOW()',
            ['ship_id' => $shipId]
        )['n'] ?? 0);
    }

    /**
     * Create a named token for the token page. Fails (without creating anything) on an empty name or when the ship already
     * has $cap unexpired tokens. The token comes back once; only its hash is stored.
     * @return array{ok: bool, error?: string, token?: string, expires_at?: string, token_name?: string}
     */
    public function createNamedToken(int $shipId, string $name, int $cap): array
    {
        $name = self::cleanName($name);
        if ($name === '') {
            return ['ok' => false, 'error' => 'Give the token a name, such as the app or device that will use it.'];
        }
        if ($this->activeTokenCount($shipId) >= max(1, $cap)) {
            return ['ok' => false, 'error' => 'You already have ' . max(1, $cap) . ' tokens, the most allowed. Revoke one first.'];
        }
        return ['ok' => true] + $this->generateToken($shipId, $name);
    }

    /** Revoke one token by id, only if it belongs to $shipId. False when there was no such token of theirs. */
    public function revokeTokenById(int $shipId, int $tokenId): bool
    {
        return $this->db->query(
            'DELETE FROM api_tokens WHERE token_id = :id AND ship_id = :ship_id',
            ['id' => $tokenId, 'ship_id' => $shipId]
        )->rowCount() > 0;
    }

    /**
     * Get all tokens for a ship
     */
    public function getShipTokens(int $shipId): array
    {
        return $this->db->fetchAll(
            'SELECT token_id, token_name, last_used_at, expires_at, created_at 
             FROM api_tokens 
             WHERE ship_id = :ship_id AND expires_at > NOW()
             ORDER BY created_at DESC',
            ['ship_id' => $shipId]
        );
    }
}

