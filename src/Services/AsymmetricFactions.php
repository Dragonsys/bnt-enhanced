<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Asymmetric Factions (game mode): two locked sides, the Empire and the Rebellion.
 *
 * - seed(): when the round starts, each side gets a team led by a command NPC (kept out of play: retired, so it never
 *   moves or respawns, and docked on its Capital), a Capital planet and `relays` relay planets. The Empire's are in the
 *   core, nearest sector 1; the Rebellion's are scattered far out. Every player is put on a side.
 * - assign(): a captain joins the side with fewer players and gets that side's ship: the Empire's is tougher (hull,
 *   beams, armour, shields) and starts in sector 1; the Rebellion's is faster and harder to see (engines, cloak,
 *   sensors) and starts at the Rebel Capital.
 * - Teams are locked for the round: nobody creates, joins or leaves a team (Team::locked()).
 * - A Capital cannot be attacked while its side holds any of its relays (CombatService). A side whose Capital is taken
 *   by the other side loses (WinConditions).
 */
class AsymmetricFactions
{
    public const SIDES = ['empire' => 'The Empire', 'rebels' => 'The Rebellion'];
    public const COMMAND = ['empire' => 'Imperial Command', 'rebels' => 'Rebel Command'];
    public const CAPITALS = ['empire' => 'Imperial Capital', 'rebels' => 'Rebel Capital'];
    public const RELAYS = ['empire' => 'Imperial Relay', 'rebels' => 'Rebel Relay'];
    /** Tech levels each side's ships start with on top of their ship type's. */
    public const LOADOUT = [
        'empire' => ['hull' => 2, 'beams' => 2, 'armor' => 2, 'shields' => 2],
        'rebels' => ['engines' => 2, 'cloak' => 2, 'sensors' => 2],
    ];

    public function __construct(private Database $db, private ?NpcService $npcs = null) {}

    /** The current round if it is an Asymmetric Factions round still running. */
    public function round(): ?array
    {
        try {
            $round = $this->db->fetchOne('SELECT * FROM rounds ORDER BY round_id DESC LIMIT 1');
        } catch (\Throwable) {
            return null;
        }
        return $round && $round['game_mode'] === 'asymmetric_factions' && $round['state'] !== 'ended' && !empty($round['empire_team'])
            ? $round : null;
    }

    /** Teams cannot be created, joined or left this round. */
    public function teamsLocked(): bool
    {
        return $this->round() !== null;
    }

    /** Place the sides' teams, Capitals and relays for a new round and put every player on a side. @return array<string, int> side => team id */
    public function seed(int $roundId, array $settings): array
    {
        $relays = max(1, (int)($settings['relays'] ?? 3));
        $order = $this->sectorsByDistance();
        if (count($order) < 2) {
            return [];
        }
        // The Empire: the Capital and relays nearest sector 1. The Rebellion: the Capital farthest away, the relays
        // scattered through the outer half.
        $empire = array_slice($order, 0, $relays + 1);
        $outer = array_values(array_diff(array_slice($order, intdiv(count($order), 2)), $empire));
        $rebelCapital = array_pop($outer) ?? end($order);
        shuffle($outer);
        $place = [
            'empire' => [$empire[0], array_slice($empire, 1)],
            'rebels' => [$rebelCapital, array_slice($outer, 0, $relays)],
        ];
        $teams = [];
        foreach ($place as $side => [$capitalSector, $relaySectors]) {
            $command = $this->command($side, $capitalSector);
            $teams[$side] = $this->team($side, $command, $roundId);
            $capital = $this->planet(self::CAPITALS[$side], $capitalSector, $command, $side, 'capital',
                (int)($settings['capital_fighters'] ?? 50000));
            foreach (array_values($relaySectors) as $i => $sector) {
                $this->planet(self::RELAYS[$side] . ' ' . ($i + 1), $sector, $command, $side, 'relay',
                    (int)($settings['relay_fighters'] ?? 10000));
            }
            // The command NPC waits on its Capital, out of reach: only the planets can be fought.
            $this->db->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $capital, 'id' => $command]);
        }
        $this->db->execute('UPDATE rounds SET empire_team = :e, rebel_team = :r WHERE round_id = :id',
            ['e' => $teams['empire'], 'r' => $teams['rebels'], 'id' => $roundId]);
        // Players kept from the last round leave their teams and are dealt out to the sides, strongest first.
        $this->db->execute('UPDATE ships SET team = 0 WHERE is_npc = FALSE');
        $this->db->execute('DELETE FROM team_invitations');
        foreach ($this->db->fetchAll('SELECT ship_id FROM ships WHERE is_npc = FALSE ORDER BY score DESC, ship_id') as $row) {
            $this->assign((int)$row['ship_id']);
        }
        return $teams;
    }

    /**
     * Put a captain on the side with fewer players (the Rebellion on a tie: the Empire's ships are stronger) and give
     * them that side's ship. Does nothing outside an Asymmetric Factions round. @return string|null the side
     */
    public function assign(int $shipId): ?string
    {
        $round = $this->round();
        if (!$round) {
            return null;
        }
        $count = fn(int $team) => (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM ships WHERE team = :t AND is_npc = FALSE AND ship_id <> :me',
            ['t' => $team, 'me' => $shipId])['c'];
        $side = $count((int)$round['empire_team']) < $count((int)$round['rebel_team']) ? 'empire' : 'rebels';
        $team = (int)$round[$side === 'empire' ? 'empire_team' : 'rebel_team'];
        $set = implode(', ', array_map(fn($col, $n) => "$col = $col + " . (int)$n, array_keys(self::LOADOUT[$side]), self::LOADOUT[$side]));
        $start = $side === 'empire' ? 1 : (int)($this->capital($round, 'rebels')['sector_id'] ?? 1);
        $this->db->execute("UPDATE ships SET team = :t, sector = :s, on_planet = FALSE, planet_id = 0, $set WHERE ship_id = :id",
            ['t' => $team, 's' => $start, 'id' => $shipId]);
        return $side;
    }

    /** Which side a team is. */
    public function sideOfTeam(array $round, int $team): ?string
    {
        return match (true) {
            $team > 0 && $team === (int)$round['empire_team'] => 'empire',
            $team > 0 && $team === (int)$round['rebel_team'] => 'rebels',
            default => null,
        };
    }

    public function capital(array $round, string $side): ?array
    {
        return $this->db->fetchOne(
            "SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, s.team AS owner_team
             FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner
             WHERE p.faction_side = :side AND p.faction_role = 'capital' ORDER BY p.planet_id DESC LIMIT 1",
            ['side' => $side]
        ) ?: null;
    }

    /** A side's relays still held by the side. */
    public function heldRelays(array $round, string $side): array
    {
        return $this->db->fetchAll(
            "SELECT p.planet_id, p.planet_name, p.sector_id FROM planets p JOIN ships s ON s.ship_id = p.owner
             WHERE p.faction_side = :side AND p.faction_role = 'relay' AND s.team = :team ORDER BY p.planet_id",
            ['side' => $side, 'team' => (int)$round[$side === 'empire' ? 'empire_team' : 'rebel_team']]
        );
    }

    /** Is this planet a Capital still shielded by its side's relays? @return string|null the refusal message */
    public function shielded(array $planet): ?string
    {
        if (($planet['faction_role'] ?? null) !== 'capital' || !($round = $this->round())) {
            return null;
        }
        $side = (string)$planet['faction_side'];
        $held = count($this->heldRelays($round, $side));
        return $held > 0
            ? "The {$planet['planet_name']} is shielded while " . self::SIDES[$side] . " holds $held relay" . ($held === 1 ? '' : 's') . '. Take the relays first.'
            : null;
    }

    /**
     * The state of both sides: Capital, relays held, players, and who has taken the Capital.
     * @return array<string, array{name: string, team: int, capital: ?array, relays: array, relays_total: int, players: int, fallen: bool}>
     */
    public function status(array $round): array
    {
        $out = [];
        foreach (self::SIDES as $side => $name) {
            $team = (int)$round[$side === 'empire' ? 'empire_team' : 'rebel_team'];
            $capital = $this->capital($round, $side);
            $out[$side] = [
                'name' => (string)($this->db->fetchOne('SELECT team_name FROM teams WHERE id = :t', ['t' => $team])['team_name'] ?? $name),
                'team' => $team,
                'capital' => $capital,
                'relays' => $this->heldRelays($round, $side),
                'relays_total' => (int)$this->db->fetchOne("SELECT COUNT(*) AS c FROM planets WHERE faction_side = :s AND faction_role = 'relay'", ['s' => $side])['c'],
                'players' => (int)$this->db->fetchOne('SELECT COUNT(*) AS c FROM ships WHERE team = :t AND is_npc = FALSE', ['t' => $team])['c'],
                // Fallen: the Capital is gone, or the other side owns it.
                'fallen' => !$capital || ($capital['owner_team'] !== null && (int)$capital['owner_team'] !== $team
                    && (int)$capital['owner_team'] === (int)$round[$side === 'empire' ? 'rebel_team' : 'empire_team']),
            ];
        }
        return $out;
    }

    /** Sectors a side can be placed in (not sector 1, a starbase or FedSpace), nearest sector 1 first. @return int[] */
    private function sectorsByDistance(): array
    {
        $ok = array_flip(array_map('intval', array_column($this->db->fetchAll(
            'SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
             WHERE u.sector_id <> 1 AND NOT u.is_starbase AND NOT COALESCE(z.is_federation, FALSE)'
        ), 'sector_id')));
        $next = [];
        foreach ($this->db->fetchAll('SELECT link_start, link_dest FROM links') as $l) {
            $next[(int)$l['link_start']][] = (int)$l['link_dest'];
        }
        $dist = [1 => 0];
        $queue = [1];
        while ($queue) {
            $at = array_shift($queue);
            foreach ($next[$at] ?? [] as $to) {
                if (!isset($dist[$to])) {
                    $dist[$to] = $dist[$at] + 1;
                    $queue[] = $to;
                }
            }
        }
        $order = array_keys(array_intersect_key($dist, $ok));
        usort($order, fn($a, $b) => [$dist[$a], $a] <=> [$dist[$b], $b]);
        return $order;
    }

    /** The side's command NPC: owns the side's planets and founds its team, never plays. */
    private function command(string $side, int $sector): int
    {
        $npc = $this->npcs->spawn('free', ['name' => self::COMMAND[$side], 'sector' => $sector]);
        $id = (int)$npc['ship_id'];
        $this->db->execute(
            "UPDATE npc_profiles SET state = state || '{\"retired\": true, \"faction_command\": true}'::jsonb, respawn_at = NULL WHERE ship_id = :id",
            ['id' => $id]
        );
        $name = self::COMMAND[$side];
        $taken = $this->db->fetchOne('SELECT 1 FROM ships WHERE character_name = :n AND ship_id <> :id', ['n' => $name, 'id' => $id]);
        $this->db->execute('UPDATE ships SET turns = 0, character_name = :n WHERE ship_id = :id',
            ['n' => $taken ? (string)$npc['character_name'] : $name, 'id' => $id]);
        return $id;
    }

    private function team(string $side, int $command, int $roundId): int
    {
        $name = self::SIDES[$side];
        if ($this->db->fetchOne('SELECT 1 FROM teams WHERE team_name = :n', ['n' => $name])) {
            $name .= " (Round $roundId)";
        }
        $id = (int)$this->db->fetchOne(
            'INSERT INTO teams (team_name, description, creator) VALUES (:n, :d, :c) RETURNING id',
            ['n' => $name, 'd' => $side === 'empire' ? 'Hold the core. Take the Rebel Capital.' : 'Strike from the rim. Take the Imperial Capital.', 'c' => $command]
        )['id'];
        $this->db->execute('UPDATE ships SET team = :t WHERE ship_id = :id', ['t' => $id, 'id' => $command]);
        return $id;
    }

    private function planet(string $name, int $sector, int $owner, string $side, string $role, int $fighters): int
    {
        return (int)$this->db->fetchOne(
            "INSERT INTO planets (planet_name, sector_id, owner, colonists, fighters, torps, base, faction_side, faction_role, ore, organics, goods, energy)
             VALUES (:n, :s, :o, 1000000, :f, :t, TRUE, :side, :role, 100000, 100000, 100000, 100000) RETURNING planet_id",
            ['n' => $name, 's' => $sector, 'o' => $owner, 'f' => $fighters, 't' => intdiv($fighters, 10), 'side' => $side, 'role' => $role]
        )['planet_id'];
    }
}
