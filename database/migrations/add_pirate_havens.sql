-- Pirate Havens: each captain's Infamy, and the automatic bounty that grows with their score.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS infamy BIGINT NOT NULL DEFAULT 0;
ALTER TABLE bounties ADD COLUMN IF NOT EXISTS infamy BOOLEAN NOT NULL DEFAULT FALSE;
