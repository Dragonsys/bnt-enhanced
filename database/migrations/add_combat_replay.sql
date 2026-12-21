-- Replayable fights (issue #142): a ship fight that used chance in combat stores the seed of its random numbers and what a
-- replay needs (the two ships as they fought and the settings used), so Admin -> Replays can play it again roll for roll.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_combat_replay.sql
-- Safe to re-run. Until it is applied fights are logged as before, without a seed or a replay.
ALTER TABLE attack_logs ADD COLUMN IF NOT EXISTS seed   BIGINT NULL;
ALTER TABLE attack_logs ADD COLUMN IF NOT EXISTS replay JSONB  NULL;

COMMENT ON COLUMN attack_logs.seed   IS 'Seed of the fight''s random numbers (chance in combat); NULL for a fixed fight';
COMMENT ON COLUMN attack_logs.replay IS 'The two ships (working levels) and the chance settings the fight used, for a replay; NULL for a fixed fight';
