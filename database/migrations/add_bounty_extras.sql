-- Bounty extras: anonymous player bounties and bounty expiry (with a partial refund to the placer).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_bounty_extras.sql
-- Safe to re-run. Existing bounties keep no expiry.
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS anonymous BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS expires_at TIMESTAMPTZ NULL;
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS expired_at TIMESTAMPTZ NULL;
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS refunded BIGINT NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS idx_bounties_expiry ON bounties (expires_at) WHERE claimed_by IS NULL AND expired_at IS NULL;
