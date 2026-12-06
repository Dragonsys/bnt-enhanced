<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Builds the universe: sectors with ports and starbases, warp links, Federation space around sector 1, the Free Trade
 * Zone and War Zone clusters, black markets and unowned planets. Used by scripts/create_universe.php and by the admin
 * Universe page, which can also reset an existing universe (keeping or wiping the players) and build a new one.
 */
class UniverseGenerator
{
    public const MODES = ['keep_players', 'wipe_all'];

    /** Map tables cleared by every reset (each is referenced only by others in the list). */
    private const MAP_TABLES = ['universe', 'links', 'planets', 'sector_defence', 'traderoutes', 'ship_known_ports',
        'movement_log', 'game_events', 'rumour_seeds', 'rumour_purchases'];

    /** Player and history tables also cleared by a full wipe (ships themselves are deleted afterwards). */
    private const PLAYER_TABLES = ['alignment_log', 'api_tokens', 'api_rate_buckets', 'attack_logs', 'bounties', 'bounty',
        'ibank_accounts', 'igb_transfers', 'news_candidates', 'interview_requests', 'logs', 'messages', 'milestones', 'news',
        'npc_profiles', 'npc_events', 'npc_action_log', 'npc_alerts', 'password_resets', 'team_invitations', 'team_messages',
        'team_treasury_log', 'teams'];

    private const PORT_TYPES = ['none', 'none', 'none', 'ore', 'organics', 'goods', 'energy'];
    private const PLANET_NAMES = ['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta', 'Theta', 'Iota', 'Kappa'];
    private const PLANET_SUFFIXES = ['Prime', 'II', 'III', 'IV', 'V', 'Minor', 'Major', 'Centauri', 'Proxima'];

    /** @var ?callable(string): void */
    private $log = null;

    public function __construct(
        private Database $db,
        private array $config,
        private ?ContrabandService $contraband = null,
        private ?SectorGraph $graph = null,
        private ?SectorRules $rules = null,
        private ?RealspaceService $realspace = null
    ) {}

    /** Progress lines (the CLI script prints them). */
    public function setLogger(?callable $log): void
    {
        $this->log = $log;
    }

    public function minSectors(): int
    {
        return (int)($this->config['universe']['min_sectors'] ?? 10);
    }

    public function maxSectors(): int
    {
        return (int)($this->config['game']['sector_max'] ?? 5000);
    }

    public function maxPlanets(): int
    {
        return (int)($this->config['universe']['max_planets'] ?? 10000);
    }

    /** @return array{sectors: int, links: int, planets: int, owned_planets: int, players: int, npcs: int, teams: int} */
    public function status(): array
    {
        $n = fn(string $sql) => (int)($this->db->fetchOne($sql)['c'] ?? 0);
        return [
            'sectors' => $n('SELECT COUNT(*) AS c FROM universe'),
            'links' => $n('SELECT COUNT(*) AS c FROM links'),
            'planets' => $n('SELECT COUNT(*) AS c FROM planets'),
            'owned_planets' => $n('SELECT COUNT(*) AS c FROM planets WHERE owner IS NOT NULL AND owner > 0'),
            'players' => $n('SELECT COUNT(*) AS c FROM ships WHERE is_npc = FALSE'),
            'npcs' => $n('SELECT COUNT(*) AS c FROM ships WHERE is_npc = TRUE'),
            'teams' => $n('SELECT COUNT(*) AS c FROM teams'),
        ];
    }

    /**
     * Build a universe in an empty database.
     *
     * @return array{success: bool, error?: string, code?: string, sectors?: int, links?: int, planets?: int, starbases?: int, black_markets?: int, message?: string}
     */
    public function create(int $sectors, int $planets): array
    {
        if ($error = $this->validate($sectors, $planets)) {
            return $error;
        }
        if ($this->status()['sectors'] > 0) {
            return ['success' => false, 'error' => 'A universe already exists; reset it instead', 'code' => 'UNIVERSE_EXISTS'];
        }
        return $this->inTransaction(fn() => $this->build($sectors, $planets));
    }

    /**
     * Clear the universe and build a new one. 'keep_players' keeps every account, ship, credit balance, team and the
     * news, and moves all ships to sector 1; 'wipe_all' also deletes every player and NPC account and their history.
     *
     * @return array{success: bool, error?: string, code?: string, sectors?: int, links?: int, planets?: int, message?: string}
     */
    public function reset(string $mode, int $sectors, int $planets): array
    {
        if (!in_array($mode, self::MODES, true)) {
            return ['success' => false, 'error' => 'Choose whether to keep or wipe the players', 'code' => 'INVALID_MODE'];
        }
        if ($error = $this->validate($sectors, $planets)) {
            return $error;
        }
        return $this->inTransaction(function () use ($mode, $sectors, $planets) {
            $this->say('Clearing the old universe...');
            $this->truncate(self::MAP_TABLES);
            if ($mode === 'wipe_all') {
                $this->say('Deleting all player and NPC accounts...');
                $this->truncate(self::PLAYER_TABLES);
                $this->db->execute('DELETE FROM bans WHERE ship_id IS NOT NULL');   // IP bans stay
                $this->db->execute('DELETE FROM ships');
                $this->db->execute("SELECT setval(pg_get_serial_sequence('ships', 'ship_id'), 1, false)");
                $this->db->execute('UPDATE zones SET owner = NULL');
            } else {
                $this->db->execute('UPDATE ships SET sector = 1, on_planet = FALSE, planet_id = 0');
            }
            $result = $this->build($sectors, $planets);
            $this->db->execute(
                "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'event')",
                $mode === 'wipe_all'
                    ? ['h' => 'A new game begins', 't' => "A new universe of {$result['sectors']} sectors has formed. Every captain starts fresh."]
                    : ['h' => 'The galaxy has been remade', 't' => "A new universe of {$result['sectors']} sectors has formed. Every ship has been recalled to sector 1; planets, sector defences and trade routes from the old universe are gone."]
            );
            $result['message'] = ($mode === 'wipe_all' ? 'Everything was wiped and a new universe' : 'A new universe')
                . " of {$result['sectors']} sectors and {$result['planets']} planets was created"
                . ($mode === 'wipe_all' ? '' : '; all ships are in sector 1');
            return $result;
        });
    }

    private function validate(int $sectors, int $planets): ?array
    {
        if ($sectors < $this->minSectors() || $sectors > $this->maxSectors()) {
            return ['success' => false, 'code' => 'INVALID_SECTORS',
                'error' => "The universe needs {$this->minSectors()} to {$this->maxSectors()} sectors"];
        }
        if ($planets < 0 || $planets > $this->maxPlanets()) {
            return ['success' => false, 'code' => 'INVALID_PLANETS', 'error' => "Choose 0 to {$this->maxPlanets()} planets"];
        }
        return null;
    }

    private function inTransaction(callable $work): array
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Universe generation failed: ' . $e->getMessage(), 'code' => 'GENERATION_FAILED'];
        }
        $this->graph?->refresh();
        $this->rules?->forget();
        return $result;
    }

    /** TRUNCATE the tables of this list that exist (older databases may lack some). */
    private function truncate(array $tables): void
    {
        $have = array_column($this->db->fetchAll("SELECT tablename FROM pg_tables WHERE schemaname = 'public'"), 'tablename');
        $tables = array_values(array_intersect($tables, $have));
        if ($tables) {
            $this->db->execute('TRUNCATE ' . implode(', ', $tables) . ' RESTART IDENTITY');
        }
    }

    private function say(string $line): void
    {
        if ($this->log) {
            ($this->log)($line);
        }
    }

    /** @return array{success: bool, sectors: int, links: int, planets: int, starbases: int, black_markets: int, message: string} */
    private function build(int $numSectors, int $numPlanets): array
    {
        $this->say("Creating $numSectors sectors...");
        $starbasePct = (float)($this->config['game']['starbase_percentage'] ?? 5.0);
        $economy = $this->config['port_economy'];
        $rows = [];
        $ports = 0;
        $starbases = 0;
        for ($i = 1; $i <= $numSectors; $i++) {
            $portType = self::PORT_TYPES[array_rand(self::PORT_TYPES)];
            // The port's own product starts full; the other commodities (its imports) start partly stocked.
            $stock = [];
            foreach (['ore', 'organics', 'goods', 'energy'] as $c) {
                $limit = (int)$this->config['trading'][$c]['limit'];
                $stock[$c] = $portType === $c ? $limit
                    : random_int((int)($limit * $economy['import_start_min_pct'] / 100), (int)($limit * $economy['import_start_max_pct'] / 100));
            }
            // Sector 1 is always a starbase; about starbase_percentage of the other ports become one.
            $isStarbase = $i === 1;
            if ($i > 1 && $portType !== 'none') {
                $ports++;
                $needed = (int)ceil($ports * $starbasePct / 100) - $starbases;
                if ($needed > 0) {
                    $chance = min(1.0, $needed / max(1, ($numSectors - $i) / 4));
                    $isStarbase = (mt_rand() / mt_getrandmax()) < $chance;
                }
            }
            $starbases += ($isStarbase && $i > 1) ? 1 : 0;
            $rows[] = [$i, "Sector $i", $portType, $stock['ore'], $stock['organics'], $stock['goods'], $stock['energy'],
                $portType !== 'none' ? random_int(5000, 50000) : 0, $isStarbase ? 'true' : 'false'];
        }
        $this->insert('universe', ['sector_id', 'sector_name', 'port_type', 'port_ore', 'port_organics', 'port_goods', 'port_energy',
            'port_colonists', 'is_starbase'], $rows, ['is_starbase' => 'BOOLEAN']);
        $this->db->execute("SELECT setval(pg_get_serial_sequence('universe', 'sector_id'), :n)", ['n' => $numSectors]);

        // Links: a chain through every sector (so all are reachable), closed into a loop, plus 2-5 random links each.
        $this->say('Creating links between sectors...');
        $adjacency = [];
        $link = function (int $a, int $b) use (&$adjacency): void {
            if ($a !== $b) {
                $adjacency[$a][$b] = true;
                $adjacency[$b][$a] = true;
            }
        };
        for ($i = 1; $i < $numSectors; $i++) {
            $link($i, $i + 1);
        }
        $link($numSectors, 1);
        for ($s = 1; $s <= $numSectors; $s++) {
            $want = min(random_int(2, 5), $numSectors - 1);
            $added = [];
            for ($guard = 0; count($added) < $want && $guard < 50; $guard++) {
                $t = random_int(1, $numSectors);
                if ($t !== $s && !isset($added[$t])) {
                    $added[$t] = true;
                    $link($s, $t);
                }
            }
        }
        $linkRows = [];
        foreach ($adjacency as $a => $targets) {
            foreach (array_keys($targets) as $b) {
                $linkRows[] = [$a, $b];
            }
        }
        $this->insert('links', ['link_start', 'link_dest'], $linkRows);

        // Positions in space for realspace travel, following the links.
        if ($this->realspace) {
            $this->say('Placing sectors in space...');
            $this->realspace->forget();
            $this->realspace->ensureCoordinates();
        }

        // Sector 1 and its neighbours are Federation space (zone 2); then a Free Trade Zone (3) and a War Zone (4),
        // each a connected cluster of about 8% of the universe, as homes for the NPC factions.
        $this->say('Marking Federation space and the faction zones...');
        $this->db->execute('UPDATE zones SET is_federation = TRUE WHERE zone_id = 2');
        $zone = [];
        foreach (array_merge([1], array_keys($adjacency[1] ?? [])) as $s) {
            $zone[$s] = 2;
        }
        foreach ([3, 4] as $zoneId) {
            $free = array_values(array_filter(range(1, $numSectors), fn($s) => !isset($zone[$s])));
            if (!$free) {
                break;
            }
            $target = max(3, (int)round($numSectors * 0.08));
            $queue = [$free[array_rand($free)]];
            $members = 0;
            while ($queue && $members < $target) {
                $node = array_shift($queue);
                if (isset($zone[$node])) {
                    continue;
                }
                $zone[$node] = $zoneId;
                $members++;
                foreach (array_keys($adjacency[$node] ?? []) as $n) {
                    $queue[] = $n;
                }
            }
        }
        foreach ([2, 3, 4] as $zoneId) {
            $ids = array_keys(array_filter($zone, fn($z) => $z === $zoneId));
            if ($ids) {
                // Starbases outside FedSpace keep the neutral zone.
                $this->db->execute('UPDATE universe SET zone_id = :z WHERE sector_id = ANY(CAST(:ids AS INT[]))'
                    . ($zoneId === 2 ? '' : ' AND is_starbase = FALSE'), ['z' => $zoneId, 'ids' => '{' . implode(',', $ids) . '}']);
            }
        }

        // Black markets for contraband (never in FedSpace or at starbases).
        $markets = $this->contraband ? $this->contraband->markMarkets() : 0;

        $this->say("Creating $numPlanets planets...");
        $planetRows = [];
        for ($i = 0; $i < $numPlanets; $i++) {
            $planetRows[] = [
                self::PLANET_NAMES[array_rand(self::PLANET_NAMES)] . ' ' . self::PLANET_SUFFIXES[array_rand(self::PLANET_SUFFIXES)] . ' ' . random_int(1, 999),
                random_int(1, $numSectors), random_int(10000, 50000), random_int(10000, 50000), random_int(10000, 50000),
                random_int(10000, 50000), random_int(10000, 100000),
            ];
        }
        $this->insert('planets', ['planet_name', 'sector_id', 'organics', 'ore', 'goods', 'energy', 'colonists'], $planetRows);

        return ['success' => true, 'sectors' => $numSectors, 'links' => count($linkRows), 'planets' => $numPlanets,
            'starbases' => $starbases + 1, 'black_markets' => $markets,
            'message' => "Universe created: $numSectors sectors, $numPlanets planets"];
    }

    /** Multi-row INSERT in chunks. $casts maps a column to a SQL type for its placeholder. */
    private function insert(string $table, array $columns, array $rows, array $casts = []): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $r => $row) {
                $ph = [];
                foreach ($columns as $c => $col) {
                    $name = "r{$r}c{$c}";
                    $params[$name] = $row[$c];
                    $ph[] = isset($casts[$col]) ? "CAST(:$name AS {$casts[$col]})" : ":$name";
                }
                $values[] = '(' . implode(', ', $ph) . ')';
            }
            $this->db->execute("INSERT INTO $table (" . implode(', ', $columns) . ') VALUES ' . implode(', ', $values), $params);
        }
    }
}
