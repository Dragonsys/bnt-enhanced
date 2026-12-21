-- Admin-forced password reset (issue #269).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_forced_password_reset.sql
-- Safe to re-run. Until it is applied nothing breaks: the player editor shows that the update is needed and no one is
-- asked to change a password.

-- TRUE: the player must choose a new password at the next page they open. Set by an admin in the player editor (which also
-- revokes the player's API tokens); cleared when the player changes the password or finishes a reset by email.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS must_change_password BOOLEAN NOT NULL DEFAULT FALSE;

COMMENT ON COLUMN ships.must_change_password IS 'TRUE: an admin made the player choose a new password; until then only the change-password page and logout work';
