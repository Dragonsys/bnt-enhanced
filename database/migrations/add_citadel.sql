-- Citadel Control: who holds sector 1 now, and how long each team has held it this round.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_holder VARCHAR(40);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_holder_name VARCHAR(100);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS citadel_checked_at TIMESTAMP;

CREATE TABLE IF NOT EXISTS citadel_control (
    round_id INTEGER NOT NULL REFERENCES rounds(round_id) ON DELETE CASCADE,
    team_key VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    seconds BIGINT NOT NULL DEFAULT 0,
    announced INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (round_id, team_key)
);
