-- Contact the admin (issue #266): a player's request to the admin, and the admin's reply.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_contact_requests.sql
-- Safe to re-run.
CREATE TABLE IF NOT EXISTS contact_requests (
  id            BIGSERIAL PRIMARY KEY,
  ship_id       INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  category      TEXT NOT NULL CHECK (category IN ('bug', 'report', 'question', 'other')),
  subject       VARCHAR(100) NOT NULL,
  message       TEXT NOT NULL,
  status        TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'done')),
  admin_read_at TIMESTAMPTZ NULL,
  reply         TEXT NULL,
  replied_at    TIMESTAMPTZ NULL,
  closed_at     TIMESTAMPTZ NULL,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_contact_requests_ship ON contact_requests (ship_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_contact_requests_status ON contact_requests (status, created_at DESC);

COMMENT ON TABLE contact_requests IS 'Requests players send to the admin from the Contact the admin page; the admin answers them in Admin -> Contact';
COMMENT ON COLUMN contact_requests.admin_read_at IS 'When the admin first opened the request; NULL = unread';
COMMENT ON COLUMN contact_requests.reply IS 'The admin''s reply (every reply is also sent to the player as an in-game message); later replies are added below the earlier ones';
