-- Smuggling detection: shielded cargo holds hide contraband from Federation scans.
ALTER TABLE ships ADD COLUMN IF NOT EXISTS dev_shieldedholds INTEGER DEFAULT 0;
