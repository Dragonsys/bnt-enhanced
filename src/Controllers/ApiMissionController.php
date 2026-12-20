<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Services\MissionService;
use BNT\Services\PlayerCounters;

/** Goal missions over REST (issue #268): the same rules and rewards as the Missions page (MissionService). */
class ApiMissionController extends ApiBaseController
{
    public function __construct(
        private MissionService $missions,
        private PlayerCounters $counters,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /**
     * GET /game/missions: every mission line with this ship's progress. Each tier has its goal, reward, state (claimed, open
     * or locked), progress and claimable flag; the line's tier is the open tier (null once all are claimed). `counters` are the
     * running totals the missions read (also for later features). Missions the admin has switched off are left out; the goals,
     * rewards, names and texts are the admin's (Admin -> Missions) or the defaults. `tier_multipliers` is only the default
     * 1 / 3 / 10 pattern: read each tier's `reward`.
     */
    public function index(): void
    {
        $ship = $this->requireAuth();
        $id = (int)$ship['ship_id'];
        ApiResponse::success([
            'enabled' => $this->missions->enabled(),
            'available' => $this->missions->available(),
            'npc' => !empty($ship['is_npc']),
            'missions' => $this->missions->enabled() ? $this->missions->forShip($id) : [],
            'counters' => (object)$this->counters->all($id),
            'tier_multipliers' => MissionService::TIER_MULTIPLIERS,
        ]);
    }

    /**
     * POST /game/missions/:key/claim: claim the open tier of one mission line, once. Errors: NOT_FOUND 404 (no such mission),
     * NOT_READY 400 (goal not reached), ALREADY_CLAIMED 400 (all tiers claimed), MISSIONS_OFF 400 (missions or this one mission
     * switched off), FORBIDDEN 403
     * (NPC ship), UPDATE_NEEDED 409 (the database update add_missions is not applied).
     */
    public function claim(string $key): void
    {
        $ship = $this->requireAuth();
        $result = $this->missions->claim((int)$ship['ship_id'], $key);
        if (!$result['success']) {
            $this->respond($result);
        }
        $fresh = $this->missions->forShip((int)$ship['ship_id']);
        $line = array_values(array_filter($fresh, fn(array $l) => $l['key'] === $key))[0] ?? null;
        $this->respond($result, null, ['mission' => $line, 'credits_claimed' => $result['data']['reward']]);
    }
}
