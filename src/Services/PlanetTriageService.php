<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Core\PlanetEconomy;

/**
 * The planet triage table (GitHub issue #93): every planet a captain owns, and those teammates share with the team,
 * with what needs attention: production going into full storage, storage nearly full, starving colonists, no
 * defences, no base, or an attack in the last day. Used by the My Planets page and GET /api/v1/game/planets.
 */
final class PlanetTriageService
{
    /** Filter key => label. */
    public const FILTERS = [
        'idle' => 'Idle production', 'storage' => 'Storage nearly full', 'starving' => 'Starving',
        'undefended' => 'No fighters or torpedoes', 'no_base' => 'No base', 'attacked' => 'Attacked in the last 24 hours',
    ];
    /** Sort key => the row value it sorts by. */
    public const SORTS = [
        'name' => 'name', 'sector' => 'sector', 'colonists' => 'colonists', 'production' => 'production',
        'idle' => 'idle_percent', 'storage' => 'storage_percent', 'fighters' => 'fighters', 'torps' => 'torps',
        'credits' => 'credits', 'attacked' => 'attacked_at',
    ];
    /** Storage counts as nearly full from this share of its limit (percent). */
    public const FULL_PERCENT = 95;
    private const COMMODITIES = ['ore', 'organics', 'goods', 'energy'];

    private PlanetEconomy $economy;

    public function __construct(private Database $db, array $config)
    {
        $this->economy = new PlanetEconomy($config['planet_economy'] ?? []);
    }

    /**
     * The captain's planets ('planets') and the team's shared ones ('team_planets'), filtered and sorted, with how
     * many of the captain's own planets each filter matches ('counts').
     */
    public function triage(int $shipId, ?string $filter = null, string $sort = 'name', string $dir = 'asc'): array
    {
        $me = $this->db->fetchOne('SELECT ship_id, team FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        $own = $this->rows($this->db->fetchAll('SELECT p.*, NULL AS owner_name FROM planets p WHERE p.owner = :id', ['id' => $shipId]));
        $team = [];
        $teamId = (int)($me['team'] ?? 0);
        if ($teamId > 0) {
            $team = $this->rows($this->db->fetchAll(
                'SELECT p.*, s.character_name AS owner_name FROM planets p JOIN ships s ON s.ship_id = p.owner
                 WHERE p.corp = :team AND s.team = :team2 AND p.owner <> :me',
                ['team' => $teamId, 'team2' => $teamId, 'me' => $shipId]
            ));
        }
        $counts = array_fill_keys(array_keys(self::FILTERS), 0);
        foreach ($own as $row) {
            foreach ($row['flags'] as $flag) {
                $counts[$flag]++;
            }
        }
        // No filter is null, and PHP 8.5 deprecates null as an array key (issue #181), so check it first.
        $filter = $filter !== null && isset(self::FILTERS[$filter]) ? $filter : null;
        $sort = isset(self::SORTS[$sort]) ? $sort : 'name';
        $dir = $dir === 'desc' ? 'desc' : 'asc';
        return ['planets' => $this->order($this->only($own, $filter), $sort, $dir),
            'team_planets' => $this->order($this->only($team, $filter), $sort, $dir),
            'counts' => $counts, 'filter' => $filter, 'sort' => $sort, 'dir' => $dir];
    }

    private function only(array $rows, ?string $filter): array
    {
        return $filter === null ? $rows : array_values(array_filter($rows, fn(array $r) => in_array($filter, $r['flags'], true)));
    }

    private function order(array $rows, string $sort, string $dir): array
    {
        $key = self::SORTS[$sort];
        usort($rows, function (array $a, array $b) use ($key, $dir): int {
            $c = is_string($a[$key]) || is_string($b[$key])
                ? strnatcasecmp((string)$a[$key], (string)$b[$key]) : ($a[$key] <=> $b[$key]);
            return ($dir === 'desc' ? -$c : $c) ?: ($a['planet_id'] <=> $b['planet_id']);
        });
        return $rows;
    }

    /** One triage row per planet row. */
    private function rows(array $planets): array
    {
        if ($planets === []) {
            return [];
        }
        $attacked = $this->recentAttacks($planets);
        $settings = $this->economy->settings();
        $out = [];
        foreach ($planets as $p) {
            $colonists = (int)$p['colonists'];
            $production = (int)floor($colonists * (float)$settings['production_rate']);
            $mix = [];
            $stock = [];
            $idle = 0.0;
            $fill = [];
            foreach (PlanetEconomy::STOCK as $resource => [, $limit]) {
                $share = (float)$p[$resource === 'torps' ? 'prod_torp' : 'prod_' . $resource];
                $have = (int)$p[$resource];
                $mix[$resource] = $share;
                $stock[$resource] = $have;
                $fill[$resource] = $limit > 0 ? min(100, (int)floor($have * 100 / $limit)) : 0;
                if ($share > 0 && $have >= $limit) {
                    $idle += $share;    // this share of production has nowhere to go
                }
            }
            $creditLimit = (int)$settings[!empty($p['base']) ? 'based_credit_limit' : 'unbased_credit_limit'];
            $fill['credits'] = $creditLimit > 0 ? min(100, (int)floor((int)$p['credits'] * 100 / $creditLimit)) : 0;
            arsort($fill);
            $fullest = (string)array_key_first($fill);
            $food = (int)ceil($colonists * (float)$settings['food_per_colonist']);
            $grown = (int)floor($production * $mix['organics'] / 100);
            $starving = $colonists > 0 && (int)$p['organics'] + $grown < $food;
            $attackedAt = $attacked[(int)$p['planet_id']] ?? null;

            $flags = [];
            if ($colonists > 0 && $production > 0 && $idle > 0) {
                $flags[] = 'idle';
            }
            if ($fill[$fullest] >= self::FULL_PERCENT) {
                $flags[] = 'storage';
            }
            if ($starving) {
                $flags[] = 'starving';
            }
            if ((int)$p['fighters'] === 0 && (int)$p['torps'] === 0) {
                $flags[] = 'undefended';
            }
            if (empty($p['base'])) {
                $flags[] = 'no_base';
            }
            if ($attackedAt !== null) {
                $flags[] = 'attacked';
            }
            $out[] = [
                'planet_id' => (int)$p['planet_id'], 'name' => (string)$p['planet_name'], 'sector' => (int)$p['sector_id'],
                'owner_name' => $p['owner_name'] ?? null, 'colonists' => $colonists, 'production' => $production,
                'production_mix' => $mix, 'idle_percent' => round($idle, 1), 'food_needed' => $food,
                'ore' => $stock['ore'], 'organics' => $stock['organics'], 'goods' => $stock['goods'], 'energy' => $stock['energy'],
                'credits' => (int)$p['credits'], 'credit_limit' => $creditLimit, 'fighters' => $stock['fighters'], 'torps' => $stock['torps'],
                'base' => !empty($p['base']), 'storage_percent' => $fill[$fullest], 'fullest' => $fullest,
                'attacked_at' => $attackedAt, 'flags' => $flags,
            ];
        }
        return $out;
    }

    /** planet_id => when it was last attacked in the last 24 hours (planet attacks are logged by planet name and sector). */
    private function recentAttacks(array $planets): array
    {
        $owners = array_values(array_unique(array_map(fn($p) => (int)$p['owner'], $planets)));
        $rows = $this->db->fetchAll(
            "SELECT defender_id, defender_name, sector, to_char(MAX(timestamp), 'YYYY-MM-DD HH24:MI') AS at FROM attack_logs
             WHERE attack_type = 'planet' AND defender_id = ANY(CAST(:owners AS INT[])) AND timestamp > now() - interval '24 hours'
             GROUP BY defender_id, defender_name, sector",
            ['owners' => '{' . implode(',', $owners) . '}']
        );
        $at = [];
        foreach ($rows as $r) {
            $at[$r['defender_id'] . '|' . $r['defender_name'] . '|' . $r['sector']] = (string)$r['at'];
        }
        $out = [];
        foreach ($planets as $p) {
            $key = (int)$p['owner'] . '|' . $p['planet_name'] . '|' . (int)$p['sector_id'];
            if (isset($at[$key])) {
                $out[(int)$p['planet_id']] = $at[$key];
            }
        }
        return $out;
    }
}
