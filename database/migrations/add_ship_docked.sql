-- Issue #297: the Federation tow waits for a ship that is docked at the starbase. A ship that docks at a starbase is marked
-- with the sector and the time, so the tow in sector 1 leaves it alone until it undocks, moves on, or has been docked longer
-- than the starbase.tow_wait_minutes setting. Moving, landing on a planet and leaving the port clear the mark.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_ship_docked.sql
-- Safe to re-run. Until it is applied the tow does not wait for anyone and the game plays on as before.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_sector INTEGER NULL;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS docked_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.docked_sector IS 'The sector whose starbase this ship is docked at (NULL = not docked); the Federation tow waits for it';
COMMENT ON COLUMN ships.docked_at IS 'When this ship docked; the tow stops waiting once starbase.tow_wait_minutes have passed';
