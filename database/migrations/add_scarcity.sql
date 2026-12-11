-- Scarcity modifier (GitHub issue #76): each port's trade limit for the round, in units bought plus sold
-- (NULL = no limit), and what it has traded so far. Drawn at universe creation when Scarcity is on.
ALTER TABLE universe ADD COLUMN IF NOT EXISTS trade_quota BIGINT;
ALTER TABLE universe ADD COLUMN IF NOT EXISTS trade_used BIGINT NOT NULL DEFAULT 0;
