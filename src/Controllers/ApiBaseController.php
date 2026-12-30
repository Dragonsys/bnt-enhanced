<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;

/** Shared plumbing for the REST API controllers added with alignment/NPCs. */
abstract class ApiBaseController
{
    private const STATUS = [
        'NOT_FOUND' => 404, 'TARGET_NOT_FOUND' => 404, 'PLANET_NOT_FOUND' => 404, 'RECIPIENT_NOT_FOUND' => 404,
        'FEDSPACE_PROTECTED' => 403, 'STARBASE_NO_COMBAT' => 403, 'STARBASE_NO_DEFENCES' => 403, 'FEDSPACE_NO_DEFENCES' => 403,
        'SERVICE_REFUSED' => 403, 'NOT_OWNER' => 403, 'NOT_STARBASE' => 403, 'FORBIDDEN' => 403, 'RESTRICTED_SECTOR' => 403, 'SECTOR_DEFENDED' => 403, 'SOFA_DISABLED' => 403, 'NOT_IN_TEAM' => 403, 'WITHDRAW_LIMIT' => 403, 'TREASURY_DISABLED' => 403,
        'TRANSFER_MIN_TURNS' => 403, 'TRANSFER_TOO_LARGE' => 422, 'TRANSFER_WAIT' => 429, 'TRANSFER_WAIT_RECEIVER' => 429,
        'MESSAGE_RATE_LIMITED' => 429, 'FACTION_LOYALTY' => 403, 'PVP_OFF' => 403, 'GATE_NOT_THIS_ROUND' => 403, 'GATE_FINISHED' => 409, 'GATE_BUSY' => 409, 'GATE_COST' => 422, 'NOT_ON_PLANET' => 409, 'PROTECTED_TARGET' => 403, 'PROTECTION_CONFIRM' => 409, 'DAILY_CAP' => 429, 'NO_BASE' => 409, 'RUMOUR_LIMIT' => 429, 'STORY_REJECTED' => 422, 'UPDATE_NEEDED' => 409,
        'BLOCKED' => 409, 'CONTACT_LIMIT' => 422, 'BLOCK_LIMIT' => 422,
        'MARKET_CLOSED' => 409, 'MARKET_OFF' => 403, 'TEAM_ONLY' => 403, 'BOUNTY_REFUSED' => 403,
        'SELF_DESTRUCT_OFF' => 403, 'IRONMAN_ROUND' => 403, 'COMBAT_LOCKOUT' => 409, 'SELF_DESTRUCT_COOLDOWN' => 429,
    ];

    protected ApiMiddleware $middleware;

    protected function requireAuth(): array
    {
        $ship = $this->middleware->requireAuth();
        if (!$ship) {
            exit; // response already sent
        }
        return $ship;
    }

    /**
     * A call that uses the starbase counts as docking there, so the Federation tow waits for the ship (up to
     * starbase.tow_wait_minutes) instead of cutting an API client off mid-purchase (issue #297). Nothing happens
     * outside a starbase.
     */
    protected function dockAtStarbase(\BNT\Core\Database $db, array $ship): void
    {
        \BNT\Services\Docking::dockAtStarbase($db, (int)$ship['ship_id'], (int)$ship['sector']);
    }

    /** JSON body, falling back to form fields. */
    protected function body(): array
    {
        $raw = file_get_contents('php://input');
        $data = $raw ? json_decode($raw, true) : null;
        return is_array($data) ? $data : $_POST;
    }

    /** Drop fields that should never leave the server. */
    protected function cleanShip(array $ship): array
    {
        unset($ship['password_hash'], $ship['trade_credit_accum']);
        return $ship;
    }

    /** Send a service result as an API response. */
    protected function respond(array $result, ?string $message = null, array $data = []): void
    {
        if (!($result['success'] ?? false)) {
            $code = (string)($result['code'] ?? 'ACTION_FAILED');
            ApiResponse::error((string)($result['error'] ?? $result['text'] ?? 'Action failed'), $code, self::STATUS[$code] ?? 400,
                (array)($result['details'] ?? []));
        }
        ApiResponse::success($data + ($result['data'] ?? []), $message ?? ($result['message'] ?? $result['text'] ?? null));
    }

    /** Boolean flag from the JSON body or form. */
    protected function flag(string $key): bool
    {
        $b = $this->body();
        return !empty($b[$key]) && $b[$key] !== 'false' && $b[$key] !== '0';
    }

    protected function intParam(array $body, string $key): int
    {
        return isset($body[$key]) ? (int)$body[$key] : 0;
    }
}
