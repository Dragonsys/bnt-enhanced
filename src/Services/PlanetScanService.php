<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Planet;
use BNT\Models\Ship;
use BNT\Models\ShipType;

/**
 * Planet scans that can fail (GitHub issue #159). Another player's planet shows only its name, owner and base until
 * the player scans it. A scan costs planet_scan.turns and rolls every value on its own at the classic Blacknova odds:
 * (10 + the scanner's sensors - the owner's cloak / 2) x 5 percent, kept between 5 and 95. The result is saved per
 * scanner and planet with its time (planet_scans), so it can be old: the planet may have changed since. A value the
 * scan missed stays unknown ("???").
 *
 * Own planets, planets of a teammate and unowned planets are shown in full and need no scan. The table comes from the
 * database update add_planet_scans; until the admin applies it nothing is saved and a scan is refused.
 */
final class PlanetScanService
{
    /** The values that are rolled one by one; "production" is the six production percentages together. */
    public const VALUES = ['colonists', 'credits', 'fighters', 'torps', 'ore', 'organics', 'goods', 'energy', 'production'];

    /** The planet columns behind the "production" value. */
    public const PRODUCTION = ['prod_ore', 'prod_organics', 'prod_goods', 'prod_energy', 'prod_fighters', 'prod_torp'];

    public const MIN_CHANCE = 5;
    public const MAX_CHANCE = 95;
    public const DEFAULT_TURNS = 1;

    /** @var null|callable(int, string): bool rolls one value at a percent chance; tests replace it */
    private $roller = null;

    private ?PlayerAlerts $alerts = null;

    public function __construct(private Database $db, private Ship $ships, private Planet $planets, private array $config = []) {}

    /** Tell the planet's owner about each scan (issue #276). */
    public function setAlerts(PlayerAlerts $alerts): void
    {
        $this->alerts = $alerts;
    }

    /** Replace the roll (tests). The callable gets the percent chance and the value's name and returns true on a hit. */
    public function setRoller(?callable $roller): void
    {
        $this->roller = $roller;
    }

    private function roll(int $chance, string $value): bool
    {
        return $this->roller ? (bool)($this->roller)($chance, $value) : random_int(1, 100) <= $chance;
    }

    /** Turns one scan costs (planet_scan.turns, 0-10, 1 by default). */
    public function turns(): int
    {
        return max(0, min(10, (int)($this->config['planet_scan']['turns'] ?? self::DEFAULT_TURNS)));
    }

    /** Whether the database update that adds the planet_scans table has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('planet_scans');
        } catch (\Throwable) {
            return false;
        }
    }

    /** The message shown while the table is missing. */
    public static function updateNeeded(): string
    {
        return 'Planet scans need the database update add_planet_scans (the admin applies it in Admin -> Database)';
    }

    /** Percent chance each value of the owner's planet is found: (10 + sensors - cloak / 2) x 5, kept between 5 and 95. */
    public function chance(array $scanner, array $owner): int
    {
        $raw = (10 + ShipType::effectiveSensors($scanner) - ShipType::effectiveCloak($owner) / 2) * 5;
        return max(self::MIN_CHANCE, min(self::MAX_CHANCE, (int)round($raw)));
    }

    /** The owner's ship row (cloak, type and team are what matters), or null for an unowned planet. */
    private function owner(array $planet): ?array
    {
        $id = (int)($planet['owner'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        return $this->db->fetchOne('SELECT ship_id, ship_type, cloak, team FROM ships WHERE ship_id = :id', ['id' => $id]) ?: ['ship_id' => $id, 'ship_type' => 'balanced', 'cloak' => 0, 'team' => 0];
    }

    /** True when the planet is shown in full: it is yours, a teammate's, or nobody's. */
    public function isOpen(array $ship, array $planet): bool
    {
        $owner = $this->owner($planet);
        if ($owner === null || (int)$owner['ship_id'] === (int)$ship['ship_id']) {
            return true;
        }
        return (int)($ship['team'] ?? 0) > 0 && (int)($owner['team'] ?? 0) === (int)$ship['team'];
    }

    /** What this ship saved from its last scan of the planet, or null: ['found' => array, 'chance', 'scanned_at', 'ago']. */
    public function saved(int $shipId, int $planetId): ?array
    {
        return $this->savedFor($shipId, [$planetId])[$planetId] ?? null;
    }

    /**
     * Saved scans for several planets at once.
     * @param int[] $planetIds
     * @return array<int, array{found: array, chance: int, scanned_at: string, ago: string}> keyed by planet id
     */
    public function savedFor(int $shipId, array $planetIds): array
    {
        if (!$planetIds || !$this->available()) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT planet_id, found, chance, scanned_at FROM planet_scans WHERE ship_id = :s AND planet_id = ANY(CAST(:ids AS INT[]))',
            ['s' => $shipId, 'ids' => '{' . implode(',', array_map('intval', $planetIds)) . '}']
        );
        $now = time();
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['planet_id']] = [
                'found' => json_decode((string)$r['found'], true) ?: [],
                'chance' => (int)$r['chance'],
                'scanned_at' => (string)$r['scanned_at'],
                'ago' => KnownPorts::ago((string)$r['scanned_at'], $now),
            ];
        }
        return $out;
    }

    /** A saved scan as the API shows it. */
    private static function scanInfo(?array $saved): ?array
    {
        return $saved === null ? null : ['scanned_at' => $saved['scanned_at'], 'chance' => $saved['chance']];
    }

    /** The production block of a planet row. @return array<string,float> */
    private static function production(array $planet): array
    {
        $out = [];
        foreach (self::PRODUCTION as $col) {
            $out[$col] = (float)($planet[$col] ?? 0);
        }
        return $out;
    }

    /**
     * What this ship may see of the planet: every value from the planet itself when it is open, else what its last
     * scan found (null = unknown).
     * @return array{open: bool, values: array<string, int|array|null>, scan: ?array, cost: int, available: bool}
     */
    public function view(array $ship, array $planet): array
    {
        $open = $this->isOpen($ship, $planet);
        $saved = $open ? null : $this->saved((int)$ship['ship_id'], (int)$planet['planet_id']);
        $values = [];
        foreach (self::VALUES as $k) {
            if ($open) {
                $values[$k] = $k === 'production' ? self::production($planet) : (int)($planet[$k] ?? 0);
            } else {
                $values[$k] = $saved['found'][$k] ?? null;
            }
        }
        return ['open' => $open, 'values' => $values, 'scan' => $saved, 'cost' => $this->turns(), 'available' => $this->available()];
    }

    /**
     * The planet rows as the API shows them to this ship: another player's planet has every unscanned value set to null
     * (what a scan found is filled in) and carries a "scan" object (scanned_at, chance), null when never scanned. Own,
     * teammate and unowned planets are returned unchanged.
     * @param array[] $planets rows from Planet::find / getPlanetsInSector
     * @return array[]
     */
    public function maskRows(array $ship, array $planets): array
    {
        $foreign = [];
        foreach ($planets as $p) {
            if (!$this->isOpen($ship, $p)) {
                $foreign[] = (int)$p['planet_id'];
            }
        }
        $saved = $foreign ? $this->savedFor((int)$ship['ship_id'], $foreign) : [];
        $out = [];
        foreach ($planets as $p) {
            if (in_array((int)$p['planet_id'], $foreign, true)) {
                $s = $saved[(int)$p['planet_id']] ?? null;
                foreach (self::VALUES as $k) {
                    if ($k === 'production') {
                        foreach (self::PRODUCTION as $col) {
                            $p[$col] = $s['found']['production'][$col] ?? null;
                        }
                    } else {
                        $p[$k] = $s['found'][$k] ?? null;
                    }
                }
                $p['scan'] = self::scanInfo($s);
            }
            $out[] = $p;
        }
        return $out;
    }

    /** One value of a planet as this ship may see it (a number), or null when it is unknown (shown as "???"). */
    public function shown(array $ship, array $planet, string $key): int|float|null
    {
        if ($this->isOpen($ship, $planet)) {
            return isset($planet[$key]) ? $planet[$key] + 0 : null;
        }
        return $this->saved((int)$ship['ship_id'], (int)$planet['planet_id'])['found'][$key] ?? null;
    }

    /**
     * Scan another player's planet in the ship's sector: costs the turns, rolls every value, saves the result.
     * @return array{success: bool, error?: string, code?: string, data?: array, message?: string}
     */
    public function scan(array $ship, int $planetId): array
    {
        $planet = $this->planets->find($planetId);
        if (!$planet) {
            return ['success' => false, 'error' => 'Planet not found', 'code' => 'NOT_FOUND'];
        }
        if ((int)$planet['sector_id'] !== (int)$ship['sector']) {
            return ['success' => false, 'error' => 'You must be in the same sector as the planet', 'code' => 'WRONG_SECTOR'];
        }
        if ($this->isOpen($ship, $planet)) {
            return ['success' => false, 'error' => 'There is nothing to scan: you can already see everything on this planet', 'code' => 'SCAN_NOT_NEEDED'];
        }
        if (!$this->available()) {
            return ['success' => false, 'error' => self::updateNeeded(), 'code' => 'UNAVAILABLE'];
        }

        $cost = $this->turns();
        $owner = $this->owner($planet);
        $chance = $this->chance($ship, $owner ?? []);

        $this->db->beginTransaction();
        try {
            if ($cost > 0 && !$this->ships->useTurns((int)$ship['ship_id'], $cost)) {
                $this->db->rollback();
                return ['success' => false, 'error' => sprintf('Not enough turns (%d needed)', $cost), 'code' => 'INSUFFICIENT_TURNS'];
            }
            $found = [];
            foreach (self::VALUES as $k) {
                $hit = $this->roll($chance, $k);
                $found[$k] = $hit ? ($k === 'production' ? self::production($planet) : (int)$planet[$k]) : null;
            }
            $this->db->execute(
                'INSERT INTO planet_scans (ship_id, planet_id, found, chance, scanned_at) VALUES (:s, :p, CAST(:f AS JSONB), :c, now())
                 ON CONFLICT (ship_id, planet_id) DO UPDATE SET found = EXCLUDED.found, chance = EXCLUDED.chance, scanned_at = now()',
                ['s' => (int)$ship['ship_id'], 'p' => $planetId, 'f' => json_encode($found), 'c' => $chance]
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }

        // The owner is told of every scan that ran, whatever it found: the sensors pick it up either way.
        $this->alerts?->planetScanned((int)$planet['owner'], $ship, (string)$planet['planet_name'], (int)$planet['sector_id']);

        $hits = count(array_filter($found, fn($v) => $v !== null));
        $saved = $this->saved((int)$ship['ship_id'], $planetId);
        return [
            'success' => true,
            'data' => [
                'scan' => self::scanInfo($saved),
                'found' => $found,
                'values_found' => $hits,
                'values_total' => count(self::VALUES),
                'turns_used' => $cost,
            ],
            'message' => sprintf('Scan of %s: %d of %d values found (%d%% chance each)', (string)$planet['planet_name'], $hits, count(self::VALUES), $chance),
        ];
    }
}
