-- Game modes: the Blitz countdown and the winner on each round, and the Hall of Fame (kept by every reset, wipe_all too).
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_team VARCHAR(40);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_name VARCHAR(100);
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS countdown_ends_at TIMESTAMP;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS winner JSONB;

CREATE TABLE IF NOT EXISTS hall_of_fame (
    id SERIAL PRIMARY KEY,
    round_id INTEGER NOT NULL,
    game_mode VARCHAR(40) NOT NULL,
    mode_label VARCHAR(100) NOT NULL,
    layout VARCHAR(40),
    modifiers TEXT,
    started_at TIMESTAMP,
    ended_at TIMESTAMP NOT NULL DEFAULT now(),
    reason VARCHAR(20) NOT NULL,
    winner_name VARCHAR(100),
    winner_score BIGINT NOT NULL DEFAULT 0,
    winner_members JSONB NOT NULL DEFAULT '[]',
    standings JSONB NOT NULL DEFAULT '[]'
);
CREATE INDEX IF NOT EXISTS idx_hall_of_fame_ended ON hall_of_fame (ended_at DESC);
