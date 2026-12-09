-- No planet may exist in sector 1 (GitHub issue #71). Planets already there (left by universe creation, the admin
-- sector editor or a genesis torpedo in a Citadel Control round) move to a random sector outside sector 1, Federation
-- space and starbases, and any ship landed on one moves with it. Then a constraint stops new ones.

-- A universe of sector 1 alone has nowhere to move them to.
DELETE FROM planets WHERE sector_id = 1 AND NOT EXISTS (SELECT 1 FROM universe WHERE sector_id <> 1);

WITH moved AS (
    UPDATE planets p SET sector_id = COALESCE(
        (SELECT u.sector_id FROM universe u LEFT JOIN zones z ON z.zone_id = u.zone_id
          WHERE u.sector_id <> 1 AND NOT u.is_starbase AND NOT COALESCE(z.is_federation, FALSE)
            AND p.planet_id > 0   -- refers to the row, so each planet draws its own sector
          ORDER BY random() LIMIT 1),
        (SELECT MIN(sector_id) FROM universe WHERE sector_id <> 1))
    WHERE p.sector_id = 1
    RETURNING p.planet_id, p.sector_id
)
UPDATE ships s SET sector = m.sector_id FROM moved m WHERE s.on_planet = TRUE AND s.planet_id = m.planet_id;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'chk_planet_not_sector_1') THEN
        ALTER TABLE planets ADD CONSTRAINT chk_planet_not_sector_1 CHECK (sector_id <> 1);
    END IF;
END $$;
