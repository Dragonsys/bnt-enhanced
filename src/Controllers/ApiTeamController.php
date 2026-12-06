<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\Team;
use BNT\Services\TeamTreasuryService;

/** Your team and its treasury over REST. */
class ApiTeamController extends ApiBaseController
{
    public function __construct(
        private Team $teams,
        private TeamTreasuryService $treasury,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    /** GET /game/team  - your team, members, treasury balance, your withdrawal allowance and recent treasury activity */
    public function show(): void
    {
        $ship = $this->requireAuth();
        $teamId = (int)$ship['team'];
        $team = $teamId > 0 ? $this->teams->find($teamId) : null;
        if (!$team) {
            ApiResponse::success(['team' => null]);
        }
        $shipId = (int)$ship['ship_id'];
        ApiResponse::success(['team' => [
            'team_id' => $teamId,
            'team_name' => $team['team_name'],
            'description' => $team['description'],
            'founder_id' => (int)$team['creator'],
            'founder_name' => $team['founder_name'],
            'is_founder' => (int)$team['creator'] === $shipId,
            'members' => array_map(fn($m) => ['ship_id' => (int)$m['ship_id'], 'character_name' => $m['character_name']], $this->teams->getMembers($teamId)),
            'treasury' => [
                'enabled' => $this->treasury->enabled(),
                'balance' => (int)$team['team_credits'],
                'member_withdraw_limit' => (int)$team['member_withdraw_limit'],
                'your_allowance' => $this->treasury->allowance($teamId, $shipId),
                'recent' => $this->treasury->history($teamId, 25),
            ],
        ]]);
    }

    /** POST /game/team/treasury/deposit  {amount} - from the credits on your ship */
    public function deposit(): void
    {
        $ship = $this->requireAuth();
        $this->respond($this->treasury->deposit((int)$ship['ship_id'], $this->intParam($this->body(), 'amount')));
    }

    /** POST /game/team/treasury/withdraw  {amount} - founder: any amount; members: up to the daily limit */
    public function withdraw(): void
    {
        $ship = $this->requireAuth();
        $this->respond($this->treasury->withdraw((int)$ship['ship_id'], $this->intParam($this->body(), 'amount')));
    }

    /** POST /game/team/treasury/limit  {limit} - founder only; daily withdrawal limit per member, 0 = founder only */
    public function limit(): void
    {
        $ship = $this->requireAuth();
        $this->respond($this->treasury->setMemberLimit((int)$ship['ship_id'], $this->intParam($this->body(), 'limit')));
    }
}
