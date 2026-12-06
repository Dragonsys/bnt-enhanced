-- Special devices: index for the long-range ship detector (last ship to enter a sector).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_special_devices.sql
-- Safe to re-run.
CREATE INDEX IF NOT EXISTS idx_movement_sector_time ON movement_log(sector_id, time DESC);
