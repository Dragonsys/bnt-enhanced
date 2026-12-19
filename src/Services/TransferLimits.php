<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\IBank;

/**
 * Limits on credits one account can send to another, against "mule" accounts that feed a main account (issue #265).
 * Four settings in config `ibank` (Admin -> Settings -> Bank), each 0 = off:
 *
 *  - transfer_min_turns: turns an account must have used (ships.turns_used) before it can send credits;
 *  - transfer_max_pct: most one transfer may be, as a share of the sender's net worth (the score squared, plus the
 *    bank balance, less any loan);
 *  - transfer_wait_minutes: wait after any transfer the sender made;
 *  - transfer_receiver_wait_minutes: wait after a transfer to the same receiver.
 *
 * Two channels move credits from one player towards another and both are checked here: a bank transfer
 * (IBank::transfer, the receiver is a player) and a deposit into the team treasury (TeamTreasuryService, the receiver is
 * the team). Treasury deposits and bank transfers count together for the wait, so switching channels does not dodge it.
 * Withdrawals from the treasury are not checked: every credit in a treasury got there by a deposit that passed these
 * limits. Moving credits between your own planets sends nothing to another player.
 */
final class TransferLimits
{
    public function __construct(private Database $db, private array $config = []) {}

    /** True when at least one limit is switched on. */
    public function active(): bool
    {
        $s = IBank::settings($this->config);
        return $s['transfer_min_turns'] > 0 || $s['transfer_max_pct'] > 0
            || $s['transfer_wait_minutes'] > 0 || $s['transfer_receiver_wait_minutes'] > 0;
    }

    /**
     * Whether $senderId may send $amount (before any fee) now. Give the receiving player in $toShipId, or the receiving
     * team in $toTeamId for a treasury deposit. Call it inside the transaction that moves the credits, after locking
     * the sender's row, so two requests at once cannot both pass the wait.
     *
     * @return array{allowed: bool, error?: string, code?: string}
     */
    public function check(int $senderId, int $amount, int $toShipId = 0, int $toTeamId = 0, string $toName = ''): array
    {
        $s = IBank::settings($this->config);
        $treasury = $toTeamId > 0;
        $verb = $treasury ? 'pay into the team treasury' : 'send transfers';

        if ($s['transfer_min_turns'] > 0) {
            $used = (int)($this->db->fetchOne('SELECT turns_used FROM ships WHERE ship_id = :id', ['id' => $senderId])['turns_used'] ?? 0);
            if ($used < $s['transfer_min_turns']) {
                return $this->refuse(sprintf(
                    'Your account is too new to %s: you must have used at least %s turns first (you have used %s)',
                    $verb, number_format($s['transfer_min_turns']), number_format($used)
                ), 'TRANSFER_MIN_TURNS');
            }
        }

        if ($s['transfer_max_pct'] > 0) {
            $netWorth = $this->netWorth($senderId);
            $most = (int)floor($netWorth * $s['transfer_max_pct']);
            if ($amount > $most) {
                return $this->refuse(sprintf(
                    'Too much at once: one %s may be at most %s%% of your net worth, which is %s credits right now (your net worth is %s)',
                    $treasury ? 'deposit' : 'transfer', $this->pct($s['transfer_max_pct']), number_format($most), number_format($netWorth)
                ), 'TRANSFER_TOO_LARGE');
            }
        }

        if ($s['transfer_wait_minutes'] > 0) {
            $ago = $this->secondsSinceLast($senderId, 0, 0);
            $left = $ago === null ? 0 : $s['transfer_wait_minutes'] * 60 - $ago;
            if ($left > 0) {
                return $this->refuse(sprintf(
                    'Please wait %s more %s before %s again (one every %s %s)',
                    $this->minutes($left), $this->unit($left), $treasury ? 'paying into the treasury' : 'sending another transfer',
                    number_format($s['transfer_wait_minutes']), $s['transfer_wait_minutes'] === 1 ? 'minute' : 'minutes'
                ), 'TRANSFER_WAIT');
            }
        }

        if ($s['transfer_receiver_wait_minutes'] > 0) {
            $ago = $this->secondsSinceLast($senderId, $toShipId, $toTeamId);
            $left = $ago === null ? 0 : $s['transfer_receiver_wait_minutes'] * 60 - $ago;
            if ($left > 0) {
                $who = $treasury ? 'the team treasury' : ($toName !== '' ? $toName : 'the same player');
                return $this->refuse(sprintf(
                    'Please wait %s more %s before sending to %s again (one every %s %s to the same %s)',
                    $this->minutes($left), $this->unit($left), $who,
                    number_format($s['transfer_receiver_wait_minutes']), $s['transfer_receiver_wait_minutes'] === 1 ? 'minute' : 'minutes',
                    $treasury ? 'treasury' : 'player'
                ), 'TRANSFER_WAIT_RECEIVER');
            }
        }

        return ['allowed' => true];
    }

    /**
     * Net worth for the cap: the score squared (as for loans, no floor; never less than the credits on the ship, since the
     * score is only refreshed on a tick), plus the bank balance, less what is owed.
     */
    public function netWorth(int $shipId): int
    {
        $ship = $this->db->fetchOne('SELECT score, credits FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        $account = $this->db->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $shipId]);
        $base = max(IBank::netWorth((int)($ship['score'] ?? 0), 0), (int)($ship['credits'] ?? 0));
        return max(0, $base + (int)($account['balance'] ?? 0) - (int)($account['loan'] ?? 0));
    }

    /**
     * Seconds since the sender last sent credits, by bank transfer or treasury deposit; with $toShipId or $toTeamId,
     * since the last to that receiver. Null when never. Planet credit moves (a row with the ship on both ends) do not count.
     */
    private function secondsSinceLast(int $senderId, int $toShipId, int $toTeamId): ?int
    {
        $bank = 'SELECT transfer_time AS t FROM igb_transfers WHERE from_ship = :s1 AND to_ship <> :s2';
        $team = "SELECT created_at AS t FROM team_treasury_log WHERE ship_id = :s3 AND action = 'deposit'";
        $params = ['s1' => $senderId, 's2' => $senderId, 's3' => $senderId];
        if ($toTeamId > 0) {
            $bank .= ' AND FALSE';
            $team .= ' AND team_id = :team';
            $params['team'] = $toTeamId;
        } elseif ($toShipId > 0) {
            $bank .= ' AND to_ship = :to';
            $team .= ' AND FALSE';
            $params['to'] = $toShipId;
        }
        $row = $this->db->fetchOne("SELECT EXTRACT(EPOCH FROM (now() - MAX(t)))::bigint AS ago FROM ($bank UNION ALL $team) x", $params);
        return $row && $row['ago'] !== null ? max(0, (int)$row['ago']) : null;
    }

    private function minutes(int $seconds): string
    {
        return number_format(max(1, (int)ceil($seconds / 60)));
    }

    private function unit(int $seconds): string
    {
        return (int)ceil($seconds / 60) <= 1 ? 'minute' : 'minutes';
    }

    private function pct(float $fraction): string
    {
        return rtrim(rtrim(number_format($fraction * 100, 2, '.', ''), '0'), '.');
    }

    /** @return array{allowed: false, error: string, code: string} */
    private function refuse(string $error, string $code): array
    {
        return ['allowed' => false, 'error' => $error, 'code' => $code];
    }
}
