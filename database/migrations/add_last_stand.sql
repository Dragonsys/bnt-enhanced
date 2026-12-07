-- Xenobe Swarm: Last Stand: the core the raiders march on, the waves launched and the raiders destroyed.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_core JSONB;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_waves INTEGER NOT NULL DEFAULT 0;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS swarm_killed INTEGER NOT NULL DEFAULT 0;
