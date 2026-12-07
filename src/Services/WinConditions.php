<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;

/**
 * Decides when a round is won (docs: GAME_MODES.md, "Win-condition handler"). Runs as the scheduler's round_check task.
 *
 * Teams win: a team's score is the sum of its members' ships.score, and a captain without a team competes alone.
 * NPC ships never count. When the round ends its winner and final top 10 go to the Hall of Fame, which every reset
 * keeps, and the game is locked (AccessGate refuses actions with ROUND_OVER) until the admin starts the next round.
 *
 * - Standard (net_worth_timer): the highest team score when the round's time runs out.
 * - Blitz (target_networth_countdown): the first team to reach the target score starts a countdown, announced in the
 *   news; if it is still at or above the target when the countdown ends, it wins. Dropping below the target cancels
 *   the countdown. If nobody wins by the end of the round, the highest team score wins.
 * - Citadel Control (citadel_timer): every check, the holder of sector 1 (the owner of its strongest planet, or with
 *   no owned planet the captain with the most sector fighters there) adds the time since the last check to their
 *   team's total (citadel_control). The first team to the target time wins; 25, 50, 75 and 90% are announced.
 *   An NPC holder blocks everyone without gaining time. At the end of the round the highest team score wins.
 * - Xenobe Swarm (exterminate_hives, co-op): every check launches the raider wave when it is due (XenobeSwarm) and
 *   announces hives the captains took. The captains win together when no hive is left. The Xenobe win when the round's
 *   time runs out, or when the captains held planets and, after the first day, hold none.
 * - Cold War (wonder_tier): every check finishes the Stellar Gate tiers whose time is up (StellarGate). The team owning
 *   the first planet with a tier-10 gate wins; if none is finished in time, the highest team score wins.
 * - Cold War: Ascension (ascension_level): every check announces teams passing 25/50/75/90% of the target (Ascension).
 *   The first team whose ships' upgrade levels reach `ascension_target` wins; at the end of the round the team with
 *   the most levels (the highest score if nobody has any).
 * - Pirate Havens (infamy_target): every check refreshes the automatic score bounties (InfamyService). The first team
 *   whose Infamy reaches the target wins; at the end of the round the most infamous team wins (the highest score if
 *   nobody earned any).
 */
class WinConditions
{
    /** Teams kept in the Hall of Fame for each round. */
    public const TOP = 10;

    /** Citadel Control: the share of the target time announced in the news. */
    public const CITADEL_MILESTONES = [25, 50, 75, 90];

    /** Citadel Control: most seconds one check may add (a scheduler that was silent for a while gives no windfall). */
    public const CITADEL_MAX_STEP = 300;

    /** This request's round summary (GameRules::summary), for the countdown and round-over banner; set in public/index.php. */
    public static ?array $banner = null;

    /** Xenobe Swarm: seconds after the round starts before losing every planet loses the round. */
    public const SWARM_GRACE = 86400;

    private ?XenobeSwarm $swarm = null;

    private ?StellarGate $gate = null;

    private ?InfamyService $infamy = null;

    private ?AsymmetricFactions $factions = null;

    public function setInfamy(InfamyService $infamy): void
    {
        $this->infamy = $infamy;
    }

    public function setFactions(AsymmetricFactions $factions): void
    {
        $this->factions = $factions;
    }

    public function setGate(StellarGate $gate): void
    {
        $this->gate = $gate;
    }

    public function __construct(private Database $db, private array $config) {}

    public function setSwarm(XenobeSwarm $swarm): void
    {
        $this->swarm = $swarm;
    }

    /** The latest round when it has ended (the game is locked), else null. */
    public function endedRound(): ?array
    {
        try {
            $row = $this->db->fetchOne('SELECT round_id, state, ended_at, winner FROM rounds ORDER BY round_id DESC LIMIT 1');
        } catch (\Throwable) {
            return null;   // no rounds table yet
        }
        return $row && $row['state'] === 'ended' ? $row : null;
    }

    public function isOver(): bool
    {
        return $this->endedRound() !== null;
    }

    /** The Hall of Fame entry of one round (its final top 10), or null. */
    public function results(int $roundId): ?array
    {
        return $this->hallOfFame(1, $roundId)[0] ?? null;
    }

    /**
     * Team standings, best first. A team is keyed "team:ID"; a captain without a team is "ship:ID".
     * @return list<array{key: string, team_id: ?int, name: string, score: int, members: list<array{ship_id: int, name: string, score: int}>}>
     */
    public function standings(?int $limit = null): array
    {
        $rows = $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.score, s.team, t.team_name
             FROM ships s LEFT JOIN teams t ON t.id = s.team
             WHERE s.is_npc = FALSE AND s.ship_destroyed = FALSE
             ORDER BY s.score DESC, s.character_name"
        );
        $teams = [];
        foreach ($rows as $r) {
            $teamId = (int)$r['team'] > 0 && $r['team_name'] !== null ? (int)$r['team'] : null;
            $key = $teamId ? "team:$teamId" : 'ship:' . (int)$r['ship_id'];
            $teams[$key] ??= ['key' => $key, 'team_id' => $teamId, 'name' => $teamId ? (string)$r['team_name'] : (string)$r['character_name'],
                'score' => 0, 'members' => []];
            $teams[$key]['score'] += (int)$r['score'];
            $teams[$key]['members'][] = ['ship_id' => (int)$r['ship_id'], 'name' => (string)$r['character_name'], 'score' => (int)$r['score']];
        }
        $teams = array_values($teams);
        usort($teams, fn($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);
        return $limit !== null ? array_slice($teams, 0, $limit) : $teams;
    }

    /**
     * Asymmetric Factions: a side whose Capital the other side has taken loses. When time runs out, the side with the
     * higher score wins.
     */
    private function capitals(array $round, array $standings): string
    {
        $status = $this->factions->status($round);
        // A side as a standings entry (a side with no players yet still has a name).
        $entry = function (array $side) use ($standings): array {
            foreach ($standings as $team) {
                if ($team['team_id'] === $side['team']) {
                    return $team;
                }
            }
            return ['key' => 'team:' . $side['team'], 'team_id' => $side['team'], 'name' => $side['name'], 'score' => 0, 'members' => []];
        };
        foreach (['empire' => 'rebels', 'rebels' => 'empire'] as $side => $other) {
            if ($status[$side]['fallen']) {
                $winner = $entry($status[$other]);
                $this->end((int)$round['round_id'], $winner, 'capital');
                return "Round over: {$winner['name']} took the " . ($status[$side]['capital']['planet_name'] ?? AsymmetricFactions::CAPITALS[$side]);
            }
        }
        if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
            $sides = [$entry($status['empire']), $entry($status['rebels'])];
            usort($sides, fn($a, $b) => $b['score'] <=> $a['score']);
            $this->end((int)$round['round_id'], $sides[0], 'time');
            return "Round over: time ran out, {$sides[0]['name']} wins";
        }
        return 'Round running: ' . implode(', ', array_map(fn($s) => "{$s['name']} holds " . count($s['relays']) . " of {$s['relays_total']} relays", $status));
    }

    /** The scheduler task: refresh the players' scores, then see whether the round is won. */
    public function check(): string
    {
        $round = $this->db->fetchOne(
            "SELECT *, CAST(EXTRACT(EPOCH FROM ends_at - now()) AS BIGINT) AS seconds_left,
                    CAST(EXTRACT(EPOCH FROM countdown_ends_at - now()) AS BIGINT) AS countdown_left,
                    CAST(EXTRACT(EPOCH FROM now() - started_at) AS BIGINT) AS seconds_in
             FROM rounds ORDER BY round_id DESC LIMIT 1"
        );
        if (!$round) {
            return 'No round';
        }
        if ($round['state'] === 'ended') {
            return 'The round is over';
        }
        $ships = new Ship($this->db);
        foreach ($this->db->fetchAll('SELECT ship_id FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE') as $row) {
            $ships->calculateScore((int)$row['ship_id']);
        }
        $standings = $this->standings();
        $settings = json_decode((string)$round['settings'], true) ?: [];
        $mode = (string)$round['game_mode'];
        $condition = GameRules::modes()[$mode]['win_condition'] ?? 'net_worth_timer';

        if ($condition === 'target_networth_countdown') {
            $result = $this->countdown($round, $settings, $standings);
            if ($result !== null) {
                return $result;
            }
        }
        $note = '';
        if ($condition === 'citadel_timer') {
            [$ended, $note] = $this->citadel($round, $settings, $standings);
            if ($ended) {
                return $note;
            }
        }
        if ($condition === 'infamy_target' && $this->infamy) {
            $this->infamy->refreshBounties();
            $teams = $this->infamy->teams($standings);
            $target = (int)($settings['infamy_target'] ?? 2500);
            $top = $teams[0] ?? null;
            if ($top && $top['infamy'] >= $target) {
                $this->end((int)$round['round_id'], $top, 'infamy');
                return "Round over: {$top['name']} reached " . number_format($top['infamy']) . ' Infamy';
            }
            if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
                $winner = $top && $top['infamy'] > 0 ? $top : ($standings[0] ?? null);
                $this->end((int)$round['round_id'], $winner, $top && $top['infamy'] > 0 ? 'infamy_time' : 'time');
                return 'Round over: time ran out' . ($winner ? ", {$winner['name']} wins" : '');
            }
            return 'Round running' . ($top ? ", most infamous {$top['name']} (" . number_format($top['infamy']) . " of " . number_format($target) . ')' : '');
        }
        if ($condition === 'bounty_target' && $this->infamy) {
            $this->infamy->refreshBounties();
            $teams = $this->infamy->teamBounties($standings);
            $target = (int)($settings['bounty_target'] ?? 5000000);
            $top = $teams[0] ?? null;
            if ($top && $top['bounty'] >= $target) {
                $this->end((int)$round['round_id'], $top, 'bounty');
                return "Round over: {$top['name']} reached a bounty of " . number_format($top['bounty']) . ' credits';
            }
            if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
                $winner = $top && $top['bounty'] > 0 ? $top : ($standings[0] ?? null);
                $this->end((int)$round['round_id'], $winner, $top && $top['bounty'] > 0 ? 'bounty_time' : 'time');
                return 'Round over: time ran out' . ($winner ? ", {$winner['name']} wins" : '');
            }
            return 'Round running' . ($top ? ", most wanted {$top['name']} (" . number_format($top['bounty']) . ' of ' . number_format($target) . ' credits)' : '');
        }
        if ($condition === 'ascension_level') {
            $ascension = new Ascension($this->db);
            $teams = $ascension->teams($standings);
            $target = (int)($settings['ascension_target'] ?? 750);
            $top = $teams[0] ?? null;
            if ($top && $top['levels'] >= $target) {
                $this->end((int)$round['round_id'], $top, 'ascension');
                return "Round over: {$top['name']} reached " . number_format($top['levels']) . ' upgrade levels';
            }
            if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
                $winner = $top && $top['levels'] > 0 ? $top : ($standings[0] ?? null);
                $this->end((int)$round['round_id'], $winner, $top && $top['levels'] > 0 ? 'ascension_time' : 'time');
                return 'Round over: time ran out' . ($winner ? ", {$winner['name']} wins" : '');
            }
            $ascension->announce((int)$round['round_id'], $teams, $target);
            return 'Round running' . ($top ? ", most advanced {$top['name']} (" . number_format($top['levels']) . ' of ' . number_format($target) . ' levels)' : '');
        }
        if ($condition === 'wonder_tier' && $this->gate) {
            foreach ($this->gate->advance() as $p) {
                foreach ($standings as $team) {
                    if (in_array((int)$p['owner'], array_column($team['members'], 'ship_id'), true)) {
                        $this->end((int)$round['round_id'], $team, 'gate');
                        return "Round over: {$team['name']} finished a Stellar Gate on {$p['planet_name']}";
                    }
                }
            }
        }
        if ($condition === 'exterminate_hives' && $this->swarm) {
            return $this->swarm($round, $settings, $standings);
        }
        if ($condition === 'survive_waves' && $this->swarm) {
            return $this->lastStand($round, $settings, $standings);
        }
        if ($condition === 'destroy_enemy_capital' && $this->factions && !empty($round['empire_team'])) {
            return $this->capitals($round, $standings);
        }
        if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
            $this->end((int)$round['round_id'], $standings[0] ?? null, 'time');
            return 'Round over: time ran out' . ($standings ? ", {$standings[0]['name']} wins" : '');
        }
        return 'Round running' . ($standings ? ", leader {$standings[0]['name']} (" . number_format($standings[0]['score']) . ')' : '') . $note;
    }

    /** Xenobe Swarm: waves, fallen hives, and the co-op win or loss. */
    private function swarm(array $round, array $settings, array $standings): string
    {
        $roundId = (int)$round['round_id'];
        $launched = $this->swarm->wave($round, $settings);
        if ($launched) {
            $this->news('The Xenobe hives launch a wave', "$launched Xenobe raider" . ($launched === 1 ? '' : 's')
                . ' left the hives to hunt the captains\' planets.');
        }
        foreach ($this->swarm->fallenHives($round) as $hive) {
            $this->news("{$hive['planet_name']} has fallen", ($hive['taken_by'] ?: 'A captain') . " took {$hive['planet_name']} in sector {$hive['sector_id']}.");
        }
        $hives = count($this->swarm->livingHives($round));
        $planets = $this->swarm->playerPlanets();
        if ($planets > 0 && !$round['swarm_players_had_planets']) {
            $this->db->execute('UPDATE rounds SET swarm_players_had_planets = TRUE WHERE round_id = :r', ['r' => $roundId]);
            $round['swarm_players_had_planets'] = true;
        }
        if ((int)$round['swarm_hives'] > 0 && $hives === 0) {
            $this->end($roundId, $this->captains($standings), 'hives');
            return 'Round over: every hive has fallen, the captains win';
        }
        if ($round['swarm_players_had_planets'] && $planets === 0 && (int)$round['seconds_in'] >= self::SWARM_GRACE) {
            $this->end($roundId, $this->xenobe(), 'planets');
            return 'Round over: the captains lost every planet, the Xenobe win';
        }
        if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
            $this->end($roundId, $this->xenobe(), 'swarm');
            return 'Round over: time ran out with hives standing, the Xenobe win';
        }
        return "Round running, $hives of {$round['swarm_hives']} hives standing, " . $this->swarm->swarmRaiders() . ' swarm raiders'
            . ($launched ? ", $launched launched" : '');
    }

    /**
     * Xenobe Swarm: Last Stand: launch the wave when due; the Xenobe win if `core_raiders` raiders are in the core at
     * once, or the captains held planets and (after the first day) hold none; the captains win if time runs out while
     * they hold a planet.
     */
    private function lastStand(array $round, array $settings, array $standings): string
    {
        $roundId = (int)$round['round_id'];
        $w = $this->swarm->lastStandWave($round, $settings);
        if ($w['launched']) {
            $this->news("Xenobe wave {$w['wave']} comes in from the rim", "{$w['launched']} Xenobe raider" . ($w['launched'] === 1 ? '' : 's')
                . ' came in from the edge of the galaxy, heading for the captains\' planets and the core around sector 1.');
        }
        $planets = $this->swarm->playerPlanets();
        if ($planets > 0 && !$round['swarm_players_had_planets']) {
            $this->db->execute('UPDATE rounds SET swarm_players_had_planets = TRUE WHERE round_id = :r', ['r' => $roundId]);
            $round['swarm_players_had_planets'] = true;
        }
        $inCore = $this->swarm->coreRaiders($round);
        $limit = (int)($settings['core_raiders'] ?? 10);
        if ($inCore >= $limit) {
            $this->end($roundId, $this->xenobe(), 'overrun');
            return "Round over: $inCore raiders overran the core, the Xenobe win";
        }
        if ($round['swarm_players_had_planets'] && $planets === 0 && (int)$round['seconds_in'] >= self::SWARM_GRACE) {
            $this->end($roundId, $this->xenobe(), 'planets');
            return 'Round over: the captains lost every planet, the Xenobe win';
        }
        if ($round['seconds_left'] !== null && (int)$round['seconds_left'] <= 0) {
            if ($planets > 0) {
                $this->end($roundId, $this->captains($standings), 'held_out');
                return 'Round over: the captains held out, the captains win';
            }
            $this->end($roundId, $this->xenobe(), 'planets');
            return 'Round over: time ran out and the captains hold no planet, the Xenobe win';
        }
        $wave = $w['wave'] ?: (int)$round['swarm_waves'];
        return "Round running, wave $wave, " . $this->swarm->swarmRaiders() . " swarm raiders, $inCore of $limit in the core"
            . ($w['launched'] ? ", {$w['launched']} launched" : '');
    }

    /** Xenobe Swarm: every captain wins together. */
    private function captains(array $standings): array
    {
        $members = array_merge(...array_map(fn($t) => $t['members'], $standings ?: [['members' => []]]));
        return ['name' => 'The captains', 'score' => array_sum(array_column($standings, 'score')), 'members' => $members];
    }

    /** Last Stand: the waves launched this round. */
    private function wavesSurvived(int $roundId): int
    {
        return (int)($this->db->fetchOne('SELECT swarm_waves FROM rounds WHERE round_id = :r', ['r' => $roundId])['swarm_waves'] ?? 0);
    }

    /** Xenobe Swarm: the Xenobe's win. */
    private function xenobe(): array
    {
        return ['name' => 'The Xenobe Swarm', 'score' => 0, 'members' => []];
    }

    /**
     * Who holds the contested sector: the owner of its strongest planet (most fighters, then torpedoes), or with no
     * owned planet there, the captain with the most sector fighters. @return ?array{key: ?string, name: string, npc: bool}
     */
    public function citadelHolder(int $sector): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT s.ship_id, s.character_name, s.team, s.is_npc, t.team_name FROM planets p JOIN ships s ON s.ship_id = p.owner
             LEFT JOIN teams t ON t.id = s.team
             WHERE p.sector_id = :s AND p.owner IS NOT NULL ORDER BY p.fighters DESC, p.torps DESC, p.planet_id LIMIT 1',
            ['s' => $sector]
        ) ?? $this->db->fetchOne(
            "SELECT s.ship_id, s.character_name, s.team, s.is_npc, t.team_name FROM sector_defence sd JOIN ships s ON s.ship_id = sd.ship_id
             LEFT JOIN teams t ON t.id = s.team
             WHERE sd.sector_id = :s AND sd.defence_type = 'F' AND sd.quantity > 0 AND sd.rogue_since IS NULL
             GROUP BY s.ship_id, s.character_name, s.team, s.is_npc, t.team_name ORDER BY SUM(sd.quantity) DESC, s.ship_id LIMIT 1",
            ['s' => $sector]
        );
        if (!$row) {
            return null;
        }
        if ($row['is_npc']) {
            return ['key' => null, 'name' => (string)$row['character_name'], 'npc' => true];
        }
        $teamId = (int)$row['team'] > 0 && $row['team_name'] !== null ? (int)$row['team'] : null;
        return ['key' => $teamId ? "team:$teamId" : 'ship:' . (int)$row['ship_id'],
            'name' => $teamId ? (string)$row['team_name'] : (string)$row['character_name'], 'npc' => false];
    }

    /** Citadel Control: credit the holder with the time since the last check. @return array{0: bool, 1: string} [ended, note] */
    private function citadel(array $round, array $settings, array $standings): array
    {
        $id = (int)$round['round_id'];
        $sector = (int)($this->config['citadel']['sector'] ?? 1);
        $target = 3600 * (int)($settings['control_hours'] ?? GameRules::defaultFor((string)$round['game_mode'], 'control_hours', $this->config));
        $holder = $this->citadelHolder($sector);
        $step = $this->db->fetchOne(
            'SELECT CAST(LEAST(GREATEST(EXTRACT(EPOCH FROM now() - citadel_checked_at), 0), :max) AS INTEGER) AS s FROM rounds WHERE round_id = :id',
            ['max' => self::CITADEL_MAX_STEP, 'id' => $id]
        )['s'];
        $step = (int)($step ?? 0);
        $this->db->execute('UPDATE rounds SET citadel_holder = :k, citadel_holder_name = :n, citadel_checked_at = now() WHERE round_id = :id',
            ['k' => $holder['key'] ?? null, 'n' => $holder['name'] ?? null, 'id' => $id]);
        if ($holder === null) {
            return [false, "; sector $sector is unheld"];
        }
        if ($holder['key'] === null) {
            return [false, "; sector $sector is held by {$holder['name']} (NPC)"];
        }
        $row = $this->db->fetchOne(
            'INSERT INTO citadel_control (round_id, team_key, name, seconds) VALUES (:r, :k, :n, :s)
             ON CONFLICT (round_id, team_key) DO UPDATE SET seconds = citadel_control.seconds + EXCLUDED.seconds, name = EXCLUDED.name
             RETURNING seconds, announced',
            ['r' => $id, 'k' => $holder['key'], 'n' => $holder['name'], 's' => $step]
        );
        $seconds = (int)$row['seconds'];
        $percent = $target > 0 ? intdiv($seconds * 100, $target) : 100;
        $hours = GameRules::format('control_hours', $target / 3600);
        // Announce the highest milestone newly passed (one news item even if a check passes two).
        $passed = array_filter(self::CITADEL_MILESTONES, fn($m) => $m > (int)$row['announced'] && $percent >= $m && $percent < 100);
        if ($passed) {
            $m = max($passed);
            $this->db->execute('UPDATE citadel_control SET announced = :m WHERE round_id = :r AND team_key = :k', ['m' => $m, 'r' => $id, 'k' => $holder['key']]);
            $this->news("{$holder['name']} has held sector $sector for $m% of the time",
                "{$holder['name']} has now held sector $sector for " . GameRules::timeLeft($seconds) . " in total, $m% of the $hours needed to win the round.");
        }
        if ($seconds >= $target) {
            $winner = null;
            foreach ($standings as $team) {
                if ($team['key'] === $holder['key']) {
                    $winner = $team;
                }
            }
            $winner ??= ['key' => $holder['key'], 'name' => $holder['name'], 'score' => 0, 'members' => []];
            $this->end($id, $winner, 'citadel');
            return [true, "Round over: {$holder['name']} held sector $sector for $hours in total"];
        }
        return [false, "; sector $sector held by {$holder['name']} ($percent%)"];
    }

    /** Citadel Control: each team's time holding the sector this round, longest first. */
    public function citadelTimes(int $roundId, int $limit = self::TOP): array
    {
        try {
            return array_map(fn($r) => ['key' => $r['team_key'], 'name' => $r['name'], 'seconds' => (int)$r['seconds']],
                $this->db->fetchAll('SELECT team_key, name, seconds FROM citadel_control WHERE round_id = :r AND seconds > 0
                    ORDER BY seconds DESC, name LIMIT ' . max(1, $limit), ['r' => $roundId]));
        } catch (\Throwable) {
            return [];
        }
    }

    /** Blitz: start, cancel or finish the countdown. Returns a result when it decided something, else null. */
    private function countdown(array $round, array $settings, array $standings): ?string
    {
        $mode = (string)$round['game_mode'];
        $target = (int)($settings['target_score'] ?? GameRules::defaultFor($mode, 'target_score', $this->config));
        $minutes = (int)($settings['countdown_minutes'] ?? GameRules::defaultFor($mode, 'countdown_minutes', $this->config));
        $id = (int)$round['round_id'];

        if ($round['state'] === 'countdown') {
            $holder = null;
            foreach ($standings as $team) {
                if ($team['key'] === $round['countdown_team']) {
                    $holder = $team;
                }
            }
            if ($holder === null || $holder['score'] < $target) {
                $this->db->execute(
                    "UPDATE rounds SET state = 'running', countdown_team = NULL, countdown_name = NULL, countdown_ends_at = NULL WHERE round_id = :id",
                    ['id' => $id]
                );
                $this->news('The countdown is broken',
                    "{$round['countdown_name']} fell below the target score of " . number_format($target) . '. The race for the billions is open again.');
                return "Countdown cancelled: {$round['countdown_name']} fell below the target";
            }
            if ((int)$round['countdown_left'] <= 0) {
                $this->end($id, $holder, 'target');
                return "Round over: {$holder['name']} held the target score to the end of the countdown";
            }
            return null;
        }

        $leader = $standings[0] ?? null;
        if ($leader !== null && $leader['score'] >= $target && (int)$round['seconds_left'] > 0) {
            $this->db->execute(
                "UPDATE rounds SET state = 'countdown', countdown_team = :k, countdown_name = :n,
                        countdown_ends_at = now() + make_interval(mins => :m) WHERE round_id = :id",
                ['k' => $leader['key'], 'n' => $leader['name'], 'm' => $minutes, 'id' => $id]
            );
            $this->news("{$leader['name']} reached the target",
                "{$leader['name']} reached a score of " . number_format($leader['score']) . ', past the target of ' . number_format($target)
                . ". If they stay above it for $minutes minutes, they win the round.");
            return "Countdown started for {$leader['name']}";
        }
        return null;
    }

    /** End the round now (Admin -> Universe): the highest team score wins. */
    public function endNow(): array
    {
        $round = $this->db->fetchOne('SELECT round_id, state FROM rounds ORDER BY round_id DESC LIMIT 1');
        if (!$round) {
            return ['success' => false, 'error' => 'There is no round to end', 'code' => 'NO_ROUND'];
        }
        if ($round['state'] === 'ended') {
            return ['success' => false, 'error' => 'The round is already over', 'code' => 'ROUND_OVER'];
        }
        $ships = new Ship($this->db);
        foreach ($this->db->fetchAll('SELECT ship_id FROM ships WHERE is_npc = FALSE AND ship_destroyed = FALSE') as $row) {
            $ships->calculateScore((int)$row['ship_id']);
        }
        $standings = $this->standings();
        $this->end((int)$round['round_id'], $standings[0] ?? null, 'admin');
        return ['success' => true, 'message' => 'The round is over' . ($standings ? ": {$standings[0]['name']} wins" : '; nobody was playing')];
    }

    /** Close the round, record the winner, write the Hall of Fame entry and the news. */
    private function end(int $roundId, ?array $winner, string $reason): void
    {
        // Citadel Control: each team's time holding the sector goes with the standings.
        $held = array_column($this->citadelTimes($roundId, 1000), 'seconds', 'key');
        $standings = array_map(fn($t) => ['name' => $t['name'], 'score' => $t['score'], 'members' => array_column($t['members'], 'name')]
            + ($held ? ['control_seconds' => (int)($held[$t['key']] ?? 0)] : []), $this->standings(self::TOP));
        // The scheduler runs each task inside its own transaction; only open one when called from elsewhere.
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $round = $this->db->fetchOne('SELECT * FROM rounds WHERE round_id = :id FOR UPDATE', ['id' => $roundId]);
            if (!$round || $round['state'] === 'ended') {
                if ($own) {
                    $pdo->rollBack();
                }
                return;
            }
            $w = $winner ? ['name' => $winner['name'], 'score' => $winner['score'], 'members' => array_column($winner['members'], 'name'),
                'reason' => $reason] : ['name' => null, 'score' => 0, 'members' => [], 'reason' => $reason];
            $this->db->execute(
                "UPDATE rounds SET state = 'ended', ended_at = now(), countdown_ends_at = NULL, winner = CAST(:w AS JSONB) WHERE round_id = :id",
                ['w' => json_encode($w), 'id' => $roundId]
            );
            $mode = (string)$round['game_mode'];
            $label = GameRules::title($mode);
            $modifiers = json_decode((string)$round['modifiers'], true) ?: [];
            $this->db->execute(
                'INSERT INTO hall_of_fame (round_id, game_mode, mode_label, layout, modifiers, started_at, reason, winner_name, winner_score, winner_members, standings)
                 VALUES (:r, :m, :l, :layout, :mods, :s, :reason, :wn, :ws, CAST(:wm AS JSONB), CAST(:st AS JSONB))',
                ['r' => $roundId, 'm' => $mode, 'l' => $label, 'layout' => $round['layout'], 'mods' => UniverseModifiers::describe($modifiers) ?: null,
                 's' => $round['started_at'], 'reason' => $reason, 'wn' => $w['name'], 'ws' => $w['score'],
                 'wm' => json_encode($w['members']), 'st' => json_encode($standings)]
            );
            if ($winner) {
                $how = match ($reason) {
                    'target' => 'held the target score until the countdown ran out',
                    'citadel' => 'held sector ' . (int)($this->config['citadel']['sector'] ?? 1) . ' long enough to win',
                    'hives' => 'destroyed every Xenobe hive together',
                    'gate' => 'finished a tier-10 Stellar Gate first',
                    'infamy' => 'reached the target Infamy first (' . number_format((int)($winner['infamy'] ?? 0)) . ')',
                    'bounty' => 'had the target price on their heads first (' . number_format((int)($winner['bounty'] ?? 0)) . ' credits)',
                    'bounty_time' => 'were the most wanted when time ran out (' . number_format((int)($winner['bounty'] ?? 0)) . ' credits of bounty)',
                    'ascension' => 'raised their ships to the target upgrade level first (' . number_format((int)($winner['levels'] ?? 0)) . ' levels)',
                    'ascension_time' => 'had the most upgrade levels when time ran out (' . number_format((int)($winner['levels'] ?? 0)) . ')',
                    'infamy_time' => 'was the most infamous when time ran out (' . number_format((int)($winner['infamy'] ?? 0)) . ' Infamy)',
                    'swarm' => 'outlasted the captains: hives still stood when time ran out',
                    'planets' => 'took every planet the captains held',
                    'overrun' => 'overran the core around sector 1',
                    'held_out' => 'held out against every Xenobe wave (' . number_format($this->wavesSurvived($roundId)) . ')',
                    'capital' => 'took the enemy Capital',
                    'admin' => 'led when the administrators closed the round',
                    default => 'had the highest score when time ran out',
                };
                $this->news("{$winner['name']} win" . (in_array($reason, ['hives', 'swarm', 'planets', 'overrun', 'held_out'], true) ? '' : 's') . ' the round', "{$winner['name']} $how"
                    . ($winner['members'] || $winner['score'] ? ', with a score of ' . number_format($winner['score']) : '')
                    . ". The round of $label is over; the results are in the Hall of Fame.");
            } else {
                $this->news('The round is over', "The round of $label is over with no winner.");
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function news(string $headline, string $text): void
    {
        $this->db->execute("INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'round')",
            ['h' => mb_substr($headline, 0, 200), 't' => $text]);
    }

    /** Hall of Fame entries, newest first (or the one of a round). */
    public function hallOfFame(int $limit = 50, ?int $roundId = null): array
    {
        try {
            $rows = $this->db->fetchAll('SELECT * FROM hall_of_fame' . ($roundId !== null ? ' WHERE round_id = :r' : '')
                . ' ORDER BY ended_at DESC, id DESC LIMIT ' . max(1, min($limit, 200)), $roundId !== null ? ['r' => $roundId] : []);
        } catch (\Throwable) {
            return [];
        }
        return array_map(function ($r) {
            $layout = $r['layout'] !== null ? (UniverseGenerator::LAYOUTS[$r['layout']] ?? $r['layout']) : null;
            return [
                'round_id' => (int)$r['round_id'], 'mode' => $r['game_mode'], 'mode_label' => $r['mode_label'],
                'layout' => $r['layout'], 'layout_label' => $layout, 'modifiers' => $r['modifiers'],
                'started_at' => $r['started_at'], 'ended_at' => $r['ended_at'], 'reason' => $r['reason'],
                'winner' => $r['winner_name'] !== null ? ['name' => $r['winner_name'], 'score' => (int)$r['winner_score'],
                    'members' => json_decode((string)$r['winner_members'], true) ?: []] : null,
                'standings' => json_decode((string)$r['standings'], true) ?: [],
            ];
        }, $rows);
    }
}
