-- Smuggling customs: a player whose contraband is found is held until they submit, bribe or flee.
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
