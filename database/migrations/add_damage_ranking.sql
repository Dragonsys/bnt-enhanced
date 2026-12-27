-- Issue #319: the damage ranking. Every ship counts, for the round, the ships it destroyed, the enemy fighters it destroyed in
-- ship fights, the planet fighters it destroyed (attacks and bombing runs) and the planets it captured. The damage score is a
-- weighted sum of the four (the weights are rankings.damage.* on Admin -> Settings -> Rankings). A new universe clears the
-- totals; self-destruct and the Ironman restart leave them alone.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_damage_ranking.sql
-- Safe to re-run. Until it is applied nothing is counted, the Damage tab is hidden and the game plays on as before.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_ships_destroyed    BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_fighters_destroyed BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_planet_damage      BIGINT NOT NULL DEFAULT 0;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS round_planets_taken      BIGINT NOT NULL DEFAULT 0;

COMMENT ON COLUMN ships.round_ships_destroyed IS 'Ships this ship destroyed this round (damage ranking); a new universe clears it';
COMMENT ON COLUMN ships.round_fighters_destroyed IS 'Enemy fighters this ship destroyed in ship fights this round (damage ranking)';
COMMENT ON COLUMN ships.round_planet_damage IS 'Planet fighters this ship destroyed this round, in attacks and bombing runs (damage ranking)';
COMMENT ON COLUMN ships.round_planets_taken IS 'Planets this ship captured this round (damage ranking)';
