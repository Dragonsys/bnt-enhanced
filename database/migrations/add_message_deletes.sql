-- Player mail: the sender and the recipient each delete a message from their own list (Sent or Inbox). The row is
-- removed once both have deleted it (Message::delete).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_message_deletes.sql
-- Safe to re-run.
ALTER TABLE messages ADD COLUMN IF NOT EXISTS deleted_by_sender BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE messages ADD COLUMN IF NOT EXISTS deleted_by_recipient BOOLEAN NOT NULL DEFAULT FALSE;
CREATE INDEX IF NOT EXISTS idx_messages_from ON messages(from_id);
