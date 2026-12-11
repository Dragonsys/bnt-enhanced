<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * "Sell all and refill" at a port (GitHub issue #90): one order that sells everything the port buys (less what the
 * captain keeps) and fills the empty holds with what the port sells. It is planned with the same prices and rules as
 * a single trade and carried out as ordinary trades inside one transaction, so it happens whole or not at all.
 */
final class QuickTradeService
{
    public function __construct(private Database $db, private TradeService $trade) {}

    /** What is kept by default: no ore, organics or goods, and all of the ship's energy (it powers shields and beams). */
    public static function defaultKeep(array $ship): array
    {
        return ['ore' => 0, 'organics' => 0, 'goods' => 0, 'energy' => (int)$ship['ship_energy']];
    }

    /** Keep amounts from a form or request, each a whole number of at least 0; missing ones take the default. */
    public static function keepFrom(array $ship, mixed $input): array
    {
        $keep = self::defaultKeep($ship);
        if (is_array($input)) {
            foreach (TradeService::COMMODITIES as $c) {
                if (isset($input[$c]) && is_numeric($input[$c])) {
                    $keep[$c] = max(0, (int)$input[$c]);
                }
            }
        }
        return $keep;
    }

    /** The plan for this ship at the port it is in now, or a refusal ['success' => false, 'error', 'code']. */
    public function plan(array $ship, array $keep, ?string $buy = null): array
    {
        $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s', ['s' => (int)$ship['sector']]);
        return $this->planFor($ship, $sector ?: null, $keep, $buy);
    }

    private function planFor(array $ship, ?array $sector, array $keep, ?string $buy): array
    {
        $type = (string)($sector['port_type'] ?? 'none');
        $buys = TradeService::portBuys($type);
        $sells = TradeService::portSells($type);
        if ($sector === null || ($buys === [] && $sells === [])) {
            return ['success' => false, 'error' => 'There is no trading port in this sector', 'code' => 'NO_PORT'];
        }
        if ($refusal = $this->trade->starbaseRefusal($ship)) {
            return ['success' => false, 'error' => $refusal, 'code' => 'SERVICE_REFUSED'];
        }
        $prices = $this->trade->prices($sector, $this->trade->bonusFor($ship));

        $sold = [];
        $earned = 0;
        $freed = 0;
        // Scarcity: sales and the purchase together stay within what the port can still trade this round.
        $quotaLeft = TradeService::quotaLeft($sector);
        $left = $quotaLeft ?? PHP_INT_MAX;
        foreach ($buys as $c) {
            $amount = min($left, max(0, (int)$ship["ship_$c"] - (int)($keep[$c] ?? 0)));
            if ($amount > 0) {
                $left -= $amount;
                $credits = $amount * (int)$prices[$c]['sell'];
                $sold[] = ['commodity' => $c, 'amount' => $amount, 'unit_price' => (int)$prices[$c]['sell'], 'credits' => $credits];
                $earned += $credits;
                $freed += $amount;
            }
        }

        // What to refill with: the one commodity the port sells, or the captain's pick at a port that sells several.
        $choice = count($sells) === 1 ? $sells[0] : (in_array($buy, $sells, true) ? $buy : null);
        $bought = null;
        $limit = null;
        $creditsAfterSales = (int)$ship['credits'] + $earned;
        if ($choice !== null) {
            $free = max(0, TradeService::holds((int)$ship['hull'], (string)$ship['ship_type']) - TradeService::usedHolds($ship) + $freed);
            $stock = max(0, (int)$sector["port_$choice"]);
            $unit = (int)$prices[$choice]['buy'];
            $amount = min($free, $stock);
            $limit = $amount === 0 ? ($free === 0 ? 'holds' : 'stock') : ($free <= $stock ? 'holds' : 'stock');
            if ($left < $amount) {
                [$amount, $limit] = [$left, 'quota'];
            }
            $affordable = $this->mostAffordable($ship, $unit, $amount, $creditsAfterSales);
            if ($affordable < $amount) {
                [$amount, $limit] = [$affordable, 'credits'];
            }
            if ($amount > 0) {
                $cost = $this->trade->adjustPurchase($amount * $unit, $ship);
                $bought = ['commodity' => $choice, 'amount' => $amount, 'unit_price' => round($cost / $amount, 2), 'credits' => $cost];
            }
        }
        $spent = $bought['credits'] ?? 0;
        $plan = [
            'success' => true, 'sector' => (int)$sector['sector_id'], 'port_type' => $type, 'keep' => $keep,
            'sell' => $sold, 'buy' => $bought, 'buy_choices' => count($sells) > 1 ? $sells : [], 'buy_choice' => $choice, 'buy_limited_by' => $choice === null ? null : $limit,
            'earned' => $earned, 'spent' => $spent, 'profit' => $earned - $spent, 'credits_after' => $creditsAfterSales - $spent,
            'quota_left' => $quotaLeft,
            'nothing_to_do' => $sold === [] && $bought === null,
        ];
        // Ties the confirmation to what the captain was shown.
        $plan['signature'] = substr(sha1(json_encode([$sold, $bought])), 0, 16);
        return $plan;
    }

    /** The most units (at most $max) this ship can pay for with $credits, with the starbase's alignment prices applied to the whole bill. */
    private function mostAffordable(array $ship, int $unit, int $max, int $credits): int
    {
        if ($unit <= 0) {
            return $max;
        }
        [$lo, $hi] = [0, min($max, intdiv($credits, $unit) + 1)];
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->trade->adjustPurchase($mid * $unit, $ship) <= $credits) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo;
    }

    /**
     * Carry out the plan. With $expect (the signature the captain was shown) the order is refused when anything changed
     * since, instead of trading other amounts. All or nothing.
     */
    public function execute(int $shipId, array $keep, ?string $buy = null, ?string $expect = null): array
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                throw new TradeRefused('Ship not found', 'NOT_FOUND');
            }
            $sector = $this->db->fetchOne('SELECT * FROM universe WHERE sector_id = :s FOR UPDATE', ['s' => (int)$ship['sector']]);
            $plan = $this->planFor($ship, $sector ?: null, $keep, $buy);
            if (!$plan['success']) {
                throw new TradeRefused($plan['error'], $plan['code']);
            }
            if ($expect !== null && $expect !== '' && !hash_equals($plan['signature'], $expect)) {
                throw new TradeRefused('Prices, stock or your cargo changed since the preview; check the new numbers and confirm again', 'PLAN_CHANGED');
            }
            if ($plan['nothing_to_do']) {
                throw new TradeRefused('There is nothing to sell or buy here', 'NOTHING_TO_TRADE');
            }
            foreach ($plan['sell'] as $s) {
                $this->step($shipId, $s['commodity'], 'sell', $s['amount']);
            }
            if ($plan['buy'] !== null) {
                $this->step($shipId, $plan['buy']['commodity'], 'buy', $plan['buy']['amount']);
            }
            $pdo->commit();
        } catch (TradeRefused $e) {
            $pdo->rollBack();
            return ['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['success' => true, 'message' => self::describe($plan), 'plan' => $plan];
    }

    private function step(int $shipId, string $commodity, string $action, int $amount): void
    {
        $r = $this->trade->trade($shipId, $commodity, $action, $amount);
        if (!$r['success']) {
            throw new TradeRefused($r['error'], $r['code']);
        }
    }

    /** "Sold 1,200 ore for 34,000 credits; bought 1,500 organics for 20,000 credits; profit 14,000 credits." */
    public static function describe(array $plan): string
    {
        $parts = [];
        if ($plan['sell'] !== []) {
            $parts[] = 'Sold ' . implode(' and ', array_map(fn(array $s) => number_format($s['amount']) . ' ' . $s['commodity'], $plan['sell']))
                . ' for ' . number_format($plan['earned']) . ' credits';
        }
        if ($plan['buy'] !== null) {
            $parts[] = ($parts === [] ? 'Bought ' : 'bought ') . number_format($plan['buy']['amount']) . ' ' . $plan['buy']['commodity']
                . ' for ' . number_format($plan['buy']['credits']) . ' credits';
        }
        $profit = (int)$plan['profit'];
        $parts[] = ($profit >= 0 ? 'profit ' : 'spent ') . number_format(abs($profit)) . ' credits';
        return implode('; ', $parts) . '.';
    }
}
