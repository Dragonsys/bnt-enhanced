-- Realspace navigation: every sector gets a position in space (light-years, sector 1 at the centre), so a ship can
-- fly straight to any sector for a turn cost set by the distance and its engines (RealspaceService).
-- Existing galaxies get their positions filled in by the game the first time they are needed.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_realspace.sql
-- Safe to re-run.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS x DOUBLE PRECISION;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS y DOUBLE PRECISION;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS z DOUBLE PRECISION;
