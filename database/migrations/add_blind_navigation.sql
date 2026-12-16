-- Issue #79: Blind Navigation and survey probes. The round rule itself is a universe modifier (stored with the other
-- modifiers in npc_settings), so the only thing to store is how many survey probes each ship carries.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS dev_surveyprobe INTEGER NOT NULL DEFAULT 0;

COMMENT ON COLUMN ships.dev_surveyprobe IS 'Survey probes carried: one use charts every sector within a few jumps of a sector the ship knows';
