<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/** Server-side helpers behind the agent/* endpoints. */
class AgentService
{
    public function __construct(
        private Database $db,
        private TradeService $trade,
        private SectorGraph $graph,
        private array $config
    ) {}

    private ?RouteRanking $ranking = null;

    public function setRanking(RouteRanking $ranking): void
    {
        $this->ranking = $ranking;
    }

    /**
     * Best buy/sell pairs among ports this ship has docked at, within $maxHops, from the prices it saved there: the
     * same ports and prices the route ranking uses for players (issue #89), so an NPC knows no more than a player.
     */
    public function findTrades(array $ship, int $maxHops): array
    {
        if ($this->ranking !== null && !$this->ranking->enabled()) {
            return ['trades' => [], 'known_ports_in_range' => 0, 'note' => $this->ranking->offReason() . ' Plan from KNOWN PORTS instead.'];
        }
        $maxHops = max(1, min(10, $maxHops));
        $from = (int)$ship['sector'];
        $reach = $this->graph->distances($from, $maxHops);
        $ports = $this->ranking?->freshPorts((int)$ship['ship_id'], array_keys($reach))['ports'] ?? [];
        if (count($ports) < 2) {
            return ['trades' => [], 'known_ports_in_range' => count($ports)];
        }
        $holds = TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']);
        $out = [];
        foreach ($ports as $a => $pa) {
            $distA = $this->graph->distances($a, $maxHops);
            foreach (TradeService::COMMODITIES as $c) {
                $buy = (int)($pa['prices'][$c]['buy'] ?? 0);
                if ($buy <= 0) {
                    continue;
                }
                foreach ($ports as $b => $pb) {
                    $sell = (int)($pb['prices'][$c]['sell'] ?? 0);
                    if ($a === $b || !isset($distA[$b]) || $sell <= $buy) {
                        continue;
                    }
                    $out[] = [
                        'commodity' => $c, 'buy_sector' => $a, 'buy_price' => $buy, 'sell_sector' => $b,
                        'sell_price' => $sell, 'profit_per_unit' => $sell - $buy,
                        'hops_to_buy' => $reach[$a], 'hops_buy_to_sell' => $distA[$b],
                        'est_profit_full_hold' => ($sell - $buy) * $holds,
                        'prices_seen' => strtotime($pa['priced_at']) <= strtotime($pb['priced_at']) ? $pa['priced_ago'] : $pb['priced_ago'],
                    ];
                }
            }
        }
        usort($out, static fn($x, $y) => ($y['est_profit_full_hold'] / (1 + $y['hops_to_buy'] + $y['hops_buy_to_sell']))
            <=> ($x['est_profit_full_hold'] / (1 + $x['hops_to_buy'] + $x['hops_buy_to_sell'])));
        return ['trades' => array_slice($out, 0, 5), 'known_ports_in_range' => count($ports)];
    }

    /** @return array{success: bool, error?: string} */
    public function saveNotebook(int $shipId, string $text): array
    {
        $max = (int)$this->config['npc']['notebook_max_chars'];
        $text = preg_replace('/[^\P{C}\n]+/u', '', $text) ?? '';
        if (mb_strlen($text) > $max) {
            return ['success' => false, 'error' => "Notebook is limited to $max characters"];
        }
        $this->db->execute('UPDATE npc_profiles SET notebook = :t WHERE ship_id = :id', ['t' => $text, 'id' => $shipId]);
        return ['success' => true];
    }
}
