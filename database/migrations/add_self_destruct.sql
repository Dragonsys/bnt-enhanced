-- Issue #273: self-destruct. A captain can scuttle their ship and start over with a new one; this records when each
-- ship last did it, for the cooldown before the same account can do it again (self_destruct.cooldown_days). NULL = never.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_self_destruct.sql
-- Safe to re-run. Until it is applied the self-destruct page says the update is needed and nothing can be scuttled.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_self_destruct_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.last_self_destruct_at IS 'When the captain last scuttled this ship to start over (the cooldown for the next self-destruct)';
