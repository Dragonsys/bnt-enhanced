<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Services\SelfDestructService;

/** Self-destruct over REST (issue #273): the same rules and guards as the Self-destruct page (SelfDestructService). */
class ApiSelfDestructController extends ApiBaseController
{
    public function __construct(private SelfDestructService $selfDestruct, ApiMiddleware $middleware)
    {
        $this->middleware = $middleware;
    }

    /**
     * GET /game/self-destruct: whether this ship may scuttle itself now. `allowed` is true when it may; otherwise `code` and
     * `reason` say why (the codes the POST uses) and `retry_after` is the seconds until time alone would allow it (0 when it
     * would not). `confirm_name` is what POST needs in `confirm`. Also the two limits (`combat_lockout_hours`,
     * `cooldown_days`) and what it would take away now: `planets` that would break away, `open_bounties` that would be
     * cancelled, the `bank_balance` and `loan` the IGB account would lose.
     */
    public function show(): void
    {
        $ship = $this->requireAuth();
        ApiResponse::success($this->selfDestruct->status($ship));
    }

    /**
     * POST /game/self-destruct  {confirm}: scuttle the ship and start over. `confirm` is the ship's name (the captain's name
     * when the ship has none), in any case. Errors: CONFIRMATION_REQUIRED 400 (missing or wrong name), SELF_DESTRUCT_OFF 403
     * (switched off), IRONMAN_ROUND 403 (a Sudden Death / Ironman round), FORBIDDEN 403 (NPC ship), COMBAT_LOCKOUT 409 (a fight
     * within the last `combat_lockout_hours`), SELF_DESTRUCT_COOLDOWN 429 (done lately, see `cooldown_days`), SHIP_DESTROYED 400,
     * and UPDATE_NEEDED 409 (the database update add_self_destruct is not applied). A refusal for time carries
     * `details.retry_after` in seconds. On success `data` says how many planets broke away, how many bounties were cancelled
     * and the loan and bank balance that were cleared.
     */
    public function scuttle(): void
    {
        $ship = $this->requireAuth();
        $body = $this->body();
        $confirm = is_string($body['confirm'] ?? null) ? $body['confirm'] : '';
        $this->respond($this->selfDestruct->scuttle((int)$ship['ship_id'], $confirm));
    }
}
