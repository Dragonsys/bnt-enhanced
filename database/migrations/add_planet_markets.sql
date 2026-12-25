-- Planet markets (issue #158): a player can open a planet as a market, and ships in the same sector can then buy its ore,
-- organics, goods and energy for credits that go into the planet. planet_markets holds one row per planet that has been
-- set up: whether it is open, who may buy (everyone or only the owner's team) and whether players with a bounty on them are
-- refused. owner_id is the owner the settings were made by; the market counts as open only while it is still the planet's
-- owner, so a planet that changes hands never sells on the old owner's terms. planet_market_goods holds the price per unit
-- (0 = not for sale) and the reserve (units the owner keeps back, never sold) for each good.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_planet_markets.sql
-- Safe to re-run. Until it is applied planets cannot be opened as markets and nothing can be bought.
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
