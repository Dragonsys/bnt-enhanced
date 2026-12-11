<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Models\ShipType;

/**
 * Two-port trade loops ranked by credits per turn, from the prices this ship saw itself (issue #89).
 *
 * Guardrails, so finding good routes stays part of the game:
 * - only ports the ship docked at or traded at (ship_known_ports.priced_at), never ports only seen on a scan;
 * - only the saved prices, never live ones, with their age; loops with a stale end (known_ports.stale_hours) are left out;
 * - trade_routes.ranking switches it off for the whole game, and it is always off in Sudden Death / Ironman rounds.
 * NPC agents' find_trade uses the same ports and prices (AgentService), so they know no more than a player.
 */
final class RouteRanking
{
    public const DEFAULT_MAX_PORTS = 60;

    /** The most ports the setting may ask for. */
    public const MAX_PORTS_LIMIT = 500;

    public function __construct(
        private array $config,
        private SectorGraph $graph,
        private KnownPorts $known,
        private ?IronmanService $ironman = null
    ) {}

    public function enabled(): bool
    {
        return $this->offReason() === null;
    }

    /** Why the ranking is off, or null when it is on. */
    public function offReason(): ?string
    {
        if (empty($this->config['trade_routes']['ranking'] ?? true)) {
            return 'The route ranking is switched off in this game.';
        }
        if ($this->ironman?->enabled()) {
            return 'Sudden Death / Ironman: the route ranking is off this round.';
        }
        return null;
    }

    private function maxHops(): int
    {
        return min((int)($this->config['trade_routes']['max_hops'] ?? 20), (int)($this->config['npc']['max_path_depth'] ?? 20));
    }

    /**
     * The ship's freshly priced ports (docked or traded at, not stale), and how many priced ports were left out as stale.
     * @return array{ports: array<int, array>, stale: int}
     */
    public function freshPorts(int $shipId, ?array $sectorIds = null): array
    {
        $ports = [];
        $stale = 0;
        // Bounded: each page compares every pair of these ports, so a huge setting would slow every Trade Routes page.
        $max = max(2, min(self::MAX_PORTS_LIMIT, (int)($this->config['trade_routes']['ranking_max_ports'] ?? self::DEFAULT_MAX_PORTS)));
        foreach ($this->known->forShip($shipId, $sectorIds) as $k) {   // most recently priced first
            if ($k['priced_at'] === null || !is_array($k['prices'])) {
                continue;   // seen from a distance only: no prices
            }
            if ($k['stale']) {
                $stale++;
                continue;
            }
            if (count($ports) < $max) {
                $ports[$k['sector_id']] = $k;
            }
        }
        return ['ports' => $ports, 'stale' => $stale];
    }

    /** What one leg earns: buy what $from sells, sell it at $to, a full hold or what $from had in stock. */
    private static function leg(array $from, array $to, int $holds): ?array
    {
        $best = null;
        foreach (TradeService::COMMODITIES as $c) {
            $buy = (int)($from['prices'][$c]['buy'] ?? 0);
            $sell = (int)($to['prices'][$c]['sell'] ?? 0);
            $units = min($holds, (int)($from['prices'][$c]['stock'] ?? 0));
            if ($buy <= 0 || $sell <= $buy || $units <= 0) {
                continue;
            }
            $profit = ($sell - $buy) * $units;
            if ($best === null || $profit > $best['profit']) {
                $best = ['commodity' => $c, 'buy' => $buy, 'sell' => $sell, 'units' => $units, 'profit' => $profit];
            }
        }
        return $best;
    }

    /**
     * The best two-port loops for this ship, by credits per turn: what one round trip earns with its holds at the
     * saved prices, divided by the turns the warp jumps both ways cost.
     *
     * @return array{enabled: bool, off_reason: ?string, routes: list<array>, ports: int, stale: int, stale_hours: int}
     */
    public function rank(array $ship, int $limit = 10): array
    {
        $out = ['enabled' => $this->enabled(), 'off_reason' => $this->offReason(), 'routes' => [], 'ports' => 0, 'stale' => 0,
            'stale_hours' => $this->known->staleHours()];
        if (!$out['enabled']) {
            return $out;
        }
        ['ports' => $ports, 'stale' => $out['stale']] = $this->freshPorts((int)$ship['ship_id']);
        $out['ports'] = count($ports);
        $type = (string)$ship['ship_type'];
        $holds = TradeService::holds((int)$ship['hull'], $type);
        $maxHops = $this->maxHops();
        $dist = [];
        foreach (array_keys($ports) as $a) {
            $dist[$a] = $this->graph->distances($a, $maxHops);
        }
        $fromHere = $this->graph->distances((int)$ship['sector'], $maxHops);
        $routes = [];
        foreach ($ports as $a => $pa) {
            foreach ($ports as $b => $pb) {
                if ($b <= $a || !isset($dist[$a][$b], $dist[$b][$a])) {
                    continue;
                }
                $out1 = self::leg($pa, $pb, $holds);
                $back = self::leg($pb, $pa, $holds);
                $profit = ($out1['profit'] ?? 0) + ($back['profit'] ?? 0);
                $turns = ShipType::jumpTurns($type, $dist[$a][$b]) + ShipType::jumpTurns($type, $dist[$b][$a]);
                if ($profit <= 0 || $turns <= 0) {
                    continue;
                }
                $older = strtotime($pa['priced_at']) <= strtotime($pb['priced_at']) ? $pa : $pb;
                $routes[] = [
                    'source' => $a, 'source_name' => $pa['name'], 'source_port' => $pa['port_type'],
                    'dest' => $b, 'dest_name' => $pb['name'], 'dest_port' => $pb['port_type'],
                    'outbound' => $out1, 'return' => $back,
                    'hops_out' => $dist[$a][$b], 'hops_back' => $dist[$b][$a], 'turns' => $turns,
                    'profit' => $profit, 'profit_per_turn' => (int)floor($profit / $turns),
                    'prices_at' => $older['priced_at'], 'prices_ago' => $older['priced_ago'],
                    'hops_to_start' => isset($fromHere[$a]) || isset($fromHere[$b])
                        ? min($fromHere[$a] ?? PHP_INT_MAX, $fromHere[$b] ?? PHP_INT_MAX) : null,
                ];
            }
        }
        usort($routes, static fn($x, $y) => [$y['profit_per_turn'], $y['profit']] <=> [$x['profit_per_turn'], $x['profit']]);
        $out['routes'] = array_slice($routes, 0, max(1, $limit));
        return $out;
    }

    /** One route for the API: ISO date instead of the "ago" text. */
    public static function forApi(array $r): array
    {
        $r['prices_at'] = date('c', (int)strtotime((string)$r['prices_at']));
        return $r;
    }
}
