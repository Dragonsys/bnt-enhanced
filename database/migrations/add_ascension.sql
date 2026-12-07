-- Cold War: Ascension: the news milestones each team has passed (team key => percent of the target).
ALTER TABLE rounds ADD COLUMN IF NOT EXISTS ascension_announced JSONB;
