-- Neglected planets declare independence (issue #149): a planet its owner has not tended for a while (14 days without a
-- base, 30 with one) may break away: from then on it rolls once a day. last_tended_at is set whenever the owner lands on
-- it, opens its page, moves cargo or credits, changes its production, builds on it, shares it or claims it.
-- neglect_warned remembers which warning the owner has had for the current neglect (0 none, 1 first, 2 last) so each is
-- sent once; neglect_rolled_at is when the planet last rolled its daily chance (NULL = not yet); both go back to their
-- start when the planet is tended. independent_since is set on a planet that broke away (it is also derelict until
-- someone claims it). unrest_enabled is the admin's per-planet switch: FALSE means the planet never grows restless.
-- Existing planets start the clock at the time of this update, so none breaks away right away.
ALTER TABLE planets ADD COLUMN IF NOT EXISTS last_tended_at TIMESTAMPTZ NOT NULL DEFAULT now();
ALTER TABLE planets ADD COLUMN IF NOT EXISTS neglect_warned SMALLINT NOT NULL DEFAULT 0;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS neglect_rolled_at TIMESTAMPTZ NULL;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS independent_since TIMESTAMPTZ NULL;
ALTER TABLE planets ADD COLUMN IF NOT EXISTS unrest_enabled BOOLEAN NOT NULL DEFAULT TRUE;

COMMENT ON COLUMN planets.last_tended_at IS 'When the owner last tended the planet (landed, opened its page, moved cargo, changed production, built, shared or claimed it)';
COMMENT ON COLUMN planets.neglect_warned IS 'The warning sent to the owner for the current neglect: 0 none, 1 first, 2 last; reset when tended';
COMMENT ON COLUMN planets.neglect_rolled_at IS 'When the planet last rolled its daily chance of breaking away (NULL = not yet); reset when tended';
COMMENT ON COLUMN planets.independent_since IS 'When the planet broke away from a neglectful owner; NULL otherwise';
COMMENT ON COLUMN planets.unrest_enabled IS 'TRUE: the planet can grow restless and declare independence when neglected; FALSE: never (set in the admin planet editor)';

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('planet_independence', 60, 'Warn owners of neglected planets and let planets nobody tended break away')
ON CONFLICT (task_name) DO NOTHING;
