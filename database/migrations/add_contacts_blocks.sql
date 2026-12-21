-- Contacts and a block list for player messages (issue #274).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_contacts_blocks.sql
-- Safe to re-run.

-- A player's saved contacts: the captains offered in the "To" box when sending a message.
CREATE TABLE IF NOT EXISTS player_contacts (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  contact_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, contact_id),
  CHECK (ship_id <> contact_id)
);

CREATE INDEX IF NOT EXISTS idx_player_contacts_contact ON player_contacts (contact_id);

COMMENT ON TABLE player_contacts IS 'Captains a player saved as contacts (picked from when sending a message); one row per pair';

-- A player's block list: messages from a blocked captain are not delivered to the blocker (the sender is not told).
CREATE TABLE IF NOT EXISTS player_blocks (
  blocker_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  blocked_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (blocker_id, blocked_id),
  CHECK (blocker_id <> blocked_id)
);

CREATE INDEX IF NOT EXISTS idx_player_blocks_blocked ON player_blocks (blocked_id);

COMMENT ON TABLE player_blocks IS 'Captains a player blocked; their player-to-player messages are dropped (admin and system messages never are)';
