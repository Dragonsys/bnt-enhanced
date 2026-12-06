-- Admin tools: bans and announcements. Maintenance mode is stored in npc_settings (keys maintenance.*).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_admin_tools.sql
-- Safe to re-run.
-- Account and IP bans (BanService). An IP ban may be a range in CIDR form (10.0.0.0/24).
CREATE TABLE IF NOT EXISTS bans (
  id          BIGSERIAL PRIMARY KEY,
  ship_id     INTEGER REFERENCES ships(ship_id) ON DELETE CASCADE,
  ip_address  INET,
  reason      TEXT NOT NULL,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at  TIMESTAMPTZ,                -- NULL = permanent
  lifted_at   TIMESTAMPTZ,
  lift_reason TEXT,
  CHECK (ship_id IS NOT NULL OR ip_address IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS idx_bans_ship ON bans (ship_id) WHERE lifted_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_bans_ip ON bans (ip_address) WHERE lifted_at IS NULL;

-- Admin announcements shown on game pages (AnnouncementService).
CREATE TABLE IF NOT EXISTS announcements (
  id         BIGSERIAL PRIMARY KEY,
  message    TEXT NOT NULL,
  level      TEXT NOT NULL DEFAULT 'info' CHECK (level IN ('info', 'warning')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at TIMESTAMPTZ,                 -- NULL = until ended
  ended_at   TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_announcements_live ON announcements (created_at DESC) WHERE ended_at IS NULL;
