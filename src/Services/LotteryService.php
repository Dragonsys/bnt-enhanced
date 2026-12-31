<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The galaxy lottery (GitHub issue #137): a weekly draw (each Monday at 00:00 server time) and a mega draw on the 1st of
 * every month at 00:00, each with a pot of its own. A ticket costs a share of the captain's score (1% by default, never
 * less than 1,000 credits); a mega ticket costs five times the weekly price. Three quarters of every ticket price goes into
 * the pot, the rest is the house's and simply leaves the economy. When a draw falls due there is a chance of no winner
 * (25% weekly, 50% mega) and no winner (or no ticket sold) passes the pot on to the next draw of the same kind; otherwise
 * one sold ticket is picked at random and its captain gets the whole pot.
 *
 * Players only: NPC ships can never buy. The lottery is off while the admin switch is off, in a Sudden Death / Ironman
 * round, and until the database update add_lottery is applied. There is always at most one open draw per kind; settling
 * closes it and opens the next one in the same step, so a draw cannot be settled twice and a missed run is made up with a
 * single draw. The clock and the random numbers can be replaced (tests do).
 */
class LotteryService
{
    public const WEEKLY = 'weekly';
    public const MEGA = 'mega';
    public const KINDS = [self::WEEKLY, self::MEGA];
    public const LABELS = [self::WEEKLY => 'Weekly lottery', self::MEGA => 'Mega lottery'];

    /** News type of the lottery's items. */
    public const NEWS_TYPE = 'lottery';

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $clock;
    /** @var \Closure(int, int): int */
    private \Closure $rng;

    /**
     * @param ?\Closure $clock returns the current time (default: now)
     * @param ?\Closure $rng returns a random whole number from the first argument to the second, both included (default: random_int)
     */
    public function __construct(
        private Database $db,
        private array $config,
        private UniverseModifiers $modifiers,
        ?\Closure $clock = null,
        ?\Closure $rng = null
    ) {
        $this->clock = $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable('now');
        $this->rng = $rng ?? static fn(int $min, int $max): int => random_int($min, $max);
    }

    // ------------------------------------------------------------------ switches and settings

    /** The admin's on/off switch (Admin -> Settings -> Lottery). */
    public function enabled(): bool
    {
        return (bool)($this->config['lottery']['enabled'] ?? true);
    }

    private ?BadgeService $badges = null;

    /** A captain who wins a draw earns the Lottery Winner badge (issue #267). */
    public function setBadges(BadgeService $badges): void
    {
        $this->badges = $badges;
    }

    /** Whether the database update add_lottery has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasTable('lottery_draws') && $this->db->hasTable('lottery_tickets');
        } catch (\Throwable) {
            return false;
        }
    }

    /** True when the lottery runs: switched on, not an Ironman round, and the database update is there. */
    public function active(): bool
    {
        return $this->enabled() && $this->modifiers->ironman() === null && $this->available();
    }

    /** The reason the lottery is closed, or null when it runs. */
    public function closedReason(): ?string
    {
        if (!$this->enabled()) {
            return 'The lottery is switched off on this server.';
        }
        if ($this->modifiers->ironman() !== null) {
            return 'There is no lottery in a Sudden Death / Ironman round.';
        }
        if (!$this->available()) {
            return 'The lottery is not ready yet: the server admin has to apply the database update add_lottery in Admin -> Database.';
        }
        return null;
    }

    private function setting(string $key, int|float $default): int|float
    {
        $v = $this->config['lottery'][$key] ?? $default;
        return is_numeric($v) ? $v + 0 : $default;
    }

    /** Most tickets one captain may hold in one draw of this kind. */
    public function maxTickets(string $kind): int
    {
        return $kind === self::MEGA
            ? max(0, (int)$this->setting('mega_max_tickets', 5))
            : max(0, (int)$this->setting('weekly_max_tickets', 10));
    }

    /** Share of each ticket price that goes into the pot, %. */
    public function payoutPct(): int
    {
        return min(100, max(0, (int)$this->setting('payout_pct', 75)));
    }

    /** Chance, %, that a draw of this kind finds no winner and rolls its pot over. */
    public function noWinnerPct(string $kind): int
    {
        return min(100, max(0, (int)($kind === self::MEGA ? $this->setting('mega_no_winner_pct', 50) : $this->setting('weekly_no_winner_pct', 25))));
    }

    /** The weekly price for a captain with this score: a share of the score, at least the minimum, in whole credits. */
    public function weeklyPrice(int $score): int
    {
        $pct = max(0.0, (float)$this->setting('price_pct', 1));
        $min = max(1, (int)$this->setting('min_price', 1000));
        return max($min, (int)round(max(0, $score) * $pct / 100));
    }

    /** The price of one ticket of this kind for a captain with this score; a mega ticket is a multiple of the weekly one. */
    public function ticketPrice(string $kind, int $score): int
    {
        $weekly = $this->weeklyPrice($score);
        return $kind === self::MEGA ? $weekly * max(1, (int)$this->setting('mega_multiplier', 5)) : $weekly;
    }

    // ------------------------------------------------------------------ the calendar

    public function now(): \DateTimeImmutable
    {
        return ($this->clock)();
    }

    /** The first draw time of this kind strictly after $from: the next Monday 00:00 (weekly) or the 1st of next month 00:00 (mega). */
    public function nextDrawTime(string $kind, \DateTimeImmutable $from): \DateTimeImmutable
    {
        $midnight = $from->setTime(0, 0, 0);
        if ($kind === self::MEGA) {
            return $midnight->modify('first day of next month')->setTime(0, 0, 0);
        }
        $daysToMonday = 8 - (int)$midnight->format('N');   // Monday = 1: a Monday waits a full week
        return $midnight->modify('+' . $daysToMonday . ' days')->setTime(0, 0, 0);
    }

    /** What names the draw that takes place at $at: the date for a weekly draw, the month for a mega draw. */
    public function periodOf(string $kind, \DateTimeImmutable $at): string
    {
        return $at->format($kind === self::MEGA ? 'Y-m' : 'Y-m-d');
    }

    // ------------------------------------------------------------------ reading

    /**
     * The open draw of a kind. While none exists yet (nothing has opened it), a stand-in with an empty pot and the next
     * draw time, so a page can show it without writing anything.
     * @return array{draw_id: ?int, kind: string, period: string, pot: int, tickets_sold: int, draws_at: \DateTimeImmutable}
     */
    public function openDraw(string $kind): array
    {
        $row = $this->db->fetchOne("SELECT draw_id, period, pot, tickets_sold, draws_at FROM lottery_draws WHERE kind = :k AND status = 'open'", ['k' => $kind]);
        if ($row) {
            return ['draw_id' => (int)$row['draw_id'], 'kind' => $kind, 'period' => (string)$row['period'], 'pot' => (int)$row['pot'],
                'tickets_sold' => (int)$row['tickets_sold'], 'draws_at' => $this->time((string)$row['draws_at'])];
        }
        $at = $this->nextDrawTime($kind, $this->now());
        return ['draw_id' => null, 'kind' => $kind, 'period' => $this->periodOf($kind, $at), 'pot' => 0, 'tickets_sold' => 0, 'draws_at' => $at];
    }

    /** A timestamp from the database in the server's time zone. */
    private function time(string $stamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($stamp))->setTimezone($this->now()->getTimezone());
    }

    /** Tickets this ship holds in the draw. */
    public function held(?int $drawId, int $shipId): int
    {
        if ($drawId === null) {
            return 0;
        }
        $row = $this->db->fetchOne('SELECT tickets FROM lottery_tickets WHERE draw_id = :d AND ship_id = :s', ['d' => $drawId, 's' => $shipId]);
        return $row ? (int)$row['tickets'] : 0;
    }

    /**
     * Everything the lottery page shows for a captain: both draws (pot, time, price, tickets held, limit) and the latest
     * draws that were settled, newest first.
     * @return array{kinds: array<string, array<string, mixed>>, recent: list<array<string, mixed>>, payout_pct: int}
     */
    public function overview(int $shipId, int $score, int $recent = 10): array
    {
        $kinds = [];
        foreach (self::KINDS as $kind) {
            $draw = $this->openDraw($kind);
            $held = $this->held($draw['draw_id'], $shipId);
            $max = $this->maxTickets($kind);
            $kinds[$kind] = ['kind' => $kind, 'label' => self::LABELS[$kind], 'draw_id' => $draw['draw_id'], 'pot' => $draw['pot'],
                'tickets_sold' => $draw['tickets_sold'], 'draws_at' => $draw['draws_at'], 'price' => $this->ticketPrice($kind, $score),
                'held' => $held, 'max' => $max, 'room' => max(0, $max - $held), 'no_winner_pct' => $this->noWinnerPct($kind)];
        }
        return ['kinds' => $kinds, 'recent' => $this->recent($recent), 'payout_pct' => $this->payoutPct()];
    }

    /**
     * Settled draws that sold at least one ticket, newest first (a week nobody played is not listed).
     * @return list<array{draw_id: int, kind: string, label: string, period: string, drawn_at: \DateTimeImmutable, pot: int, tickets_sold: int, rolled_over: bool, winner_ship_id: ?int, winner_name: ?string, prize: int}>
     */
    public function recent(int $limit = 10): array
    {
        $limit = max(1, min($limit, 100));
        $out = [];
        foreach ($this->db->fetchAll("SELECT draw_id, kind, period, drawn_at, pot, tickets_sold, rolled_over, winner_ship_id, winner_name, prize
            FROM lottery_draws WHERE status = 'drawn' AND tickets_sold > 0 ORDER BY drawn_at DESC, draw_id DESC LIMIT $limit") as $r) {
            $out[] = ['draw_id' => (int)$r['draw_id'], 'kind' => (string)$r['kind'], 'label' => self::LABELS[$r['kind']] ?? (string)$r['kind'],
                'period' => (string)$r['period'], 'drawn_at' => $this->time((string)$r['drawn_at']), 'pot' => (int)$r['pot'],
                'tickets_sold' => (int)$r['tickets_sold'], 'rolled_over' => $this->truthy($r['rolled_over']),
                'winner_ship_id' => $r['winner_ship_id'] === null ? null : (int)$r['winner_ship_id'],
                'winner_name' => $r['winner_name'] === null ? null : (string)$r['winner_name'], 'prize' => (int)$r['prize']];
        }
        return $out;
    }

    private function truthy(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === '1' || $v === 1 || $v === 'true';
    }

    // ------------------------------------------------------------------ buying

    /**
     * Buy tickets for the open draw of a kind. Checks the switch, NPCs, the limit and the credits, and does it all in one
     * transaction with the ship's row locked, so two clicks at once cannot spend the same credits twice.
     * @return array{success: bool, error?: string, code?: string, message?: string, data?: array}
     */
    public function buy(int $shipId, string $kind, int $quantity): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return $this->fail('Unknown lottery', 'NOT_FOUND');
        }
        $reason = $this->closedReason();
        if ($reason !== null) {
            return $this->fail($reason, ($this->enabled() && $this->modifiers->ironman() === null) ? 'UPDATE_NEEDED' : 'LOTTERY_OFF');
        }
        if ($quantity < 1) {
            return $this->fail('Choose how many tickets to buy', 'INVALID');
        }
        $pdo = $this->db->getConnection();
        if (!$pdo->inTransaction()) {
            $this->tick();   // a draw that has fallen due is settled first, so these tickets go into the next one
        }
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ship = $this->db->fetchOne('SELECT ship_id, is_npc, credits, score, ship_destroyed FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                return $this->abort($own, $this->fail('Ship not found', 'NOT_FOUND'));
            }
            if ($this->truthy($ship['is_npc'])) {
                return $this->abort($own, $this->fail('NPC ships cannot buy lottery tickets', 'FORBIDDEN'));
            }
            if ($this->truthy($ship['ship_destroyed'])) {
                return $this->abort($own, $this->fail('A destroyed ship cannot buy lottery tickets', 'FORBIDDEN'));
            }
            $draw = $this->lockOpenDraw($kind);
            $held = $this->held($draw['draw_id'], $shipId);
            $max = $this->maxTickets($kind);
            $label = strtolower(self::LABELS[$kind]);
            if ($held + $quantity > $max) {
                $left = max(0, $max - $held);
                return $this->abort($own, $this->fail($left === 0
                    ? "You already hold the most tickets allowed in this draw ($max)."
                    : "You can hold $max tickets in this draw and already have $held, so you can buy $left more at most.", 'LIMIT_REACHED'));
            }
            $price = $this->ticketPrice($kind, (int)$ship['score']);
            $cost = $price * $quantity;
            if ((int)$ship['credits'] < $cost) {
                return $this->abort($own, $this->fail('You need ' . number_format($cost) . ' credits for ' . $quantity . ' ticket' . ($quantity === 1 ? '' : 's')
                    . ' and have ' . number_format((int)$ship['credits']) . '.', 'INSUFFICIENT_CREDITS'));
            }
            $toPot = intdiv($cost * $this->payoutPct(), 100);
            $this->db->execute('UPDATE ships SET credits = credits - :c WHERE ship_id = :id', ['c' => $cost, 'id' => $shipId]);
            $this->db->execute(
                'INSERT INTO lottery_tickets (draw_id, ship_id, tickets, spent) VALUES (:d, :s, :t, :c)
                 ON CONFLICT (draw_id, ship_id) DO UPDATE SET tickets = lottery_tickets.tickets + EXCLUDED.tickets, spent = lottery_tickets.spent + EXCLUDED.spent',
                ['d' => $draw['draw_id'], 's' => $shipId, 't' => $quantity, 'c' => $cost]
            );
            $this->db->execute('UPDATE lottery_draws SET pot = pot + :p, tickets_sold = tickets_sold + :t WHERE draw_id = :d',
                ['p' => $toPot, 't' => $quantity, 'd' => $draw['draw_id']]);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['success' => true,
            'message' => 'You bought ' . $quantity . ' ' . $label . ' ticket' . ($quantity === 1 ? '' : 's') . ' for ' . number_format($cost) . ' credits.',
            'data' => ['kind' => $kind, 'quantity' => $quantity, 'price' => $price, 'cost' => $cost, 'held' => $held + $quantity, 'max' => $max,
                'pot' => $draw['pot'] + $toPot, 'draws_at' => $draw['draws_at']->format('c')]];
    }

    /** @return array{success: false, error: string, code: string} */
    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }

    /** Undo the transaction this call opened and hand back the failure. */
    private function abort(bool $own, array $failure): array
    {
        if ($own && $this->db->getConnection()->inTransaction()) {
            $this->db->getConnection()->rollBack();
        }
        return $failure;
    }

    /**
     * The open draw of a kind with its row locked, opening it first when none exists. Needs a transaction.
     * @return array{draw_id: int, kind: string, period: string, pot: int, tickets_sold: int, draws_at: \DateTimeImmutable}
     */
    private function lockOpenDraw(string $kind): array
    {
        $sql = "SELECT draw_id, period, pot, tickets_sold, draws_at FROM lottery_draws WHERE kind = :k AND status = 'open' FOR UPDATE";
        $row = $this->db->fetchOne($sql, ['k' => $kind]);
        if (!$row) {
            $this->openNext($kind, 0);
            $row = $this->db->fetchOne($sql, ['k' => $kind]);
        }
        return ['draw_id' => (int)$row['draw_id'], 'kind' => $kind, 'period' => (string)$row['period'], 'pot' => (int)$row['pot'],
            'tickets_sold' => (int)$row['tickets_sold'], 'draws_at' => $this->time((string)$row['draws_at'])];
    }

    /** Open the draw after now for a kind, starting with this pot. Does nothing when one is open already. */
    private function openNext(string $kind, int $pot): void
    {
        // Never earlier than a draw of this kind already on file, so a clock that stepped back cannot reuse a period.
        $last = $this->db->fetchOne('SELECT MAX(draws_at) AS at FROM lottery_draws WHERE kind = :k', ['k' => $kind]);
        $from = $this->now();
        if ($last && $last['at'] !== null && ($known = $this->time((string)$last['at'])) > $from) {
            $from = $known;
        }
        $at = $this->nextDrawTime($kind, $from);
        $this->db->execute(
            'INSERT INTO lottery_draws (kind, period, pot, draws_at) VALUES (:k, :p, :pot, :at) ON CONFLICT DO NOTHING',
            ['k' => $kind, 'p' => $this->periodOf($kind, $at), 'pot' => $pot, 'at' => $at->format('c')]
        );
    }

    // ------------------------------------------------------------------ drawing

    /** The scheduler task (lottery_draw): settle every draw that is due. */
    public function drawTask(): string
    {
        $closed = $this->closedReason();
        if ($closed !== null) {
            return 'lottery closed';
        }
        $parts = [];
        foreach ($this->tick() as $r) {
            if (in_array($r['status'], ['won', 'rolled'], true)) {
                $parts[] = $r['kind'] . ' ' . ($r['status'] === 'won' ? 'won by ' . $r['winner_name'] . ' (' . number_format($r['prize']) . ')' : 'rolled over (' . number_format($r['pot']) . ')');
            }
        }
        return $parts ? implode(', ', $parts) : 'no draw due';
    }

    /**
     * Settle every draw that has fallen due, and open the draws that are missing. Safe to call as often as you like:
     * a draw is settled once, and one run after a long gap settles it once, not once per missed period.
     * @return list<array{kind: string, status: string, draw_id: ?int, pot: int, prize: int, winner_ship_id: ?int, winner_name: ?string}>
     */
    public function tick(): array
    {
        if (!$this->active()) {
            return [];
        }
        $out = [];
        foreach (self::KINDS as $kind) {
            $out[] = $this->settle($kind);
        }
        return $out;
    }

    /** @return array{kind: string, status: string, draw_id: ?int, pot: int, prize: int, winner_ship_id: ?int, winner_name: ?string} status: opened, waiting, won or rolled */
    private function settle(string $kind): array
    {
        $result = ['kind' => $kind, 'status' => 'waiting', 'draw_id' => null, 'pot' => 0, 'prize' => 0, 'winner_ship_id' => null, 'winner_name' => null];
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $draw = $this->db->fetchOne(
                "SELECT draw_id, pot, draws_at FROM lottery_draws WHERE kind = :k AND status = 'open' FOR UPDATE",
                ['k' => $kind]
            );
            if (!$draw) {
                $this->openNext($kind, 0);
                $result['status'] = 'opened';
            } elseif ($this->time((string)$draw['draws_at']) <= $this->now()) {
                $result = $this->draw($kind, (int)$draw['draw_id'], (int)$draw['pot']);
            } else {
                $result['draw_id'] = (int)$draw['draw_id'];
                $result['pot'] = (int)$draw['pot'];
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return $result;
    }

    /** Settle one due draw (its row is locked): roll for a winner, pay, close it and open the next. */
    private function draw(string $kind, int $drawId, int $pot): array
    {
        $rows = $this->db->fetchAll('SELECT t.ship_id, t.tickets, s.character_name FROM lottery_tickets t JOIN ships s ON s.ship_id = t.ship_id
            WHERE t.draw_id = :d ORDER BY t.ship_id', ['d' => $drawId]);
        $total = 0;
        foreach ($rows as $r) {
            $total += (int)$r['tickets'];
        }
        $now = $this->now()->format('c');
        $winner = null;
        if ($total > 0 && ($this->rng)(1, 100) > $this->noWinnerPct($kind)) {
            $pick = ($this->rng)(1, $total);
            foreach ($rows as $r) {
                $pick -= (int)$r['tickets'];
                if ($pick <= 0) {
                    $winner = $r;
                    break;
                }
            }
        }
        $result = ['kind' => $kind, 'status' => 'rolled', 'draw_id' => $drawId, 'pot' => $pot, 'prize' => 0, 'winner_ship_id' => null, 'winner_name' => null];
        if ($winner === null) {
            $this->db->execute(
                "UPDATE lottery_draws SET status = 'drawn', drawn_at = :n, tickets_sold = :t, rolled_over = TRUE WHERE draw_id = :d",
                ['n' => $now, 't' => $total, 'd' => $drawId]
            );
            $this->openNext($kind, $pot);
            if ($kind === self::MEGA && $total > 0) {
                $this->news('Mega lottery rolls over', 'Nobody took the mega lottery this month. The pot of ' . number_format($pot) . ' credits carries over to the next draw.');
            }
            return $result;
        }
        $name = (string)$winner['character_name'];
        $shipId = (int)$winner['ship_id'];
        $this->db->execute('UPDATE ships SET credits = credits + :p WHERE ship_id = :id', ['p' => $pot, 'id' => $shipId]);
        $this->db->execute(
            "UPDATE lottery_draws SET status = 'drawn', drawn_at = :n, tickets_sold = :t, winner_ship_id = :w, winner_name = :wn, prize = :p WHERE draw_id = :d",
            ['n' => $now, 't' => $total, 'w' => $shipId, 'wn' => $name, 'p' => $pot, 'd' => $drawId]
        );
        $this->openNext($kind, 0);
        $this->badges?->award($shipId, 'lottery_winner');
        $this->news($kind === self::MEGA ? 'Mega lottery winner' : 'Lottery winner',
            $name . ' won the ' . ($kind === self::MEGA ? 'mega ' : '') . 'galaxy lottery and takes home ' . number_format($pot) . ' credits.');
        return ['kind' => $kind, 'status' => 'won', 'draw_id' => $drawId, 'pot' => $pot, 'prize' => $pot, 'winner_ship_id' => $shipId, 'winner_name' => $name];
    }

    private function news(string $headline, string $text): void
    {
        $this->db->execute(
            'INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, :type)',
            ['h' => $headline, 't' => $text, 'type' => self::NEWS_TYPE]
        );
    }
}
