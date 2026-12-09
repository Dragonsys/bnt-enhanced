-- Ship refit (GitHub issue #75): when the ship last changed its ship type at a starbase, for the wait between refits
-- (starbase.refit_cooldown_hours).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS refit_at TIMESTAMP;
