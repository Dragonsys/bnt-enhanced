-- Random and server-wide events.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_game_events.sql
-- Safe to re-run.
-- Random and server-wide events (EventService). Local events are logged with closed = TRUE; a server-wide event
-- is closed (and its end announced) by the random_events task once ends_at has passed.
CREATE TABLE IF NOT EXISTS game_events (
  id          BIGSERIAL PRIMARY KEY,
  kind        TEXT NOT NULL,
  scope       TEXT NOT NULL CHECK (scope IN ('local', 'global')),
  headline    TEXT NOT NULL,
  description TEXT NOT NULL,
  sector_id   INTEGER NULL,
  planet_id   INTEGER NULL,
  ship_id     INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL,
  effects     JSONB NOT NULL DEFAULT '{}',
  starts_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  ends_at     TIMESTAMPTZ NULL,
  closed      BOOLEAN NOT NULL DEFAULT FALSE,
  created_by  TEXT NOT NULL DEFAULT 'scheduler' CHECK (created_by IN ('scheduler', 'admin')),
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_game_events_global ON game_events (ends_at) WHERE scope = 'global';
CREATE INDEX IF NOT EXISTS idx_game_events_recent ON game_events (created_at DESC);

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('random_events', 60, 'Roll random local events and start or end server-wide events')
ON CONFLICT (task_name) DO NOTHING;
