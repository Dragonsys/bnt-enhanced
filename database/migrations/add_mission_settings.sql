-- Admin -> Missions (issue #292): per-mission on/off, goals, rewards and text.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_mission_settings.sql
-- Safe to re-run. A mission without a row plays on its built-in defaults, so a game that never opens the page is unchanged.
CREATE TABLE IF NOT EXISTS mission_settings (
  mission     TEXT PRIMARY KEY,
  enabled     BOOLEAN NOT NULL DEFAULT TRUE,
  name        VARCHAR(40) NULL,
  description VARCHAR(300) NULL,
  goal_1      BIGINT NOT NULL CHECK (goal_1 > 0),
  goal_2      BIGINT NOT NULL CHECK (goal_2 > goal_1),
  goal_3      BIGINT NOT NULL CHECK (goal_3 > goal_2),
  reward_1    BIGINT NOT NULL CHECK (reward_1 >= 0),
  reward_2    BIGINT NOT NULL CHECK (reward_2 >= 0),
  reward_3    BIGINT NOT NULL CHECK (reward_3 >= 0),
  updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

COMMENT ON TABLE mission_settings IS 'What the admin changed on a goal mission (Admin -> Missions); one row per mission line, none = the built-in defaults';
COMMENT ON COLUMN mission_settings.name IS 'NULL = the default name';
COMMENT ON COLUMN mission_settings.description IS 'NULL = the default text players see';
