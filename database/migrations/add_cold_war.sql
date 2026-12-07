-- Cold War: each planet's Stellar Gate (the tier finished, and when the tier being built is done).
ALTER TABLE planets ADD COLUMN IF NOT EXISTS wonder_tier INTEGER NOT NULL DEFAULT 0;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS wonder_ready_at TIMESTAMP;
