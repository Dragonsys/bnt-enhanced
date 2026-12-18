<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Cold War's wonder project: a Stellar Gate built on a planet, one tier at a time, up to tier 10 (the win).
 *
 * - Starting a tier takes its cost from the planet (ore, organics, goods, energy and credits, growing with the tier,
 *   scaled by `wonder.cost_percent`) and is announced in the news with the planet's sector, so rivals know where to
 *   strike once the ceasefire ends.
 * - The tier is finished `wonder.tier_hours` later (the round check calls advance()). One tier at a time per planet.
 * - The gate belongs to the planet: whoever captures the planet carries on building it.
 * - The owner must be on the planet to start a tier, as for building a base. Only in rounds with `wonder.enabled`.
 */
class StellarGate
{
    public const TIERS = 10;

    /** Cost of tier 1; tier N costs N times this. */
    public const BASE_COST = ['ore' => 10000, 'organics' => 10000, 'goods' => 10000, 'energy' => 10000, 'credits' => 1000000];

    public function __construct(private Database $db, private array $config) {}

    public function enabled(): bool
    {
        return !empty($this->config['wonder']['enabled']);
    }

    /** What tier $tier costs. @return array{ore: int, organics: int, goods: int, energy: int, credits: int} */
    public function cost(int $tier): array
    {
        $pct = (int)($this->config['wonder']['cost_percent'] ?? 100);
        return array_map(fn($v) => intdiv($v * $tier * $pct, 100), self::BASE_COST);
    }

    public function tierHours(): int
    {
        return (int)($this->config['wonder']['tier_hours'] ?? 12);
    }

    /** A planet's gate: the tier finished, the one being built and when it is done, and the next tier's cost. */
    public function status(array $planet): array
    {
        $tier = (int)($planet['wonder_tier'] ?? 0);
        $building = !empty($planet['wonder_ready_at']);
        $next = $tier + 1;
        $cost = $next <= self::TIERS ? $this->cost($next) : null;
        $row = $building ? $this->db->fetchOne(
            'SELECT CAST(EXTRACT(EPOCH FROM wonder_ready_at - now()) AS BIGINT) AS s FROM planets WHERE planet_id = :p',
            ['p' => (int)$planet['planet_id']]
        ) : null;
        return [
            'tier' => $tier,
            'building' => $building ? $next : null,
            'ready_at' => $planet['wonder_ready_at'] ?? null,
            'time_left' => $row ? GameRules::timeLeft(max(0, (int)$row['s'])) : null,
            'next' => $next <= self::TIERS ? $next : null,
            'cost' => $cost,
            'affordable' => $cost !== null && $this->shortfall($planet, $cost) === [],
            'hours' => $this->tierHours(),
        ];
    }

    /** The resources the planet is short of for $cost. @return list<string> */
    private function shortfall(array $planet, array $cost): array
    {
        return array_values(array_filter(array_keys($cost), fn($k) => (int)($planet[$k] ?? 0) < $cost[$k]));
    }

    /** Start the next tier on a planet. @return array{success: bool, code: ?string, text: string, data: array} */
    public function start(array $ship, int $planetId): array
    {
        if (!$this->enabled()) {
            return $this->refuse('Stellar Gates are only built in Cold War rounds', 'GATE_NOT_THIS_ROUND');
        }
        $planet = $this->db->fetchOne('SELECT * FROM planets WHERE planet_id = :p FOR UPDATE', ['p' => $planetId]);
        if (!$planet || (int)$planet['owner'] !== (int)$ship['ship_id']) {
            return $this->refuse('You do not own this planet', 'NOT_OWNER');
        }
        if (empty($ship['on_planet']) || (int)$ship['planet_id'] !== $planetId) {
            return $this->refuse('Land on the planet to direct the work', 'NOT_ON_PLANET');
        }
        $tier = (int)$planet['wonder_tier'] + 1;
        if ($tier > self::TIERS) {
            return $this->refuse('This Stellar Gate is finished', 'GATE_FINISHED');
        }
        if (!empty($planet['wonder_ready_at'])) {
            return $this->refuse('A tier is already being built here', 'GATE_BUSY');
        }
        $cost = $this->cost($tier);
        $short = $this->shortfall($planet, $cost);
        if ($short) {
            return $this->refuse('The planet does not have enough ' . implode(', ', $short) . ' for tier ' . $tier, 'GATE_COST');
        }
        $this->db->execute(
            'UPDATE planets SET ore = ore - :ore, organics = organics - :organics, goods = goods - :goods, energy = energy - :energy,
                    credits = credits - :credits, wonder_ready_at = now() + make_interval(hours => :h) WHERE planet_id = :p',
            $cost + ['h' => $this->tierHours(), 'p' => $planetId]
        );
        PlanetIndependenceService::tend($this->db, $planetId);   // tending (issue #149)
        $this->news("Stellar Gate tier $tier under way in sector {$planet['sector_id']}",
            "{$ship['character_name']} began tier $tier of " . self::TIERS . " of a Stellar Gate on {$planet['planet_name']} in sector {$planet['sector_id']}.");
        if ($this->tierHours() === 0) {
            $this->advance();
        }
        return ['success' => true, 'code' => null, 'text' => "Tier $tier of the Stellar Gate is under way", 'data' => ['tier' => $tier, 'cost' => $cost]];
    }

    /**
     * Finish the tiers whose time is up (the round check). @return list<array> planets that reached the top tier, first
     * finished first, with their owners
     */
    public function advance(): array
    {
        $done = $this->db->fetchAll(
            'UPDATE planets SET wonder_tier = wonder_tier + 1, wonder_ready_at = NULL
             WHERE wonder_ready_at IS NOT NULL AND wonder_ready_at <= now()
             RETURNING planet_id, planet_name, sector_id, owner, wonder_tier'
        );
        foreach ($done as $p) {
            $this->news("Stellar Gate tier {$p['wonder_tier']} complete in sector {$p['sector_id']}",
                "{$p['planet_name']} in sector {$p['sector_id']} finished tier {$p['wonder_tier']} of " . self::TIERS . ' of its Stellar Gate.');
        }
        return $this->db->fetchAll('SELECT planet_id, planet_name, sector_id, owner FROM planets WHERE wonder_tier >= :t AND owner IS NOT NULL ORDER BY planet_id',
            ['t' => self::TIERS]);
    }

    /** The most advanced gates, for the Round and main pages. */
    public function leaders(int $limit = 10): array
    {
        return $this->db->fetchAll(
            "SELECT p.planet_id, p.planet_name, p.sector_id, p.wonder_tier, p.wonder_ready_at, s.character_name AS owner_name,
                    s.team, t.team_name, CAST(EXTRACT(EPOCH FROM p.wonder_ready_at - now()) AS BIGINT) AS seconds_left
             FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner LEFT JOIN teams t ON t.id = s.team
             WHERE p.wonder_tier > 0 OR p.wonder_ready_at IS NOT NULL
             ORDER BY p.wonder_tier DESC, p.wonder_ready_at NULLS LAST, p.planet_id LIMIT :n",
            ['n' => $limit]
        );
    }

    private function news(string $headline, string $text): void
    {
        $this->db->execute("INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'round')",
            ['h' => mb_substr($headline, 0, 200), 't' => $text]);
    }

    private function refuse(string $text, string $code): array
    {
        return ['success' => false, 'code' => $code, 'text' => $text, 'data' => []];
    }
}
