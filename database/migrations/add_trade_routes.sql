-- Trade routes: names and run statistics for the existing traderoutes table.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_trade_routes.sql
-- Safe to re-run.
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS name VARCHAR(40);
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS times_run INTEGER NOT NULL DEFAULT 0;
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS total_profit BIGINT NOT NULL DEFAULT 0;
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS created_at TIMESTAMP NOT NULL DEFAULT NOW();
ALTER TABLE traderoutes ADD COLUMN IF NOT EXISTS last_run_at TIMESTAMP;
