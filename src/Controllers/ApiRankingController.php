<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\ApiMiddleware;
use BNT\Core\ApiResponse;
use BNT\Models\PlayerInfo;
use BNT\Models\Ranking;
use BNT\Services\DamageRanking;

/**
 * The rankings and a captain's public profile over REST (issue #319), read-only, with the damage ranking next to the
 * score. The same figures as the Rankings page and the Player Info page on the web.
 */
class ApiRankingController extends ApiBaseController
{
    /** The sorts GET /game/rankings takes (the damage sort needs the damage ranking to be switched on). */
    private const SORTS = ['score', 'turns', 'login', 'good', 'bad', 'alignment', 'alliance', 'efficiency'];

    public function __construct(
        private Ranking $ranking,
        private PlayerInfo $playerInfo,
        private ?DamageRanking $damage,
        private array $config,
        ApiMiddleware $middleware
    ) {
        $this->middleware = $middleware;
    }

    private ?\BNT\Services\BadgeService $badges = null;

    /** The badges on a captain's profile (issue #267). */
    public function setBadges(\BNT\Services\BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    /**
     * GET /game/rankings?sort=score&limit=100: the captains in rank order, destroyed ships included (`is_destroyed`; a
     * destroyed ship keeps the score it had when it was destroyed). `sort` is score (the default), damage,
     * turns, login, good, bad, alignment, alliance or efficiency; an unknown sort is read as score, and so is damage
     * while the damage ranking is switched off (`damage_enabled` says which). `limit` is 1 to the game's max_rank
     * (100). Every entry has `rank`, `ship_id`, `character_name`, `score`, `turns_used`, `efficiency`, `team`,
     * `is_npc`, `is_destroyed` and `is_online`, and `damage`: the round's totals (`ships_destroyed`, `fighters_destroyed`,
     * `planet_damage`, `planets_taken`) and the damage `score`, or null when the damage ranking is hidden.
     */
    public function rankings(): void
    {
        $this->requireAuth();
        $damage = $this->damage !== null && $this->damage->enabled() ? $this->damage : null;
        $sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'score';
        if (!in_array($sort, $damage !== null ? [...self::SORTS, 'damage'] : self::SORTS, true)) {
            $sort = 'score';
        }
        $max = max(1, (int)($this->config['max_rank'] ?? 100));
        $limit = isset($_GET['limit']) ? max(1, min($max, (int)$_GET['limit'])) : $max;
        $includeNpcs = (bool)($this->config['npc']['show_in_rankings'] ?? false);

        $rows = $this->ranking->getRankings($sort, $limit, $includeNpcs, $damage);
        $out = [];
        foreach ($rows as $i => $row) {
            $out[] = [
                'rank' => $i + 1,
                'ship_id' => (int)$row['ship_id'],
                'character_name' => $row['character_name'],
                'score' => (int)$row['score'],
                'turns_used' => (int)$row['turns_used'],
                'efficiency' => (int)$row['efficiency'],
                'team' => $row['team_name'],
                'is_npc' => (bool)$row['is_npc'],
                'is_destroyed' => (bool)$row['ship_destroyed'],
                'is_online' => (bool)$row['is_online'],
                'damage' => $damage !== null ? $damage->fromRow($row) : null,
            ];
        }
        ApiResponse::success([
            'sort' => $sort,
            'damage_enabled' => $damage !== null,
            'players' => $out,
            'total_players' => $this->ranking->getPlayerCount($includeNpcs),
        ]);
    }

    /**
     * GET /game/player/:id: the public profile of a captain. `damage` holds the round's totals and the damage `score`
     * (null while the damage ranking is hidden), and `badges` the achievement badges the captain has earned (an empty list
     * for an NPC, null while badges are switched off or not installed). 404 PLAYER_NOT_FOUND for an unknown ship.
     */
    public function player(int $id): void
    {
        $this->requireAuth();
        $p = $this->playerInfo->getPlayerInfo($id);
        if (!$p) {
            ApiResponse::error('Player not found', 'PLAYER_NOT_FOUND', 404);
        }
        $damage = null;
        if ($this->damage !== null && $this->damage->enabled()) {
            $damage = $this->damage->of($id);
        }
        $badges = null;
        if ($this->badges !== null && $this->badges->visible()) {
            $badges = [];
            foreach ($p['is_npc'] ? [] : $this->badges->caseOf($id) as $b) {
                if ($b['earned']) {
                    $badges[] = ['key' => $b['key'], 'name' => $b['name'], 'tier' => $b['tier'], 'tier_name' => $b['tiered'] ? $b['tier_name'] : null,
                        'max_tier' => $b['max_tier'], 'earned_at' => $b['earned_at'], 'image' => $b['image']];
                }
            }
        }
        ApiResponse::success([
            'player' => [
                'ship_id' => (int)$p['ship_id'],
                'character_name' => $p['character_name'],
                'score' => (int)$p['score'],
                'rank' => $this->playerInfo->getPlayerRank($id),
                'turns_used' => (int)$p['turns_used'],
                'ship_level' => PlayerInfo::calculateShipLevel($p),
                'planets' => $this->playerInfo->getPlanetCount($id),
                'team' => $p['team_name'],
                'is_npc' => (bool)$p['is_npc'],
                'is_destroyed' => (bool)$p['ship_destroyed'],
                'is_online' => (bool)$p['is_online'],
                'damage' => $damage,
                'badges' => $badges,
            ],
        ]);
    }
}
