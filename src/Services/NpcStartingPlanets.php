<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * NPC starting planets (issue #217): when a universe is built, a share of the planets just made goes to the NPC factions,
 * so a new game has NPC-held planets to find, trade near, raid or capture.
 *
 * - How many: universe.npc_planet_pct (Admin -> Settings -> Planets, 0 to 50, default 10, 0 = off) of the unowned planets
 *   the universe has when this runs, split between the factions by their npc.factions count_per_1000 (the Galactic
 *   Courier and any faction with a count of 0 get none) with largest-remainder rounding, and at least one each when the
 *   total reaches the number of factions.
 * - Which planets: planets already made and still unowned (the planet count stays what the admin asked for). Each is moved
 *   to a sector that fits its owner and never to sector 1:
 *   - police (Federation): FedSpace sectors first, then the sectors nearest sector 1 by warps;
 *   - xenobe: War Zone sectors first, then the sectors farthest from sector 1 by warps; in a Xenobe Swarm round (hives
 *     exist) the hive sectors instead, one planet per hive sector in turn (the hives themselves are not touched);
 *   - guild: trade lanes first (port sectors warp-linked to another port sector), then any port sector, never FedSpace;
 *   - free captains: Free Trade Zone sectors first, then port sectors.
 *   A short pool falls back to any other sector (not sector 1); planets spread over distinct sectors while there are enough.
 * - Owner: one holder NPC per faction that gets planets, kept out of play like the Xenobe Hive Mind (retired and flagged
 *   planet_holder in npc_profiles.state, so it never moves, respawns or counts towards its faction, with 0 turns), docked
 *   on its first planet where nobody can shoot it. A holder left over from an earlier universe is reused. Players attack
 *   and capture the planets by the normal rules.
 * - Values: PLANETS below, per faction; the commodities stay as generated and the production shares are not touched.
 * - During play the same holders gain planets (NpcPlanetClaims, issue #218) through holderFor().
 */
class NpcStartingPlanets
{
    /**
     * What a planet of each faction starts with, and its holder's name: colonists, fighters, torps, a base, credits.
     * @var array<string, array{holder: string, colonists: int, fighters: int, torps: int, base: bool, credits: int}>
     */
    public const PLANETS = [
        'police' => ['holder' => 'Federation Holdings', 'colonists' => 500000, 'fighters' => 5000, 'torps' => 2000, 'base' => true, 'credits' => 0],
        'guild' => ['holder' => 'Guild Holdings', 'colonists' => 800000, 'fighters' => 2000, 'torps' => 500, 'base' => true, 'credits' => 5000000],
        'xenobe' => ['holder' => 'Xenobe Brood', 'colonists' => 200000, 'fighters' => 8000, 'torps' => 4000, 'base' => true, 'credits' => 0],
        'free' => ['holder' => "Free Captains' Holdings", 'colonists' => 300000, 'fighters' => 1500, 'torps' => 500, 'base' => false, 'credits' => 1000000],
    ];

    /** The largest share the setting allows, %. */
    public const MAX_PCT = 50;

    public function __construct(private Database $db, private array $config, private NpcService $npcs) {}

    /** The share of planets given to NPCs, % (0 = none). */
    public function percent(): int
    {
        return max(0, min(self::MAX_PCT, (int)($this->config['universe']['npc_planet_pct'] ?? 10)));
    }

    /** Faction => weight (count_per_1000) for the factions that can hold planets. @return array<string, int|float> */
    public function weights(): array
    {
        $out = [];
        foreach ($this->config['npc']['factions'] ?? [] as $faction => $tpl) {
            $w = (float)($tpl['count_per_1000'] ?? 0);
            if ($w > 0 && isset(self::PLANETS[$faction])) {
                $out[$faction] = $w;
            }
        }
        return $out;
    }

    /**
     * Split $total planets between the weights: largest-remainder rounding (ties go to the larger weight, then the
     * earlier faction), then, when $total reaches the number of factions, one planet each at least (taken from the
     * faction with the most). @param array<string, int|float> $weights @return array<string, int>
     */
    public static function split(int $total, array $weights): array
    {
        $weights = array_filter($weights, fn($w) => $w > 0);
        $sum = array_sum($weights);
        if ($total <= 0 || $sum <= 0) {
            return array_fill_keys(array_keys($weights), 0);
        }
        $out = [];
        $rest = [];
        foreach ($weights as $f => $w) {
            $exact = $total * $w / $sum;
            $out[$f] = (int)floor($exact);
            $rest[$f] = $exact - $out[$f];
        }
        $order = array_keys($weights);
        usort($order, fn($a, $b) => [$rest[$b], $weights[$b]] <=> [$rest[$a], $weights[$a]]);
        for ($i = 0, $left = $total - array_sum($out); $left > 0; $i++, $left--) {
            $out[$order[$i % count($order)]]++;
        }
        if ($total >= count($out)) {
            foreach ($out as $f => $n) {
                if ($n === 0) {
                    $biggest = array_keys($out, max($out), true)[0];
                    $out[$biggest]--;
                    $out[$f] = 1;
                }
            }
        }
        return $out;
    }

    /**
     * Give the planets out. Call it inside the universe build, after the map, the planets and any game mode's own planets
     * exist. @return array{pct: int, total: int, factions: array<string, int>} planets given, by faction
     */
    public function seed(): array
    {
        $result = ['pct' => $this->percent(), 'total' => 0, 'factions' => []];
        $free = array_map('intval', array_column($this->db->fetchAll(
            'SELECT planet_id FROM planets WHERE owner IS NULL AND sector_id <> 1 ORDER BY planet_id'
        ), 'planet_id'));
        $weights = $this->weights();
        if ($result['pct'] === 0 || !$free || !$weights) {
            return $result;
        }
        shuffle($free);
        $want = min(count($free), (int)round(count($free) * $result['pct'] / 100));
        $shares = array_filter(self::split($want, $weights));
        if (!$shares) {
            return $result;
        }
        $pools = $this->pools(array_keys($shares));
        foreach ($shares as $faction => $count) {
            $take = array_splice($free, 0, $count);
            $spot = $pools[$faction];
            $p = self::PLANETS[$faction];
            $holder = $this->holder($faction, $spot[0]);
            foreach ($take as $i => $planetId) {
                $this->db->execute(
                    'UPDATE planets SET sector_id = :s, owner = :o, colonists = :c, fighters = :f, torps = :t, base = :b, credits = :cr
                     WHERE planet_id = :id',
                    ['s' => $spot[$i % count($spot)], 'o' => $holder, 'c' => $p['colonists'], 'f' => $p['fighters'], 't' => $p['torps'],
                        'b' => $p['base'] ? 'true' : 'false', 'cr' => $p['credits'], 'id' => $planetId]
                );
            }
            // The holder waits on its first planet, out of reach: only the planets can be fought.
            $this->db->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $take[0], 'id' => $holder]);
            $result['factions'][$faction] = count($take);
            $result['total'] += count($take);
        }
        return $result;
    }

    /** "Federation 4, Guild 9" for the universe-created message; '' when nothing was given. */
    public function describe(array $seeded): string
    {
        $parts = [];
        foreach ($seeded['factions'] ?? [] as $faction => $n) {
            $parts[] = ($this->config['npc']['factions'][$faction]['tag'] ?? $faction) . " $n";
        }
        return $parts ? 'NPC factions hold ' . array_sum($seeded['factions']) . ' planets (' . implode(', ', $parts) . ')' : '';
    }

    /** The faction's holder NPC: one from an earlier universe, put back in play at $sector, else a new one. */
    private function holder(string $faction, int $sector): int
    {
        $id = $this->findHolder($faction);
        if ($id === null) {
            return $this->spawnHolder($faction, $sector);
        }
        $this->db->execute('UPDATE ships SET ship_destroyed = FALSE, sector = :s, on_planet = FALSE, planet_id = 0, turns = 0 WHERE ship_id = :id',
            ['s' => $sector, 'id' => $id]);
        return $id;
    }

    /**
     * The faction's holder for a planet it gains during play (NpcPlanetClaims): the one that already holds its planets,
     * or a new one when there is none yet. A holder that is not docked anywhere (new, or put out of play) docks on this
     * planet, where nobody can shoot it. $sector is the planet's sector.
     */
    public function holderFor(string $faction, int $sector, int $planetId): int
    {
        $id = $this->findHolder($faction) ?? $this->spawnHolder($faction, $sector);
        $this->db->execute(
            'UPDATE ships SET ship_destroyed = FALSE, sector = :s, on_planet = TRUE, planet_id = :p, turns = 0
             WHERE ship_id = :id AND (ship_destroyed OR NOT on_planet)',
            ['s' => $sector, 'p' => $planetId, 'id' => $id]
        );
        return $id;
    }

    /** The holder NPC an earlier universe or an earlier claim made for the faction, if there is one. */
    private function findHolder(string $faction): ?int
    {
        $old = $this->db->fetchOne(
            "SELECT ship_id FROM npc_profiles WHERE faction = :f AND (state ->> 'planet_holder') = 'true' ORDER BY ship_id LIMIT 1",
            ['f' => $faction]
        );
        return $old ? (int)$old['ship_id'] : null;
    }

    /** A new holder NPC, retired at once so it stays out of play. */
    private function spawnHolder(string $faction, int $sector): int
    {
        $npc = $this->npcs->spawn($faction, ['name' => self::PLANETS[$faction]['holder'], 'sector' => $sector]);
        $id = (int)$npc['ship_id'];
        $this->db->execute(
            "UPDATE npc_profiles SET state = state || '{\"retired\": true, \"planet_holder\": true}'::jsonb, respawn_at = NULL WHERE ship_id = :id",
            ['id' => $id]
        );
        $this->db->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $id]);
        return $id;
    }

    /**
     * The sectors each faction's planets go to, best fit first and then every other sector but sector 1, so a faction
     * with more planets than fitting sectors still finds a place. @param string[] $factions @return array<string, int[]>
     */
    private function pools(array $factions): array
    {
        $ids = fn(string $where) => array_map('intval', array_column($this->db->fetchAll(
            "SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id WHERE u.sector_id <> 1 AND $where"
        ), 'sector_id'));
        $shuffled = function (array $list): array {
            shuffle($list);
            return $list;
        };
        $all = $ids('TRUE');
        $near = UniverseGenerator::sectorsByDistance($this->db);
        $fed = 'COALESCE(z.is_federation, FALSE)';
        $ports = $ids("u.port_type <> 'none' AND NOT $fed");
        $portSet = array_flip($ports);
        $lanes = [];
        foreach ($this->db->fetchAll('SELECT link_start, link_dest FROM links') as $l) {
            $a = (int)$l['link_start'];
            $b = (int)$l['link_dest'];
            if ($a !== $b && isset($portSet[$a], $portSet[$b])) {
                $lanes[$a] = true;
            }
        }
        $lists = [
            'police' => [$shuffled($ids($fed)), $near],
            'xenobe' => [$shuffled($ids("u.zone_id = 4 AND NOT $fed")), array_reverse($near)],
            'guild' => [$shuffled(array_keys($lanes)), $shuffled($ports)],
            'free' => [$shuffled($ids("u.zone_id = 3 AND NOT $fed")), $shuffled($ports)],
        ];
        $out = [];
        foreach ($factions as $f) {
            $out[$f] = array_values(array_unique(array_merge($lists[$f][0], $lists[$f][1], $shuffled($all))));
        }
        // Xenobe Swarm: the Xenobe share sits in the hive sectors, one planet per hive sector in turn (more than one a
        // sector only when there are more planets than hives). Rounds without hives keep the placement above.
        $hives = array_map('intval', array_column($this->db->fetchAll(
            'SELECT sector_id FROM planets WHERE is_hive AND owner IS NOT NULL AND sector_id <> 1 ORDER BY planet_id'
        ), 'sector_id'));
        if ($hives && isset($out['xenobe'])) {
            $out['xenobe'] = array_values(array_unique($hives));
        }
        return $out;
    }
}
