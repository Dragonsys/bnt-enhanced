<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * What each ship remembers about the ports it has seen (GitHub issue #88). ship_known_ports.seen_at is when the ship
 * last saw a port at all (arriving, a sector scan or a long-range scan); prices and priced_at are the prices and stock
 * it saw the last time it docked there or traded. Everything shown from here carries its age ("14m ago"), so old
 * prices never look live; snapshots older than known_ports.stale_hours are marked stale.
 */
final class KnownPorts
{
    public const DEFAULT_STALE_HOURS = 24;

    public function __construct(private Database $db, private array $config = []) {}

    /** Hours after which saved prices count as stale (known_ports.stale_hours; 0 never). */
    public function staleHours(): int
    {
        return max(0, (int)($this->config['known_ports']['stale_hours'] ?? self::DEFAULT_STALE_HOURS));
    }

    /** "just now", "14m ago", "3h ago", "2d ago"; "never" for null. */
    public static function ago(?string $at, ?int $now = null): string
    {
        if ($at === null || $at === '') {
            return 'never';
        }
        $t = strtotime($at);
        if ($t === false) {
            return 'never';
        }
        $s = max(0, ($now ?? time()) - $t);
        return match (true) {
            $s < 60 => 'just now',
            $s < 3600 => intdiv($s, 60) . 'm ago',
            $s < 86400 => intdiv($s, 3600) . 'h ago',
            default => intdiv($s, 86400) . 'd ago',
        };
    }

    /** Whether a snapshot taken at $at is older than the stale limit. */
    public function isStale(?string $at, ?int $now = null): bool
    {
        $hours = $this->staleHours();
        $t = $at === null ? false : strtotime($at);
        return $t !== false && $hours > 0 && ($now ?? time()) - $t > $hours * 3600;
    }

    /**
     * Save the prices and stock a ship sees at a port, as shown to it (the TradeService::prices() rows).
     * @param array<string, array{buy:int, sell:int, stock:int}> $prices
     */
    public function record(int $shipId, int $sectorId, array $prices): void
    {
        $snap = [];
        foreach (TradeService::COMMODITIES as $c) {
            if (isset($prices[$c])) {
                $snap[$c] = ['buy' => (int)$prices[$c]['buy'], 'sell' => (int)$prices[$c]['sell'], 'stock' => (int)$prices[$c]['stock']];
            }
        }
        $this->db->execute(
            'INSERT INTO ship_known_ports (ship_id, sector_id, seen_at, prices, priced_at) VALUES (:ship, :sec, now(), CAST(:p AS JSONB), now())
             ON CONFLICT (ship_id, sector_id) DO UPDATE SET seen_at = now(), prices = EXCLUDED.prices, priced_at = now()',
            ['ship' => $shipId, 'sec' => $sectorId, 'p' => json_encode($snap)]
        );
    }

    /**
     * The ports this ship knows, most recently priced first (then most recently seen), with their ages.
     * @param ?int[] $sectorIds only these sectors
     * @return list<array{sector_id:int, name:string, port_type:string, starbase:bool, seen_at:string, priced_at:?string,
     *     prices:?array, seen_ago:string, priced_ago:string, stale:bool}>
     */
    public function forShip(int $shipId, ?array $sectorIds = null, ?int $limit = null): array
    {
        $where = '';
        $params = ['ship' => $shipId];
        if ($sectorIds !== null) {
            if (!$sectorIds) {
                return [];
            }
            $where = ' AND k.sector_id = ANY(CAST(:ids AS INT[]))';
            $params['ids'] = '{' . implode(',', array_map('intval', $sectorIds)) . '}';
        }
        $rows = $this->db->fetchAll(
            "SELECT k.sector_id, u.sector_name, u.port_type, u.is_starbase, k.seen_at, k.prices, k.priced_at
             FROM ship_known_ports k JOIN universe u ON u.sector_id = k.sector_id
             WHERE k.ship_id = :ship$where
             ORDER BY k.priced_at DESC NULLS LAST, k.seen_at DESC, k.sector_id"
                . ($limit !== null ? ' LIMIT ' . max(1, $limit) : ''),
            $params
        );
        $now = time();
        return array_map(fn(array $r) => [
            'sector_id' => (int)$r['sector_id'],
            'name' => (string)($r['sector_name'] ?? ''),
            'port_type' => (string)$r['port_type'],
            'starbase' => (bool)$r['is_starbase'],
            'seen_at' => (string)$r['seen_at'],
            'priced_at' => $r['priced_at'] !== null ? (string)$r['priced_at'] : null,
            'prices' => $r['prices'] !== null ? (json_decode((string)$r['prices'], true) ?: null) : null,
            'seen_ago' => self::ago((string)$r['seen_at'], $now),
            'priced_ago' => self::ago($r['priced_at'] !== null ? (string)$r['priced_at'] : null, $now),
            'stale' => $this->isStale($r['priced_at'] !== null ? (string)$r['priced_at'] : null, $now),
        ], $rows);
    }

    /** forShip() keyed by sector id. @return array<int, array> */
    public function bySector(int $shipId, ?array $sectorIds = null): array
    {
        return array_column($this->forShip($shipId, $sectorIds), null, 'sector_id');
    }

    /** One known port as the API shows it: ISO timestamps instead of the "ago" strings. */
    public static function forApi(array $k): array
    {
        return [
            'sector_id' => $k['sector_id'], 'name' => $k['name'], 'port_type' => $k['port_type'], 'starbase' => $k['starbase'],
            'seen_at' => date('c', (int)strtotime($k['seen_at'])),
            'priced_at' => $k['priced_at'] !== null ? date('c', (int)strtotime($k['priced_at'])) : null,
            'prices' => $k['prices'], 'stale' => $k['stale'], 'live' => (bool)($k['live'] ?? false),
        ];
    }

    /** "ore buy 12 (stock 3,000), goods sell 45" from a snapshot, the goods this port trades only. */
    public static function summary(?array $prices): string
    {
        if (!$prices) {
            return '';
        }
        $sells = [];
        $buys = [];
        foreach (TradeService::COMMODITIES as $c) {   // the game's order: JSONB does not keep the saved one
            $p = $prices[$c] ?? null;
            if ($p !== null && (int)$p['buy'] > 0) {
                $sells[] = "$c sells at " . number_format((int)$p['buy']) . ' (stock ' . number_format((int)$p['stock']) . ')';
            } elseif ($p !== null && (int)$p['sell'] > 0) {
                $buys[] = "$c buys at " . number_format((int)$p['sell']);
            }
        }
        return implode(', ', array_merge($sells, $buys));
    }
}
