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

    /** Map layouts, key => admin label. */
    public const LAYOUTS = ['random_web' => 'Random Web (standard map)', 'concentric_rings' => 'Concentric Rings',
        'the_gauntlet' => 'The Gauntlet', 'dead_end_tycoon' => 'Dead-End Tycoon'];

    /** npc_settings key holding the layout of the current universe. */
    public const LAYOUT_KEY = 'universe.layout';

    /** Map tables cleared by every reset (each is referenced only by others in the list). */
    private const MAP_TABLES = ['universe', 'links', 'planets', 'sector_defence', 'traderoutes', 'ship_known_ports',
        'movement_log', 'game_events', 'rumour_seeds', 'rumour_purchases', 'salvage', 'customs_stops', 'ship_explored_sectors', 'planet_scans',
        'player_counters', 'mission_claims', 'lottery_tickets', 'lottery_draws', 'planet_market_goods', 'planet_markets'];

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

    private ?NpcSettings $npcSettings = null;

    /** The shared NPC settings (so a cached copy sees the switch Living Galaxy sets). */
    public function setNpcSettings(NpcSettings $settings): void
    {
        $this->npcSettings = $settings;
    }

    private function npcSettings(): NpcSettings
    {
        return $this->npcSettings ??= new NpcSettings($this->db, $this->config);
    }

    /** @return array{sectors: int, links: int, planets: int, owned_planets: int, players: int, npcs: int, teams: int, layout: string} */
    public function status(): array
    {
        $n = fn(string $sql) => (int)($this->db->fetchOne($sql)['c'] ?? 0);
        return [
            'layout' => $this->layout(),
            'round' => (new GameRules($this->db, $this->config))->current(),
            'mode_defaults' => $this->modeDefaults(),
            'modifiers' => (new UniverseModifiers($this->db))->active(),
            'npc_enabled' => $this->npcSettings()->npcEnabled(),
            'smuggling_enabled' => $this->contraband?->enabled() ?? false,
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
     * Each game mode's starting settings on this server (its preset over the server's own settings, never the current
     * round's), for the Create / Reset form. @return array<string, array<string, int|float>>
     */
    public function modeDefaults(): array
    {
        $out = [];
        foreach (GameRules::modes() as $mode => $preset) {
            foreach (GameRules::settingsFor($mode) as $key) {
                $out[$mode][$key] = GameRules::defaultFor($mode, $key, $this->config);
            }
        }
        return $out;
    }

    /** Layout of the current universe (universes built before layouts existed are Random Web). */
    public function layout(): string
    {
        try {
            $row = $this->db->fetchOne('SELECT value FROM npc_settings WHERE key = :k', ['k' => self::LAYOUT_KEY]);
        } catch (\Throwable) {
            $row = null;
        }
        return isset(self::LAYOUTS[$row['value'] ?? '']) ? $row['value'] : 'random_web';
    }

    /**
     * Build a universe in an empty database.
     *
     * @return array{success: bool, error?: string, code?: string, sectors?: int, links?: int, planets?: int, starbases?: int, black_markets?: int, message?: string}
     */
    public function create(int $sectors, int $planets, string $layout = 'random_web', array $modifiers = [], array $round = []): array
    {
        if ($error = $this->validate($sectors, $planets, $layout, $modifiers, $round)) {
            return $error;
        }
        if ($this->status()['sectors'] > 0) {
            return ['success' => false, 'error' => 'A universe already exists; reset it instead', 'code' => 'UNIVERSE_EXISTS'];
        }
        return $this->inTransaction(fn() => $this->build($sectors, $planets, $layout, $modifiers, $round));
    }

    /**
     * Clear the universe and build a new one. 'keep_players' keeps every account, ship, credit balance, team and the
     * news, and moves all ships to sector 1; 'wipe_all' also deletes every player and NPC account and their history.
     *
     * @return array{success: bool, error?: string, code?: string, sectors?: int, links?: int, planets?: int, message?: string}
     */
    public function reset(string $mode, int $sectors, int $planets, string $layout = 'random_web', array $modifiers = [], array $round = []): array
    {
        if (!in_array($mode, self::MODES, true)) {
            return ['success' => false, 'error' => 'Choose whether to keep or wipe the players', 'code' => 'INVALID_MODE'];
        }
        if ($error = $this->validate($sectors, $planets, $layout, $modifiers, $round)) {
            return $error;
        }
        return $this->inTransaction(function () use ($mode, $sectors, $planets, $layout, $modifiers, $round) {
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
                DamageRanking::clear($this->db);   // the damage ranking counts a round; the ships stay, so its totals start over (issue #319)
                // Players knocked out of the last round (Ironman) may start over at once in the new one.
                $this->db->execute('UPDATE ships SET respawn_at = now() WHERE eliminated_at IS NOT NULL AND ship_destroyed = TRUE');
            }
            $result = $this->build($sectors, $planets, $layout, $modifiers, $round);
            $this->db->execute(
                "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'event')",
                $mode === 'wipe_all'
                    ? ['h' => 'A new game begins', 't' => "A new universe of {$result['sectors']} sectors has formed for a round of {$result['game_mode_label']}. Every captain starts fresh."]
                    : ['h' => 'The galaxy has been remade', 't' => "A new universe of {$result['sectors']} sectors has formed for a round of {$result['game_mode_label']}. Every ship has been recalled to sector 1; planets, sector defences and trade routes from the old universe are gone."]
            );
            $result['message'] = ($mode === 'wipe_all' ? 'Everything was wiped and a new universe' : 'A new universe')
                . " of {$result['sectors']} sectors and {$result['planets']} planets ({$result['game_mode_label']}, " . self::LAYOUTS[$layout]
                . ($result['modifiers'] ? '; modifiers: ' . UniverseModifiers::describe($result['modifiers']) : '') . ') was created'
                . ($mode === 'wipe_all' ? '' : '; all ships are in sector 1')
                . ($result['npc_planets_text'] ? '; ' . $result['npc_planets_text'] : '');
            return $result;
        });
    }

    private function validate(int $sectors, int $planets, string $layout = 'random_web', array $modifiers = [], array $round = []): ?array
    {
        $mode = GameRules::normalise((string)($round['mode'] ?? GameRules::DEFAULT_MODE), (array)($round['settings'] ?? []), $this->config);
        if (isset($mode['error'])) {
            return $mode;
        }
        if (!isset(self::LAYOUTS[$layout])) {
            return ['success' => false, 'code' => 'INVALID_LAYOUT', 'error' => 'Choose a map layout'];
        }
        $checked = UniverseModifiers::normalise($modifiers, $this->config);
        if (isset($checked['error'])) {
            return $checked;
        }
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
    private ?XenobeSwarm $swarm = null;

    private ?AsymmetricFactions $factions = null;

    public function setFactions(AsymmetricFactions $factions): void
    {
        $this->factions = $factions;
    }

    public function setSwarm(XenobeSwarm $swarm): void
    {
        $this->swarm = $swarm;
    }

    private ?NpcStartingPlanets $npcPlanets = null;

    /** Gives a share of the new planets to the NPC factions (issue #217). */
    public function setNpcPlanets(NpcStartingPlanets $npcPlanets): void
    {
        $this->npcPlanets = $npcPlanets;
    }

    private function build(int $numSectors, int $numPlanets, string $layout = 'random_web', array $modifiers = [], array $round = []): array
    {
        // Xenobe Swarm (both variants) needs the NPC factions: Living Galaxy is always on in its rounds.
        if (in_array($round['mode'] ?? null, ['xenobe_swarm', 'xenobe_last_stand'], true) && empty($modifiers['living_galaxy'])) {
            $modifiers['living_galaxy'] = '1';
        }
        $modifiers = UniverseModifiers::normalise($modifiers, $this->config)['modifiers'];
        $game = GameRules::normalise((string)($round['mode'] ?? GameRules::DEFAULT_MODE), (array)($round['settings'] ?? []), $this->config);
        $this->say("Creating $numSectors sectors (" . self::LAYOUTS[$layout] . ')...');
        $starbasePct = (float)($this->config['game']['starbase_percentage'] ?? 5.0);
        $economy = $this->config['port_economy'];
        $rings = $layout === 'concentric_rings';
        $tierOf = [];
        if ($rings) {
            foreach ($this->ringTiers($numSectors) as $t => $ids) {
                foreach ($ids as $s) {
                    $tierOf[$s] = $t;
                }
            }
        }
        $portPct = $this->rings()['port_pct'] ?? [1 => 70, 2 => 57, 3 => 35];
        $rows = [];
        $ports = 0;
        $starbases = 0;
        for ($i = 1; $i <= $numSectors; $i++) {
            if ($rings && $i === 1) {
                $portType = TradeService::SUPER_PORT;   // sells everything, always full
            } elseif ($rings) {
                $portType = random_int(1, 100) <= (int)($portPct[$tierOf[$i]] ?? 57)
                    ? TradeService::COMMODITIES[array_rand(TradeService::COMMODITIES)] : 'none';
            } else {
                $portType = self::PORT_TYPES[array_rand(self::PORT_TYPES)];
            }
            // Pirate Havens: ports in only port_percent of the sectors (sector 1 keeps its starbase).
            if (isset($game['settings']['port_percent']) && $i > 1 && !$rings) {
                $portType = random_int(1, 100) <= (int)$game['settings']['port_percent']
                    ? TradeService::COMMODITIES[array_rand(TradeService::COMMODITIES)] : 'none';
            }
            // The port's own products start full; the other commodities (its imports) start partly stocked.
            $stock = [];
            foreach (['ore', 'organics', 'goods', 'energy'] as $c) {
                $limit = (int)$this->config['trading'][$c]['limit'];
                $stock[$c] = in_array($c, TradeService::portSells($portType), true) ? $limit
                    : random_int((int)($limit * $economy['import_start_min_pct'] / 100), (int)($limit * $economy['import_start_max_pct'] / 100));
            }
            // Sector 1 is always a starbase; about starbase_percentage of the other ports become one.
            $isStarbase = $i === 1;
            if ($i > 1 && $portType !== 'none') {
                $ports++;
                $needed = (int)ceil($ports * $starbasePct / 100) - $starbases;
                if ($needed > 0) {
                    $chance = min(1.0, $needed / max(1, ($numSectors - $i) / 4));
                    $isStarbase = (mt_rand() / mt_getrandmax()) < $chance;   // NOSONAR: game randomness, not security
                }
            }
            $starbases += ($isStarbase && $i > 1) ? 1 : 0;
            $rows[] = [$i, "Sector $i", $portType, $stock['ore'], $stock['organics'], $stock['goods'], $stock['energy'],
                $portType !== 'none' ? random_int(5000, 50000) : 0, $isStarbase ? 'true' : 'false', $tierOf[$i] ?? null];
        }
        $this->insert('universe', ['sector_id', 'sector_name', 'port_type', 'port_ore', 'port_organics', 'port_goods', 'port_energy',
            'port_colonists', 'is_starbase', 'ring_tier'], $rows, ['is_starbase' => 'BOOLEAN', 'ring_tier' => 'SMALLINT']);
        $this->db->execute("SELECT setval(pg_get_serial_sequence('universe', 'sector_id'), :n)", ['n' => $numSectors]);

        $this->say('Creating links between sectors...');
        $adjacency = [];
        $oneWay = [];      // [from, to] links with no way back (Dead-End Tycoon)
        $clusters = [];
        $link = function (int $a, int $b) use (&$adjacency): void {
            if ($a !== $b) {
                $adjacency[$a][$b] = true;
                $adjacency[$b][$a] = true;
            }
        };
        if ($rings) {
            $this->ringLinks($this->ringTiers($numSectors), $link, $adjacency);
        } elseif ($layout === 'the_gauntlet') {
            $this->gauntletLinks($numSectors, $link);
        } elseif ($layout === 'dead_end_tycoon') {
            $clusters = $this->deadEndLinks($numSectors, $link, $oneWay);
        } else {
            $this->randomWebLinks($numSectors, $link);
        }
        $linkRows = [];
        foreach ($adjacency as $a => $targets) {
            foreach (array_keys($targets) as $b) {
                $linkRows[] = [$a, $b];
            }
        }
        foreach ($oneWay as [$a, $b]) {
            if (!isset($adjacency[$a][$b])) {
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

        // Sector 1 and its neighbours are Federation space (zone 2) - on Dead-End Tycoon, sector 1's whole cluster; then a
        // Free Trade Zone (3) and a War Zone (4), each a connected group of about 8% of the universe, as homes for the NPC
        // factions. One-way links count both ways here: a zone is a neighbourhood, not a route.
        $this->say('Marking Federation space and the faction zones...');
        $this->db->execute('UPDATE zones SET is_federation = TRUE WHERE zone_id = 2');
        $zoneAdjacency = $adjacency;
        foreach ($oneWay as [$a, $b]) {
            $zoneAdjacency[$a][$b] = $zoneAdjacency[$b][$a] = true;
        }
        $zone = [];
        foreach ($clusters ? $clusters[0] : array_merge([1], array_keys($adjacency[1] ?? [])) as $s) {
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
                foreach (array_keys($zoneAdjacency[$node] ?? []) as $n) {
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
        for ($i = 0; $i < $numPlanets && $numSectors > 1; $i++) {
            $planetRows[] = [
                self::PLANET_NAMES[array_rand(self::PLANET_NAMES)] . ' ' . self::PLANET_SUFFIXES[array_rand(self::PLANET_SUFFIXES)] . ' ' . random_int(1, 999),
                // Never sector 1: no planet may exist there (database constraint chk_planet_not_sector_1).
                random_int(2, $numSectors), random_int(10000, 50000), random_int(10000, 50000), random_int(10000, 50000),
                random_int(10000, 50000), random_int(10000, 100000),
            ];
        }
        $this->insert('planets', ['planet_name', 'sector_id', 'organics', 'ore', 'goods', 'energy', 'colonists'], $planetRows);

        $this->db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => self::LAYOUT_KEY, 'v' => $layout]);
        $this->db->getConnection()->prepare(
            'INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()'
        )->execute(['k' => UniverseModifiers::KEY, 'v' => json_encode($modifiers, JSON_FORCE_OBJECT)]);
        // Living Galaxy switches the NPC factions (npc.enabled, npc.llm_enabled) for the round. Without it the faction
        // NPCs kept from the last round stand down (their ships are put away, not deleted); with it, stood-down NPCs
        // return at the next population run. The Galactic Courier is never touched.
        $npc = $this->npcSettings();
        if (isset($modifiers['living_galaxy'])) {
            $npc->set('enabled', true);
            $npc->set('llm_enabled', (bool)$modifiers['living_galaxy']['llm']);
            $this->db->execute(
                "UPDATE npc_profiles SET respawn_at = now()
                 WHERE (state ->> 'retired') IS NULL AND ship_id IN (SELECT ship_id FROM ships WHERE ship_destroyed = TRUE AND is_npc = TRUE)"
            );
        } else {
            $npc->set('enabled', false);
            $npc->set('llm_enabled', false);
            $this->db->execute(
                "UPDATE ships SET ship_destroyed = TRUE
                 WHERE is_npc = TRUE AND ship_id IN (SELECT ship_id FROM npc_profiles WHERE faction <> 'press')"
            );
            $this->db->execute("UPDATE npc_profiles SET respawn_at = NULL WHERE faction <> 'press'");
        }
        // Smuggling switches contraband trading for the round. Black markets are marked either way (closed when off);
        // contraband held from an earlier round stays in the holds and can be sold again in a round with Smuggling.
        $this->contraband?->setRoundSwitch(isset($modifiers['smuggling']));
        // Scarcity: every trading port draws its trade limit for the round (bought plus sold, in units) at random,
        // weighted by its zone; without it ports trade without a limit.
        $this->db->execute('UPDATE universe SET trade_quota = NULL, trade_used = 0');
        if (isset($modifiers['scarcity'])) {
            $s = $modifiers['scarcity'];
            $weights = $this->config['modifiers']['scarcity']['zone_weights'] ?? [1 => 1.0, 2 => 0.5, 3 => 0.75, 4 => 1.5];
            $case = 'CASE';
            $params = ['lo' => (int)$s['quota_min'], 'span' => (int)$s['quota_max'] - (int)$s['quota_min']];
            foreach ($weights as $zoneId => $w) {
                $case .= ' WHEN zone_id = ' . (int)$zoneId . ' THEN ' . (float)$w;
            }
            $case .= ' ELSE 1.0 END';
            $this->db->execute(
                "UPDATE universe SET trade_quota = GREATEST(1, ROUND((:lo + random() * :span) * $case))
                 WHERE port_type IN ('ore', 'organics', 'goods', 'energy', 'super')",
                $params
            );
        }
        if (isset($modifiers['ironman'])) {
            // Ironman: escape pods and emergency warp drives are not allowed, so ships kept from the last round lose them.
            $this->db->execute('UPDATE ships SET dev_escapepod = FALSE, dev_emerwarp = 0');
        }

        // The round: its game mode and settings, fixed until the next reset (GameRules applies them on every request).
        $roundId = GameRules::startRound($this->db, $game['mode'], $game['settings'], $layout, $modifiers);
        if ($game['mode'] === 'xenobe_swarm' && $this->swarm) {
            $this->say('Placing the Xenobe hives...');
            $this->swarm->seed($roundId, $game['settings']);
        }
        if ($game['mode'] === 'xenobe_last_stand' && $this->swarm) {
            $this->say('Marking the core the Xenobe will march on...');
            $this->swarm->seedLastStand($roundId, $game['settings']);
        }
        if ($game['mode'] === 'asymmetric_factions' && $this->factions) {
            $this->say('Placing the Empire and the Rebellion...');
            $this->factions->seed($roundId, $game['settings']);
        }
        // A share of the planets goes to the NPC factions (every mode; planets a mode already gave out stay as they are).
        $npcPlanets = ['pct' => 0, 'total' => 0, 'factions' => []];
        $npcLine = '';
        if ($this->npcPlanets) {
            $npcPlanets = $this->npcPlanets->seed();
            if ($npcPlanets['total'] > 0) {
                $this->say('Gave ' . $npcPlanets['total'] . ' planets to the NPC factions...');
                $npcLine = $this->npcPlanets->describe($npcPlanets);
            }
        }
        $modeLabel = GameRules::title($game['mode']);

        return ['success' => true, 'sectors' => $numSectors, 'links' => count($linkRows), 'planets' => $numPlanets,
            'starbases' => $starbases + 1, 'black_markets' => $markets, 'layout' => $layout, 'modifiers' => $modifiers,
            'npc_planets' => $npcPlanets['factions'], 'npc_planets_text' => $npcLine,
            'round_id' => $roundId, 'game_mode' => $game['mode'], 'game_mode_label' => $modeLabel, 'round_settings' => $game['settings'],
            'message' => "Universe created: $numSectors sectors, $numPlanets planets ($modeLabel, " . self::LAYOUTS[$layout]
                . ($modifiers ? '; modifiers: ' . UniverseModifiers::describe($modifiers) : '') . ')' . ($npcLine ? '; ' . $npcLine : '')];
    }

    /** Sectors that can hold a mode's special planets or targets (not sector 1, a starbase or FedSpace), nearest sector 1 first (by warps). @return int[] */
    public static function sectorsByDistance(Database $db): array
    {
        $ok = array_flip(array_map('intval', array_column($db->fetchAll(
            'SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
             WHERE u.sector_id <> 1 AND NOT u.is_starbase AND NOT COALESCE(z.is_federation, FALSE)'
        ), 'sector_id')));
        $next = [];
        foreach ($db->fetchAll('SELECT link_start, link_dest FROM links') as $l) {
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

    /**
     * Concentric Rings: which sectors are in which ring. Sector 1 is the core (tier 0); the rest are split by sector id
     * into the inner ring (1), mid ring (2) and outer rim (3) by topology.rings.tier_share_pct.
     *
     * @return array<int, int[]> tier => sector ids, in order
     */
    public function ringTiers(int $numSectors): array
    {
        $share = $this->rings()['tier_share_pct'] ?? [1 => 10, 2 => 30, 3 => 60];
        $rest = $numSectors - 1;
        $inner = max(1, (int)round($rest * $share[1] / 100));
        $mid = max(1, min($rest - $inner - 1, (int)round($rest * $share[2] / 100)));
        return [
            0 => [1],
            1 => range(2, 1 + $inner),
            2 => range(2 + $inner, 1 + $inner + $mid),
            3 => range(2 + $inner + $mid, $numSectors),
        ];
    }

    private function rings(): array
    {
        return $this->config['topology']['rings'] ?? [];
    }

    /** Standard map: a chain through every sector (so all are reachable), closed into a loop, plus 2-5 random links each. */
    private function randomWebLinks(int $numSectors, callable $link): void
    {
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
    }

    /**
     * Concentric Rings: each ring is a loop of its sectors, with extra links to nearby sectors of the same ring (many in
     * the inner ring, none on the rim), a few "spokes" from each ring to the next one in, and sector 1 linked to 6-8
     * inner-ring sectors. All links are two-way, so every sector reaches sector 1 and back.
     *
     * @param array<int, int[]> $tiers
     */
    private function ringLinks(array $tiers, callable $link, array &$adjacency): void
    {
        $cfg = $this->rings();
        $evenly = function (array $ids, int $count): array {
            $count = max(0, min($count, count($ids)));
            $offset = random_int(0, max(0, count($ids) - 1));
            $picked = [];
            for ($k = 0; $k < $count; $k++) {
                $picked[] = $ids[($offset + (int)floor($k * count($ids) / $count)) % count($ids)];
            }
            return $picked;
        };
        foreach ([1, 2, 3] as $t) {
            $ids = $tiers[$t];
            $n = count($ids);
            for ($k = 0; $k < $n && $n > 1; $k++) {
                if ($n > 2 || $k === 0) {
                    $link($ids[$k], $ids[($k + 1) % $n]);   // the ring itself
                }
            }
            [$lo, $hi] = $cfg['extra_links'][$t] ?? [0, 0];
            foreach ($ids as $k => $s) {
                $want = random_int((int)$lo, (int)$hi);
                for ($guard = 0; $want > 0 && $guard < 20 && $n > 3; $guard++) {
                    $step = random_int(2, 3) * (random_int(0, 1) ? 1 : -1);
                    $other = $ids[(($k + $step) % $n + $n) % $n];
                    if ($other !== $s && !isset($adjacency[$s][$other])) {
                        $link($s, $other);
                        $want--;
                    }
                }
            }
        }
        [$lo, $hi] = $cfg['core_links'] ?? [6, 8];
        foreach ($evenly($tiers[1], random_int((int)$lo, (int)$hi)) as $s) {
            $link(1, $s);
        }
        foreach ([2, 3] as $t) {
            $ids = $tiers[$t];
            $inward = $tiers[$t - 1];
            $count = max(2, (int)round(count($ids) / max(1, (int)($cfg['spoke_every'][$t] ?? 4))));
            foreach ($evenly($ids, $count) as $s) {
                // Spoke to the sector at the same place around the next ring in.
                $position = array_search($s, $ids, true) / count($ids);
                $link($s, $inward[min(count($inward) - 1, (int)floor($position * count($inward)))]);
            }
        }
    }

    /**
     * The Gauntlet: one long corridor 1 - 2 - ... - N, not closed into a loop. topology.gauntlet.bypass_pct of the sectors
     * get either a short bypass (a link to a sector 2-3 ids away) or are turned into a dead-end spur (taken off the
     * corridor, which then runs straight past them, and left hanging off the sector before). Spurs never sit side by side,
     * so the corridor stays unbroken; all links are two-way, so every sector reaches sector 1 and back.
     */
    private function gauntletLinks(int $numSectors, callable $link): void
    {
        $cfg = $this->config['topology']['gauntlet'] ?? [];
        [$lo, $hi] = $cfg['bypass_pct'] ?? [10, 15];
        $spurShare = (int)($cfg['spur_share_pct'] ?? 50);
        $candidates = $numSectors > 3 ? range(2, $numSectors - 1) : [];
        shuffle($candidates);
        $picked = array_slice($candidates, 0, (int)round($numSectors * random_int((int)$lo, (int)$hi) / 100));
        $spur = [];
        $bypass = [];
        foreach ($picked as $s) {
            if (random_int(1, 100) <= $spurShare) {
                if (!isset($spur[$s - 1]) && !isset($spur[$s + 1])) {
                    $spur[$s] = true;
                }
            } else {
                $bypass[] = $s;
            }
        }
        for ($i = 1; $i < $numSectors; $i++) {
            if (!isset($spur[$i])) {
                $link($i, $i + 1);
            }
        }
        foreach (array_keys($spur) as $s) {
            $link($s - 1, $s + 1);   // the corridor runs past the spur
        }
        foreach ($bypass as $s) {
            $step = random_int(2, 3);
            $other = random_int(0, 1) ? $s + $step : $s - $step;
            if ($other < 1 || $other > $numSectors) {
                $other = $other < 1 ? $s + $step : $s - $step;
            }
            if ($other >= 1 && $other <= $numSectors) {
                $link($s, $other);
            }
        }
    }

    /**
     * Dead-End Tycoon: isolated clusters of topology.dead_end.cluster_size consecutive sector ids (sector 1's cluster
     * first), each a two-way web inside. Clusters are joined only by one-way exits: a loop of them through every cluster
     * in random order (so no cluster is a trap and every sector reaches sector 1 and back), extra one-way exits to random
     * clusters, and a few two-way wormholes across the map.
     *
     * @param array<int, array{0: int, 1: int}> $oneWay filled with the one-way [from, to] links
     * @return array<int, int[]> the clusters, sector 1's first
     */
    private function deadEndLinks(int $numSectors, callable $link, array &$oneWay): array
    {
        $cfg = $this->config['topology']['dead_end'] ?? [];
        [$sizeLo, $sizeHi] = $cfg['cluster_size'] ?? [10, 15];
        [$innerLo, $innerHi] = $cfg['inner_links'] ?? [1, 2];
        [$exitLo, $exitHi] = $cfg['exits'] ?? [1, 2];
        [$holeLo, $holeHi] = $cfg['wormholes'] ?? [1, 2];

        $clusters = [];
        for ($start = 1; $start <= $numSectors; ) {
            $size = random_int((int)$sizeLo, (int)$sizeHi);
            if ($numSectors - ($start + $size - 1) < (int)$sizeLo) {
                $size = $numSectors - $start + 1;   // too few left for another cluster: fold them into this one
            }
            $clusters[] = range($start, $start + $size - 1);
            $start += $size;
        }

        // Inside a cluster: a loop through its sectors plus a few random links, all two-way.
        foreach ($clusters as $ids) {
            $n = count($ids);
            for ($k = 0; $k < $n && $n > 1; $k++) {
                if ($n > 2 || $k === 0) {
                    $link($ids[$k], $ids[($k + 1) % $n]);
                }
            }
            foreach ($ids as $s) {
                for ($want = random_int((int)$innerLo, (int)$innerHi); $want > 0 && $n > 3; $want--) {
                    $link($s, $ids[array_rand($ids)]);
                }
            }
        }

        $count = count($clusters);
        if ($count < 2) {
            return $clusters;
        }
        $seen = [];
        $exit = function (int $from, int $to) use (&$oneWay, &$seen, $clusters): void {
            // Not the reverse of an exit already made: two opposite one-way exits between the same two sectors would be
            // a two-way link between clusters, which only the wormholes are (#252). Clusters so small that every pair is
            // taken keep the last pick, since the exit itself matters more.
            for ($try = 0; $try < 50; $try++) {
                $a = $clusters[$from][array_rand($clusters[$from])];
                $b = $clusters[$to][array_rand($clusters[$to])];
                if (!isset($seen["$b-$a"])) {
                    break;
                }
            }
            if (!isset($seen["$a-$b"])) {
                $seen["$a-$b"] = true;
                $oneWay[] = [$a, $b];
            }
        };
        // The loop of one-way exits through every cluster, in random order.
        $order = range(0, $count - 1);
        shuffle($order);
        foreach ($order as $k => $c) {
            $exit($c, $order[($k + 1) % $count]);
        }
        // Extra one-way exits to random other clusters.
        foreach (array_keys($clusters) as $c) {
            for ($extra = random_int((int)$exitLo, (int)$exitHi) - 1; $extra > 0; $extra--) {
                $to = random_int(0, $count - 2);
                $exit($c, $to >= $c ? $to + 1 : $to);
            }
        }
        // Rare two-way wormholes between distant clusters.
        for ($holes = random_int((int)$holeLo, (int)$holeHi); $holes > 0; $holes--) {
            $from = random_int(0, $count - 1);
            $to = ($from + intdiv($count, 2)) % $count;
            if ($to !== $from) {
                $link($clusters[$from][array_rand($clusters[$from])], $clusters[$to][array_rand($clusters[$to])]);
            }
        }
        return $clusters;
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
