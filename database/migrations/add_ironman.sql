-- Sudden Death / Ironman (a universe modifier): when a player's ship is destroyed they are eliminated
-- (eliminated_at); under the cooldown rule they may start over at respawn_at, under permadeath respawn_at stays NULL.
-- Planets of a destroyed ship turn derelict: no owner, no production, defences left in place.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_ironman.sql
-- Safe to re-run.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS eliminated_at TIMESTAMP;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS respawn_at TIMESTAMP;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS derelict BOOLEAN NOT NULL DEFAULT FALSE;
