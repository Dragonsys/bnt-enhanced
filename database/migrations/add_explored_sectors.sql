-- Issue #92: each ship remembers the sectors it has been to or scanned, and what it saw there (mines, fighters and
-- who laid them, the exits it saw), so a hazard summary can warn about a sector before a warp, with its age.
-- This is the per-player explored-sector record that later features (fog of war, exploration skills) build on.
CREATE TABLE IF NOT EXISTS ship_explored_sectors (
  ship_id       INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  sector_id     INTEGER NOT NULL,
  first_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_seen_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  how           TEXT NOT NULL DEFAULT 'visit' CHECK (how IN ('visit', 'scan')),
  defended      BOOLEAN NOT NULL DEFAULT FALSE,
  mines         INTEGER NULL,
  fighters      INTEGER NULL,
  defences      JSONB NULL,
  links         INTEGER[] NULL,
  link_count    INTEGER NULL,
  PRIMARY KEY (ship_id, sector_id)
);

COMMENT ON TABLE ship_explored_sectors IS 'One row per ship and sector it has visited or scanned, with the snapshot it saw at last_seen_at';
COMMENT ON COLUMN ship_explored_sectors.how IS 'visit: the ship was in the sector; scan: seen from a distance only (long-range scan)';
COMMENT ON COLUMN ship_explored_sectors.defended IS 'Whether sector defences were there when last seen';
COMMENT ON COLUMN ship_explored_sectors.mines IS 'Mines seen (null: not known, a distant scan does not tell)';
COMMENT ON COLUMN ship_explored_sectors.fighters IS 'Sector fighters seen (null: not known)';
COMMENT ON COLUMN ship_explored_sectors.defences IS 'Who the defences belonged to: [{owner, name, team, rogue, mines, fighters}], null when not known';
COMMENT ON COLUMN ship_explored_sectors.links IS 'The sectors this one links to, as seen (null: not known)';
COMMENT ON COLUMN ship_explored_sectors.link_count IS 'How many links leave this sector, as seen (a long-range scan shows only the count)';

-- The captain can switch the hazard summary off.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS hide_hazard_summary BOOLEAN NOT NULL DEFAULT FALSE;
COMMENT ON COLUMN ships.hide_hazard_summary IS 'The captain asked not to see the hazard summary before a jump';
