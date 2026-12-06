-- Team treasury.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_team_treasury.sql
-- Safe to re-run. Also creates team_invitations and team_messages, which the team pages used but no schema created.
-- Team treasury (TeamTreasuryService) and the team tables the team pages need.
ALTER TABLE teams ADD COLUMN IF NOT EXISTS team_credits BIGINT NOT NULL DEFAULT 0;           -- shared balance
ALTER TABLE teams ADD COLUMN IF NOT EXISTS member_withdraw_limit BIGINT NOT NULL DEFAULT 0;  -- per member per day; 0 = founder only
ALTER TABLE teams ADD COLUMN IF NOT EXISTS notes TEXT;                                      -- members-only notes

CREATE TABLE IF NOT EXISTS team_invitations (
  invitation_id SERIAL PRIMARY KEY,
  team_id       INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
  inviter_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  invitee_id    INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  created_date  TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (team_id, invitee_id)
);

CREATE TABLE IF NOT EXISTS team_messages (
  message_id   SERIAL PRIMARY KEY,
  team_id      INTEGER NOT NULL REFERENCES teams(id) ON DELETE CASCADE,
  ship_id      INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
  message      TEXT NOT NULL,
  created_date TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_team_messages_team ON team_messages (team_id, created_date DESC);

-- Every treasury movement. Kept after a team is disbanded, so no foreign key to teams.
CREATE TABLE IF NOT EXISTS team_treasury_log (
  id            BIGSERIAL PRIMARY KEY,
  team_id       INTEGER NOT NULL,
  ship_id       INTEGER REFERENCES ships(ship_id) ON DELETE SET NULL,
  action        TEXT NOT NULL CHECK (action IN ('deposit', 'withdraw', 'limit', 'disband_payout')),
  amount        BIGINT NOT NULL,
  balance_after BIGINT NOT NULL,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_team_treasury_log_team ON team_treasury_log (team_id, created_at DESC);
