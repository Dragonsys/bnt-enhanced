-- Issue #91: an opt-in inbox reminder when a ship's stored turns reach the cap (game.max_turns).
ALTER TABLE ships ADD COLUMN IF NOT EXISTS turns_full_reminder BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS turns_full_notified BOOLEAN NOT NULL DEFAULT FALSE;

COMMENT ON COLUMN ships.turns_full_reminder IS 'The captain asked for an inbox message when their turns are full';
COMMENT ON COLUMN ships.turns_full_notified IS 'The reminder was sent for the current full bank; reset when turns drop below the cap';
