-- Ship-type turn costs for warp jumps. Turns are whole numbers, so the part of a turn a jump has been paid for but
-- not used is kept here, in hundredths of a turn (0-99), for the next jump (ShipType::jumpCharge).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_turn_credit.sql
-- Safe to re-run.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS turn_credit SMALLINT NOT NULL DEFAULT 0;
