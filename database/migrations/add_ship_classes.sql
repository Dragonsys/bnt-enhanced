-- Issue #84: two new ship classes, Phantom (stealth) and Seeker (detection).
-- Replaces the ship_type CHECK constraint (whatever its name) with one that allows all six classes. Safe to run again.
DO $$
DECLARE c RECORD;
BEGIN
    FOR c IN
        SELECT con.conname FROM pg_constraint con
        JOIN pg_class rel ON rel.oid = con.conrelid
        WHERE rel.relname = 'ships' AND con.contype = 'c' AND pg_get_constraintdef(con.oid) LIKE '%ship_type%'
    LOOP
        EXECUTE format('ALTER TABLE ships DROP CONSTRAINT %I', c.conname);
    END LOOP;
END $$;

ALTER TABLE ships ADD CONSTRAINT ships_ship_type_check
    CHECK (ship_type IN ('scout', 'merchant', 'warship', 'balanced', 'phantom', 'seeker'));

COMMENT ON COLUMN ships.ship_type IS 'Ship class: scout (fast/cheap turns), merchant (cargo), warship (combat), balanced (average), phantom (stealth), seeker (detection)';
