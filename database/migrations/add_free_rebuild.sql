-- Issue #160: free rebuild for small ships. A ship destroyed without an escape pod, whose average component level is
-- small enough (rebuild.max_average_level), starts over as the same ship at its next sign-in, at most once per
-- rebuild.cooldown_days. This records when each ship last had one. NULL = never.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS last_free_rebuild_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ships.last_free_rebuild_at IS 'When the ship was last rebuilt for free after being destroyed (the cooldown for the next one)';
