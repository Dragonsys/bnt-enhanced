<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Team treasury: a shared credit balance (teams.team_credits) that members pay into from the credits on their ship.
 * The founder can withdraw any amount and sets how much each other member may withdraw per day
 * (teams.member_withdraw_limit, 0 = founder only). Every movement is written to team_treasury_log.
 * When a team is disbanded the balance goes to the founder.
 *
 * A deposit is a transfer to the team, so it meets the limits against mule accounts (TransferLimits, issue #265):
 * minimum turns played, a share of net worth per deposit, and the waits. Withdrawals are not checked, because every
 * credit in the treasury came in through a checked deposit.
 */
class TeamTreasuryService
{
    public function __construct(private Database $db, private array $config = []) {}

    public function enabled(): bool
    {
        return (bool)($this->config['teams']['treasury_enabled'] ?? true);
    }

    /** Smallest deposit or withdrawal. */
    public function minimum(): int
    {
        return max(1, (int)($this->config['teams']['treasury_minimum'] ?? 1));
    }

    /** Move credits from the ship to its team's treasury. */
    public function deposit(int $shipId, int $amount): array
    {
        return $this->move($shipId, $amount, 'deposit');
    }

    /** Move credits from the team's treasury to the ship (founder: any amount; members: up to the daily limit). */
    public function withdraw(int $shipId, int $amount): array
    {
        return $this->move($shipId, $amount, 'withdraw');
    }

    private function move(int $shipId, int $amount, string $action): array
    {
        if (!$this->enabled()) {
            return $this->fail('The team treasury is closed on this server', 'TREASURY_DISABLED');
        }
        if ($amount < $this->minimum()) {
            return $this->fail('Enter an amount of at least ' . number_format($this->minimum()) . ' credits', 'INVALID_AMOUNT');
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $ship = $this->db->fetchOne('SELECT ship_id, credits, team, ship_destroyed FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship || (int)$ship['team'] <= 0) {
                throw new \DomainException('You are not in a team|NOT_IN_TEAM');
            }
            if (!empty($ship['ship_destroyed']) && $ship['ship_destroyed'] !== 'f') {
                throw new \DomainException('Your ship has been destroyed|SHIP_DESTROYED');
            }
            $team = $this->db->fetchOne('SELECT id, creator, team_credits, member_withdraw_limit FROM teams WHERE id = :id FOR UPDATE', ['id' => (int)$ship['team']]);
            if (!$team) {
                throw new \DomainException('Your team no longer exists|NOT_IN_TEAM');
            }
            $teamId = (int)$team['id'];
            if ($action === 'deposit') {
                if ((int)$ship['credits'] < $amount) {
                    throw new \DomainException('You do not have that many credits on your ship|INSUFFICIENT_CREDITS');
                }
                // The treasury is the one way credits reach another member without the bank, so a deposit meets the same
                // limits as a bank transfer (issue #265). The ship row is already locked above.
                $limit = (new TransferLimits($this->db, $this->config))->check($shipId, $amount, 0, $teamId);
                if (!$limit['allowed']) {
                    throw new \DomainException($limit['error'] . '|' . $limit['code']);
                }
                $this->db->execute('UPDATE ships SET credits = credits - :a WHERE ship_id = :id', ['a' => $amount, 'id' => $shipId]);
                $this->db->execute('UPDATE teams SET team_credits = team_credits + :a WHERE id = :id', ['a' => $amount, 'id' => $teamId]);
                $balance = (int)$team['team_credits'] + $amount;
                $message = 'Deposited ' . number_format($amount) . ' credits in the team treasury';
            } else {
                if ((int)$team['team_credits'] < $amount) {
                    throw new \DomainException('The treasury only holds ' . number_format((int)$team['team_credits']) . ' credits|INSUFFICIENT_FUNDS');
                }
                if ((int)$team['creator'] !== $shipId) {
                    $left = $this->allowanceLeft($teamId, $shipId, (int)$team['member_withdraw_limit']);
                    if ($left <= 0) {
                        throw new \DomainException(((int)$team['member_withdraw_limit'] > 0
                            ? 'You have reached your withdrawal limit for today'
                            : 'Only the founder can withdraw from the treasury') . '|WITHDRAW_LIMIT');
                    }
                    if ($amount > $left) {
                        throw new \DomainException('You can withdraw at most ' . number_format($left) . ' more credits today|WITHDRAW_LIMIT');
                    }
                }
                $this->db->execute('UPDATE teams SET team_credits = team_credits - :a WHERE id = :id', ['a' => $amount, 'id' => $teamId]);
                $this->db->execute('UPDATE ships SET credits = credits + :a WHERE ship_id = :id', ['a' => $amount, 'id' => $shipId]);
                $balance = (int)$team['team_credits'] - $amount;
                $message = 'Withdrew ' . number_format($amount) . ' credits from the team treasury';
            }
            $this->log($teamId, $shipId, $action, $amount, $balance);
            if ($own) {
                $pdo->commit();
            }
            return ['success' => true, 'message' => $message, 'data' => ['treasury' => $balance, 'amount' => $amount]];
        } catch (\DomainException $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            [$text, $code] = array_pad(explode('|', $e->getMessage(), 2), 2, 'ACTION_FAILED');
            return $this->fail($text, $code);
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Founder sets how much each other member may withdraw per day (0 = founder only). */
    public function setMemberLimit(int $founderId, int $limit): array
    {
        $team = $this->db->fetchOne('SELECT t.id FROM teams t JOIN ships s ON s.team = t.id AND s.ship_id = t.creator WHERE t.creator = :id', ['id' => $founderId]);
        if (!$team) {
            return $this->fail('Only the founder can set the withdrawal limit', 'FORBIDDEN');
        }
        if ($limit < 0) {
            return $this->fail('The limit cannot be negative', 'INVALID_AMOUNT');
        }
        $this->db->execute('UPDATE teams SET member_withdraw_limit = :l WHERE id = :id', ['l' => $limit, 'id' => (int)$team['id']]);
        $this->log((int)$team['id'], $founderId, 'limit', $limit, $this->balance((int)$team['id']));
        return ['success' => true, 'message' => $limit > 0
            ? 'Members may now withdraw up to ' . number_format($limit) . ' credits a day'
            : 'Only you can withdraw from the treasury now', 'data' => ['member_withdraw_limit' => $limit]];
    }

    /** Credits a member may still withdraw today (founder: the whole balance). */
    public function allowance(int $teamId, int $shipId): int
    {
        $team = $this->db->fetchOne('SELECT creator, team_credits, member_withdraw_limit FROM teams WHERE id = :id', ['id' => $teamId]);
        if (!$team) {
            return 0;
        }
        if ((int)$team['creator'] === $shipId) {
            return (int)$team['team_credits'];
        }
        return min((int)$team['team_credits'], $this->allowanceLeft($teamId, $shipId, (int)$team['member_withdraw_limit']));
    }

    private function allowanceLeft(int $teamId, int $shipId, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $used = (int)$this->db->fetchOne(
            "SELECT COALESCE(SUM(amount), 0) AS s FROM team_treasury_log
             WHERE team_id = :t AND ship_id = :s AND action = 'withdraw' AND created_at >= date_trunc('day', now())",
            ['t' => $teamId, 's' => $shipId]
        )['s'];
        return max(0, $limit - $used);
    }

    public function balance(int $teamId): int
    {
        return (int)($this->db->fetchOne('SELECT team_credits FROM teams WHERE id = :id', ['id' => $teamId])['team_credits'] ?? 0);
    }

    /** Recent treasury movements, newest first. */
    public function history(int $teamId, int $limit = 25): array
    {
        $limit = max(1, min($limit, 200));
        return array_map(function ($r) {
            $r['amount'] = (int)$r['amount'];
            $r['balance_after'] = (int)$r['balance_after'];
            return $r;
        }, $this->db->fetchAll(
            "SELECT l.action, l.amount, l.balance_after, l.created_at, l.ship_id, s.character_name
             FROM team_treasury_log l LEFT JOIN ships s ON s.ship_id = l.ship_id
             WHERE l.team_id = :t ORDER BY l.created_at DESC, l.id DESC LIMIT $limit",
            ['t' => $teamId]
        ));
    }

    /** Deposits and withdrawals per member, for the team page. */
    public function totals(int $teamId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT ship_id, SUM(CASE WHEN action = 'deposit' THEN amount ELSE 0 END) AS deposited,
                    SUM(CASE WHEN action = 'withdraw' THEN amount ELSE 0 END) AS withdrawn
             FROM team_treasury_log WHERE team_id = :t AND ship_id IS NOT NULL GROUP BY ship_id",
            ['t' => $teamId]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int)$r['ship_id']] = ['deposited' => (int)$r['deposited'], 'withdrawn' => (int)$r['withdrawn']];
        }
        return $out;
    }

    /**
     * Pay the balance to the founder before a team is deleted. Returns the amount paid.
     * Called by Team::delete (disband, last member leaving, admin delete).
     */
    public function payOutOnDisband(int $teamId): int
    {
        $team = $this->db->fetchOne('SELECT creator, team_credits FROM teams WHERE id = :id', ['id' => $teamId]);
        $amount = (int)($team['team_credits'] ?? 0);
        if ($amount <= 0) {
            return 0;
        }
        $this->db->execute('UPDATE ships SET credits = credits + :a WHERE ship_id = :id', ['a' => $amount, 'id' => (int)$team['creator']]);
        $this->db->execute('UPDATE teams SET team_credits = 0 WHERE id = :id', ['id' => $teamId]);
        $this->log($teamId, (int)$team['creator'], 'disband_payout', $amount, 0);
        return $amount;
    }

    private function log(int $teamId, ?int $shipId, string $action, int $amount, int $balance): void
    {
        $this->db->execute(
            'INSERT INTO team_treasury_log (team_id, ship_id, action, amount, balance_after) VALUES (:t, :s, :a, :m, :b)',
            ['t' => $teamId, 's' => $shipId, 'a' => $action, 'm' => $amount, 'b' => $balance]
        );
    }

    private function fail(string $error, string $code): array
    {
        return ['success' => false, 'error' => $error, 'code' => $code];
    }
}
