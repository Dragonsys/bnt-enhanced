-- Xenobe Swarm: hive planets, and the round's hive mind (their owner), raider waves and whether players have held planets.
ALTER TABLE planets ADD COLUMN IF NOT EXISTS is_hive BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_mind INTEGER;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_hives INTEGER NOT NULL DEFAULT 0;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_wave_at TIMESTAMP;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_players_had_planets BOOLEAN NOT NULL DEFAULT FALSE;
