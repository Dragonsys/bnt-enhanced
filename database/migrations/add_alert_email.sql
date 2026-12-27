-- Issue #317: email a captain the player alerts (attacks, bounties, scans) they missed while away. A captain opts in on the
-- Status page (ships.alert_email); alert_emailed_at is when the last alert email went out (for the gap between emails), and
-- messages.alert_email_due marks an alert that came in while its owner was away and has not been emailed yet.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_alert_email.sql
-- Safe to re-run. Until it is applied the Status page hides the option and no alert emails are sent.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS alert_email BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE ships ADD COLUMN IF NOT EXISTS alert_emailed_at TIMESTAMPTZ NULL;
ALTER TABLE messages ADD COLUMN IF NOT EXISTS alert_email_due BOOLEAN NOT NULL DEFAULT FALSE;

CREATE INDEX IF NOT EXISTS idx_messages_alert_email_due ON messages (to_id) WHERE alert_email_due;

COMMENT ON COLUMN ships.alert_email IS 'The captain asked for player alerts by email while they are away';
COMMENT ON COLUMN ships.alert_emailed_at IS 'When the last alert email was sent to this captain (NULL = never)';
COMMENT ON COLUMN messages.alert_email_due IS 'A player alert that came in while its owner was away and is still to be emailed';
