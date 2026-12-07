-- Sudden Death / Ironman, part 2: when a player is knocked out their deployed sector fighters and mines go rogue
-- (rogue_since) and attack everyone, their old team and their own restarted ship included. The rows stay tied to the
-- old ship for the record; they are cleared after the round's rogue_defence_hours (0 = they stay until destroyed).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_rogue_defences.sql
-- Safe to re-run.
ALTER TABLE sector_defence ADD COLUMN IF NOT EXISTS rogue_since TIMESTAMP;
