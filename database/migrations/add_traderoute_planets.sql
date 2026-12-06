-- Trade routes with planet ends: a route can link a trading port and one of the ship's own planets.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_traderoute_planets.sql
-- Safe to re-run.
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS source_planet_id INTEGER REFERENCES planets(planet_id) ON DELETE CASCADE;
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS dest_planet_id INTEGER REFERENCES planets(planet_id) ON DELETE CASCADE;
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS supply_planet BOOLEAN NOT NULL DEFAULT FALSE;
