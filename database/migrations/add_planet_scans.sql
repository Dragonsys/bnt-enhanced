-- Planet scans (issue #159): what a ship learned from scanning another player's planet. Every value (colonists,
-- credits, fighters, torps, ore, organics, goods, energy, production) is rolled on its own; a value the scan missed is
-- stored as null and stays unknown ("???"). One row per scanner and planet; a rescan replaces it.
CREATE TABLE IF NOT EXISTS planet_scans (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  planet_id  INTEGER NOT NULL REFERENCES planets(planet_id) ON DELETE CASCADE,
  found      JSONB NOT NULL DEFAULT '{}'::jsonb,
  chance     INTEGER NOT NULL,
  scanned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, planet_id)
);

CREATE INDEX IF NOT EXISTS idx_planet_scans_planet ON planet_scans(planet_id);

COMMENT ON TABLE planet_scans IS 'The last scan each ship made of another player''s planet: the values it found (null = missed), the chance used and when';
