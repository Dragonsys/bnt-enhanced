-- Milestone news.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_milestones.sql
-- Safe to re-run. Lifetime trade volume starts at 0 for existing ships; the first milestone scan records what is
-- already reached without announcing it.
-- Player, trade and team milestones (MilestoneService). Each level is recorded once per player or team.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS trade_volume BIGINT NOT NULL DEFAULT 0;   -- lifetime credits bought and sold at ports

CREATE TABLE IF NOT EXISTS milestones (
  id           BIGSERIAL PRIMARY KEY,
  subject_type TEXT NOT NULL CHECK (subject_type IN ('ship', 'team')),
  subject_id   INTEGER NOT NULL,
  kind         TEXT NOT NULL,
  level        BIGINT NOT NULL,
  value        BIGINT NOT NULL,
  announced    BOOLEAN NOT NULL DEFAULT FALSE,
  achieved_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (subject_type, subject_id, kind, level)
);

CREATE INDEX IF NOT EXISTS idx_milestones_recent ON milestones (achieved_at DESC);

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('milestone_news', 30, 'Record player, trade and team milestones and report new ones in the news')
ON CONFLICT (task_name) DO NOTHING;
