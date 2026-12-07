-- Sudden Death / Ironman, part 3: salvage. A share of every ship destroyed under Ironman drops in the sector where it
-- died; the ship that destroyed it has the first claim until claim_until, then anyone there may scoop it until expires_at.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_salvage.sql
-- Safe to re-run.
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
