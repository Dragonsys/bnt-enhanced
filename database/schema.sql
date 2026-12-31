-- BlackNova Traders - PostgreSQL Schema
-- Modern version with proper constraints and indexes

-- Ships (Players)
CREATE TABLE IF NOT EXISTS ships (
    ship_id SERIAL PRIMARY KEY,
    email VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    character_name VARCHAR(50) NOT NULL UNIQUE,
    ship_name VARCHAR(50),

    -- Ship stats
    hull INTEGER DEFAULT 0,
    engines INTEGER DEFAULT 0,
    power INTEGER DEFAULT 0,
    computer INTEGER DEFAULT 0,
    sensors INTEGER DEFAULT 0,
    beams INTEGER DEFAULT 0,
    torp_launchers INTEGER DEFAULT 0,
    shields INTEGER DEFAULT 0,
    armor INTEGER DEFAULT 0,
    cloak INTEGER DEFAULT 0,

    -- Cargo
    ship_ore BIGINT DEFAULT 0,
    ship_organics BIGINT DEFAULT 0,
    ship_goods BIGINT DEFAULT 0,
    ship_energy BIGINT DEFAULT 0,
    ship_colonists BIGINT DEFAULT 0,
    ship_fighters INTEGER DEFAULT 0,
    torps INTEGER DEFAULT 0,
    armor_pts INTEGER DEFAULT 100,

    -- Resources
    credits BIGINT DEFAULT 1000,
    turns INTEGER DEFAULT 1200,
    score INTEGER DEFAULT 0,

    -- Devices
    dev_warpedit INTEGER DEFAULT 0,
    dev_genesis INTEGER DEFAULT 0,
    dev_beacon INTEGER DEFAULT 0,
    dev_emerwarp INTEGER DEFAULT 0,
    dev_minedeflector INTEGER DEFAULT 0,
    dev_escapepod BOOLEAN DEFAULT FALSE,
    dev_fuelscoop BOOLEAN DEFAULT FALSE,
    dev_lssd BOOLEAN DEFAULT FALSE,

    -- Location and status
    sector INTEGER DEFAULT 1,
    planet_id INTEGER DEFAULT 0,
    on_planet BOOLEAN DEFAULT FALSE,
    ship_destroyed BOOLEAN DEFAULT FALSE,
    ship_damage REAL DEFAULT 0,

    -- Team and zone
    team INTEGER DEFAULT 0,
    cleared_defences VARCHAR(200) DEFAULT '',

    -- Character progression (also available through migrations/add_skills.sql)
    skill_trading INTEGER DEFAULT 0 CHECK (skill_trading >= 0 AND skill_trading <= 100),
    skill_combat INTEGER DEFAULT 0 CHECK (skill_combat >= 0 AND skill_combat <= 100),
    skill_engineering INTEGER DEFAULT 0 CHECK (skill_engineering >= 0 AND skill_engineering <= 100),
    skill_leadership INTEGER DEFAULT 0 CHECK (skill_leadership >= 0 AND skill_leadership <= 100),
    skill_points INTEGER DEFAULT 0 CHECK (skill_points >= 0),

    -- Timestamps
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_login TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    turns_used INTEGER DEFAULT 0,

    CONSTRAINT chk_turns CHECK (turns >= 0 AND turns <= 2500)
);

CREATE INDEX idx_ships_email ON ships(email);
CREATE INDEX idx_ships_sector ON ships(sector);
CREATE INDEX idx_ships_team ON ships(team);

-- Universe (Sectors)
CREATE TABLE IF NOT EXISTS universe (
    sector_id SERIAL PRIMARY KEY,
    sector_name VARCHAR(100),
    zone_id INTEGER DEFAULT 1,
    port_type VARCHAR(20) DEFAULT 'none',
    port_colonists BIGINT DEFAULT 0,
    is_starbase BOOLEAN DEFAULT FALSE,
    port_organics BIGINT DEFAULT 0,
    port_ore BIGINT DEFAULT 0,
    port_goods BIGINT DEFAULT 0,
    port_energy BIGINT DEFAULT 0,
    beacon TEXT DEFAULT '',

    CONSTRAINT chk_port_type CHECK (port_type IN ('none', 'ore', 'organics', 'goods', 'energy', 'special', 'super'))
);

CREATE INDEX idx_universe_zone ON universe(zone_id);
CREATE INDEX idx_universe_port ON universe(port_type);

-- Links (Sector connections)
CREATE TABLE IF NOT EXISTS links (
    link_id SERIAL PRIMARY KEY,
    link_start INTEGER NOT NULL,
    link_dest INTEGER NOT NULL,

    CONSTRAINT fk_link_start FOREIGN KEY (link_start) REFERENCES universe(sector_id) ON DELETE CASCADE,
    CONSTRAINT fk_link_dest FOREIGN KEY (link_dest) REFERENCES universe(sector_id) ON DELETE CASCADE,
    CONSTRAINT chk_no_self_link CHECK (link_start != link_dest)
);

CREATE INDEX idx_links_start ON links(link_start);
CREATE INDEX idx_links_dest ON links(link_dest);
CREATE UNIQUE INDEX idx_links_unique ON links(link_start, link_dest);

-- Planets
CREATE TABLE IF NOT EXISTS planets (
    planet_id SERIAL PRIMARY KEY,
    planet_name VARCHAR(100) NOT NULL,
    sector_id INTEGER NOT NULL,
    owner INTEGER DEFAULT NULL,
    corp INTEGER DEFAULT 0,

    -- Resources
    organics BIGINT DEFAULT 0,
    ore BIGINT DEFAULT 0,
    goods BIGINT DEFAULT 0,
    energy BIGINT DEFAULT 0,
    credits BIGINT DEFAULT 0,
    colonists BIGINT DEFAULT 0,

    -- Production percentages
    prod_ore REAL DEFAULT 20.0,
    prod_organics REAL DEFAULT 20.0,
    prod_goods REAL DEFAULT 20.0,
    prod_energy REAL DEFAULT 20.0,
    prod_fighters REAL DEFAULT 10.0,
    prod_torp REAL DEFAULT 10.0,

    -- Defense
    fighters INTEGER DEFAULT 0,
    torps INTEGER DEFAULT 0,
    base BOOLEAN DEFAULT FALSE,
    defeated BOOLEAN DEFAULT FALSE,

    -- Timestamps
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_planet_sector FOREIGN KEY (sector_id) REFERENCES universe(sector_id) ON DELETE CASCADE,
    CONSTRAINT fk_planet_owner FOREIGN KEY (owner) REFERENCES ships(ship_id) ON DELETE SET NULL,
    CONSTRAINT chk_planet_not_sector_1 CHECK (sector_id <> 1),
    CONSTRAINT chk_prod_total CHECK (prod_ore + prod_organics + prod_goods + prod_energy + prod_fighters + prod_torp = 100)
);

CREATE INDEX idx_planets_sector ON planets(sector_id);
CREATE INDEX idx_planets_owner ON planets(owner);
CREATE INDEX idx_planets_corp ON planets(corp);

-- Sector Defenses (Mines and Fighters)
CREATE TABLE IF NOT EXISTS sector_defence (
    defence_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL,
    sector_id INTEGER NOT NULL,
    defence_type CHAR(1) NOT NULL,
    quantity INTEGER DEFAULT 0,

    CONSTRAINT fk_defence_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT fk_defence_sector FOREIGN KEY (sector_id) REFERENCES universe(sector_id) ON DELETE CASCADE,
    CONSTRAINT chk_defence_type CHECK (defence_type IN ('F', 'M'))
);

CREATE INDEX idx_defence_ship ON sector_defence(ship_id);
CREATE INDEX idx_defence_sector ON sector_defence(sector_id);

-- Teams
CREATE TABLE IF NOT EXISTS teams (
    id SERIAL PRIMARY KEY,
    team_name VARCHAR(50) NOT NULL UNIQUE,
    description TEXT,
    creator INTEGER NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_team_creator FOREIGN KEY (creator) REFERENCES ships(ship_id) ON DELETE CASCADE
);

-- Zones
CREATE TABLE IF NOT EXISTS zones (
    zone_id SERIAL PRIMARY KEY,
    zone_name VARCHAR(50) NOT NULL,
    owner INTEGER DEFAULT NULL,
    corp_zone BOOLEAN DEFAULT FALSE,

    CONSTRAINT fk_zone_owner FOREIGN KEY (owner) REFERENCES ships(ship_id) ON DELETE SET NULL
);

-- Insert default zones
INSERT INTO zones (zone_id, zone_name, owner, corp_zone) VALUES
(1, 'Neutral Zone', NULL, FALSE),
(2, 'Federation Space', NULL, TRUE),
(3, 'Free Trade Zone', NULL, FALSE),
(4, 'War Zone', NULL, FALSE)
ON CONFLICT (zone_id) DO NOTHING;

-- Explicit seed IDs must not collide with the next player-created zone.
SELECT setval(pg_get_serial_sequence('zones', 'zone_id'),
    GREATEST((SELECT MAX(zone_id) FROM zones),
             (SELECT last_value FROM zones_zone_id_seq)), true);

-- Messages/Mail
CREATE TABLE IF NOT EXISTS messages (
    message_id SERIAL PRIMARY KEY,
    from_id INTEGER NOT NULL,
    to_id INTEGER NOT NULL,
    subject VARCHAR(100),
    message TEXT,
    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    read BOOLEAN DEFAULT FALSE,

    CONSTRAINT fk_message_from FOREIGN KEY (from_id) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT fk_message_to FOREIGN KEY (to_id) REFERENCES ships(ship_id) ON DELETE CASCADE
);

CREATE INDEX idx_messages_to ON messages(to_id);
CREATE INDEX idx_messages_read ON messages(read);

-- Logs
CREATE TABLE IF NOT EXISTS logs (
    log_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL,
    log_type INTEGER NOT NULL,
    log_data TEXT,
    logged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_log_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE
);

CREATE INDEX idx_logs_ship ON logs(ship_id);
CREATE INDEX idx_logs_time ON logs(logged_at);

-- News
CREATE TABLE IF NOT EXISTS news (
    news_id SERIAL PRIMARY KEY,
    headline VARCHAR(200) NOT NULL,
    newstext TEXT,
    user_id INTEGER DEFAULT 0,
    date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    news_type VARCHAR(50) DEFAULT 'general',

    CONSTRAINT fk_news_user FOREIGN KEY (user_id) REFERENCES ships(ship_id) ON DELETE SET DEFAULT
);

CREATE INDEX idx_news_date ON news(date DESC);
CREATE INDEX idx_news_type ON news(news_type);

-- IGB (Intergalactic Bank)
CREATE TABLE IF NOT EXISTS ibank_accounts (
    account_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL UNIQUE,
    balance BIGINT DEFAULT 0,
    loan BIGINT DEFAULT 0,
    loantime TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_ibank_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT chk_balance CHECK (balance >= 0)
);

CREATE INDEX idx_ibank_ship ON ibank_accounts(ship_id);

-- Trade Routes
CREATE TABLE IF NOT EXISTS traderoutes (
    traderoute_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL,
    source_sector INTEGER NOT NULL,
    dest_sector INTEGER NOT NULL,
    source_type VARCHAR(20),
    dest_type VARCHAR(20),
    move_type VARCHAR(20),
    name VARCHAR(40),
    times_run INTEGER NOT NULL DEFAULT 0,
    total_profit BIGINT NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT NOW(),
    last_run_at TIMESTAMP,
    source_planet_id INTEGER REFERENCES planets(planet_id) ON DELETE CASCADE,
    dest_planet_id INTEGER REFERENCES planets(planet_id) ON DELETE CASCADE,
    supply_planet BOOLEAN NOT NULL DEFAULT FALSE,

    CONSTRAINT fk_traderoute_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT fk_traderoute_source FOREIGN KEY (source_sector) REFERENCES universe(sector_id) ON DELETE CASCADE,
    CONSTRAINT fk_traderoute_dest FOREIGN KEY (dest_sector) REFERENCES universe(sector_id) ON DELETE CASCADE
);

CREATE INDEX idx_traderoutes_ship ON traderoutes(ship_id);

-- Bounty
CREATE TABLE IF NOT EXISTS bounty (
    bounty_id SERIAL PRIMARY KEY,
    bounty_on INTEGER NOT NULL,
    placed_by INTEGER NOT NULL,
    amount BIGINT NOT NULL,
    placed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_bounty_target FOREIGN KEY (bounty_on) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT fk_bounty_placer FOREIGN KEY (placed_by) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT chk_bounty_amount CHECK (amount > 0)
);

CREATE INDEX idx_bounty_target ON bounty(bounty_on);

-- Scheduler
CREATE TABLE IF NOT EXISTS scheduler (
    scheduler_id SERIAL PRIMARY KEY,
    last_run TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    task_name VARCHAR(50) NOT NULL UNIQUE
);

-- Movement Log
CREATE TABLE IF NOT EXISTS movement_log (
    movement_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL,
    sector_id INTEGER NOT NULL,
    time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_movement_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE
);

CREATE INDEX idx_movement_ship ON movement_log(ship_id);
CREATE INDEX idx_movement_time ON movement_log(time);
CREATE INDEX idx_movement_sector_time ON movement_log(sector_id, time DESC);

-- IP Bans
CREATE TABLE IF NOT EXISTS ip_bans (
    ban_id SERIAL PRIMARY KEY,
    ip_address INET NOT NULL UNIQUE,
    reason TEXT,
    banned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    banned_by INTEGER,

    CONSTRAINT fk_ban_admin FOREIGN KEY (banned_by) REFERENCES ships(ship_id) ON DELETE SET NULL
);

CREATE INDEX idx_ipban_address ON ip_bans(ip_address);

-- IGB Transfers Log
CREATE TABLE IF NOT EXISTS igb_transfers (
    transfer_id SERIAL PRIMARY KEY,
    from_ship INTEGER NOT NULL,
    to_ship INTEGER NOT NULL,
    amount BIGINT NOT NULL,
    transfer_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_transfer_from FOREIGN KEY (from_ship) REFERENCES ships(ship_id) ON DELETE CASCADE,
    CONSTRAINT fk_transfer_to FOREIGN KEY (to_ship) REFERENCES ships(ship_id) ON DELETE CASCADE
);

CREATE INDEX idx_transfers_from ON igb_transfers(from_ship);
CREATE INDEX idx_transfers_to ON igb_transfers(to_ship);
CREATE INDEX idx_transfers_time ON igb_transfers(transfer_time);

-- Scheduler system tables
-- Tracks last run times and execution logs for automated tasks

-- Table to track when each task last ran
CREATE TABLE IF NOT EXISTS scheduler_tasks (
    task_name VARCHAR(50) PRIMARY KEY,
    last_run TIMESTAMP NOT NULL DEFAULT NOW(),
    interval_minutes INTEGER NOT NULL,
    enabled BOOLEAN DEFAULT TRUE,
    description TEXT
);

-- Table to log scheduler executions
CREATE TABLE IF NOT EXISTS scheduler_log (
    log_id SERIAL PRIMARY KEY,
    task_name VARCHAR(50) NOT NULL,
    status VARCHAR(20) NOT NULL CHECK (status IN ('success', 'error', 'skipped')),
    result TEXT,
    duration_ms FLOAT,
    run_time TIMESTAMP DEFAULT NOW()
);

-- Create index for faster log queries
CREATE INDEX IF NOT EXISTS idx_scheduler_log_task ON scheduler_log(task_name);
CREATE INDEX IF NOT EXISTS idx_scheduler_log_time ON scheduler_log(run_time DESC);

-- Insert default scheduled tasks
INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('turn_generation', 2, 'Generate turns for all active players'),
    ('port_production', 2, 'Produce commodities at all ports'),
    ('planet_production', 2, 'Produce resources on all colonized planets'),
    ('igb_interest', 2, 'Apply interest to IGB accounts'),
    ('ranking_update', 30, 'Update player and team rankings'),
    ('fighter_degradation', 6, 'Degrade deployed fighters over time'),
    ('cleanup', 60, 'Clean up old logs and expired data')
ON CONFLICT (task_name) DO NOTHING;

-- Add comments
COMMENT ON TABLE scheduler_tasks IS 'Tracks scheduled tasks and their execution intervals';
COMMENT ON TABLE scheduler_log IS 'Logs all scheduler task executions for monitoring';
COMMENT ON COLUMN scheduler_tasks.interval_minutes IS 'How often the task should run (in minutes)';
COMMENT ON COLUMN scheduler_tasks.enabled IS 'Whether the task is currently active';

-- Attack Logs Table
-- Tracks all combat events for player review

CREATE TABLE IF NOT EXISTS attack_logs (
    log_id SERIAL PRIMARY KEY,
    attacker_id INTEGER NOT NULL,
    attacker_name VARCHAR(50) NOT NULL,
    defender_id INTEGER,
    defender_name VARCHAR(50),
    attack_type VARCHAR(20) NOT NULL,
    result VARCHAR(20) NOT NULL,
    damage_dealt INTEGER DEFAULT 0,
    sector INTEGER DEFAULT 0,
    timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT chk_attack_type CHECK (attack_type IN ('ship', 'planet', 'defense')),
    CONSTRAINT chk_result CHECK (result IN ('success', 'failure', 'destroyed', 'escaped'))
);

CREATE INDEX idx_attack_logs_attacker ON attack_logs(attacker_id);
CREATE INDEX idx_attack_logs_defender ON attack_logs(defender_id);
CREATE INDEX idx_attack_logs_timestamp ON attack_logs(timestamp DESC);

-- Durable publication markers survive news retention and prevent duplicates.
ALTER TABLE attack_logs ADD COLUMN IF NOT EXISTS news_published BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE news ADD COLUMN IF NOT EXISTS source_attack_log_id INTEGER;
CREATE UNIQUE INDEX IF NOT EXISTS idx_news_source_attack ON news(source_attack_log_id);
CREATE INDEX IF NOT EXISTS idx_attack_logs_unpublished_news ON attack_logs(log_id)
    WHERE news_published = FALSE AND result = 'destroyed' AND attack_type IN ('ship', 'planet');

INSERT INTO scheduler_tasks (task_name, interval_minutes, description)
VALUES ('news_generation', 15, 'Publish ship destructions and planet captures')
ON CONFLICT (task_name) DO NOTHING;

-- =============================================================================
-- Alignment, Federation police, NPC framework and LLM agent interface
-- (kept identical to database/migrations/add_alignment_npcs.sql so that fresh
-- installs get the same objects; every statement is idempotent)
-- =============================================================================

-- ---------------------------------------------------------------------------
-- Features that previously shipped only as migrations. They are idempotent and kept
-- in database/migrations/ for upgrading existing installs; a fresh install needs no migrations.
-- ---------------------------------------------------------------------------

-- add_api_tokens.sql
-- API Tokens for mobile app authentication
CREATE TABLE IF NOT EXISTS api_tokens (
    token_id SERIAL PRIMARY KEY,
    ship_id INTEGER NOT NULL,
    token_hash VARCHAR(255) NOT NULL UNIQUE,
    token_name VARCHAR(100) DEFAULT 'Mobile App',
    last_used_at TIMESTAMP,
    expires_at TIMESTAMP,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    
    CONSTRAINT fk_api_token_ship FOREIGN KEY (ship_id) REFERENCES ships(ship_id) ON DELETE CASCADE
);

CREATE INDEX idx_api_tokens_ship ON api_tokens(ship_id);
CREATE INDEX idx_api_tokens_hash ON api_tokens(token_hash);
CREATE INDEX idx_api_tokens_expires ON api_tokens(expires_at);

-- add_port_colonists.sql
-- Add port_colonists column to universe table
ALTER TABLE universe ADD COLUMN IF NOT EXISTS port_colonists BIGINT DEFAULT 0;

COMMENT ON COLUMN universe.port_colonists IS 'Number of colonists available at this port';

-- add_ship_types.sql
-- Add ship types to the game
-- Different ship classes with unique strengths and weaknesses

ALTER TABLE ships
ADD COLUMN IF NOT EXISTS ship_type VARCHAR(20) DEFAULT 'balanced' CHECK (ship_type IN ('scout', 'merchant', 'warship', 'balanced', 'phantom', 'seeker'));

-- Add comment
COMMENT ON COLUMN ships.ship_type IS 'Ship class: scout (fast/cheap turns), merchant (cargo), warship (combat), balanced (average)';

-- Update existing ships to balanced type
UPDATE ships SET ship_type = 'balanced' WHERE ship_type IS NULL;

-- add_skills.sql
-- Add skill system to ships table
-- Run this migration to add character skill progression

ALTER TABLE ships
ADD COLUMN IF NOT EXISTS skill_trading INTEGER DEFAULT 0 CHECK (skill_trading >= 0 AND skill_trading <= 100),
ADD COLUMN IF NOT EXISTS skill_combat INTEGER DEFAULT 0 CHECK (skill_combat >= 0 AND skill_combat <= 100),
ADD COLUMN IF NOT EXISTS skill_engineering INTEGER DEFAULT 0 CHECK (skill_engineering >= 0 AND skill_engineering <= 100),
ADD COLUMN IF NOT EXISTS skill_leadership INTEGER DEFAULT 0 CHECK (skill_leadership >= 0 AND skill_leadership <= 100),
ADD COLUMN IF NOT EXISTS skill_points INTEGER DEFAULT 0 CHECK (skill_points >= 0);

-- Add comments for documentation
COMMENT ON COLUMN ships.skill_trading IS 'Trading skill level (0-100): Improves port prices and reduces fees';
COMMENT ON COLUMN ships.skill_combat IS 'Combat skill level (0-100): Increases damage dealt in combat';
COMMENT ON COLUMN ships.skill_engineering IS 'Engineering skill level (0-100): Reduces ship upgrade costs';
COMMENT ON COLUMN ships.skill_leadership IS 'Leadership skill level (0-100): Provides team bonuses';
COMMENT ON COLUMN ships.skill_points IS 'Unallocated skill points earned through gameplay';

-- add_starbases.sql
-- Add starbase support to universe
-- Starbases are safe zones where combat is prohibited and ships can be upgraded

ALTER TABLE universe 
ADD COLUMN IF NOT EXISTS is_starbase BOOLEAN DEFAULT FALSE;

-- Mark Sector 1 as starbase (always)
UPDATE universe 
SET is_starbase = TRUE 
WHERE sector_id = 1;

-- Create index for faster starbase lookups
CREATE INDEX IF NOT EXISTS idx_universe_starbase ON universe(is_starbase) WHERE is_starbase = TRUE;

COMMENT ON COLUMN universe.is_starbase IS 'If true, this sector is a starbase where combat is prohibited and ships can be upgraded';

-- fix_planet_owner_nullable.sql
-- Make planet owner column nullable to allow NULL for unowned planets
-- This fixes the foreign key constraint issue when creating unowned planets
ALTER TABLE planets ALTER COLUMN owner DROP NOT NULL;
ALTER TABLE planets ALTER COLUMN owner DROP DEFAULT;
ALTER TABLE planets ALTER COLUMN owner SET DEFAULT NULL;

-- Update existing planets with owner = 0 to NULL
UPDATE planets SET owner = NULL WHERE owner = 0;

COMMENT ON COLUMN planets.owner IS 'Ship ID that owns this planet, NULL for unowned planets';

-- ---------------------------------------------------------------------------
-- Ships: alignment, Wanted status, NPC flag, last known position (police pursuit)
-- ---------------------------------------------------------------------------
ALTER TABLE ships
  ADD COLUMN IF NOT EXISTS alignment     INTEGER     NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS wanted_until  TIMESTAMPTZ NULL,
  ADD COLUMN IF NOT EXISTS is_npc        BOOLEAN     NOT NULL DEFAULT FALSE,
  ADD COLUMN IF NOT EXISTS last_known_sector INTEGER NULL,
  ADD COLUMN IF NOT EXISTS last_known_at     TIMESTAMPTZ NULL;

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_ships_alignment') THEN
    ALTER TABLE ships ADD CONSTRAINT chk_ships_alignment CHECK (alignment BETWEEN -10000 AND 10000);
  END IF;
END $$;

-- ---------------------------------------------------------------------------
-- Zones: Federation flag. Zone 2 ("Federation Space") is the default Federation
-- zone; sector 1 and its neighbours are placed in it.
-- ---------------------------------------------------------------------------
ALTER TABLE zones ADD COLUMN IF NOT EXISTS is_federation BOOLEAN NOT NULL DEFAULT FALSE;

UPDATE zones SET is_federation = TRUE WHERE zone_id = 2;

UPDATE universe SET zone_id = 2
 WHERE sector_id = 1
    OR sector_id IN (SELECT link_dest FROM links WHERE link_start = 1);

-- ---------------------------------------------------------------------------
-- Alignment log
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS alignment_log (
  id         BIGSERIAL PRIMARY KEY,
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  delta      INTEGER NOT NULL,
  new_value  INTEGER NOT NULL,
  reason     TEXT    NOT NULL,
  related_ship_id INTEGER NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- Bounties. The legacy `bounty` table is folded into this one so there is a
-- single payout path (Combat::collectBounty -> BountyService::claim).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bounties (
  id          BIGSERIAL PRIMARY KEY,
  target_id   INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  placed_by   INTEGER NULL REFERENCES ships(ship_id),   -- NULL = Federation
  amount      BIGINT  NOT NULL CHECK (amount > 0),
  claimed_by  INTEGER NULL REFERENCES ships(ship_id),
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  claimed_at  TIMESTAMPTZ NULL,
  anonymous   BOOLEAN NOT NULL DEFAULT FALSE,           -- placer hidden from players
  expires_at  TIMESTAMPTZ NULL,                         -- player bounties only; NULL = never
  expired_at  TIMESTAMPTZ NULL,
  refunded    BIGINT  NOT NULL DEFAULT 0                -- paid back to the placer on expiry
);

CREATE INDEX IF NOT EXISTS idx_bounties_expiry ON bounties (expires_at) WHERE claimed_by IS NULL AND expired_at IS NULL;

-- One-time copy of legacy rows (only while the new table is still empty).
INSERT INTO bounties (target_id, placed_by, amount, created_at)
SELECT b.bounty_on, b.placed_by, b.amount, COALESCE(b.placed_at, now())
  FROM bounty b
 WHERE NOT EXISTS (SELECT 1 FROM bounties);

-- ---------------------------------------------------------------------------
-- NPC framework
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS npc_profiles (
  ship_id      INTEGER PRIMARY KEY REFERENCES ships(ship_id) ON DELETE CASCADE,
  faction      TEXT    NOT NULL CHECK (faction IN ('police','guild','xenobe','free')),
  archetype    TEXT    NOT NULL,
  controller   TEXT    NOT NULL DEFAULT 'scripted' CHECK (controller IN ('scripted','llm')),
  persona      JSONB   NOT NULL DEFAULT '{}',
  model        TEXT    NULL,
  notebook     TEXT    NOT NULL DEFAULT '' CHECK (length(notebook) <= 2000),
  state        JSONB   NOT NULL DEFAULT '{}',
  home_zone    INTEGER NULL REFERENCES zones(zone_id),
  respawn_at   TIMESTAMPTZ NULL,
  last_wake_at TIMESTAMPTZ NULL
);

CREATE TABLE IF NOT EXISTS npc_events (
  id         BIGSERIAL PRIMARY KEY,
  ship_id    INTEGER NOT NULL REFERENCES npc_profiles(ship_id) ON DELETE CASCADE,
  kind       TEXT    NOT NULL,
  payload    JSONB   NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  consumed_at TIMESTAMPTZ NULL
);

-- No foreign key on ship_id: logs survive NPC deletion for investigation.
CREATE TABLE IF NOT EXISTS npc_action_log (
  id          BIGSERIAL PRIMARY KEY,
  ship_id     INTEGER NOT NULL,
  wake_id     UUID    NOT NULL,
  step        SMALLINT NOT NULL,
  model       TEXT    NULL,
  tool        TEXT    NULL,
  arguments   JSONB   NULL,
  result      JSONB   NULL,
  input_tokens  INTEGER NULL,
  output_tokens INTEGER NULL,
  cost_usd    NUMERIC(10,6) NULL,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS ship_known_ports (
  ship_id   INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  sector_id INTEGER NOT NULL,
  seen_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  prices    JSONB NULL,          -- prices and stock as this ship last saw them when docked or trading (issue #88)
  priced_at TIMESTAMPTZ NULL,    -- when those prices were seen
  PRIMARY KEY (ship_id, sector_id)
);

CREATE TABLE IF NOT EXISTS npc_worker_status (
  id           SMALLINT PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  heartbeat_at TIMESTAMPTZ NOT NULL
);

-- Runtime overrides for npc.* config keys (kill switch, model, budgets).
CREATE TABLE IF NOT EXISTS npc_settings (
  key        TEXT PRIMARY KEY,
  value      TEXT NOT NULL,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Anomaly and monitoring alerts shown on the NPC admin page.
CREATE TABLE IF NOT EXISTS npc_alerts (
  id          BIGSERIAL PRIMARY KEY,
  kind        TEXT NOT NULL,
  ship_id     INTEGER NULL,
  detail      JSONB NOT NULL DEFAULT '{}',
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  emailed_at  TIMESTAMPTZ NULL,
  acknowledged_at TIMESTAMPTZ NULL
);

-- Token bucket state for API rate limiting (one row per API token).
CREATE TABLE IF NOT EXISTS api_rate_buckets (
  bucket_key TEXT PRIMARY KEY,
  tokens     DOUBLE PRECISION NOT NULL,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------------
-- Indexes
-- ---------------------------------------------------------------------------
CREATE INDEX IF NOT EXISTS idx_alignment_log_ship   ON alignment_log (ship_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_bounties_open        ON bounties (target_id) WHERE claimed_by IS NULL;
CREATE INDEX IF NOT EXISTS idx_npc_events_pending   ON npc_events (ship_id) WHERE consumed_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_npc_action_log_wake  ON npc_action_log (ship_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_ships_wanted         ON ships (wanted_until) WHERE wanted_until IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_ships_npc            ON ships (is_npc) WHERE is_npc;
CREATE INDEX IF NOT EXISTS idx_npc_alerts_open      ON npc_alerts (created_at DESC) WHERE acknowledged_at IS NULL;

-- ---------------------------------------------------------------------------
-- Scheduler tasks
-- ---------------------------------------------------------------------------
INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('npc_population',    10,   'Spawn and respawn NPCs to faction target counts'),
    ('npc_scripted_tick', 2,    'Run scripted NPC behaviours (capped at 25 NPCs / 200 ms)'),
    ('police_dispatch',   2,    'Assign Federation police to Wanted ships and recall idle police'),
    ('alignment_drift',   1440, 'Apply daily alignment drift and expire Wanted status')
ON CONFLICT (task_name) DO NOTHING;

-- Fractional trade credits carried between trades (+1 alignment per 10,000 credits traded).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS trade_credit_accum BIGINT NOT NULL DEFAULT 0;

-- Alignment tier of each party at the time of the fight (shown in combat logs; never the number).
ALTER TABLE attack_logs
  ADD COLUMN IF NOT EXISTS attacker_tier TEXT NULL,
  ADD COLUMN IF NOT EXISTS defender_tier TEXT NULL;

-- Contraband trade good (identical to database/migrations/add_contraband.sql)
ALTER TABLE ships    ADD COLUMN IF NOT EXISTS ship_contraband BIGINT NOT NULL DEFAULT 0 CHECK (ship_contraband >= 0);
ALTER TABLE universe ADD COLUMN IF NOT EXISTS is_blackmarket  BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS port_contraband BIGINT  NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS idx_universe_blackmarket ON universe (sector_id) WHERE is_blackmarket;

-- Newbie protection, NPC journalist, generated rumours (identical to database/migrations/add_protection_news_rumours.sql)

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_name = 'ships' AND column_name = 'protection_state') THEN
    ALTER TABLE ships ADD COLUMN protection_state TEXT NOT NULL DEFAULT 'protected'
        CHECK (protection_state IN ('protected','grace','none'));
    UPDATE ships SET protection_state = 'none' WHERE protection_state = 'protected';   -- ships from before protection had none
  END IF;
END $$;

ALTER TABLE ships
  ADD COLUMN IF NOT EXISTS protection_ended_at     TIMESTAMPTZ NULL,
  ADD COLUMN IF NOT EXISTS active_days             INTEGER NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS last_active_date        DATE NULL,
  ADD COLUMN IF NOT EXISTS respawn_shield_until    TIMESTAMPTZ NULL,
  ADD COLUMN IF NOT EXISTS last_respawn_shield_at  TIMESTAMPTZ NULL,
  ADD COLUMN IF NOT EXISTS interview_opt_out       BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN IF NOT EXISTS turns_full_reminder     BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN IF NOT EXISTS turns_full_notified     BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN IF NOT EXISTS upgrade_target_component TEXT NULL,
  ADD COLUMN IF NOT EXISTS upgrade_target_level    INTEGER NULL,
  ADD COLUMN IF NOT EXISTS signup_ip               TEXT NULL,
  ADD COLUMN IF NOT EXISTS signup_device           TEXT NULL;

CREATE INDEX IF NOT EXISTS idx_ships_protection ON ships (protection_state) WHERE protection_state <> 'none';
CREATE INDEX IF NOT EXISTS idx_ships_signup_ip  ON ships (signup_ip) WHERE signup_ip IS NOT NULL;

-- Galactic News: `headline` already exists on the original table, so only source and status are new.
ALTER TABLE news ADD COLUMN IF NOT EXISTS headline TEXT NULL;
ALTER TABLE news ADD COLUMN IF NOT EXISTS source TEXT NOT NULL DEFAULT 'system';
ALTER TABLE news ADD COLUMN IF NOT EXISTS status TEXT NOT NULL DEFAULT 'published';
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_news_status') THEN
    ALTER TABLE news ADD CONSTRAINT chk_news_status CHECK (status IN ('published','pending_review','rejected'));
  END IF;
END $$;
CREATE INDEX IF NOT EXISTS idx_news_source_status ON news (source, status, date DESC);

-- The reporter is an NPC of its own faction.
ALTER TABLE npc_profiles DROP CONSTRAINT IF EXISTS npc_profiles_faction_check;
ALTER TABLE npc_profiles ADD CONSTRAINT npc_profiles_faction_check CHECK (faction IN ('police','guild','xenobe','free','press'));

CREATE TABLE IF NOT EXISTS news_candidates (
  id          BIGSERIAL PRIMARY KEY,
  score       NUMERIC(8,2) NOT NULL,
  fact_sheet  JSONB NOT NULL,
  event_ids   BIGINT[] NOT NULL,
  status      TEXT NOT NULL DEFAULT 'open'
      CHECK (status IN ('open','interviewing','written','fallback','skipped')),
  news_id     INTEGER NULL,
  kind        TEXT NOT NULL DEFAULT 'event',      -- 'event' or 'digest'
  ready_at    TIMESTAMPTZ NULL,                   -- interviews: when the reply window closes
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS interview_requests (
  id           BIGSERIAL PRIMARY KEY,
  candidate_id BIGINT NOT NULL REFERENCES news_candidates(id) ON DELETE CASCADE,
  ship_id      INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  question     TEXT NOT NULL,
  reply        TEXT NULL CHECK (length(reply) <= 300),
  asked_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  replied_at   TIMESTAMPTZ NULL
);

CREATE TABLE IF NOT EXISTS rumour_seeds (
  id          BIGSERIAL PRIMARY KEY,
  type        TEXT NOT NULL,
  shown_facts JSONB NOT NULL,   -- what the buyer is told (possibly perturbed)
  true_facts  JSONB NOT NULL,   -- what was actually true, revealed on expiry
  truth_state TEXT NOT NULL CHECK (truth_state IN ('true','stale','false')),
  zone_scope  INTEGER NULL,     -- NULL = sold everywhere
  planted_by  INTEGER NULL REFERENCES ships(ship_id),
  expires_at  TIMESTAMPTZ NOT NULL,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS rumour_lines (
  id        BIGSERIAL PRIMARY KEY,
  type      TEXT NOT NULL,
  template  TEXT NOT NULL CHECK (length(template) <= 400),
  approved  BOOLEAN NOT NULL DEFAULT FALSE,
  retired   BOOLEAN NOT NULL DEFAULT FALSE,
  uses      INTEGER NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS rumour_purchases (
  id          BIGSERIAL PRIMARY KEY,
  ship_id     INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  seed_id     BIGINT  NOT NULL REFERENCES rumour_seeds(id) ON DELETE CASCADE,
  line_id     BIGINT  NULL REFERENCES rumour_lines(id),
  tier        TEXT    NOT NULL CHECK (tier IN ('tavern','informant')),
  port_sector INTEGER NOT NULL,
  price       BIGINT  NOT NULL,
  text        TEXT    NOT NULL,
  purchased_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (ship_id, seed_id)
);

CREATE INDEX IF NOT EXISTS idx_candidates_open   ON news_candidates (score DESC) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS idx_rumour_seeds_live ON rumour_seeds (type, expires_at);
CREATE INDEX IF NOT EXISTS idx_rumour_buys_daily ON rumour_purchases (ship_id, port_sector, purchased_at);

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('protection_tick', 10,  'Advance newbie protection: exit conditions and grace periods'),
    ('news_candidates', 30,  'Score events and queue journalist story candidates and interviews'),
    ('rumour_seeds',    60,  'Generate rumour seeds with their truth state and expire old ones')
ON CONFLICT (task_name) DO NOTHING;

-- Forgotten-password reset tokens (identical to database/migrations/add_password_resets.sql)
CREATE TABLE IF NOT EXISTS password_resets (
  id            BIGSERIAL PRIMARY KEY,
  ship_id       INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  token_hash    CHAR(64) NOT NULL UNIQUE,
  expires_at    TIMESTAMPTZ NOT NULL,
  used_at       TIMESTAMPTZ NULL,
  requested_ip  TEXT NULL,
  created_by    TEXT NOT NULL DEFAULT 'user' CHECK (created_by IN ('user', 'admin')),
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_password_resets_ship ON password_resets (ship_id, created_at DESC);

-- Random and server-wide events (identical to database/migrations/add_game_events.sql)
-- Random and server-wide events (EventService). Local events are logged with closed = TRUE; a server-wide event
-- is closed (and its end announced) by the random_events task once ends_at has passed.
CREATE TABLE IF NOT EXISTS game_events (
  id          BIGSERIAL PRIMARY KEY,
  kind        TEXT NOT NULL,
  scope       TEXT NOT NULL CHECK (scope IN ('local', 'global')),
  headline    TEXT NOT NULL,
  description TEXT NOT NULL,
  sector_id   INTEGER NULL,
  planet_id   INTEGER NULL,
  ship_id     INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL,
  effects     JSONB NOT NULL DEFAULT '{}',
  starts_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  ends_at     TIMESTAMPTZ NULL,
  closed      BOOLEAN NOT NULL DEFAULT FALSE,
  created_by  TEXT NOT NULL DEFAULT 'scheduler' CHECK (created_by IN ('scheduler', 'admin')),
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_game_events_global ON game_events (ends_at) WHERE scope = 'global';
CREATE INDEX IF NOT EXISTS idx_game_events_recent ON game_events (created_at DESC);

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('random_events', 60, 'Roll random local events and start or end server-wide events')
ON CONFLICT (task_name) DO NOTHING;

-- Milestones (identical to database/migrations/add_milestones.sql)
-- Player, trade and team milestones (MilestoneService). Each level is recorded once per player or team.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS trade_volume BIGINT NOT NULL DEFAULT 0;   -- lifetime credits bought and sold at ports

CREATE TABLE IF NOT EXISTS milestones (
  id           BIGSERIAL PRIMARY KEY,
  subject_type TEXT NOT NULL CHECK (subject_type IN ('ship', 'team')),
  subject_id   INTEGER NOT NULL,
  kind         TEXT NOT NULL,
  level        BIGINT NOT NULL,
  value        BIGINT NOT NULL,
  announced    BOOLEAN NOT NULL DEFAULT FALSE,
  achieved_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (subject_type, subject_id, kind, level)
);

CREATE INDEX IF NOT EXISTS idx_milestones_recent ON milestones (achieved_at DESC);

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('milestone_news', 30, 'Record player, trade and team milestones and report new ones in the news')
ON CONFLICT (task_name) DO NOTHING;

-- Team treasury (identical to database/migrations/add_team_treasury.sql)
-- Team treasury (TeamTreasuryService) and the team tables the team pages need.
ALTER TABLE teams ADD COLUMN IF NOT EXISTS team_credits BIGINT NOT NULL DEFAULT 0;           -- shared balance
ALTER TABLE teams ADD COLUMN IF NOT EXISTS member_withdraw_limit BIGINT NOT NULL DEFAULT 0;  -- per member per day; 0 = founder only
ALTER TABLE teams ADD COLUMN IF NOT EXISTS notes TEXT;                                      -- members-only notes

CREATE TABLE IF NOT EXISTS team_invitations (
  invitation_id SERIAL PRIMARY KEY,
  team_id       INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
  inviter_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  invitee_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_date  TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (team_id, invitee_id)
);

CREATE TABLE IF NOT EXISTS team_messages (
  message_id   SERIAL PRIMARY KEY,
  team_id      INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
  ship_id      INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  message      TEXT NOT NULL,
  created_date TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_team_messages_team ON team_messages (team_id, created_date DESC);

-- Every treasury movement. Kept after a team is disbanded, so no foreign key to teams.
CREATE TABLE IF NOT EXISTS team_treasury_log (
  id            BIGSERIAL PRIMARY KEY,
  team_id       INTEGER NOT NULL,
  ship_id       INTEGER REFERENCES ships(ship_id) ON DELETE SET NULL,
  action        TEXT NOT NULL CHECK (action IN ('deposit', 'withdraw', 'limit', 'disband_payout')),
  amount        BIGINT NOT NULL,
  balance_after BIGINT NOT NULL,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_team_treasury_log_team ON team_treasury_log (team_id, created_at DESC);

-- Admin tools (identical to database/migrations/add_admin_tools.sql)
-- Account and IP bans (BanService). An IP ban may be a range in CIDR form (10.0.0.0/24).
CREATE TABLE IF NOT EXISTS bans (
  id          BIGSERIAL PRIMARY KEY,
  ship_id     INTEGER REFERENCES ships(ship_id) ON DELETE CASCADE,
  ip_address  INET,
  reason      TEXT NOT NULL,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at  TIMESTAMPTZ,                -- NULL = permanent
  lifted_at   TIMESTAMPTZ,
  lift_reason TEXT,
  CHECK (ship_id IS NOT NULL OR ip_address IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS idx_bans_ship ON bans (ship_id) WHERE lifted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_bans_ip ON bans (ip_address) WHERE lifted_at IS NULL;

-- Admin announcements shown on game pages (AnnouncementService).
CREATE TABLE IF NOT EXISTS announcements (
  id         BIGSERIAL PRIMARY KEY,
  message    TEXT NOT NULL,
  level      TEXT NOT NULL DEFAULT 'info' CHECK (level IN ('info', 'warning')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at TIMESTAMPTZ,                 -- NULL = until ended
  ended_at   TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_announcements_live ON announcements (created_at DESC) WHERE ended_at IS NULL;

-- Migration tracking (identical to database/migrations/add_schema_migrations.sql). The browser setup page and
-- scripts/init_db.sh record every migration file as applied after loading this file, since it already contains them.
CREATE TABLE IF NOT EXISTS schema_migrations (
  name       VARCHAR(100) PRIMARY KEY,   -- file name without .sql, e.g. add_admin_tools
  checksum   CHAR(40) NOT NULL,          -- sha1 of the file when it was applied
  applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- Realspace navigation (identical to database/migrations/add_realspace.sql): sector positions in light-years.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS x DOUBLE PRECISION;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS y DOUBLE PRECISION;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS z DOUBLE PRECISION;

-- Map layouts (identical to database/migrations/add_ring_tier.sql): the sector's ring in a Concentric Rings universe,
-- and the 'super' port type.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS ring_tier SMALLINT;
ALTER TABLE universe DROP CONSTRAINT IF EXISTS chk_port_type;
ALTER TABLE universe ADD CONSTRAINT chk_port_type CHECK (port_type IN ('none', 'ore', 'organics', 'goods', 'energy', 'special', 'super'));

-- Sudden Death / Ironman (identical to database/migrations/add_ironman.sql): eliminated players and derelict planets.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS eliminated_at TIMESTAMP;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS respawn_at TIMESTAMP;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS derelict BOOLEAN NOT NULL DEFAULT FALSE;

-- Rogue sector defences (identical to database/migrations/add_rogue_defences.sql): Ironman knock-outs leave hostile defences.
ALTER TABLE sector_defence ADD COLUMN IF NOT EXISTS rogue_since TIMESTAMP;

-- Salvage (identical to database/migrations/add_salvage.sql): wrecks of ships destroyed under Ironman.
CREATE TABLE IF NOT EXISTS salvage (
    salvage_id SERIAL PRIMARY KEY,
    sector_id INTEGER NOT NULL REFERENCES universe(sector_id) ON DELETE CASCADE,
    from_ship_id INTEGER REFERENCES ships(ship_id) ON DELETE SET NULL,
    from_name VARCHAR(100) NOT NULL DEFAULT '',
    claim_ship_id INTEGER REFERENCES ships(ship_id) ON DELETE SET NULL,
    claim_until TIMESTAMP NOT NULL DEFAULT now(),
    expires_at TIMESTAMP NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT now(),
    credits BIGINT NOT NULL DEFAULT 0,
    ore BIGINT NOT NULL DEFAULT 0,
    organics BIGINT NOT NULL DEFAULT 0,
    goods BIGINT NOT NULL DEFAULT 0,
    energy BIGINT NOT NULL DEFAULT 0,
    colonists BIGINT NOT NULL DEFAULT 0,
    contraband INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX IF NOT EXISTS idx_salvage_sector ON salvage(sector_id);

-- Smuggling detection (identical to database/migrations/add_smuggling_detection.sql): shielded cargo holds.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS dev_shieldedholds INTEGER DEFAULT 0;

-- Customs stops (identical to database/migrations/add_customs_stops.sql): Smuggling customs choice.
CREATE TABLE IF NOT EXISTS customs_stops (
    ship_id INTEGER PRIMARY KEY REFERENCES ships(ship_id) ON DELETE CASCADE,
    sector_id INTEGER NOT NULL,
    scan VARCHAR(20) NOT NULL,
    units INTEGER NOT NULL DEFAULT 0,
    fine BIGINT NOT NULL DEFAULT 0,
    police_ship_id INTEGER REFERENCES ships(ship_id) ON DELETE SET NULL,
    police_name VARCHAR(100),
    created_at TIMESTAMP NOT NULL DEFAULT now(),
    expires_at TIMESTAMP NOT NULL
);

-- Customs drop-off (identical to database/migrations/add_customs_dropoff.sql): seized contraband.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS seized_contraband INTEGER NOT NULL DEFAULT 0;

-- Rounds (identical to database/migrations/add_rounds.sql): game modes.
CREATE TABLE IF NOT EXISTS rounds (
    round_id SERIAL PRIMARY KEY,
    game_mode VARCHAR(40) NOT NULL DEFAULT 'standard',
    layout VARCHAR(40) NOT NULL DEFAULT 'random_web',
    modifiers JSONB NOT NULL DEFAULT '{}',
    settings JSONB NOT NULL DEFAULT '{}',
    state VARCHAR(12) NOT NULL DEFAULT 'running',
    started_at TIMESTAMP NOT NULL DEFAULT now(),
    ends_at TIMESTAMP,
    ended_at TIMESTAMP
);

-- Hall of Fame (identical to database/migrations/add_hall_of_fame.sql): game-mode winners.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_team VARCHAR(40);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_name VARCHAR(100);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_ends_at TIMESTAMP;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS winner JSONB;

CREATE TABLE IF NOT EXISTS hall_of_fame (
    id SERIAL PRIMARY KEY,
    round_id INTEGER NOT NULL,
    game_mode VARCHAR(40) NOT NULL,
    mode_label VARCHAR(100) NOT NULL,
    layout VARCHAR(40),
    modifiers TEXT,
    started_at TIMESTAMP,
    ended_at TIMESTAMP NOT NULL DEFAULT now(),
    reason VARCHAR(20) NOT NULL,
    winner_name VARCHAR(100),
    winner_score BIGINT NOT NULL DEFAULT 0,
    winner_members JSONB NOT NULL DEFAULT '[]',
    standings JSONB NOT NULL DEFAULT '[]'
);
CREATE INDEX IF NOT EXISTS idx_hall_of_fame_ended ON hall_of_fame (ended_at DESC);

-- Citadel Control (identical to database/migrations/add_citadel.sql): sector 1 control time.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_holder VARCHAR(40);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_holder_name VARCHAR(100);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_checked_at TIMESTAMP;

CREATE TABLE IF NOT EXISTS citadel_control (
    round_id INTEGER NOT NULL REFERENCES rounds(round_id) ON DELETE CASCADE,
    team_key VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    seconds BIGINT NOT NULL DEFAULT 0,
    announced INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (round_id, team_key)
);

-- Xenobe Swarm (identical to database/migrations/add_xenobe_swarm.sql): hives and raider waves.
ALTER TABLE planets ADD COLUMN IF NOT EXISTS is_hive BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_mind INTEGER;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_hives INTEGER NOT NULL DEFAULT 0;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_wave_at TIMESTAMP;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_players_had_planets BOOLEAN NOT NULL DEFAULT FALSE;

-- Cold War (identical to database/migrations/add_cold_war.sql): Stellar Gates.
ALTER TABLE planets ADD COLUMN IF NOT EXISTS wonder_tier INTEGER NOT NULL DEFAULT 0;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS wonder_ready_at TIMESTAMP;

-- Pirate Havens (identical to database/migrations/add_pirate_havens.sql): Infamy and score bounties.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS infamy BIGINT NOT NULL DEFAULT 0;
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS infamy BOOLEAN NOT NULL DEFAULT FALSE;

-- Asymmetric Factions (identical to database/migrations/add_asymmetric_factions.sql): the sides, Capitals and relays.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS empire_team INTEGER;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS rebel_team INTEGER;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS faction_side VARCHAR(10);
ALTER TABLE planets ADD COLUMN IF NOT EXISTS faction_role VARCHAR(10);

-- Xenobe Swarm: Last Stand (identical to database/migrations/add_last_stand.sql): the core, waves and raiders destroyed.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_core JSONB;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_waves INTEGER NOT NULL DEFAULT 0;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_killed INTEGER NOT NULL DEFAULT 0;

-- Cold War: Ascension (identical to database/migrations/add_ascension.sql): the news milestones each team has passed.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS ascension_announced JSONB;

-- Admin -> Performance (identical to database/migrations/add_request_metrics.sql): requests per hour and route.
CREATE TABLE IF NOT EXISTS request_metrics (
    bucket TIMESTAMP NOT NULL,          -- the hour (date_trunc)
    method VARCHAR(8) NOT NULL,
    route VARCHAR(200) NOT NULL,        -- the matched route pattern, e.g. /admin/players/:id/edit
    requests INTEGER NOT NULL DEFAULT 0,
    errors INTEGER NOT NULL DEFAULT 0,  -- HTTP 500 and up
    slow INTEGER NOT NULL DEFAULT 0,    -- slower than metrics.slow_ms
    total_ms DOUBLE PRECISION NOT NULL DEFAULT 0,
    max_ms DOUBLE PRECISION NOT NULL DEFAULT 0,
    max_memory BIGINT NOT NULL DEFAULT 0, -- peak memory of one request, bytes
    PRIMARY KEY (bucket, method, route)
);

-- Ship-type warp jump costs (identical to database/migrations/add_turn_credit.sql): the part of a turn paid for but
-- not yet used, in hundredths of a turn (0-99).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS turn_credit SMALLINT NOT NULL DEFAULT 0;

-- Player mail deletes (identical to database/migrations/add_message_deletes.sql): sender and recipient each hide a
-- message from their own list; the row goes once both have.
ALTER TABLE messages ADD COLUMN IF NOT EXISTS deleted_by_sender BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE messages ADD COLUMN IF NOT EXISTS deleted_by_recipient BOOLEAN NOT NULL DEFAULT FALSE;

-- Ship refit (identical to database/migrations/add_ship_refit.sql): when the ship last changed its ship type at a
-- starbase, for the wait between refits (starbase.refit_cooldown_hours).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS refit_at TIMESTAMP;

-- Scarcity modifier (identical to database/migrations/add_scarcity.sql): each port's trade limit for the round, in
-- units bought plus sold (NULL = no limit), and what it has traded so far.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS trade_quota BIGINT;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS trade_used BIGINT NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS idx_messages_from ON messages(from_id);

-- Explored sectors (identical to database/migrations/add_explored_sectors.sql, issue #92): what each ship saw in the
-- sectors it visited or scanned; the hazard summary reads it. Plus the captain's switch to hide that summary.
CREATE TABLE IF NOT EXISTS ship_explored_sectors (
  ship_id       INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  sector_id     INTEGER NOT NULL,
  first_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_seen_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  how           TEXT NOT NULL DEFAULT 'visit' CHECK (how IN ('visit', 'scan')),
  defended      BOOLEAN NOT NULL DEFAULT FALSE,
  mines         INTEGER NULL,
  fighters      INTEGER NULL,
  defences      JSONB NULL,
  links         INTEGER[] NULL,
  link_count    INTEGER NULL,
  PRIMARY KEY (ship_id, sector_id)
);

ALTER TABLE ships ADD COLUMN IF NOT EXISTS hide_hazard_summary BOOLEAN NOT NULL DEFAULT FALSE;

-- Blind Navigation and survey probes (identical to database/migrations/add_blind_navigation.sql, issue #79).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS dev_surveyprobe INTEGER NOT NULL DEFAULT 0;

-- Free rebuild for small ships (identical to database/migrations/add_free_rebuild.sql, issue #160).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_free_rebuild_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.last_free_rebuild_at IS 'When the ship was last rebuilt for free after being destroyed (the cooldown for the next one)';

-- Planet scans (identical to database/migrations/add_planet_scans.sql, issue #159).
CREATE TABLE IF NOT EXISTS planet_scans (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  planet_id  INTEGER NOT NULL REFERENCES planets(planet_id) ON DELETE CASCADE,
  found      JSONB NOT NULL DEFAULT '{}'::jsonb,
  chance     INTEGER NOT NULL,
  scanned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, planet_id)
);

CREATE INDEX IF NOT EXISTS idx_planet_scans_planet ON planet_scans(planet_id);

COMMENT ON TABLE planet_scans IS 'The last scan each ship made of another player''s planet: the values it found (null = missed), the chance used and when';

-- Neglected planets declare independence (identical to database/migrations/add_planet_independence.sql, issue #149).
-- Neglected planets declare independence (issue #149): a planet its owner has not tended for a while (14 days without a
-- base, 30 with one) may break away: from then on it rolls once a day. last_tended_at is set whenever the owner lands on
-- it, opens its page, moves cargo or credits, changes its production, builds on it, shares it or claims it.
-- neglect_warned remembers which warning the owner has had for the current neglect (0 none, 1 first, 2 last) so each is
-- sent once; neglect_rolled_at is when the planet last rolled its daily chance (NULL = not yet); both go back to their
-- start when the planet is tended. independent_since is set on a planet that broke away (it is also derelict until
-- someone claims it). unrest_enabled is the admin's per-planet switch: FALSE means the planet never grows restless.
-- Existing planets start the clock at the time of this update, so none breaks away right away.
ALTER TABLE planets ADD COLUMN IF NOT EXISTS last_tended_at TIMESTAMPTZ NOT NULL DEFAULT now();
ALTER TABLE planets ADD COLUMN IF NOT EXISTS neglect_warned SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS neglect_rolled_at TIMESTAMPTZ NULL;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS independent_since TIMESTAMPTZ NULL;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS unrest_enabled BOOLEAN NOT NULL DEFAULT TRUE;

COMMENT ON COLUMN planets.last_tended_at IS 'When the owner last tended the planet (landed, opened its page, moved cargo, changed production, built, shared or claimed it)';
COMMENT ON COLUMN planets.neglect_warned IS 'The warning sent to the owner for the current neglect: 0 none, 1 first, 2 last; reset when tended';
COMMENT ON COLUMN planets.neglect_rolled_at IS 'When the planet last rolled its daily chance of breaking away (NULL = not yet); reset when tended';
COMMENT ON COLUMN planets.independent_since IS 'When the planet broke away from a neglectful owner; NULL otherwise';
COMMENT ON COLUMN planets.unrest_enabled IS 'TRUE: the planet can grow restless and declare independence when neglected; FALSE: never (set in the admin planet editor)';

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('planet_independence', 60, 'Warn owners of neglected planets and let planets nobody tended break away')
ON CONFLICT (task_name) DO NOTHING;

-- Goal missions with claimable rewards (identical to database/migrations/add_missions.sql, issue #268).
CREATE TABLE IF NOT EXISTS player_counters (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  counter    TEXT NOT NULL,
  value      BIGINT NOT NULL DEFAULT 0,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, counter)
);

COMMENT ON TABLE player_counters IS 'Running totals of what a player has done this round, one row per player and counter key; NPC ships are never counted';

CREATE TABLE IF NOT EXISTS mission_claims (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  mission    TEXT NOT NULL,
  tier       SMALLINT NOT NULL CHECK (tier >= 1),
  reward     BIGINT NOT NULL CHECK (reward >= 0),
  claimed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, mission, tier)
);

COMMENT ON TABLE mission_claims IS 'The mission tiers a player has claimed this round, with the credits paid';

-- Admin-forced password reset (identical to database/migrations/add_forced_password_reset.sql, issue #269).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS must_change_password BOOLEAN NOT NULL DEFAULT FALSE;

COMMENT ON COLUMN ships.must_change_password IS 'TRUE: an admin made the player choose a new password; until then only the change-password page and logout work';
-- Contacts and a block list for player messages (identical to database/migrations/add_contacts_blocks.sql, issue #274).
-- A player's saved contacts: the captains offered in the "To" box when sending a message.
CREATE TABLE IF NOT EXISTS player_contacts (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  contact_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, contact_id),
  CHECK (ship_id <> contact_id)
);

CREATE INDEX IF NOT EXISTS idx_player_contacts_contact ON player_contacts (contact_id);

COMMENT ON TABLE player_contacts IS 'Captains a player saved as contacts (picked from when sending a message); one row per pair';

-- A player's block list: messages from a blocked captain are not delivered to the blocker (the sender is not told).
CREATE TABLE IF NOT EXISTS player_blocks (
  blocker_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  blocked_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (blocker_id, blocked_id),
  CHECK (blocker_id <> blocked_id)
);

CREATE INDEX IF NOT EXISTS idx_player_blocks_blocked ON player_blocks (blocked_id);

COMMENT ON TABLE player_blocks IS 'Captains a player blocked; their player-to-player messages are dropped (admin and system messages never are)';
-- Contact the admin (identical to database/migrations/add_contact_requests.sql, issue #266).
CREATE TABLE IF NOT EXISTS contact_requests (
  id            BIGSERIAL PRIMARY KEY,
  ship_id       INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  category      TEXT NOT NULL CHECK (category IN ('bug', 'report', 'question', 'other')),
  subject       VARCHAR(100) NOT NULL,
  message       TEXT NOT NULL,
  status        TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done')),
  admin_read_at TIMESTAMPTZ NULL,
  reply         TEXT NULL,
  replied_at    TIMESTAMPTZ NULL,
  closed_at     TIMESTAMPTZ NULL,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_contact_requests_ship ON contact_requests (ship_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_contact_requests_status ON contact_requests (status, created_at DESC);

COMMENT ON TABLE contact_requests IS 'Requests players send to the admin from the Contact the admin page; the admin answers them in Admin -> Contact';
COMMENT ON COLUMN contact_requests.admin_read_at IS 'When the admin first opened the request; NULL = unread';
COMMENT ON COLUMN contact_requests.reply IS 'The admin''s reply (every reply is also sent to the player as an in-game message); later replies are added below the earlier ones';

-- Admin -> Missions: what the admin changed on a goal mission (identical to database/migrations/add_mission_settings.sql, issue #292).
CREATE TABLE IF NOT EXISTS mission_settings (
  mission     TEXT PRIMARY KEY,
  enabled     BOOLEAN NOT NULL DEFAULT TRUE,
  name        VARCHAR(40) NULL,
  description VARCHAR(300) NULL,
  goal_1      BIGINT NOT NULL CHECK (goal_1 > 0),
  goal_2      BIGINT NOT NULL CHECK (goal_2 > goal_1),
  goal_3      BIGINT NOT NULL CHECK (goal_3 > goal_2),
  reward_1    BIGINT NOT NULL CHECK (reward_1 >= 0),
  reward_2    BIGINT NOT NULL CHECK (reward_2 >= 0),
  reward_3    BIGINT NOT NULL CHECK (reward_3 >= 0),
  updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

COMMENT ON TABLE mission_settings IS 'What the admin changed on a goal mission (Admin -> Missions); one row per mission line, none = the built-in defaults';
COMMENT ON COLUMN mission_settings.name IS 'NULL = the default name';
COMMENT ON COLUMN mission_settings.description IS 'NULL = the default text players see';

-- Damaged ship components (identical to database/migrations/add_component_damage.sql, issue #140).
CREATE TABLE IF NOT EXISTS ship_component_damage (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  component  TEXT NOT NULL CHECK (component IN ('hull', 'engines', 'power', 'computer', 'sensors', 'beams', 'torp_launchers', 'shields', 'armor', 'cloak')),
  levels     INTEGER NOT NULL CHECK (levels > 0),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, component)
);

COMMENT ON TABLE ship_component_damage IS 'Levels each damaged ship component has lost until repaired (starbase repair, or slowly on its captain''s own planet); no row = undamaged';
COMMENT ON COLUMN ship_component_damage.updated_at IS 'When the component was last damaged or repaired: the own-planet repair takes one level back per repairs.planet_component_hours after this';

-- Replayable fights (identical to database/migrations/add_combat_replay.sql, issue #142).
ALTER TABLE attack_logs ADD COLUMN IF NOT EXISTS seed   BIGINT NULL;
ALTER TABLE attack_logs ADD COLUMN IF NOT EXISTS replay JSONB  NULL;

COMMENT ON COLUMN attack_logs.seed   IS 'Seed of the fight''s random numbers (chance in combat); NULL for a fixed fight';
COMMENT ON COLUMN attack_logs.replay IS 'The two ships (working levels) and the chance settings the fight used, for a replay; NULL for a fixed fight';

-- The galaxy lottery (identical to database/migrations/add_lottery.sql, issue #137).
CREATE TABLE IF NOT EXISTS lottery_draws (
    draw_id        SERIAL PRIMARY KEY,
    kind           TEXT NOT NULL CHECK (kind IN ('weekly', 'mega')),
    period         TEXT NOT NULL,
    status         TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'drawn')),
    pot            BIGINT NOT NULL DEFAULT 0 CHECK (pot >= 0),
    tickets_sold   INTEGER NOT NULL DEFAULT 0 CHECK (tickets_sold >= 0),
    draws_at       TIMESTAMPTZ NOT NULL,
    drawn_at       TIMESTAMPTZ NULL,
    rolled_over    BOOLEAN NOT NULL DEFAULT FALSE,
    winner_ship_id INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL,
    winner_name    VARCHAR(100) NULL,
    prize          BIGINT NOT NULL DEFAULT 0 CHECK (prize >= 0),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (kind, period)
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_lottery_one_open ON lottery_draws(kind) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS idx_lottery_drawn ON lottery_draws(drawn_at DESC) WHERE status = 'drawn';

CREATE TABLE IF NOT EXISTS lottery_tickets (
    draw_id INTEGER NOT NULL REFERENCES lottery_draws(draw_id) ON DELETE CASCADE,
    ship_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
    tickets INTEGER NOT NULL CHECK (tickets > 0),
    spent   BIGINT NOT NULL DEFAULT 0 CHECK (spent >= 0),
    PRIMARY KEY (draw_id, ship_id)
);

COMMENT ON TABLE lottery_draws IS 'The galaxy lottery: one open draw per kind (weekly, mega) holding the pot, and the settled ones as history';
COMMENT ON COLUMN lottery_draws.period IS 'weekly: the draw date (YYYY-MM-DD); mega: the month (YYYY-MM); unique per kind so a draw is settled once';
COMMENT ON COLUMN lottery_draws.rolled_over IS 'TRUE: nobody won (no tickets sold, or the no-winner roll hit) and the pot went to the next draw of this kind';
COMMENT ON COLUMN lottery_draws.winner_name IS 'The winner''s captain name when the draw was settled (kept if the ship is later deleted)';
COMMENT ON TABLE lottery_tickets IS 'How many tickets each ship holds in a draw, and the credits it paid for them';

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('lottery_draw', 10, 'Settle the weekly and monthly lottery draws when they are due')
ON CONFLICT (task_name) DO NOTHING;

-- Planet markets (identical to database/migrations/add_planet_markets.sql, issue #158).
CREATE TABLE IF NOT EXISTS planet_markets (
    planet_id     INTEGER PRIMARY KEY REFERENCES planets(planet_id) ON DELETE CASCADE,
    owner_id      INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
    is_open       BOOLEAN NOT NULL DEFAULT FALSE,
    team_only     BOOLEAN NOT NULL DEFAULT FALSE,
    refuse_bounty BOOLEAN NOT NULL DEFAULT FALSE,
    updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS planet_market_goods (
    planet_id INTEGER NOT NULL REFERENCES planet_markets(planet_id) ON DELETE CASCADE,
    commodity TEXT NOT NULL CHECK (commodity IN ('ore', 'organics', 'goods', 'energy')),
    price     BIGINT NOT NULL DEFAULT 0 CHECK (price >= 0),
    reserve   BIGINT NOT NULL DEFAULT 0 CHECK (reserve >= 0),
    PRIMARY KEY (planet_id, commodity)
);

CREATE INDEX IF NOT EXISTS idx_planet_markets_owner ON planet_markets(owner_id);

COMMENT ON TABLE planet_markets IS 'Planets opened as markets: ships in the sector can buy the planet''s goods; one row per planet that was ever set up';
COMMENT ON COLUMN planet_markets.owner_id IS 'The owner who made these settings; the market is open only while this is still the planet''s owner';
COMMENT ON COLUMN planet_markets.team_only IS 'TRUE: only members of the owner''s team may buy; FALSE: everyone';
COMMENT ON COLUMN planet_markets.refuse_bounty IS 'TRUE: ships with an open bounty on them are refused';
COMMENT ON TABLE planet_market_goods IS 'The price and the reserve of each good a planet market may sell';
COMMENT ON COLUMN planet_market_goods.price IS 'Credits per unit; 0 = this good is not for sale';
COMMENT ON COLUMN planet_market_goods.reserve IS 'Units the owner keeps back: the market sells only what the planet holds above this';

-- Self-destruct (identical to database/migrations/add_self_destruct.sql, issue #273).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_self_destruct_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.last_self_destruct_at IS 'When the captain last scuttled this ship to start over (the cooldown for the next self-destruct)';

-- Alert emails (identical to database/migrations/add_alert_email.sql, issue #317).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS alert_email BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS alert_emailed_at TIMESTAMPTZ NULL;
ALTER TABLE messages ADD COLUMN IF NOT EXISTS alert_email_due BOOLEAN NOT NULL DEFAULT FALSE;

CREATE INDEX IF NOT EXISTS idx_messages_alert_email_due ON messages (to_id) WHERE alert_email_due;

COMMENT ON COLUMN ships.alert_email IS 'The captain asked for player alerts by email while they are away';
COMMENT ON COLUMN ships.alert_emailed_at IS 'When the last alert email was sent to this captain (NULL = never)';
COMMENT ON COLUMN messages.alert_email_due IS 'A player alert that came in while its owner was away and is still to be emailed';
-- Damage ranking (identical to database/migrations/add_damage_ranking.sql, issue #319).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_ships_destroyed    BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_fighters_destroyed BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_planet_damage      BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_planets_taken      BIGINT NOT NULL DEFAULT 0;

COMMENT ON COLUMN ships.round_ships_destroyed IS 'Ships this ship destroyed this round (damage ranking); a new universe clears it';
COMMENT ON COLUMN ships.round_fighters_destroyed IS 'Enemy fighters this ship destroyed in ship fights this round (damage ranking)';
COMMENT ON COLUMN ships.round_planet_damage IS 'Planet fighters this ship destroyed this round, in attacks and bombing runs (damage ranking)';
COMMENT ON COLUMN ships.round_planets_taken IS 'Planets this ship captured this round (damage ranking)';

-- Docked at the starbase (identical to database/migrations/add_ship_docked.sql, issue #297).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_sector INTEGER NULL;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.docked_sector IS 'The sector whose starbase this ship is docked at (NULL = not docked); the Federation tow waits for it';
COMMENT ON COLUMN ships.docked_at IS 'When this ship docked; the tow stops waiting once starbase.tow_wait_minutes have passed';

-- Start over after a lost ship (identical to database/migrations/add_ship_replaced_by.sql, issue #328).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS replaced_by INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_ships_replaced_by ON ships (replaced_by) WHERE replaced_by IS NOT NULL;

COMMENT ON COLUMN ships.replaced_by IS 'The ship that replaced this one when its captain started over after a lost ship (NULL = not replaced)';

-- Achievement badges (identical to database/migrations/add_player_badges.sql, issue #267).
CREATE TABLE IF NOT EXISTS player_badges (
  ship_id   INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  badge     TEXT NOT NULL,
  tier      SMALLINT NOT NULL DEFAULT 1 CHECK (tier >= 1),
  earned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, badge, tier)
);

COMMENT ON TABLE player_badges IS 'Achievement badges a player has earned, one row per badge and tier; NPC ships never get one';
