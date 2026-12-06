-- Migration tracking: one row per file in database/migrations/ that has been applied (Migrator, Admin -> Database).
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_schema_migrations.sql
-- Safe to re-run. Admin -> Database creates this table itself, so servers without a terminal need not run it.
CREATE TABLE IF NOT EXISTS schema_migrations (
  name       VARCHAR(100) PRIMARY KEY,   -- file name without .sql, e.g. add_admin_tools
  checksum   CHAR(40) NOT NULL,          -- sha1 of the file when it was applied
  applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
