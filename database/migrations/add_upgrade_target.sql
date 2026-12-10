-- Issue #94: one saved upgrade target per ship (the component level the captain is saving for).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS upgrade_target_component TEXT NULL;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS upgrade_target_level INTEGER NULL;

COMMENT ON COLUMN ships.upgrade_target_component IS 'The component the captain is saving for (hull, engines, ...), or null';
COMMENT ON COLUMN ships.upgrade_target_level IS 'The level of that component they are saving for';
