-- Issue #328: a captain whose ship was destroyed for good starts over on a brand-new ship row. This links the retired row
-- to the row that replaced it, so a ban (which belongs to the account) goes on the live row and a ban on any earlier row
-- still applies. NULL = the ship has not been replaced. Without this update starting over still works; there is just no link.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS replaced_by INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL;

CREATE INDEX IF NOT EXISTS idx_ships_replaced_by ON ships (replaced_by) WHERE replaced_by IS NOT NULL;

COMMENT ON COLUMN ships.replaced_by IS 'The ship that replaced this one when its captain started over after a lost ship (NULL = not replaced)';
