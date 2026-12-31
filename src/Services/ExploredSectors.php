<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Skill;

/**
 * What each ship remembers about the sectors it has been to or scanned (GitHub issue #92): one row per ship and sector
 * in ship_explored_sectors, with when it first and last saw the sector, how ('visit': the ship was there; 'scan': seen
 * from a distance only) and a snapshot of what it saw at last_seen_at: whether defences were there, the mines and
 * fighters and who laid them, and the exits. A snapshot is never updated behind the player's back: it only changes when
 * the ship sees the sector again, so everything shown from it carries its age.
 *
 * This is the shared explored-sector record: the hazard summary (HazardSummary) reads it today, and later explored-sector
 * features build on the same rows. It is a memory, so a missing table (a server that has not applied the migration yet)
 * never stops a jump or a scan: writes are skipped and reads find nothing.
 *
 * Exploration skill points (GitHub issue #207): a ship earns 1 skill point for every SECTORS_PER_SKILL_POINT distinct
 * sectors it has visited. A sector counts once however often the ship returns, and a sector only scanned from afar does
 * not count until the ship goes there.
 */
final class ExploredSectors
{
    /** Distinct sectors a ship must have visited for each skill point (the Skills page reads this too). */
    public const SECTORS_PER_SKILL_POINT = 100;

    public function __construct(private Database $db, private ?Skill $skills = null) {}

    private ?PlayerCounters $counters = null;
    private ?BadgeService $badges = null;

    /** The 100th sector a captain visits earns the Explorer badge (issue #267). */
    public function setBadges(BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    /** Count each newly visited sector for the goal missions (issue #268). */
    public function setCounters(PlayerCounters $counters): void
    {
        $this->counters = $counters;
    }

    /**
     * The ship is in the sector: save its defences (with their owners) and the links that leave it, as they are now.
     * Call it after arrival has been resolved, and when the ship scans the sector it is in.
     */
    public function recordVisit(int $shipId, int $sectorId): void
    {
        try {
            $before = $this->db->fetchOne('SELECT how FROM ship_explored_sectors WHERE ship_id = :ship AND sector_id = :sec',
                ['ship' => $shipId, 'sec' => $sectorId]);
            $owners = [];
            $rows = $this->db->fetchAll(
                'SELECT sd.ship_id, sd.defence_type, sd.quantity, (sd.rogue_since IS NOT NULL) AS rogue, s.character_name, s.team
                 FROM sector_defence sd JOIN ships s ON s.ship_id = sd.ship_id
                 WHERE sd.sector_id = :sec AND sd.quantity > 0 ORDER BY sd.defence_id',
                ['sec' => $sectorId]
            );
            $mines = $fighters = 0;
            foreach ($rows as $r) {
                $rogue = (bool)$r['rogue'];
                $key = $rogue ? 'rogue' : (string)(int)$r['ship_id'];   // rogue defences answer to no one
                $owners[$key] ??= ['owner' => $rogue ? 0 : (int)$r['ship_id'], 'name' => $rogue ? '' : (string)$r['character_name'],
                    'team' => $rogue ? 0 : (int)$r['team'], 'rogue' => $rogue, 'mines' => 0, 'fighters' => 0];
                if ($r['defence_type'] === 'M') {
                    $owners[$key]['mines'] += (int)$r['quantity'];
                    $mines += (int)$r['quantity'];
                } else {
                    $owners[$key]['fighters'] += (int)$r['quantity'];
                    $fighters += (int)$r['quantity'];
                }
            }
            $links = array_map(fn(array $l) => (int)$l['link_dest'],
                $this->db->fetchAll('SELECT link_dest FROM links WHERE link_start = :sec ORDER BY link_dest', ['sec' => $sectorId]));
            $this->db->execute(
                "INSERT INTO ship_explored_sectors (ship_id, sector_id, how, defended, mines, fighters, defences, links, link_count)
                 VALUES (:ship, :sec, 'visit', :def, :mines, :fighters, CAST(:owners AS JSONB), CAST(:links AS INT[]), :lc)
                 ON CONFLICT (ship_id, sector_id) DO UPDATE SET last_seen_at = now(), how = 'visit', defended = EXCLUDED.defended,
                    mines = EXCLUDED.mines, fighters = EXCLUDED.fighters, defences = EXCLUDED.defences,
                    links = EXCLUDED.links, link_count = EXCLUDED.link_count",
                ['ship' => $shipId, 'sec' => $sectorId, 'def' => $mines + $fighters > 0, 'mines' => $mines, 'fighters' => $fighters,
                    'owners' => json_encode(array_values($owners)), 'links' => '{' . implode(',', $links) . '}', 'lc' => count($links)]
            );
            // A sector never seen, or only scanned, is now visited for the first time: count the ship's visited sectors.
            if (($before['how'] ?? null) !== 'visit') {
                $this->awardExploration($shipId);
                $this->counters?->increment($shipId, PlayerCounters::SECTORS_EXPLORED);
            }
        } catch (\Throwable) {
            // not migrated yet: the jump goes on without a memory
        }
    }

    /**
     * One skill point each time the ship's count of visited sectors reaches a multiple of SECTORS_PER_SKILL_POINT, and the
     * Explorer badge (no reward) when it reaches BadgeService::EXPLORER_SECTORS.
     */
    private function awardExploration(int $shipId): void
    {
        if ($this->skills === null && $this->badges === null) {
            return;
        }
        $visited = (int)($this->db->fetchOne("SELECT COUNT(*) AS c FROM ship_explored_sectors WHERE ship_id = :ship AND how = 'visit'",
            ['ship' => $shipId])['c'] ?? 0);
        if ($visited > 0 && $visited % self::SECTORS_PER_SKILL_POINT === 0) {
            $this->skills?->awardSkillPoints($shipId, 1);
        }
        if ($visited === BadgeService::EXPLORER_SECTORS) {
            $this->badges?->award($shipId, 'explorer');
        }
    }

    /**
     * Sectors seen from a distance by a long-range scan, which shows only whether defences are there and how many
     * links leave a sector: not their type, owner or where the links go. A sector the ship visited keeps its fuller
     * snapshot, except that a scan now showing no defences clears the defences it remembered.
     * @param list<array{sector_id:int, defended:bool, links:int}> $sectors
     */
    public function recordScan(int $shipId, array $sectors): void
    {
        if (!$sectors) {
            return;
        }
        $values = [];
        $params = ['ship' => $shipId];
        foreach (array_values($sectors) as $i => $s) {
            $values[] = "(:ship, :s$i, 'scan', :d$i, :c$i)";
            $params["s$i"] = (int)$s['sector_id'];
            $params["d$i"] = (bool)$s['defended'];
            $params["c$i"] = (int)$s['links'];
        }
        try {
            $this->db->execute(
                'INSERT INTO ship_explored_sectors (ship_id, sector_id, how, defended, link_count) VALUES ' . implode(', ', $values) . "
                 ON CONFLICT (ship_id, sector_id) DO UPDATE SET last_seen_at = now(),
                    defended = EXCLUDED.defended,
                    mines = CASE WHEN ship_explored_sectors.defences IS NULL THEN NULL ELSE 0 END,
                    fighters = CASE WHEN ship_explored_sectors.defences IS NULL THEN NULL ELSE 0 END,
                    defences = CASE WHEN ship_explored_sectors.defences IS NULL THEN NULL ELSE CAST('[]' AS JSONB) END,
                    links = CASE WHEN EXCLUDED.link_count IS DISTINCT FROM cardinality(ship_explored_sectors.links) THEN NULL ELSE ship_explored_sectors.links END,
                    link_count = EXCLUDED.link_count
                 WHERE ship_explored_sectors.defences IS NULL OR (ship_explored_sectors.defended AND NOT EXCLUDED.defended)",
                $params
            );
        } catch (\Throwable) {
            // not migrated yet
        }
    }

    /**
     * What this ship remembers of the given sectors, keyed by sector id (sectors it never saw are left out).
     * @param int[] $sectorIds
     * @return array<int, array{sector_id:int, first_seen_at:string, last_seen_at:string, how:string, defended:bool,
     *     mines:?int, fighters:?int, defences:?array, links:?array, link_count:?int}>
     */
    public function forSectors(int $shipId, array $sectorIds): array
    {
        if (!$sectorIds) {
            return [];
        }
        try {
            $rows = $this->db->fetchAll(
                'SELECT * FROM ship_explored_sectors WHERE ship_id = :ship AND sector_id = ANY(CAST(:ids AS INT[])) ORDER BY sector_id',
                ['ship' => $shipId, 'ids' => '{' . implode(',', array_map('intval', $sectorIds)) . '}']
            );
        } catch (\Throwable) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $links = $r['links'] === null ? null
                : array_values(array_map('intval', array_filter(explode(',', trim((string)$r['links'], '{}')), 'strlen')));
            $out[(int)$r['sector_id']] = [
                'sector_id' => (int)$r['sector_id'],
                'first_seen_at' => (string)$r['first_seen_at'],
                'last_seen_at' => (string)$r['last_seen_at'],
                'how' => (string)$r['how'],
                'defended' => (bool)$r['defended'],
                'mines' => $r['mines'] === null ? null : (int)$r['mines'],
                'fighters' => $r['fighters'] === null ? null : (int)$r['fighters'],
                'defences' => $r['defences'] === null ? null : (json_decode((string)$r['defences'], true) ?: []),
                'links' => $links,
                'link_count' => $r['link_count'] === null ? null : (int)$r['link_count'],
            ];
        }
        return $out;
    }

    /**
     * Sectors revealed by a survey probe (GitHub issue #79): the sectors' full snapshot (defences and where the links
     * go) is saved as if the ship had looked at them, but they are recorded as 'scan', never 'visit', because the ship
     * was not there. A visited sector keeps 'visit' (a survey never downgrades it); its snapshot is refreshed.
     * @param int[] $sectorIds
     * @return int how many sectors were recorded
     */
    public function recordSurvey(int $shipId, array $sectorIds): int
    {
        $ids = array_values(array_unique(array_map('intval', $sectorIds)));
        sort($ids);
        $done = 0;
        foreach (array_chunk($ids, 100) as $chunk) {
            try {
                $done += $this->surveyChunk($shipId, $chunk);
            } catch (\Throwable) {
                // not migrated yet: the probe's reveal is lost, which is why launching one checks for the table first
            }
        }
        return $done;
    }

    /** @param int[] $ids */
    private function surveyChunk(int $shipId, array $ids): int
    {
        $list = '{' . implode(',', $ids) . '}';
        $owners = [];
        $totals = [];
        foreach ($this->db->fetchAll(
            'SELECT sd.sector_id, sd.ship_id, sd.defence_type, sd.quantity, (sd.rogue_since IS NOT NULL) AS rogue, s.character_name, s.team
             FROM sector_defence sd JOIN ships s ON s.ship_id = sd.ship_id
             WHERE sd.sector_id = ANY(CAST(:ids AS INT[])) AND sd.quantity > 0 ORDER BY sd.sector_id, sd.defence_id',
            ['ids' => $list]
        ) as $r) {
            $sec = (int)$r['sector_id'];
            $rogue = (bool)$r['rogue'];
            $key = $rogue ? 'rogue' : (string)(int)$r['ship_id'];   // rogue defences answer to no one
            $owners[$sec][$key] ??= ['owner' => $rogue ? 0 : (int)$r['ship_id'], 'name' => $rogue ? '' : (string)$r['character_name'],
                'team' => $rogue ? 0 : (int)$r['team'], 'rogue' => $rogue, 'mines' => 0, 'fighters' => 0];
            $totals[$sec] ??= ['mines' => 0, 'fighters' => 0];
            $field = $r['defence_type'] === 'M' ? 'mines' : 'fighters';
            $owners[$sec][$key][$field] += (int)$r['quantity'];
            $totals[$sec][$field] += (int)$r['quantity'];
        }
        $links = [];
        foreach ($this->db->fetchAll(
            'SELECT link_start, link_dest FROM links WHERE link_start = ANY(CAST(:ids AS INT[])) ORDER BY link_start, link_dest',
            ['ids' => $list]
        ) as $r) {
            $links[(int)$r['link_start']][] = (int)$r['link_dest'];
        }
        $existing = $this->db->fetchAll('SELECT sector_id FROM universe WHERE sector_id = ANY(CAST(:ids AS INT[])) ORDER BY sector_id', ['ids' => $list]);
        $values = [];
        $params = ['ship' => $shipId];
        foreach ($existing as $i => $row) {
            $sec = (int)$row['sector_id'];
            $t = $totals[$sec] ?? ['mines' => 0, 'fighters' => 0];
            $out = $links[$sec] ?? [];
            $values[] = "(:ship, :s$i, 'scan', :def$i, :m$i, :f$i, CAST(:o$i AS JSONB), CAST(:l$i AS INT[]), :c$i)";
            $params["s$i"] = $sec;
            $params["def$i"] = $t['mines'] + $t['fighters'] > 0;
            $params["m$i"] = $t['mines'];
            $params["f$i"] = $t['fighters'];
            $params["o$i"] = json_encode(array_values($owners[$sec] ?? []));
            $params["l$i"] = '{' . implode(',', $out) . '}';
            $params["c$i"] = count($out);
        }
        if (!$values) {
            return 0;
        }
        $this->db->execute(
            'INSERT INTO ship_explored_sectors (ship_id, sector_id, how, defended, mines, fighters, defences, links, link_count) VALUES '
            . implode(', ', $values) . "
             ON CONFLICT (ship_id, sector_id) DO UPDATE SET last_seen_at = now(),
                how = CASE WHEN ship_explored_sectors.how = 'visit' THEN 'visit' ELSE 'scan' END,
                defended = EXCLUDED.defended, mines = EXCLUDED.mines, fighters = EXCLUDED.fighters,
                defences = EXCLUDED.defences, links = EXCLUDED.links, link_count = EXCLUDED.link_count",
            $params
        );
        return count($values);
    }

    /**
     * Everything this ship remembers, keyed by sector id (see forSectors for the row).
     * @return array<int, array>
     */
    public function allForShip(int $shipId): array
    {
        try {
            $ids = array_map(fn(array $r) => (int)$r['sector_id'],
                $this->db->fetchAll('SELECT sector_id FROM ship_explored_sectors WHERE ship_id = :ship ORDER BY sector_id', ['ship' => $shipId]));
        } catch (\Throwable) {
            return [];
        }
        return $this->forSectors($shipId, $ids);
    }

    /**
     * The links this ship knows: out of every sector it saw in full (visited, or revealed by a survey probe), as
     * sector => [destinations]. A sector seen only by a long-range scan has no known exits.
     * @return array<int, int[]>
     */
    public function knownLinks(int $shipId): array
    {
        $out = [];
        foreach ($this->allForShip($shipId) as $id => $row) {
            if ($row['links'] !== null) {
                $out[$id] = $row['links'];
            }
        }
        return $out;
    }

    /** How many sectors this ship has explored. */
    public function count(int $shipId): int
    {
        try {
            return (int)($this->db->fetchOne('SELECT COUNT(*) AS c FROM ship_explored_sectors WHERE ship_id = :ship', ['ship' => $shipId])['c'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }
    }
}
