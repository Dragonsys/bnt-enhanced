-- Smuggling customs drop-off: contraband a ship took from a kill or a wreck is held as seized evidence.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS seized_contraband INTEGER NOT NULL DEFAULT 0;
