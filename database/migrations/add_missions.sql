-- Goal missions with claimable rewards (issue #268).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_missions.sql
-- Safe to re-run. Nothing is counted for actions made before it is applied.

-- One generic counter per player and key (trades, sectors_explored, bases_built, ...). The missions read it today; the
-- starter checklist (#262) and achievement badges (#267) can share it. Cleared by every universe reset (a new round).
CREATE TABLE IF NOT EXISTS player_counters (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  counter    TEXT NOT NULL,
  value      BIGINT NOT NULL DEFAULT 0,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, counter)
);

COMMENT ON TABLE player_counters IS 'Running totals of what a player has done this round, one row per player and counter key; NPC ships are never counted';

-- A claimed mission tier. The primary key is the guard against claiming a reward twice.
CREATE TABLE IF NOT EXISTS mission_claims (
  ship_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  mission    TEXT NOT NULL,
  tier       SMALLINT NOT NULL CHECK (tier >= 1),
  reward     BIGINT NOT NULL CHECK (reward >= 0),
  claimed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, mission, tier)
);

COMMENT ON TABLE mission_claims IS 'The mission tiers a player has claimed this round, with the credits paid';
