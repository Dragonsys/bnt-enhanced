<?php

declare(strict_types=1);

// This server's own settings go in config/local.php (git-ignored, so upgrades never overwrite it). The web installer at
// /setup/ writes the database connection and admin password hash there, but it can set ANY setting in this file: it
// returns an array shaped like this one, and only the keys it names change, for example
//     return ['mail' => ['driver' => 'smtp', 'host' => 'mail.example.com'], 'npc' => ['worker_ips' => ['203.0.113.5']]];
// Lists (such as worker_ips) are replaced whole. Sections added by hand survive later saves by the installer.
// Order of precedence: this file's defaults < config/local.php < an environment variable, when one is set and not empty
// < Admin -> Settings (stored in the database, for the settings that page shows). No setting needs an environment variable.
$localConfigPath = getenv('BNT_LOCAL_CONFIG') ?: __DIR__ . '/local.php';
if (is_file($localConfigPath) && !is_readable($localConfigPath)) {
    // The installer saves it readable by the web server's user only (it holds the database password).
    $who = function_exists('posix_geteuid') ? ((posix_getpwuid(posix_geteuid()) ?: [])['name'] ?? 'this user') : 'this user';
    throw new \RuntimeException($localConfigPath . ' exists but ' . $who . ' cannot read it. Run this as the web server\'s'
        . ' user or as root (on Synology, set the Task Scheduler task\'s user to root), or let this user\'s group read the file.');
}
$local = is_file($localConfigPath) ? (require $localConfigPath) : [];
$local = is_array($local) ? $local : [];
$localDb = is_array($local['database'] ?? null) ? $local['database'] : [];
$localScheduler = is_array($local['scheduler'] ?? null) ? $local['scheduler'] : [];

// getenv() that remembers which settings an environment variable set, so config/local.php does not override those.
$bntEnvPaths = [];
$env = static function (string $name, string $path) use (&$bntEnvPaths): string|false {
    $value = getenv($name);
    if ($value !== false && $value !== '') {
        $bntEnvPaths[$path] = true;
    }
    return $value;
};

// The game's version is set in one place, src/Version.php (docs/VERSIONING.md).
require_once dirname(__DIR__) . '/src/Version.php';

$config = [
    // Database Configuration
    'database' => [
        'driver' => 'pgsql',
        'host' => $env('DB_HOST', 'database.host') ?: ($localDb['host'] ?? 'localhost'),
        'port' => (int)($env('DB_PORT', 'database.port') ?: ($localDb['port'] ?? 5432)),
        'database' => $env('DB_NAME', 'database.database') ?: ($localDb['database'] ?? 'blacknova'),
        'username' => $env('DB_USER', 'database.username') ?: ($localDb['username'] ?? 'bnt'),
        'password' => $env('DB_PASS', 'database.password') ?: ($localDb['password'] ?? 'bnt'),
        // True once the connection has been set, by environment variables or by the installer (config/local.php).
        'configured' => getenv('DB_NAME') !== false || getenv('DB_HOST') !== false || $localDb !== [],
        'charset' => 'utf8',
        // Admin -> Database: how long (seconds) one migration waits for a table another connection is using before it is
        // rolled back, and how long it may run at all. Set under 'database' in config/local.php to change them.
        'migration_lock_timeout' => max(1, (int)($localDb['migration_lock_timeout'] ?? 10)),
        'migration_statement_timeout' => max(1, (int)($localDb['migration_statement_timeout'] ?? 120)),
        'options' => [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ],
    ],

    // Game Configuration
    'game' => [
        'name' => 'BlackNova Traders',
        'version' => \BNT\Version::CURRENT,   // set in src/Version.php, not here
        // AGPL-3.0-or-later: every page footer links here so players can get the source of the code this server runs.
        // Point it at your own public repository if you run a modified version.
        'source_url' => $env('SOURCE_URL', 'game.source_url') ?: 'https://github.com/Dragonsys/bnt-enhanced',
        'max_turns' => 2500,
        'turn_warning_pct' => 90,   // main and status pages warn when stored turns reach this share of max_turns (issue #91)
        'start_turns' => 1200,
        'start_credits' => 1000,
        'start_energy' => 100,
        'start_fighters' => 10,
        'start_armor' => 10,
        'universe_size' => 200,
        'sector_max' => 5000,
        'max_links' => 10,
        'min_bases_to_own' => 3,
        'base_credits' => 10000000,
        'base_ore' => 10000,
        'base_organics' => 10000,
        'base_goods' => 10000,
        'starbase_percentage' => 5.0, // Percentage of ports that should be starbases (5% default)
    ],

    // The look of the pages (issue #167). deep_space: the Deep Space style (a dark panel with a sidebar menu) instead of
    // the classic style. It applies to the whole game; Admin -> Settings -> Look switches it.
    // max_width (issue #165): 0 fills the browser window; a number of pixels (800 or more) caps the page width instead,
    // 1200 being the old look.
    'ui' => [
        'deep_space' => false,
        'max_width' => 0,
    ],
    
    // Starbase Configuration
    // Ship classes (issue #84): each class's highest level per component. The defaults are ShipType::CAPS (strengths
    // 50, weak spots 35-45); change any number here or in config/local.php, e.g.
    //     'ship_types' => ['caps' => ['scout' => ['hull' => 40]]],
    // Ships above a lowered cap are sold back to it at the half refund by the scheduler, and their captains told.
    'ship_types' => [
        'caps' => [],
    ],

    'starbase' => [
        'fighter_price' => 50,      // Price per fighter
        'torpedo_price' => 100,     // Price per torpedo
        'max_hull_level' => 5,      // Ships with hull above this level are towed out of sector 1
        'max_score' => 0,           // Ships with a score above this are towed out too (0 = off; the Rankings score counts planets and credits)
        'tow_wait_minutes' => 15,   // The tow waits this many minutes for a ship docked at the sector 1 starbase to leave, then tows it anyway
        'emergency_warp_price' => 50000, // Price for Emergency Warp Drive device
        'mine_deflector_price' => 25000, // Price for Mine Deflector device
        'escape_pod_price' => 100000,       // Escape pod: respawn in sector 1 on the next login after your ship is destroyed
        'fuel_scoop_price' => 100000,       // Fuel scoop: gathers energy on every warp jump
        'shielded_holds_price' => 250000,   // One level of shielded cargo holds (Smuggling)
        'lssd_price' => 10000000,           // Long-range ship detector: shows the last ship seen in nearby sectors
        'warp_editor_price' => 100000,      // Warp editor: one use creates or destroys a warp link
        'beacon_price' => 100,              // Space beacon: one use leaves a message in the current sector
        'genesis_price' => 1000000,         // Genesis torpedo: one use creates a planet in the current sector
        'survey_probe_price' => 25000,      // Survey probe: one use charts every sector within a few jumps of a sector you know
        'refit_price' => 100000,            // Refit to another ship type: base price ...
        'refit_price_per_level' => 10000,   // ... plus this much per total ship level (sum of all component levels)
        'refit_cooldown_hours' => 24,       // Hours before a ship can be refitted again (0 = no wait)
    ],

    // Security Configuration
    'security' => [
        'session_lifetime' => 3600, // 1 hour
        'password_min_length' => 8,
        'password_max_length' => 72, // bcrypt limit
        // Failed sign-ins (issue #336): wrong passwords only, a correct one never counts. Each is the number of failures let
        // through in a burst; after that one more is allowed every login_window_minutes / N minutes. 0 switches a limit off.
        'login_ip_failures' => 10,      // players: per address (website and API share it)
        'login_account_failures' => 5,  // players: per account, whatever the address
        'admin_login_failures' => 5,    // the admin login: per address (there is only one password)
        'login_window_minutes' => 15,   // the time N failures take to count as used up and to be earned back
        // bcrypt hash of the admin password: chosen in the web installer (/setup/) or with scripts/set_admin_password.php
        // and saved in config/local.php, or given as ADMIN_PASSWORD_HASH. There is no default: admin sign-in stays off
        // until one is set.
        'admin_password' => $env('ADMIN_PASSWORD_HASH', 'security.admin_password') ?: (string)($local['security']['admin_password'] ?? ''),
    ],

    // Scheduler Configuration
    'scheduler' => [
        'ticks' => 6, // minutes between scheduler runs
        'turns' => 2, // New turns rate
        'ports' => 2, // Port production
        'planets' => 2, // Planet production
        'igb' => 2, // IGB interest
        'ranking' => 30, // Rankings generation
        'news' => 15, // News generation
        'degrade' => 6, // Fighter degradation
        // Page loads run the due tasks. Turn this off once bin/scheduler.php runs from cron: SCHEDULER_ON_PAGE_LOAD=false,
        // or 'scheduler' => ['run_on_page_load' => false] in config/local.php (the environment variable wins).
        'run_on_page_load' => filter_var($env('SCHEDULER_ON_PAGE_LOAD', 'scheduler.run_on_page_load') !== false ? $env('SCHEDULER_ON_PAGE_LOAD', 'scheduler.run_on_page_load')
            : var_export($localScheduler['run_on_page_load'] ?? true, true), FILTER_VALIDATE_BOOLEAN),
        // With page loads off, they still run the tasks while the cron runner has been silent this long (0 = never).
        'cron_fallback_minutes' => (int)($localScheduler['cron_fallback_minutes'] ?? 10),
        // Turns on /cron (the due tasks over HTTP, for a cron job that calls curl): at least 16 characters, sent in an
        // X-Cron-Key header. Empty = /cron is off. CRON_KEY wins over config/local.php.
        'cron_key' => (string)($env('CRON_KEY', 'scheduler.cron_key') ?: ($localScheduler['cron_key'] ?? '')),
    ],

    // Per planet-production cycle. These are configurable modern defaults.
    'planet_economy' => [
        'production_rate' => 0.01,
        'growth_rate' => 0.0005,
        'food_per_colonist' => 0.001,
        'starvation_rate' => 0.01,
        'tax_per_colonist' => 0.001,
        'interest_rate' => 0.0005,
        'population_limit' => 100000000,
        'unbased_credit_limit' => 10000000,
        'based_credit_limit' => 100000000000,
    ],

    // Intergalactic Bank. Rates are fractions (0.05 = 5%); "per tick" is one run of the igb_interest task.
    'ibank' => [
        'interest' => 0.0003,      // added to every positive balance each tick
        'loan_interest' => 0.001,  // added to every outstanding loan each tick
        'transfer_fee' => 0.05,    // paid by the sender on player-to-player transfers, on top of the amount
        'loan_fee' => 0.10,        // one-time origination fee, kept back from a new loan
        'loan_limit' => 0.25,      // total outstanding loans may not exceed this share of net worth (the score squared)
        'min_net_worth' => 10000,  // net worth used for the loan limit when a ship's own is lower
        // Limits against mule accounts feeding a main account (issue #265), 0 = off. They cover bank transfers to a player
        // and deposits into the team treasury, so a team cannot be used to get around them.
        'transfer_min_turns' => 100,            // turns an account must have used before it can send credits
        'transfer_max_pct' => 0.5,              // most one transfer or treasury deposit may be, as a share of the sender's net worth
        'transfer_wait_minutes' => 5,           // minutes a sender waits between transfers (to anyone)
        'transfer_receiver_wait_minutes' => 30, // minutes a sender waits between transfers to the same player (or the same team treasury)
        // Moving credits between your own planets through the bank (issue #157); both planets need a base.
        'planet_fee' => 0.05,        // share of the credits moved that the bank keeps (the target planet gets the rest)
        'planet_move_turns' => 1,    // turns one move costs
        'planet_sweep_turns' => 1,   // turns a sweep costs for every ten planets it takes from (rounded up)
        'planet_daily_cap' => 0,     // most credits (before the fee) one ship may move per real day; 0 = no limit
    ],

    // Public address used in emailed links (password resets). Set APP_URL in production; when unset the links use the
    // address the request came in on, which is only as trustworthy as the Host header.
    'app_url' => rtrim((string)($env('APP_URL', 'app_url') ?: ''), '/'),

    // Outgoing email. driver: smtp | mail (PHP mail()) | log (append to log_path, for development) | none.
    'mail' => [
        'driver' => $env('MAIL_DRIVER', 'mail.driver') ?: 'none',
        'host' => $env('MAIL_HOST', 'mail.host') ?: 'localhost',
        'port' => (int)($env('MAIL_PORT', 'mail.port') ?: 587),
        'encryption' => $env('MAIL_ENCRYPTION', 'mail.encryption') ?: 'tls',     // tls (STARTTLS), ssl (implicit TLS) or none
        'username' => $env('MAIL_USERNAME', 'mail.username') ?: '',
        'password' => $env('MAIL_PASSWORD', 'mail.password') ?: '',
        'from' => $env('MAIL_FROM', 'mail.from') ?: 'noreply@localhost',
        'from_name' => $env('MAIL_FROM_NAME', 'mail.from_name') ?: 'BlackNova Traders',
        'log_path' => $env('MAIL_LOG_PATH', 'mail.log_path') ?: sys_get_temp_dir() . '/bnt_mail.log',
        'timeout' => 10,
    ],

    // Forgotten-password reset.
    'password_reset' => [
        'ttl_minutes' => 60,
        'per_account_per_hour' => 3,     // emails per account per hour
        'ip_per_minute' => 5,            // requests per address (token bucket)
    ],

    // Alignment & Federation enforcement. All thresholds/percentages are starting values.
    'alignment' => [
        'enabled' => filter_var($env('ALIGNMENT_ENABLED', 'alignment.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'min' => -10000,
        'max' => 10000,
        // Attacking a ship whose score is under this fraction of the attacker's doubles the attacker's alignment penalties.
        'mismatch_ratio' => 0.25,
        // Lower bound of each tier (Pirate is everything at or below outlaw_min - 1).
        'tiers' => ['paragon' => 1000, 'lawful' => 100, 'neutral' => -99, 'outlaw' => -999],
        'last_seen_hours' => 48,        // the bounty board shows where a Wanted captain was last seen, if this recent
        'starbase_paragon_discount_pct' => 5,   // at most 15: more would let levels be bought and sold back for a profit
        'starbase_outlaw_surcharge_pct' => 15,
        'paragon_bounty_multiplier' => 1.25,
        'deltas' => [
            'attack_lawful' => -100,       // attack a ship whose owner is Neutral or better
            'destroy_lawful' => -250,      // in addition to the attack penalty
            'attack_outlaw' => 50,
            'destroy_outlaw' => 150,
            'capture_lawful_planet' => -150,
            'capture_outlaw_planet' => 50,
            'fedspace_hostile' => -500,    // also sets Wanted
            'destroy_pirate_npc' => 100,   // replaces destroy_outlaw for Xenobe NPCs
            'destroy_trader_npc' => -300,  // replaces destroy_lawful for Guild/Police/Free NPCs
            'contraband_trade' => -200,    // each contraband buy or sell action (never earns the trading bonus)
            'contraband_fedspace' => -500, // entering FedSpace carrying contraband (also sets Wanted)
            'contraband_bribe' => -250,    // bribing customs to keep found contraband
            'contraband_flee' => -500,     // fleeing customs (also sets Wanted)
            'contraband_dropoff' => 5,     // per unit of seized contraband handed in at a starbase
        ],
        'trade_credits_per_point' => 10000,
        'trade_daily_cap' => 20,
        'drift_pct_per_day' => (int)($env('ALIGNMENT_DRIFT_PCT', 'alignment.drift_pct_per_day') ?: 1),
        'wanted_days' => (int)($env('ALIGNMENT_WANTED_DAYS', 'alignment.wanted_days') ?: 7),
        'fine_restore_to' => -99,
        'fine_credits_per_point' => 100,   // fine = points below 0 * this (min fine_minimum)
        'fine_minimum' => 10000,
        'bounty_credits_per_100_points' => 1000,
        'player_bounty_minimum' => 10000,
        'player_bounty_days' => 30,               // player bounties expire after this many days (0 = never)
        'player_bounty_expiry_refund_pct' => 50,  // share of an expired bounty paid back to the placer's IGB account
        'anonymous_bounty_fee_pct' => 10,         // extra charge for hiding the placer's name
        'police_points_per_unit' => 500,
        'police_max_per_offender' => 5,
        'police_return_hours' => 48,
    ],

    // NPC framework and LLM agent interface
    'npc' => [
        'enabled' => filter_var($env('NPC_ENABLED', 'npc.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'llm_enabled' => filter_var($env('NPC_LLM_ENABLED', 'npc.llm_enabled') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'wake_interval_min' => 10,
        'min_turns_to_wake' => 10,
        'max_steps' => 8,
        'event_debounce_min' => 5,
        'daily_budget_usd' => (float)($env('NPC_DAILY_BUDGET_USD', 'npc.daily_budget_usd') ?: 1.00),
        'wake_budget_usd' => (float)($env('NPC_WAKE_BUDGET_USD', 'npc.wake_budget_usd') ?: 0.25),
        // Used only when OpenRouter does not report a cost: deliberately conservative USD per million tokens.
        'price_per_million' => ['input' => 3.0, 'output' => 15.0],
        'global_daily_budget_usd' => (float)($env('NPC_GLOBAL_DAILY_BUDGET_USD', 'npc.global_daily_budget_usd') ?: 10.00),
        'default_model' => $env('NPC_DEFAULT_MODEL', 'npc.default_model') ?: '',   // OpenRouter model id; set by admin
        'default_fallback_models' => [],
        'show_in_rankings' => false,
        'log_retention_days' => 30,
        'worker_checkin_timeout_min' => 15,
        'llm_failure_threshold' => 3,
        'respawn_cooldown_hours' => 2,
        // Explicit NPC advantage (visible on the admin page): hulls and fighters restored in the faction's home zone.
        'repair_at_home' => true,
        // NPC wealth sink: credits above (faction loadout credits x this) are taxed away by the Federation each
        // population run, so successful traders do not compound without bound. 0 disables the cap.
        'credit_cap_multiplier' => 20,
        'raider_attack_cooldown_min' => 180,  // minimum gap between a Xenobe Raider's attacks
        'raider_target_ratio' => 0.5,         // Raiders only attack ships rated below this fraction of their own rating
        // NPC planet claims (NpcPlanetClaims, GitHub issue #218); all of them are on Admin -> Settings -> Planets.
        // The master switch: off, NPCs neither settle planets nor capture them.
        'planet_claims_enabled' => true,
        // Merchant Guild and Free Captain traders settle an unowned planet they are at (never FedSpace, a starbase or sector 1):
        // this chance per action, and this many hours before the same NPC settles another. The planet goes to the faction's holder.
        'settle_chance_pct' => 10,
        'settle_cooldown_hours' => 12,
        // Xenobe raiders attack and capture players' planets outside Xenobe Swarm rounds (off by default); a planet they take goes to the Xenobe holder.
        'xenobe_raid_planets' => false,
        // The most one faction may hold of ALL planets (its holder's plus its NPCs'), %: both settling and raids stop there. 0 = no claims.
        'planet_share_cap_pct' => 15,
        'scripted_tick_max_npcs' => 25,
        'scripted_tick_max_ms' => 200,
        'scripted_tick_margin_ms' => 10,   // don't start an action with less than this left in the budget
        'graph_cache_seconds' => 600,
        'graph_cache_path' => $env('NPC_GRAPH_CACHE', 'npc.graph_cache_path') ?: sys_get_temp_dir() . '/bnt_sector_graph.json',
        'max_path_depth' => 20,
        'message_limit_per_hour' => 5,
        'message_max_chars' => 280,
        'notebook_max_chars' => 2000,
        // NPC API tokens are only accepted from these addresses.
        'worker_ips' => array_filter(array_map('trim', explode(',', $env('NPC_WORKER_IPS', 'npc.worker_ips') ?: '127.0.0.1,::1'))),
        'token_lifetime_days' => 30,
        'alert_email' => $env('NPC_ALERT_EMAIL', 'npc.alert_email') ?: '',
        // The LLM worker (bin/npc-agent.php, or the llm_worker task that webcron runs). The API key and the game's API
        // address are normally set on Admin -> NPCs -> Global (stored in the database, which wins over these).
        'openrouter_url' => $env('OPENROUTER_URL', 'npc.openrouter_url') ?: 'https://openrouter.ai/api/v1/chat/completions',
        'openrouter_api_key' => $env('OPENROUTER_API_KEY', 'npc.openrouter_api_key') ?: '',
        // Empty: app_url + /api/v1, or else the address webcron was called on.
        'api_base_url' => $env('NPC_API_BASE_URL', 'npc.api_base_url') ?: '',
        // NPC API tokens (ship_id => token), written by Admin -> NPCs -> Global -> Issue tokens. Outside the web root.
        'tokens_file' => $env('NPC_TOKENS_FILE', 'npc.tokens_file') ?: dirname(__DIR__) . '/storage/npc_tokens.json',
        'lock_file' => $env('NPC_LOCK_FILE', 'npc.lock_file') ?: dirname(__DIR__) . '/storage/npc-agent.lock',
        // How long one webcron run of the llm_worker task may keep waking NPCs (seconds).
        'webcron_seconds' => 40,
        'prompt_dir' => __DIR__ . '/npc_prompts',
        // faction => template. count_per_1000 scales with universe size.
        'factions' => [
            'police' => ['label' => 'Federation Police', 'tag' => 'Fed', 'archetype' => 'police', 'alignment' => 5000, 'count_per_1000' => 4,
                'home_zone' => 2, 'turn_multiplier' => 1.0,
                'loadout' => ['hull' => 6, 'engines' => 6, 'beams' => 7, 'shields' => 7, 'armor' => 6, 'computer' => 5, 'ship_fighters' => 800, 'torps' => 100, 'credits' => 100000, 'ship_type' => 'warship']],
            'guild' => ['label' => 'Merchant Guild', 'tag' => 'Guild', 'archetype' => 'trader', 'alignment' => 500, 'count_per_1000' => 10,
                'home_zone' => 1, 'turn_multiplier' => 1.0,
                'loadout' => ['hull' => 4, 'engines' => 4, 'beams' => 3, 'shields' => 5, 'armor' => 5, 'computer' => 3, 'ship_fighters' => 250, 'torps' => 0, 'credits' => 50000, 'ship_type' => 'merchant', 'skill_trading' => 20]],
            'xenobe' => ['label' => 'Xenobe Raiders', 'tag' => 'Xenobe', 'archetype' => 'raider', 'alignment' => -3000, 'count_per_1000' => 3,
                'home_zone' => 4, 'turn_multiplier' => 1.0,
                'loadout' => ['hull' => 5, 'engines' => 5, 'beams' => 6, 'shields' => 5, 'armor' => 5, 'computer' => 4, 'ship_fighters' => 500, 'torps' => 60, 'credits' => 30000, 'ship_type' => 'warship']],
            // The Galactic Courier: docked at the Sector 1 starbase, never populated automatically (count 0).
            'press' => ['label' => 'Galactic Courier', 'tag' => 'Press', 'archetype' => 'press', 'alignment' => 500, 'count_per_1000' => 0,
                'home_zone' => 2, 'turn_multiplier' => 1.0,
                'loadout' => ['hull' => 1, 'engines' => 1, 'beams' => 0, 'shields' => 1, 'armor' => 1, 'computer' => 1, 'ship_fighters' => 0, 'torps' => 0, 'credits' => 10000, 'ship_type' => 'balanced']],
            'free' => ['label' => 'Free Captains', 'tag' => 'Free', 'archetype' => 'free_captain', 'alignment' => 0, 'count_per_1000' => 4,
                'home_zone' => 3, 'turn_multiplier' => 1.0,
                'loadout' => ['hull' => 4, 'engines' => 4, 'beams' => 4, 'shields' => 5, 'armor' => 5, 'computer' => 3, 'ship_fighters' => 300, 'torps' => 20, 'credits' => 50000, 'ship_type' => 'balanced', 'skill_trading' => 10]],
        ],
    ],

    // API behaviour
    'api' => [
        // Phase 2 switches: the extended game endpoints (trade/attack/defences/...) and rate limiting.
        'extended_enabled' => filter_var($env('API_EXTENDED_ENABLED', 'api.extended_enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'rate_limit_enabled' => filter_var($env('API_RATE_LIMIT_ENABLED', 'api.rate_limit_enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        // Token bucket per API token: requests per minute.
        'rate_limit_player_per_min' => 60,
        'rate_limit_npc_per_min' => 30,
        // Unexpired API tokens one player can hold (the API token page makes no more past this; tokens made by signing in count).
        'max_tokens_per_player' => 10,
        'player_message_limit_per_hour' => 30,
    ],

    // Newbie protection: a starting shield for new ships (existing ships are veterans).
    'protection' => [
        'enabled' => filter_var($env('PROTECTION_ENABLED', 'protection.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'score_fraction' => 0.25,        // exit at this fraction of the active players' score...
        'score_percentile' => 50,        // ...taken at this percentile (50 = median); raise/lower it on skewed servers
        'score_floor' => 10000,          // never less than this
        'active_days' => 14,             // days with at least one login
        'max_planets' => 3,              // planets covered by protection
        'grace_hours' => 12,
        'grace_protects' => false,       // false: the ship is attackable during grace (the warning period)
        'respawn_shield_hours' => 24,
        'respawn_shield_cooldown_days' => 7,
        'transfer_cap' => 50000,         // credits per real day between protected and non-protected accounts
        'max_team_protected' => 2,
        'active_player_days' => 7,       // "active player" for the median: logged in within this many days
    ],

    // Free rebuild (GitHub issue #160): a ship destroyed without an escape pod starts over as the same ship (components
    // kept, cargo and devices lost, no respawn shield) when its average component level is small enough. Needs the
    // database update add_free_rebuild; never in Sudden Death / Ironman rounds.
    'rebuild' => [
        'enabled' => true,
        'max_average_level' => 8,        // average of the ten component levels (hull ... cloak) at or below this
        'cooldown_days' => 7,            // at most one free rebuild per ship in this many days
    ],

    // Chance in combat (GitHub issue #142). OFF by default: with 'enabled' false every ship fight gives exactly the results it
    // always did. On, a fight rolls (all numbers are Admin -> Settings): to hit (base + per beams level of the shooter - per engines
    // level of the target, kept between min and max, damage varying by spread either way), for component damage (levels knocked off
    // a component of the ship hit until it is repaired, see 'repairs'), for the target's lucky return hit, and to escape (base + per
    // level of the better of the engines and cloak advantages; a successful escape can cost a level of engines, shields or armour).
    // Each roll has its own switch that counts only while 'enabled' is on. Every fight stores its seed and what a replay needs with
    // its attack log (database update add_combat_replay), and Admin -> Replays plays it again without changing anything.
    'combat_chance' => [
        'enabled' => false,
        'hit_enabled' => true,
        'hit_base_pct' => 85,
        'hit_per_beam_pct' => 5,
        'hit_per_engine_pct' => 5,
        'hit_min_pct' => 10,
        'hit_max_pct' => 95,
        'spread_pct' => 10,
        'damage_enabled' => true,
        'damage_chance_pct' => 30,
        'damage_max_levels' => 2,
        'lucky_enabled' => true,
        'lucky_chance_pct' => 5,
        'lucky_multiplier' => 2.0,
        'escape_enabled' => true,
        'escape_base_pct' => 30,
        'escape_per_level_pct' => 10,
        'escape_min_pct' => 5,
        'escape_max_pct' => 95,
        'escape_damage_pct' => 20,
    ],

    // Repairs (GitHub issue #140). At a starbase a captain buys armour points (up to what the ship's Armor level holds) and
    // repairs damaged components; on their own planet ships repair slowly and for free. Damage itself needs the database
    // update add_component_damage; nothing is damaged until then.
    'repairs' => [
        'armor_price' => 5,              // credits per armour point at a starbase (at the starbase's alignment prices)
        'component_pct' => 60,           // a damaged level costs this % of what that level costs at the Upgrades page
        'planet_enabled' => true,        // ships in a sector with one of their own planets repair over time
        'planet_armor_pct' => 0.005,     // share of the armour maximum restored per tick (every 2 minutes; at least 1 point)
        'planet_component_hours' => 6,   // hours for one damaged level to repair itself there (0 = components do not repair there)
    ],

    // Neglected planets declare independence (GitHub issue #149): a planet its owner has not tended (landed on, opened,
    // moved cargo or credits, changed production, built on, shared, claimed) for this many days MAY break away; from then
    // on it rolls once a day (daily_chance_pct). A planet that breaks away has no owner, is derelict and keeps 75-100 percent
    // of its fighters and torpedoes. NPC planets and faction capitals never do. Needs the database update
    // add_planet_independence.
    'planet_independence' => [
        'enabled' => true,
        'days_without_base' => 14,       // days untended before a planet without a base may break away (1-365)
        'days_with_base' => 30,          // days untended before a planet with a base may break away (1-365)
        'warning_days' => 5,             // days of warning before that (1-30); the last warning is always 1 day before
        'daily_chance_pct' => 20,        // chance per day, once past the days above, that it breaks away (1-100)
    ],

    // Planet scans (GitHub issue #159): another player's planet shows only its name, owner and base until its sensors
    // are scanned; each value is a roll (10 + your sensors - the owner's cloak / 2, times 5, kept between 5 and 95 percent)
    // and the result is saved with its time. Needs the database update add_planet_scans.
    'planet_scan' => [
        'turns' => 1,                    // turns one scan costs (0-10)
    ],

    // Planet markets (GitHub issue #158; database update add_planet_markets): a planet's owner can open it as a market where
    // ships in the same sector buy its ore, organics, goods and energy, and the credits go into the planet. The owner sets a
    // price and a reserve for each good, who may buy (everyone or the owner's team) and whether ships with a bounty are refused.
    // Buying costs no turns, like a port trade. Switch it on and off on Admin -> Settings -> Planets.
    'planet_market' => [
        'enabled' => true,
        'max_price' => 1000,             // the most credits per unit an owner may ask (1-1,000,000)
    ],

    // Dump cargo (GitHub issue #264): throw ore, organics, goods, energy or colonists out of the hold. Not in Federation space.
    // What is dumped drifts in the sector as debris (a salvage field) that any ship there can scoop up for a turn.
    'dump_cargo' => [
        'turns' => 1,                    // turns one dump costs (0-10)
        'colonist_penalty' => 10,        // alignment points dumping colonists costs (0-1000; 0 = none)
    ],

    // The damage ranking (GitHub issue #319; database update add_damage_ranking): every ship counts, for the round, the ships it
    // destroyed, the enemy fighters it destroyed in ship fights, the planet fighters it destroyed and the planets it captured.
    // The damage score is those four totals times the weights below. The Rankings page gets a Damage tab and a captain's profile
    // and the API show the totals. A new universe clears them; self-destruct and the Ironman restart keep them. All of it is on
    // Admin -> Settings -> Rankings; `enabled` off hides the ranking everywhere (the totals keep counting).
    'rankings' => [
        'damage' => [
            'enabled' => true,
            'weight_ship' => 100,            // points for each ship destroyed
            'weight_fighter' => 1,           // points for each enemy fighter destroyed in a ship fight
            'weight_planet_damage' => 1,     // points for each planet fighter destroyed (an attack or a bombing run)
            'weight_planet_taken' => 50,     // points for each planet captured
        ],
    ],

    // Self-destruct (GitHub issue #273; database update add_self_destruct): a captain who has wrecked their game, with deep debt,
    // a Wanted status or a ship that cannot move, can scuttle the ship and start over from a brand-new ship's start. They type the
    // ship's name to confirm. It is refused soon after a fight, and an account can do it again only after a cooldown. Bounties on the
    // ship are cancelled (nobody is paid), the captain's planets break away as in planet independence, and no free rebuild or
    // respawn shield follows. Not in a Sudden Death / Ironman round. Switch it on and off on Admin -> Settings -> Self-destruct.
    'self_destruct' => [
        'enabled' => true,
        'combat_lockout_hours' => 24,    // refused for this many hours after the ship attacked or was attacked (0-720; 0 = no lockout)
        'cooldown_days' => 7,            // days before the same account can self-destruct again (0-365; 0 = no cooldown)
    ],

    // Goal missions (GitHub issue #268): long-term goals with a credit reward the player claims on the Missions page.
    // Each line has three tiers; the first tier pays the reward below, the second 3 times it and the third 10 times it.
    // Progress is counted whether or not missions are on. Needs the database update add_missions.
    // Admin -> Missions (database update add_mission_settings) can switch single missions off and change each mission's
    // goals, rewards, name and text; the rewards below are the defaults for a mission that has not been changed there.
    'missions' => [
        'enabled' => true,
        'trader_min_value' => 1000,      // credits a trade must move to count for the Trader mission (Admin -> Missions)
        'reward_trader' => 20000,        // 50 / 250 / 1,000 trades of at least 1,000 credits
        'reward_merchant' => 50000,      // 1 million / 10 million / 100 million credits traded
        'reward_explorer' => 25000,      // 50 / 200 / 500 sectors visited
        'reward_builder' => 250000,      // 1 / 3 / 10 bases built
        'reward_bounty_hunter' => 100000, // 1 / 5 / 20 bounties collected
        'reward_warrior' => 50000,       // 1 / 10 / 50 ships destroyed
    ],

    // The galaxy lottery (LotteryService, GitHub issue #137; database update add_lottery): a weekly draw (Mondays 00:00 server
    // time) and a mega draw on the 1st of each month, each with its own pot. Players only, and never in a Sudden Death / Ironman
    // round. All of it is on Admin -> Settings -> Lottery.
    'lottery' => [
        'enabled' => true,
        'price_pct' => 1,                // a weekly ticket costs this % of the captain's score ...
        'min_price' => 1000,             // ... but never less than this many credits
        'mega_multiplier' => 5,          // a mega ticket costs this many times the weekly price
        'weekly_max_tickets' => 10,      // tickets one captain may hold in one weekly draw
        'mega_max_tickets' => 5,         // tickets one captain may hold in one mega draw
        'payout_pct' => 75,              // % of each ticket price that goes into the pot; the rest leaves the economy
        'weekly_no_winner_pct' => 25,    // chance a weekly draw finds no winner and rolls its pot over
        'mega_no_winner_pct' => 50,      // the same for the mega draw
    ],

    // Contact the admin (GitHub issue #266): the page where a signed-in player sends the admin a request (a bug, a report
    // about a player, a question), and Admin -> Contact where the admin reads, answers and closes them. Needs the database
    // update add_contact_requests.
    'contact' => [
        'daily_limit' => 5,              // requests one player may send in 24 hours; 0 closes the page (Admin -> Settings -> Communication)
        'email_admin' => false,          // also email the admin address below when a request arrives (needs a working 'mail' driver)
        'admin_email' => $env('CONTACT_ADMIN_EMAIL', 'contact.admin_email') ?: '',   // set in config/local.php: 'contact' => ['admin_email' => '...']
    ],

    // Player alerts (GitHub issue #276): the Courier messages a player when their ship is attacked, when a planet of theirs is
    // attacked, captured or scanned, and when a bounty is placed on them, naming who did it (an anonymous bounty never names
    // its placer). Repeats of one kind (for planets, on one planet) are bundled into one unread message while it is no more
    // than bundle_minutes old. All of it is on Admin -> Settings -> Player alerts.
    'alerts' => [
        'ship_attacked' => true,         // your ship was attacked (also when it escaped or was destroyed)
        'planet_attacked' => true,       // a planet of yours was attacked or bombed
        'planet_captured' => true,       // a planet of yours was captured
        'bounty_placed' => true,         // a player bounty was placed on you
        'planet_scanned' => true,        // a planet of yours was scanned
        'market_sale' => true,           // a ship bought goods at the market of one of your planets
        'bundle_minutes' => 60,          // minutes a message stays open to repeats (0-1440; 0 = every event gets its own message)
        // Alerts by email (GitHub issue #317): a captain who ticks "Email me alerts while I'm away" on the Status page gets the
        // alerts that came in while they were away in one email, at most one every email_min_gap_minutes. Needs a working
        // 'mail' driver (not 'none') and the database update add_alert_email.
        'email_enabled' => true,         // the server-wide switch; it does nothing while the mail driver is 'none'
        'email_away_minutes' => 15,      // a captain counts as away after this many minutes without loading a page (1-1440)
        'email_min_gap_minutes' => 60,   // the least time between two alert emails to one captain (5-10080)
    ],

    // NPC journalist (Galactic News stories written by an LLM around facts the game supplies)
    'news' => [
        'journalist_enabled' => filter_var($env('NEWS_JOURNALIST_ENABLED', 'news.journalist_enabled') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'review_mode' => filter_var($env('NEWS_REVIEW_MODE', 'news.review_mode') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'min_score' => 20,
        'interview_score' => 50,
        'max_stories_per_day' => 6,
        'interview_window_hours' => 2,
        'interview_max_participants' => 2,
        'quote_max_words' => 25,
        'interview_npcs' => true,        // ask NPCs the same questions? They answer at once (config/courier_npc_answers.json)
        'npc_ai_answers' => true,        // an LLM-controlled NPC writes its own answer (needs the LLM worker set up); else the written ones
        'npc_ai_timeout' => 15,          // seconds to wait for the model before the written answer is used
        'reporter_name' => 'Talia Venn',
        'reporter_title' => 'Galactic Courier',
        'recency_half_life_hours' => 12,
        'lookback_hours' => 48,
        'include_npc_only' => false,     // cover events with no human participant?
        'model' => '',                   // OpenRouter model for stories; blank = npc.default_model
        'prompt_version' => 'v1',
        'base_scores' => ['ship_destroyed' => 10, 'planet_captured' => 8, 'bounty_claimed' => 7, 'wanted_set' => 6, 'rank_top10' => 5],
    ],

    // Generated rumours bought at ports
    'rumours' => [
        'enabled' => filter_var($env('RUMOURS_ENABLED', 'rumours.enabled') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'truth_split' => ['true' => 60, 'stale' => 25, 'false' => 15],
        'informant_bonus' => 15,         // percentage points moved from false/stale to true for the paid informant
        'starbase_true_pct' => 75,
        'raider_zone_true_pct' => 45,
        'raider_zone_price_factor' => 0.5,
        'raider_zone_id' => 4,
        'price_tavern' => 1000,
        'price_informant' => 10000,
        'daily_limit_per_port' => 3,
        'expiry_hours_moving' => 6,      // fat cargo and Wanted sightings
        'expiry_hours_other' => 24,
        'tavern_region_size' => 10,
        'fat_cargo_value' => 500000,
        'soft_planet_fighter_capacity' => 1000,
        'price_spike_ratio' => 2.0,
        'raider_nest_min' => 3,
        'max_seeds_per_type' => 6,
        'pool_min' => 6,                 // approved flavour lines wanted per type
        'require_line_approval' => true, // new LLM lines wait for an admin
        'lines_batch_size' => 20,
        'line_max_words' => 40,
        'model' => '',
    ],

    // Contraband ("Void Relics"): rare, very valuable, illegal. The Smuggling universe modifier switches it per round;
    // 'enabled' is the default for scripts/create_universe.php and for universes built before the modifier existed.
    'contraband' => [
        'enabled' => filter_var($env('CONTRABAND_ENABLED', 'contraband.enabled') ?: 'false', FILTER_VALIDATE_BOOLEAN),
        'name' => 'Void Relics',
        'base_price' => 1000,            // credits per unit (about 40x goods)
        'price_swing' => 0.5,            // price rises up to +50% as a market's stock runs low
        'spread' => 0.10,                // markets buy 10% under and sell 10% over the mid price
        'stock_limit' => 200,            // per-market stock cap
        'regeneration_rate' => 0.01,     // of the empty space per port-production cycle
        'carry_cap' => 50,               // most units one ship may hold
        'markets_per_1000' => 7,         // black-market sectors per 1,000 sectors (min 2)
        'starbase_fine' => 50000,        // levied when inspectors confiscate cargo at a starbase
        // Detection. A scan finds contraband with this percent chance, less cloak_per_level for each cloak level
        // (never below min_chance). Units in shielded cargo holds are never found; only the exposed units are taken.
        'detection' => [
            'starbase' => 90,            // inspectors at a starbase
            'federation' => 60,          // scanners in Federation space
            'police' => 50,              // a Federation Police ship in the sector you arrive in
            'cloak_per_level' => 3,
            'min_chance' => 10,
        ],
        'shielded_hold_units' => 10,     // units each level of shielded cargo holds hides
        'police_fine' => 25000,          // levied when a police ship finds and seizes contraband
        'federation_fine' => 25000,      // levied when FedSpace scanners find contraband and you submit
        // Customs choice. A player whose cargo is found is stopped until they submit (confiscation and the fine),
        // bribe (bribe_percent of their credits, at least bribe_min; alignment contraband_bribe) or flee
        // (flee_base + flee_per_engine per engine level percent; Wanted and alignment contraband_flee if it works,
        // confiscation and flee_fail_multiplier times the fine if not). Undecided after decide_minutes = submit.
        'customs' => [
            'decide_minutes' => 15,
            'bribe_percent' => 25,
            'bribe_min' => 5000,
            'flee_base' => 40,
            'flee_per_engine' => 3,
            'flee_min' => 10,
            'flee_max' => 90,
            'flee_fail_multiplier' => 2,
            // Drop-off: seized contraband (taken from kills and wrecks) handed in at a starbase pays this many credits a
            // unit, and alignment contraband_dropoff a unit. With Alignment & Bounties only Lawful captains may use it.
            'dropoff_price' => 500,
        ],
    ],

    // Trading Configuration
    //
    // Each port sells one product and buys the other three. Every production run the port's own product refills
    // by 'regeneration_rate' of the gap to its limit, and each imported commodity is consumed by 'consumption_rate'
    // of the stock it holds. Production does not depend on imports, and the two rates are equal by default so a
    // product recovers as fast as an import drains. Price = price + delta x (1 - stock / limit), so a commodity is
    // dear where it is scarce and cheap where it is plentiful; stock never exceeds 'limit'.
    'port_economy' => [
        'import_start_min_pct' => 25,   // new universes start a port's imports at this range of the limit...
        'import_start_max_pct' => 60,   // ...to this one
    ],

    // Saved port-to-port trade routes (TradeRouteService). Each run is one trip between the two ports.
    'trade_routes' => [
        'max_routes' => 10,             // routes a player can keep
        'max_runs_per_request' => 10,   // runs one click (or API call) can make
        'max_hops' => 20,               // longest allowed route in jumps (also capped by npc.max_path_depth)
        'team_planets' => true,         // planets a teammate shares with the team can be route ends
        // Rank two-port loops by credits per turn on the Trade Routes page, from the prices each ship saved when it docked
        // (issue #89). Always off in Sudden Death / Ironman rounds. NPC agents' find_trade follows the same switch.
        'ranking' => true,
        'ranking_max_ports' => 60,      // the most recently priced ports the ranking compares (at most 500)
    ],

    // Navigation computer and long-range scanner (NavigationService).
    'navigation' => [
        'max_hops' => 20,                 // longest course it plots (also capped by npc.max_path_depth)
        'lrscan_enabled' => true,
        'lrscan_turns' => 1,              // turns one long-range scan costs
        'lrscan_range' => 2,              // jumps it reaches...
        'lrscan_sensors_per_jump' => 10,  // ...plus one per this many sensor levels...
        'lrscan_max_range' => 4,          // ...up to this
        'lrscan_max_sectors' => 150,      // most sectors one scan reports
    ],

    // Realspace navigation (RealspaceService): fly straight to any sector instead of along warp links.
    // Turns = ceil(distance / speed), speed = base_speed * engine_factor ^ engines (light-years per turn), times the
    // ship type's turn cost and cost_multiplier; at least 1. Sector 1 sits at the centre of a galaxy galaxy_radius across.
    'realspace' => [
        'enabled' => filter_var($env('REALSPACE_ENABLED', 'realspace.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'galaxy_radius' => 1000,          // light-years from sector 1 to the edge
        'base_speed' => 10,               // light-years per turn with engines at level 0
        'engine_factor' => 1.2,           // each engine level multiplies the speed by this
        'cost_multiplier' => 1.0,         // raise it to make realspace dearer next to warp travel
        'scoop_energy_per_ly' => 1,       // fuel scoop: energy gathered per light-year flown (warp jumps: devices.fuel_scoop_energy)
    ],

    // Map layouts (chosen when a universe is created or reset; ring_tier is set only by Concentric Rings). Concentric Rings: a rich, dense core around sector 1 and
    // a sparse, poor outer rim. Tiers: 1 = inner ring, 2 = mid ring, 3 = outer rim (sector 1 is tier 0, the Super-Port).
    'topology' => [
        'rings' => [
            'tier_share_pct' => [1 => 10, 2 => 30, 3 => 60],    // share of the sectors in each ring
            'port_pct' => [1 => 70, 2 => 57, 3 => 35],          // chance a sector has a port (the standard map: 57)
            'restock_factor' => [1 => 1.5, 2 => 1.0, 3 => 0.5], // times trading.*.regeneration_rate for a port's product
            'core_links' => [6, 8],                             // sector 1 links to this many inner-ring sectors
            'extra_links' => [1 => [1, 2], 2 => [0, 1], 3 => [0, 0]], // links each sector adds to nearby sectors of its ring,
                                                                    // on top of the ring itself (each counts at both ends)
            'spoke_every' => [2 => 4, 3 => 5],                  // about one link inward per this many sectors of the ring
        ],
        // The Gauntlet: one long corridor from sector 1 to the last sector with rare short bypasses and dead-end spurs.
        'gauntlet' => [
            'bypass_pct' => [10, 15],     // share of the sectors that get a bypass or become a spur
            'spur_share_pct' => 50,       // of those, the share made into dead-end spurs (the rest get a bypass)
            'warp_editors' => false,      // warp editors would cut new paths through the corridor: not sold or usable
        ],
        // Dead-End Tycoon: isolated clusters of sectors joined only by one-way exits and a few two-way wormholes.
        'dead_end' => [
            'cluster_size' => [10, 15],   // sectors in a cluster (consecutive sector ids; sector 1's cluster is Federation space;
                                          // the last cluster also takes any left-over sectors too few for a cluster of their own)
            'inner_links' => [1, 2],      // random two-way links each sector adds inside its cluster, besides the cluster's loop
            'exits' => [1, 2],            // one-way exits out of each cluster (the first is part of a loop through every cluster)
            'wormholes' => [1, 2],        // two-way wormholes across the whole map
        ],
    ],

    // Universe modifiers (UniverseModifiers), switched on when a universe is created or reset and fixed until the next
    // reset. These are the defaults the Admin -> Universe form starts from.
    'modifiers' => [
        // Sudden Death / Ironman: no escape pods or emergency warp drives; a destroyed player is eliminated and their
        // planets turn derelict. death_penalty 'cooldown_reset' (start over with a new ship after cooldown_hours) or
        // 'permadeath_spectator' (out until the next reset).
        'ironman' => [
            'death_penalty' => 'cooldown_reset',
            'cooldown_hours' => 24,
            'rogue_defence_hours' => 24,   // a knocked-out player's fighters and mines attack everyone, then are cleared after this; 0 = until destroyed
            'salvage_percent' => 35,       // share of a destroyed ship's cargo, credits and upgrade/device value left as salvage (0 = none)
            'salvage_claim_minutes' => 30, // the ship that destroyed it has the first claim for this long
            'salvage_hours' => 48,         // unclaimed salvage disappears after this
        ],
        // Scarcity: ports restock more slowly and each one can trade only so many units (bought plus sold) this round.
        // Each port draws its limit at random between quota_min and quota_max at universe creation, times its zone's
        // weight (zone_id => factor: Federation smallest, War Zone largest).
        'scarcity' => [
            'quota_min' => 200000,
            'quota_max' => 800000,
            'restock_percent' => 50,       // port restocking at this percent of the normal rate (trading.*.regeneration_rate)
            'zone_weights' => [1 => 1.0, 2 => 0.5, 3 => 0.75, 4 => 1.5],
        ],
        // Wreck Fields: salvage in any round. Every destroyed ship (players and NPCs) leaves a wreck holding percent of its
        // cargo plus percent of what its upgrades and devices cost, as credits; its owner keeps their credits. The ship
        // that destroyed it has the first claim for claim_minutes, then anyone in the sector may scoop it (1 turn);
        // wrecks last hours. In an Ironman round, Ironman's own salvage settings apply instead.
        'wreck_fields' => [
            'percent' => 35,
            'claim_minutes' => 30,
            'hours' => 48,
        ],
        // Blind Navigation: unexplored sectors are hidden on the galaxy map, the long-range scan reaches scan_range_penalty
        // jumps less (never below 1) and shows no port details for sectors the player has not charted, and the course
        // plotter uses only the links the player knows. Players only: NPCs are not affected.
        'blind_navigation' => [
            'scan_range_penalty' => 1,
        ],
        // Fuel-Starved: every warp jump burns energy_per_jump energy from the hold (a realspace jump that much per turn it
        // costs). Without enough energy a ship drifts: the jump costs drift_multiplier times the turns and burns none.
        // Fuel scoops gather nothing in a Fuel-Starved round.
        'fuel_starved' => [
            'energy_per_jump' => 10,
            'drift_multiplier' => 3,
        ],
        // Living Galaxy: the NPC factions run this round (sets npc.enabled and npc.llm_enabled at create/reset).
        'living_galaxy' => [
            'population_percent' => 100,   // NPCs per faction: count_per_1000 x this / 100 (25-400)
            'llm' => false,                // let LLM-controlled NPCs think with a model (needs the worker and a budget)
        ],
    ],

    // Universe generation (UniverseGenerator: scripts/create_universe.php and Admin -> Universe).
    // The largest universe is game.sector_max.
    'universe' => [
        'default_sectors' => 1000,
        'default_planets' => 200,
        'min_sectors' => 10,
        'max_planets' => 10000,
        // Share of the new planets given to the NPC factions when a universe is created or reset, % (0 = none, 50 at most),
        // split by each faction's npc.factions count_per_1000 (NpcStartingPlanets). Admin -> Settings -> Planets.
        'npc_planet_pct' => 10,
    ],

    // Admin tools: bans, announcements and maintenance mode (AdminToolsController, AccessGate).
    'admin_tools' => [
        'maintenance_message' => 'The game is down for maintenance. Please check back soon.',
        'announcement_max_length' => 500,
        'banner_limit' => 3,         // running announcements shown on game pages (newest first)
    ],

    // Admin -> Performance: every page and API request adds its time to an hourly total per route (request_metrics).
    'metrics' => [
        'enabled' => filter_var($env('METRICS_ENABLED', 'metrics.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'keep_days' => 14,           // hourly totals (and the scheduler's run log) older than this are deleted by the cleanup task
        'slow_ms' => 1000,           // a request slower than this counts as slow
    ],

    // Admin -> Backups (and scripts/backup.php): the whole game database as one gzipped file. Keep the folder outside
    // the web root (public/); the web server needs to be able to write to it.
    'backup' => [
        'dir' => $env('BACKUP_DIR', 'backup.dir') ?: dirname(__DIR__) . '/storage/backups',
        'auto_hours' => (int)(is_numeric($env('BACKUP_AUTO_HOURS', 'backup.auto_hours')) ? $env('BACKUP_AUTO_HOURS', 'backup.auto_hours') : 24),   // hours between the scheduler's automatic backups (0 = off)
        'keep' => 7,                 // automatic backups kept (the oldest beyond this are deleted); manual ones are never deleted
    ],

    // Admin -> Images (ArtImages, issue #166): the admin's replacement pictures, as WebP files named after their slot. The
    // game serves them as /art/<slot>.webp; keep the folder outside the web root, writable by the web server, and across updates.
    'art' => [
        'dir' => $env('ART_DIR', 'art.dir') ?: dirname(__DIR__) . '/storage/art',
    ],

    // Update check (UpdateCheck): once a day, ask the game's GitHub repository for its latest release and show a notice
    // on Admin -> Dashboard when it is newer than this server. Nothing is downloaded. The repository is "owner/name";
    // left empty, it is the one game.source_url points at. Switch it off here or in Admin -> Settings.
    'update_check' => [
        'enabled' => filter_var($env('UPDATE_CHECK', 'update_check.enabled') === false ? 'true' : $env('UPDATE_CHECK', 'update_check.enabled'), FILTER_VALIDATE_BOOLEAN),
        'repository' => $env('UPDATE_CHECK_REPOSITORY', 'update_check.repository') ?: '',
    ],

    // Teams. The treasury is a shared balance members pay into from their ship's credits; the founder withdraws
    // freely and sets a daily limit for the other members (TeamTreasuryService).
    'teams' => [
        'treasury_enabled' => true,
        'treasury_minimum' => 1,     // smallest deposit or withdrawal
    ],

    // Milestone news (MilestoneService, milestone_news task every 30 minutes). Levels per kind are ascending;
    // an empty list switches a kind off. Kinds and default levels: MilestoneService::KINDS.
    'milestones' => [
        'enabled' => true,
        'include_npcs' => false,     // NPC captains and their teams earn milestones too
        'levels' => [],              // e.g. 'trade_volume' => [5000000, 50000000], 'turns_used' => []
    ],

    // Achievement badges (BadgeService, GitHub issue #267): the badge case on the player profile and the `badges` field of
    // GET /api/v1/game/player/:id. Badges are for show only. Tiers follow the milestone levels above; switching this off
    // only hides them, they keep being earned.
    'badges' => [
        'enabled' => true,
    ],

    // Random and server-wide events (EventService, hourly random_events task). Admins can also start them.
    'events' => [
        'enabled' => filter_var($env('EVENTS_ENABLED', 'events.enabled') ?: 'true', FILTER_VALIDATE_BOOLEAN),
        'random_chance_pct' => 25,      // chance each hour that a random local event happens somewhere
        'global_chance_pct' => 4,       // chance each hour that a server-wide event starts (when none is running)
        'global_hours' => [12, 48],     // length of a server-wide event, picked at random
        'pirate_min_credits' => 1000000000, // pirate raids (#156) only target planets holding at least this many credits
        // Per-kind overrides, e.g. 'random' => ['space_plague' => ['weight' => 0]] turns one kind off,
        // 'global' => ['trade_boom' => ['effects' => ['sell_bonus_pct' => 30]]] changes an effect.
        // Kinds and defaults: EventService::RANDOM and EventService::GLOBAL. A pirate raid's repel chance can be tuned
        // with 'random' => ['pirate_raid' => ['repel_scale' => 10000, 'repel_max' => 75, 'pct' => [1, 20]]].
        'random' => [],
        'global' => [],
    ],

    // Planet combat extras (CombatService).
    'combat' => [
        'sofa_enabled' => true,         // SOFA: bomb a planet's fighters with your own fighters
        'sofa_turn_cost' => 1,          // turns per bombing run
        'sofa_planet_beams' => 100,     // fighters a planet's beams can shoot down per run (limited by its energy)
        'sofa_base_beams' => 500,       // the same for a planet with a base
    ],

    // Special devices (DeviceService). Prices are in the 'starbase' section above.
    'devices' => [
        'max_warp_editors' => 10,       // warp editors a ship can carry
        'max_beacons' => 10,            // beacons a ship can carry
        'beacon_max_length' => 100,     // characters in a beacon message
        'fuel_scoop_energy' => 100,     // energy gathered per warp jump (limited by free holds)
        'max_genesis' => 10,            // genesis torpedoes a ship can carry
        'max_survey_probes' => 10,      // survey probes a ship can carry
        'survey_probe_range' => 3,      // jumps from the chosen sector that a survey probe charts (1-10)
        'max_shielded_holds' => 5,      // levels of shielded cargo holds a ship can fit (Smuggling)
        'max_planets_per_sector' => 5,  // a genesis torpedo cannot add a planet past this
        'planet_name_max_length' => 40, // characters in a genesis planet's name
    ],
    // Known ports (issue #88): each ship remembers the prices and stock it saw when it last docked at a port. Saved
    // prices older than this many hours are marked stale (greyed out); 0 never marks them stale.
    'known_ports' => [
        'stale_hours' => 24,
    ],

    'trading' => [
        'ore' => [
            'price' => 11,           // Base price
            'delta' => 5,            // Price factor (max price variation)
            'rate' => 75000,         // Reference rate (legacy, kept for compatibility)
            'limit' => 100000,       // Max stock a port holds
            'regeneration_rate' => 0.005, // share of the gap to the limit refilled per run (equal to consumption_rate)
            'consumption_rate' => 0.005,  // share of imported stock consumed per run (half-life about 4.6 hours at 2-minute runs)
        ],
        'organics' => [
            'price' => 5,
            'delta' => 2,
            'rate' => 5000,
            'limit' => 100000,
            'regeneration_rate' => 0.005,
            'consumption_rate' => 0.005,
        ],
        'goods' => [
            'price' => 15,
            'delta' => 7,
            'rate' => 75000,
            'limit' => 100000,
            'regeneration_rate' => 0.005,
            'consumption_rate' => 0.005,
        ],
        'energy' => [
            'price' => 3,
            'delta' => 1,
            'rate' => 75000,
            'limit' => 200000,
            'regeneration_rate' => 0.005,
            'consumption_rate' => 0.005,
        ],
    ],
];

// config/local.php may set any key above. Associative arrays merge key by key; lists and plain values are replaced.
$bntMerge = static function (array $base, array $over) use (&$bntMerge): array {
    foreach ($over as $key => $value) {
        $base[$key] = is_array($value) && is_array($base[$key] ?? null) && !array_is_list($value) && !array_is_list($base[$key])
            ? $bntMerge($base[$key], $value) : $value;
    }
    return $base;
};
$merged = $bntMerge($config, $local);
// ...except settings an environment variable set: those keep the environment's value.
foreach (array_keys($bntEnvPaths) as $path) {
    $from = $config;
    $to = &$merged;
    foreach (explode('.', $path) as $part) {
        $from = $from[$part];
        $to = &$to[$part];
    }
    $to = $from;
    unset($to);
}
return $merged;
