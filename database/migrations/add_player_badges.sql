-- Achievement badges on the player profile (issue #267).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_player_badges.sql
-- Safe to re-run. Badges already earned are picked up by the scheduler's next milestone run (the milestone_news task).

-- One row per badge a ship has earned. A tiered badge (trader, commander, colonist, warrior, veteran) gets a row for every
-- tier reached, a one-time badge a single row with tier 1. Badges are for show only: nothing here pays credits or skills.
-- Not cleared by a universe reset (a captain keeps what they earned), and a ship that is destroyed and replaced by a new
-- captain (issue #328) keeps its own rows while the new ship starts with none. NPC ships never get a row.
CREATE TABLE IF NOT EXISTS player_badges (
  ship_id   INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  badge     TEXT NOT NULL,
  tier      SMALLINT NOT NULL DEFAULT 1 CHECK (tier >= 1),
  earned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (ship_id, badge, tier)
);

COMMENT ON TABLE player_badges IS 'Achievement badges a player has earned, one row per badge and tier; NPC ships never get one';
