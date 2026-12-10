-- Issue #88: each ship remembers the prices and stock it saw at a port, and when, so old prices are shown with their age.
ALTER TABLE ship_known_ports ADD COLUMN IF NOT EXISTS prices JSONB NULL;
ALTER TABLE ship_known_ports ADD COLUMN IF NOT EXISTS priced_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN ship_known_ports.prices IS 'Prices and stock per commodity as this ship last saw them when docked or trading';
COMMENT ON COLUMN ship_known_ports.priced_at IS 'When this ship last saw the prices (null: seen from a distance only)';
