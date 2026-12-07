-- Map layouts: each sector records which ring of a Concentric Rings universe it is in (0 = sector 1, 1 = inner ring,
-- 2 = mid ring, 3 = outer rim); NULL in the standard Random Web layout. Port restocking reads it (rich core, poor rim).
-- Also allows the 'super' port type: the Super-Port at sector 1 of a Concentric Rings universe.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_ring_tier.sql
-- Safe to re-run.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS ring_tier SMALLINT;
ALTER TABLE universe DROP CONSTRAINT IF EXISTS chk_port_type;
ALTER TABLE universe ADD CONSTRAINT chk_port_type CHECK (port_type IN ('none', 'ore', 'organics', 'goods', 'energy', 'special', 'super'));
