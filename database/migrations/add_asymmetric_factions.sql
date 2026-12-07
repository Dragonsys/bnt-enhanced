-- Asymmetric Factions: the two sides' teams for the round, and each side's Capital and relay planets.
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS empire_team INTEGER;
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS rebel_team INTEGER;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS faction_side VARCHAR(10);
ALTER TABLE planets ADD COLUMN IF NOT EXISTS faction_role VARCHAR(10);
