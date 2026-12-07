<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Xenobe Swarm (co-op game mode): hive planets owned by the round's Xenobe hive mind, raider waves launched from them,
 * and the state the win check reads.
 *
 * - seed(): when the round starts, a hive mind (a Xenobe NPC account kept out of play: retired, so it never moves,
 *   respawns or counts towards the faction, and docked on its first hive so no captain can shoot it) and `hives` heavily defended planets far from sector 1, outside FedSpace.
 * - A hive is alive while the hive mind owns it; a captain who captures it kills it (raiders that take it back do not
 *   revive it).
 * - wave(): every `wave_minutes`, each living hive launches one raider (a temporary Xenobe NPC marked "swarm") at its
 *   sector, up to three per living hive at a time. Swarm raiders hunt players' planets (NpcScriptedBrain) and are not
 *   respawned when destroyed.
 */
class XenobeSwarm
{
    /** Swarm raiders alive at once, per living hive. */
    public const RAIDERS_PER_HIVE = 3;

    public function __construct(private Database $db, private array $config, private NpcService $npcs) {}

    /** Place the hive mind and the hives for a new round. @return int hives placed */
    public function seed(int $roundId, array $settings): int
    {
        $want = (int)($settings['hives'] ?? 5);
        $fighters = (int)($settings['hive_fighters'] ?? 20000);
        // Far from sector 1, never FedSpace or a starbase; the raider zone first.
        $sectors = array_map('intval', array_column($this->db->fetchAll(
            "SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
             WHERE u.sector_id <> 1 AND NOT u.is_starbase AND NOT COALESCE(z.is_federation, FALSE)
             ORDER BY (u.zone_id = :raider) DESC, random() LIMIT :n",
            ['raider' => (int)($this->config['npc']['factions']['xenobe']['home_zone'] ?? 4), 'n' => $want]
        ), 'sector_id'));
        if (!$sectors) {
            return 0;
        }
        $mind = $this->npcs->spawn('xenobe', ['name' => 'Hive Mind', 'sector' => $sectors[0]]);
        $this->db->execute(
            "UPDATE npc_profiles SET state = state || '{\"retired\": true, \"hive_mind\": true}'::jsonb, respawn_at = NULL WHERE ship_id = :id",
            ['id' => $mind['ship_id']]
        );
        $this->db->execute('UPDATE ships SET turns = 0 WHERE ship_id = :id', ['id' => $mind['ship_id']]);
        $first = null;
        foreach ($sectors as $i => $sector) {
            $id = (int)$this->db->fetchOne(
                "INSERT INTO planets (planet_name, sector_id, owner, colonists, fighters, torps, base, is_hive, ore, organics, goods, energy)
                 VALUES (:n, :s, :o, 1000000, :f, :t, TRUE, TRUE, 100000, 100000, 100000, 100000) RETURNING planet_id",
                ['n' => 'Xenobe Hive ' . ($i + 1), 's' => $sector, 'o' => $mind['ship_id'], 'f' => $fighters, 't' => intdiv($fighters, 10)]
            )['planet_id'];
            $first ??= $id;
        }
        // The hive mind waits on its first hive, out of reach: only its hives can be fought.
        $this->db->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $first, 'id' => $mind['ship_id']]);
        $this->db->execute(
            'UPDATE rounds SET swarm_mind = :m, swarm_hives = :h,
                    swarm_wave_at = now() + make_interval(mins => :w) WHERE round_id = :r',
            ['m' => $mind['ship_id'], 'h' => count($sectors), 'w' => (int)($settings['wave_minutes'] ?? 60), 'r' => $roundId]
        );
        return count($sectors);
    }

    /** The living hives: planets the round's hive mind still owns. */
    public function livingHives(array $round): array
    {
        if (empty($round['swarm_mind'])) {
            return [];
        }
        return $this->db->fetchAll('SELECT planet_id, planet_name, sector_id, fighters FROM planets WHERE is_hive AND owner = :m ORDER BY planet_id',
            ['m' => (int)$round['swarm_mind']]);
    }

    /** Hives a captain took: no longer hives. @return list<array> the fallen hives with their new owners */
    public function fallenHives(array $round): array
    {
        if (empty($round['swarm_mind'])) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT p.planet_id, p.planet_name, p.sector_id, s.character_name AS taken_by FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner
             WHERE p.is_hive AND p.owner IS DISTINCT FROM :m',
            ['m' => (int)$round['swarm_mind']]
        );
        if ($rows) {
            $this->db->execute('UPDATE planets SET is_hive = FALSE WHERE planet_id = ANY(CAST(:ids AS INT[]))',
                ['ids' => '{' . implode(',', array_column($rows, 'planet_id')) . '}']);
        }
        return $rows;
    }

    /** Launch a wave when it is due. @return int raiders launched */
    public function wave(array $round, array $settings): int
    {
        // Swarm raiders that were destroyed stay dead.
        $this->db->execute(
            "UPDATE npc_profiles SET state = state || '{\"retired\": true}'::jsonb, respawn_at = NULL
             WHERE (state ->> 'swarm') = 'true' AND (state ->> 'retired') IS NULL
               AND ship_id IN (SELECT ship_id FROM ships WHERE ship_destroyed = TRUE)"
        );
        $due = $this->db->fetchOne('SELECT swarm_wave_at IS NOT NULL AND swarm_wave_at <= now() AS due FROM rounds WHERE round_id = :r',
            ['r' => (int)$round['round_id']]);
        if (!$due || !$due['due']) {
            return 0;
        }
        $this->db->execute('UPDATE rounds SET swarm_wave_at = now() + make_interval(mins => :w) WHERE round_id = :r',
            ['w' => (int)($settings['wave_minutes'] ?? 60), 'r' => (int)$round['round_id']]);
        $hives = $this->livingHives($round);
        $room = count($hives) * self::RAIDERS_PER_HIVE - $this->swarmRaiders();
        $launched = 0;
        foreach ($hives as $hive) {
            if ($launched >= $room) {
                break;
            }
            $r = $this->npcs->spawn('xenobe', ['sector' => (int)$hive['sector_id'], 'temporary' => true]);
            $this->db->execute("UPDATE npc_profiles SET state = state || '{\"swarm\": true}'::jsonb WHERE ship_id = :id", ['id' => $r['ship_id']]);
            $launched++;
        }
        return $launched;
    }

    /** Swarm raiders alive now. */
    public function swarmRaiders(): int
    {
        return (int)$this->db->fetchOne(
            "SELECT COUNT(*) AS c FROM npc_profiles p JOIN ships s ON s.ship_id = p.ship_id
             WHERE (p.state ->> 'swarm') = 'true' AND s.ship_destroyed = FALSE AND (p.state ->> 'retired') IS NULL"
        )['c'];
    }

    /** Planets players (not NPCs) own now. */
    public function playerPlanets(): int
    {
        return (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM planets p JOIN ships s ON s.ship_id = p.owner WHERE s.is_npc = FALSE')['c'];
    }
}
