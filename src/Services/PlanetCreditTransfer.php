<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Moving credits between your own planets through the Intergalactic Bank (issue #157).
 *
 * Move: credits from one of your planets to another. Sweep: credits from all your planets (optionally only those holding
 * at least a minimum, and at most a maximum from each) into one target planet. Both planets of a move, and every planet a
 * sweep takes from, need a base; the target of a sweep needs one too. Planets only: nothing goes to or from the bank
 * account, and newbie protection's transfer cap does not apply because the credits stay with the same player.
 *
 * Cost: a fee (ibank.planet_fee, default 5%) taken out of the credits moved, so the target receives the amount minus the
 * fee (the fee is rounded up in whole credits, so rounding never creates credits), plus turns: ibank.planet_move_turns
 * for a move, and ibank.planet_sweep_turns for every ten planets swept (rounded up) for a sweep.
 *
 * Daily cap: ibank.planet_daily_cap is the most credits (before the fee) one ship may move per real day, 0 = no limit.
 * It is counted in igb_transfers, the table that holds the protection transfer cap: a move is a row with the ship as both
 * sender and recipient, which the bank's player-to-player transfers (never to yourself) and the protection cap ignore.
 * A move that would pass the cap is refused; a sweep takes only what is left of the cap (the richest planets first) and
 * says how many planets it left untouched.
 *
 * One transaction locks the planets involved in planet_id order (the order PlanetTransferService uses before it locks the
 * ship) and then the ship, so concurrent moves cannot overdraw a planet or the cap.
 *
 * Results: ['success' => true, 'message' => ..., 'data' => [...]] or ['success' => false, 'error' => ..., 'code' => ...].
 */
class PlanetCreditTransfer
{
    /** Used for any key missing from config `ibank`. */
    public const DEFAULTS = [
        'planet_fee' => 0.05,
        'planet_move_turns' => 1,
        'planet_sweep_turns' => 1,
        'planet_daily_cap' => 0,
    ];

    /** The log_type of the logs rows this writes (99 is a tow, 100 an emergency warp). */
    public const LOG_TYPE = 101;

    private const PER_SWEEP_TURN = 10;

    public function __construct(private Database $db, private array $config = []) {}

    /** @return array{fee: float, move_turns: int, sweep_turns: int, daily_cap: int} */
    public function settings(): array
    {
        $s = array_merge(self::DEFAULTS, is_array($this->config['ibank'] ?? null) ? $this->config['ibank'] : []);
        return [
            'fee' => min(1.0, max(0.0, (float)$s['planet_fee'])),
            'move_turns' => max(0, (int)$s['planet_move_turns']),
            'sweep_turns' => max(0, (int)$s['planet_sweep_turns']),
            'daily_cap' => max(0, (int)$s['planet_daily_cap']),
        ];
    }

    /**
     * The fee on $amount credits at $rate (0.05 = 5%), rounded up to whole credits in integer arithmetic (so 60 * 5% is
     * exactly 3, never 4) and never more than the amount.
     */
    public static function fee(int $amount, float $rate): int
    {
        $amount = max(0, $amount);
        $bp = (int)round(max(0.0, min(1.0, $rate)) * 10000);
        if ($bp === 0 || $amount === 0) {
            return 0;
        }
        $whole = intdiv($amount, 10000);
        $rest = $amount % 10000;
        return min($amount, $whole * $bp + intdiv($rest * $bp + 9999, 10000));
    }

    /** Turns a sweep of $planets planets costs: $perTen for every ten planets, rounded up. */
    public static function sweepTurns(int $planets, int $perTen): int
    {
        return $planets <= 0 ? 0 : (int)ceil($planets / self::PER_SWEEP_TURN) * max(0, $perTen);
    }

    /** Credits this ship has moved between its planets today (before the fee). */
    public function movedToday(int $shipId): int
    {
        return (int)$this->db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM igb_transfers
             WHERE from_ship = :a AND to_ship = :b AND transfer_time >= date_trunc('day', now())",
            ['a' => $shipId, 'b' => $shipId]
        )['s'];
    }

    /**
     * What the Planet credits section and the API show: the ship's planets, the costs and the cap.
     *
     * @return array{planets: list<array{planet_id: int, name: string, sector: int, base: bool, credits: int}>, fee_pct: float,
     *   move_turns: int, sweep_turns_per_10: int, daily_cap: int, moved_today: int, remaining_today: ?int, turns: int}
     */
    public function overview(int $shipId): array
    {
        $s = $this->settings();
        $planets = array_map(static fn(array $p): array => [
            'planet_id' => (int)$p['planet_id'], 'name' => (string)$p['planet_name'], 'sector' => (int)$p['sector_id'],
            'base' => self::truthy($p['base']), 'credits' => (int)$p['credits'],
        ], $this->db->fetchAll('SELECT planet_id, planet_name, sector_id, base, credits FROM planets WHERE owner = :me ORDER BY planet_name, planet_id', ['me' => $shipId]));
        $moved = $s['daily_cap'] > 0 ? $this->movedToday($shipId) : 0;
        $ship = $this->db->fetchOne('SELECT turns FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        return [
            'planets' => $planets,
            'fee_pct' => round($s['fee'] * 100, 2),
            'move_turns' => $s['move_turns'],
            'sweep_turns_per_10' => $s['sweep_turns'],
            'daily_cap' => $s['daily_cap'],
            'moved_today' => $moved,
            'remaining_today' => $s['daily_cap'] > 0 ? max(0, $s['daily_cap'] - $moved) : null,
            'turns' => (int)($ship['turns'] ?? 0),
        ];
    }

    /** Move $amount credits (before the fee) from one of the ship's planets to another. */
    public function move(int $shipId, int $fromId, int $toId, int $amount): array
    {
        if ($amount <= 0) {
            return $this->fail('Enter an amount of at least 1 credit', 'INVALID_AMOUNT');
        }
        if ($fromId === $toId) {
            return $this->fail('Pick two different planets', 'SAME_PLANET');
        }
        return $this->transaction(function () use ($shipId, $fromId, $toId, $amount): array {
            $s = $this->settings();
            $ids = [$fromId, $toId];
            sort($ids);
            $rows = [];
            foreach ($this->db->fetchAll('SELECT * FROM planets WHERE planet_id IN (:a, :b) ORDER BY planet_id FOR UPDATE', ['a' => $ids[0], 'b' => $ids[1]]) as $p) {
                $rows[(int)$p['planet_id']] = $p;
            }
            $ship = $this->lockShip($shipId);
            foreach ([$fromId, $toId] as $id) {
                if (!isset($rows[$id])) {
                    throw new TradeRefused('Planet not found', 'PLANET_NOT_FOUND');
                }
                if ((int)$rows[$id]['owner'] !== $shipId) {
                    throw new TradeRefused('You do not own ' . $rows[$id]['planet_name'], 'NOT_OWNER');
                }
                if (!self::truthy($rows[$id]['base'])) {
                    throw new TradeRefused($rows[$id]['planet_name'] . ' has no base; both planets need one to use the bank', 'NO_BASE');
                }
            }
            if ((int)$rows[$fromId]['credits'] < $amount) {
                throw new TradeRefused($rows[$fromId]['planet_name'] . ' holds only ' . number_format((int)$rows[$fromId]['credits']) . ' credits', 'INSUFFICIENT_CREDITS');
            }
            $fee = self::fee($amount, $s['fee']);
            $net = $amount - $fee;
            if ($net < 1) {
                throw new TradeRefused('That amount is too small: the ' . number_format($fee) . ' credit fee would take all of it', 'INVALID_AMOUNT');
            }
            $this->requireTurns($ship, $s['move_turns']);
            if ($s['daily_cap'] > 0) {
                $left = max(0, $s['daily_cap'] - $this->movedToday($shipId));
                if ($amount > $left) {
                    throw new TradeRefused('The bank moves at most ' . number_format($s['daily_cap']) . ' credits between your planets per day; '
                        . number_format($left) . ' left today', 'DAILY_CAP');
                }
            }
            $this->db->execute('UPDATE planets SET credits = credits - :a WHERE planet_id = :id', ['a' => $amount, 'id' => $fromId]);
            $this->db->execute('UPDATE planets SET credits = credits + :a WHERE planet_id = :id', ['a' => $net, 'id' => $toId]);
            \BNT\Services\PlanetIndependenceService::tend($this->db, $fromId, $toId);   // tending (issue #149)
            $this->charge($shipId, $s['move_turns']);
            $this->record($shipId, $amount, [
                'action' => 'planet_credit_move', 'from_planet' => $fromId, 'to_planet' => $toId,
                'amount' => $amount, 'fee' => $fee, 'received' => $net, 'turns' => $s['move_turns'],
            ]);
            return [
                'success' => true,
                'message' => sprintf('Moved %s credits from %s to %s (fee %s credits, %s arrived; %d %s)', number_format($amount),
                    $rows[$fromId]['planet_name'], $rows[$toId]['planet_name'], number_format($fee), number_format($net),
                    $s['move_turns'], $s['move_turns'] === 1 ? 'turn' : 'turns'),
                'data' => [
                    'amount' => $amount, 'fee' => $fee, 'received' => $net, 'turns_used' => $s['move_turns'],
                    'from_credits' => (int)$rows[$fromId]['credits'] - $amount, 'to_credits' => (int)$rows[$toId]['credits'] + $net,
                    'remaining_today' => $s['daily_cap'] > 0 ? max(0, $s['daily_cap'] - $this->movedToday($shipId)) : null,
                ],
            ];
        });
    }

    /**
     * Sweep credits from all the ship's planets with a base (except the target) into the target planet.
     * A planet is only swept when it holds at least $min credits (at least 1), and gives at most $max (null or 0 = all).
     */
    public function sweep(int $shipId, int $targetId, ?int $min = null, ?int $max = null): array
    {
        $min = max(1, (int)$min);
        $max = $max !== null && $max > 0 ? $max : null;
        if ($max !== null && $max < $min) {
            return $this->fail('The most to take from a planet cannot be below the minimum', 'INVALID_AMOUNT');
        }
        return $this->transaction(function () use ($shipId, $targetId, $min, $max): array {
            $s = $this->settings();
            // Every planet of the ship, locked in planet_id order; the target must be one of them.
            $rows = $this->db->fetchAll('SELECT * FROM planets WHERE owner = :me ORDER BY planet_id FOR UPDATE', ['me' => $shipId]);
            $target = null;
            foreach ($rows as $p) {
                if ((int)$p['planet_id'] === $targetId) {
                    $target = $p;
                }
            }
            $ship = $this->lockShip($shipId);
            if ($target === null) {
                $exists = $this->db->fetchOne('SELECT planet_id FROM planets WHERE planet_id = :id', ['id' => $targetId]);
                throw new TradeRefused($exists ? 'You do not own that planet' : 'Planet not found', $exists ? 'NOT_OWNER' : 'PLANET_NOT_FOUND');
            }
            if (!self::truthy($target['base'])) {
                throw new TradeRefused($target['planet_name'] . ' has no base; the planet that receives the credits needs one', 'NO_BASE');
            }
            $skipped = ['no_base' => 0, 'below_minimum' => 0, 'too_small' => 0, 'daily_cap' => 0];
            $sources = [];
            foreach ($rows as $p) {
                if ((int)$p['planet_id'] === $targetId) {
                    continue;
                }
                if (!self::truthy($p['base'])) {
                    $skipped['no_base']++;
                } elseif ((int)$p['credits'] < $min) {
                    $skipped['below_minimum']++;
                } else {
                    $sources[] = $p;
                }
            }
            // The richest planets first, so a cap that cuts the sweep short leaves the small ones.
            usort($sources, static fn(array $a, array $b): int => ((int)$b['credits'] <=> (int)$a['credits']) ?: ((int)$a['planet_id'] <=> (int)$b['planet_id']));
            $left = $s['daily_cap'] > 0 ? max(0, $s['daily_cap'] - $this->movedToday($shipId)) : PHP_INT_MAX;
            $takes = [];
            foreach ($sources as $p) {
                $take = min((int)$p['credits'], $max ?? PHP_INT_MAX);
                if ($take > $left) {
                    $take = $left;
                }
                if ($take <= 0) {
                    $skipped['daily_cap']++;
                    continue;
                }
                $fee = self::fee($take, $s['fee']);
                if ($take - $fee < 1) {
                    $skipped['too_small']++;
                    continue;
                }
                $takes[] = ['planet' => $p, 'take' => $take, 'fee' => $fee];
                $left -= $take;
            }
            if ($takes === [] && $skipped['daily_cap'] > 0) {
                throw new TradeRefused('The bank moves at most ' . number_format($s['daily_cap']) . ' credits between your planets per day; none left today', 'DAILY_CAP');
            }
            if ($takes === []) {
                throw new TradeRefused('No planet has credits to sweep: ' . $this->skippedText($skipped, true), 'NOTHING_TO_SWEEP');
            }
            $turns = self::sweepTurns(count($takes), $s['sweep_turns']);
            $this->requireTurns($ship, $turns);
            $gross = $fees = 0;
            foreach ($takes as $t) {
                $gross += $t['take'];
                $fees += $t['fee'];
                $this->db->execute('UPDATE planets SET credits = credits - :a WHERE planet_id = :id', ['a' => $t['take'], 'id' => (int)$t['planet']['planet_id']]);
            }
            $net = $gross - $fees;
            $this->db->execute('UPDATE planets SET credits = credits + :a WHERE planet_id = :id', ['a' => $net, 'id' => $targetId]);
            \BNT\Services\PlanetIndependenceService::tend($this->db, $targetId, ...array_map(static fn(array $t): int => (int)$t['planet']['planet_id'], $takes));   // tending (issue #149)
            $this->charge($shipId, $turns);
            $this->record($shipId, $gross, [
                'action' => 'planet_credit_sweep', 'to_planet' => $targetId, 'from_planets' => array_map(static fn(array $t): int => (int)$t['planet']['planet_id'], $takes),
                'amount' => $gross, 'fee' => $fees, 'received' => $net, 'turns' => $turns, 'skipped' => $skipped,
            ]);
            $skippedTotal = array_sum($skipped);
            return [
                'success' => true,
                'message' => sprintf('Swept %s credits from %d %s into %s (fee %s credits, %s arrived; %d %s)%s', number_format($gross), count($takes),
                    count($takes) === 1 ? 'planet' : 'planets', $target['planet_name'], number_format($fees), number_format($net), $turns,
                    $turns === 1 ? 'turn' : 'turns', $skippedTotal > 0 ? '. Skipped ' . $this->skippedText($skipped) : ''),
                'data' => [
                    'amount' => $gross, 'fee' => $fees, 'received' => $net, 'planets_swept' => count($takes), 'turns_used' => $turns,
                    'skipped' => $skipped, 'to_credits' => (int)$target['credits'] + $net,
                    'remaining_today' => $s['daily_cap'] > 0 ? max(0, $s['daily_cap'] - $this->movedToday($shipId)) : null,
                ],
            ];
        });
    }

    /** "2 planets without a base, 1 below the minimum" for the result message. */
    private function skippedText(array $skipped, bool $none = false): string
    {
        $labels = ['no_base' => 'without a base', 'below_minimum' => 'with too few credits (below the minimum, or empty)',
            'too_small' => 'too small to cover the fee', 'daily_cap' => 'left out by the daily cap'];
        $parts = [];
        foreach ($labels as $key => $label) {
            if ($skipped[$key] > 0) {
                $parts[] = $skipped[$key] . ' ' . ($skipped[$key] === 1 ? 'planet' : 'planets') . ' ' . $label;
            }
        }
        return $parts === [] ? ($none ? 'you have no other planet with a base' : 'none') : implode(', ', $parts);
    }

    /** Runs $work in a transaction (or inside the caller's), turning a refusal into a failure result. */
    private function transaction(callable $work): array
    {
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $result = $work();
            if ($own) {
                $pdo->commit();
            }
            return $result;
        } catch (TradeRefused $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return $this->fail($e->getMessage(), $e->errorCode);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function lockShip(int $shipId): array
    {
        $ship = $this->db->fetchOne('SELECT ship_id, turns, ship_destroyed FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
        if (!$ship) {
            throw new TradeRefused('Ship not found', 'NOT_FOUND');
        }
        if (self::truthy($ship['ship_destroyed'])) {
            throw new TradeRefused('Your ship has been destroyed', 'SHIP_DESTROYED');
        }
        return $ship;
    }

    private function requireTurns(array $ship, int $turns): void
    {
        if ((int)$ship['turns'] < $turns) {
            throw new TradeRefused(sprintf('You need %d %s for this and have %d', $turns, $turns === 1 ? 'turn' : 'turns', (int)$ship['turns']), 'INSUFFICIENT_TURNS');
        }
    }

    private function charge(int $shipId, int $turns): void
    {
        if ($turns > 0) {
            $this->db->execute('UPDATE ships SET turns = turns - :t, turns_used = turns_used + :t2 WHERE ship_id = :id', ['t' => $turns, 't2' => $turns, 'id' => $shipId]);
        }
    }

    /** The daily-cap row (the ship as sender and recipient) and the log entry. */
    private function record(int $shipId, int $gross, array $log): void
    {
        $this->db->execute('INSERT INTO igb_transfers (from_ship, to_ship, amount) VALUES (:f, :t, :a)', ['f' => $shipId, 't' => $shipId, 'a' => $gross]);
        $this->db->execute(
            'INSERT INTO logs (ship_id, log_type, log_data, logged_at) VALUES (:ship_id, :type, :data, NOW())',
            ['ship_id' => $shipId, 'type' => self::LOG_TYPE, 'data' => json_encode($log)]
        );
    }

    /** PostgreSQL booleans arrive as true/false or 't'/'f' depending on the driver. */
    private static function truthy(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === '1' || $v === 1 || $v === 'true';
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
