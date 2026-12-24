-- The galaxy lottery (issue #137): a weekly draw and a monthly mega draw, each with its own pot. A draw row is open while
-- it takes tickets and drawn once it has been settled; there is never more than one open row per kind. period names the
-- draw (the draw date for a weekly one, the month for a mega one) so the same draw can never be settled twice. A draw
-- that finds no winner passes its pot to the next draw of its kind (rolled_over); a win records the winner and the prize
-- and the next pot starts at 0. lottery_tickets holds how many tickets each ship has in a draw and what they cost.
-- Apply with: psql -v ON_ERROR_STOP=1 --single-transaction -f database/migrations/add_lottery.sql
-- Safe to re-run. Until it is applied the lottery page is closed and no draw runs.
CREATE TABLE IF NOT EXISTS lottery_draws (
    draw_id        SERIAL PRIMARY KEY,
    kind           TEXT NOT NULL CHECK (kind IN ('weekly', 'mega')),
    period         TEXT NOT NULL,
    status         TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'drawn')),
    pot            BIGINT NOT NULL DEFAULT 0 CHECK (pot >= 0),
    tickets_sold   INTEGER NOT NULL DEFAULT 0 CHECK (tickets_sold >= 0),
    draws_at       TIMESTAMPTZ NOT NULL,
    drawn_at       TIMESTAMPTZ NULL,
    rolled_over    BOOLEAN NOT NULL DEFAULT FALSE,
    winner_ship_id INTEGER NULL REFERENCES ships(ship_id) ON DELETE SET NULL,
    winner_name    VARCHAR(100) NULL,
    prize          BIGINT NOT NULL DEFAULT 0 CHECK (prize >= 0),
    created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
    UNIQUE (kind, period)
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_lottery_one_open ON lottery_draws(kind) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS idx_lottery_drawn ON lottery_draws(drawn_at DESC) WHERE status = 'drawn';

CREATE TABLE IF NOT EXISTS lottery_tickets (
    draw_id INTEGER NOT NULL REFERENCES lottery_draws(draw_id) ON DELETE CASCADE,
    ship_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
    tickets INTEGER NOT NULL CHECK (tickets > 0),
    spent   BIGINT NOT NULL DEFAULT 0 CHECK (spent >= 0),
    PRIMARY KEY (draw_id, ship_id)
);

COMMENT ON TABLE lottery_draws IS 'The galaxy lottery: one open draw per kind (weekly, mega) holding the pot, and the settled ones as history';
COMMENT ON COLUMN lottery_draws.period IS 'weekly: the draw date (YYYY-MM-DD); mega: the month (YYYY-MM); unique per kind so a draw is settled once';
COMMENT ON COLUMN lottery_draws.rolled_over IS 'TRUE: nobody won (no tickets sold, or the no-winner roll hit) and the pot went to the next draw of this kind';
COMMENT ON COLUMN lottery_draws.winner_name IS 'The winner''s captain name when the draw was settled (kept if the ship is later deleted)';
COMMENT ON TABLE lottery_tickets IS 'How many tickets each ship holds in a draw, and the credits it paid for them';

INSERT INTO scheduler_tasks (task_name, interval_minutes, description) VALUES
    ('lottery_draw', 10, 'Settle the weekly and monthly lottery draws when they are due')
ON CONFLICT (task_name) DO NOTHING;
