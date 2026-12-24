<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Services\LotteryService;

/** The galaxy lottery over REST (issue #137): the same rules and prices as the Lottery page (LotteryService). */
class ApiLotteryController extends ApiBaseController
{
    public function __construct(private LotteryService $lottery, ApiMiddleware $middleware)
    {
        $this->middleware = $middleware;
    }

    /**
     * GET /game/lottery: `open` is true while the lottery runs (`closed_reason` says why not), `npc` is true for an NPC ship (which
     * cannot buy). `draws` has one entry per kind (`weekly`, `mega`): the pot, when it is drawn (ISO 8601), this ship's ticket
     * `price`, the tickets it `held`, the `max` per captain, how many it can still buy (`room`), and the tickets sold so far. `recent` lists the latest settled draws, newest first.
     */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $reason = $this->lottery->closedReason();
        $draws = (object)[];
        $recent = [];
        if ($reason === null) {
            $o = $this->lottery->overview((int)$ship['ship_id'], (int)($ship['score'] ?? 0));
            $draws = [];
            foreach ($o['kinds'] as $kind => $d) {
                $draws[$kind] = ['draw_id' => $d['draw_id'], 'pot' => $d['pot'], 'draws_at' => $d['draws_at']->format('c'), 'price' => $d['price'],
                    'held' => $d['held'], 'max' => $d['max'], 'room' => $d['room'], 'tickets_sold' => $d['tickets_sold']];
            }
            foreach ($o['recent'] as $r) {
                $recent[] = ['kind' => $r['kind'], 'period' => $r['period'], 'drawn_at' => $r['drawn_at']->format('c'), 'rolled_over' => $r['rolled_over'],
                    'pot' => $r['pot'], 'tickets_sold' => $r['tickets_sold'], 'winner' => $r['winner_name'], 'prize' => $r['prize']];
            }
        }
        ApiResponse::success([
            'open' => $reason === null,
            'closed_reason' => $reason,
            'npc' => !empty($ship['is_npc']),
            'payout_pct' => $this->lottery->payoutPct(),
            'draws' => $draws,
            'recent' => $recent,
        ]);
    }

    /**
     * POST /game/lottery/buy  {kind: "weekly"|"mega", quantity}. Errors: NOT_FOUND 404 (no such lottery), INVALID 400 (no quantity),
     * LIMIT_REACHED 400 (over the per-draw limit), INSUFFICIENT_CREDITS 400, LOTTERY_OFF 400 (switched off or an Ironman round),
     * FORBIDDEN 403 (NPC ship) and UPDATE_NEEDED 409 (the database update add_lottery is not applied).
     */
    public function buy(): void
    {
        $ship = $this->requireAuth();
        $body = $this->body();
        $result = $this->lottery->buy((int)$ship['ship_id'], (string)($body['kind'] ?? ''), $this->intParam($body, 'quantity'));
        $this->respond($result);
    }
}
