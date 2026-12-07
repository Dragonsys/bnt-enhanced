-- Game modes: one row per round, started when a universe is created or reset. Kept by every reset (round history).
CREATE TABLE IF NOT EXISTS rounds (
    round_id SERIAL PRIMARY KEY,
    game_mode VARCHAR(40) NOT NULL DEFAULT 'standard',
    layout VARCHAR(40) NOT NULL DEFAULT 'random_web',
    modifiers JSONB NOT NULL DEFAULT '{}',
    settings JSONB NOT NULL DEFAULT '{}',
    state VARCHAR(12) NOT NULL DEFAULT 'running',
    started_at TIMESTAMP NOT NULL DEFAULT now(),
    ends_at TIMESTAMP,
    ended_at TIMESTAMP
);
