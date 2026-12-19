<?php
declare(strict_types=1);

namespace BNT\Models;

use BNT\Core\Database;

class IBank
{
    private ?\BNT\Services\ProtectionService $protection = null;
    private ?\BNT\Services\TransferLimits $limits = null;

    /** Used for any key missing from config `ibank` (see config/config.php for what each one means). */
    public const DEFAULTS = [
        'interest' => 0.0003,
        'loan_interest' => 0.001,
        'transfer_fee' => 0.05,
        'loan_fee' => 0.10,
        'loan_limit' => 0.25,
        'min_net_worth' => 10000,
        'transfer_min_turns' => 100,
        'transfer_max_pct' => 0.5,
        'transfer_wait_minutes' => 5,
        'transfer_receiver_wait_minutes' => 30,
    ];

    public function __construct(private Database $db) {}

    /**
     * The bank settings from config `ibank`, with defaults filled in.
     *
     * @return array{interest: float, loan_interest: float, transfer_fee: float, loan_fee: float, loan_limit: float, min_net_worth: int,
     *               transfer_min_turns: int, transfer_max_pct: float, transfer_wait_minutes: int, transfer_receiver_wait_minutes: int}
     */
    public static function settings(array $config): array
    {
        $s = array_merge(self::DEFAULTS, is_array($config['ibank'] ?? null) ? $config['ibank'] : []);
        foreach (['interest', 'loan_interest', 'transfer_fee', 'loan_fee', 'loan_limit', 'transfer_max_pct'] as $key) {
            $s[$key] = max(0.0, (float)$s[$key]);
        }
        foreach (['min_net_worth', 'transfer_min_turns', 'transfer_wait_minutes', 'transfer_receiver_wait_minutes'] as $key) {
            $s[$key] = max(0, (int)$s[$key]);
        }
        return $s;
    }

    /**
     * Net worth used for loans, never less than the configured floor. The score is the square root of the ship's net
     * worth (Ship::calculateScore), so its square is the net worth, as in BlackNova Traders (score * score * limit).
     */
    public static function netWorth(int $score, int $minNetWorth = self::DEFAULTS['min_net_worth']): int
    {
        $score = max(0, $score);
        return max($minNetWorth, $score > 3037000499 ? PHP_INT_MAX : $score * $score);
    }

    public function setProtection(\BNT\Services\ProtectionService $protection): void
    {
        $this->protection = $protection;
    }

    /** Limits against mule accounts (issue #265); a bank without them sends transfers unchecked. */
    public function setTransferLimits(\BNT\Services\TransferLimits $limits): void
    {
        $this->limits = $limits;
    }

    /**
     * Get player's bank account information
     *
     * @param int $shipId Player's ship ID
     * @return array|null Account data or null if not found
     */
    public function getAccount(int $shipId): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM ibank_accounts WHERE ship_id = :ship_id',
            ['ship_id' => $shipId]
        );
    }

    /**
     * Deposit credits from ship to bank account
     *
     * @param int $shipId Player's ship ID
     * @param int $amount Amount to deposit
     * @return array Result with success/error message
     */
    public function deposit(int $shipId, int $amount): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Invalid deposit amount'];
        }

        // Get ship credits
        $ship = $this->db->fetchOne(
            'SELECT credits FROM ships WHERE ship_id = :ship_id',
            ['ship_id' => $shipId]
        );

        if (!$ship) {
            return ['success' => false, 'error' => 'Ship not found'];
        }

        if ($ship['credits'] < $amount) {
            return ['success' => false, 'error' => 'Insufficient credits on ship'];
        }

        // Perform transaction
        $this->db->beginTransaction();

        try {
            // Deduct from ship
            $this->db->execute(
                'UPDATE ships SET credits = credits - :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $shipId]
            );

            // Add to bank
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance + :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $shipId]
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => sprintf('Deposited %s credits to your bank account', number_format($amount))
            ];
        } catch (\Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Transaction failed'];
        }
    }

    /**
     * Withdraw credits from bank to ship
     *
     * @param int $shipId Player's ship ID
     * @param int $amount Amount to withdraw
     * @return array Result with success/error message
     */
    public function withdraw(int $shipId, int $amount): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Invalid withdrawal amount'];
        }

        // Get bank account
        $account = $this->getAccount($shipId);

        if (!$account) {
            return ['success' => false, 'error' => 'Account not found'];
        }

        if ($account['balance'] < $amount) {
            return ['success' => false, 'error' => 'Insufficient bank balance'];
        }

        // Perform transaction
        $this->db->beginTransaction();

        try {
            // Deduct from bank
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance - :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $shipId]
            );

            // Add to ship
            $this->db->execute(
                'UPDATE ships SET credits = credits + :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $shipId]
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => sprintf('Withdrawn %s credits from your bank account', number_format($amount))
            ];
        } catch (\Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Transaction failed'];
        }
    }

    /**
     * Transfer credits to another player
     *
     * @param int $fromShipId Sender's ship ID
     * @param int $toShipId Recipient's ship ID
     * @param int $amount Amount to transfer
     * @param float $paymentFee Payment fee percentage (0.05 = 5%)
     * @return array Result with success/error message
     */
    public function transfer(int $fromShipId, int $toShipId, int $amount, float $paymentFee): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Invalid transfer amount'];
        }

        if ($fromShipId === $toShipId) {
            return ['success' => false, 'error' => 'Cannot transfer to yourself'];
        }

        // Newbie protection: capped daily transfers between protected and non-protected accounts
        if ($this->protection) {
            $check = $this->protection->creditTransferAllowed($fromShipId, $toShipId, $amount);
            if (!$check['allowed']) {
                return ['success' => false, 'error' => $check['error']];
            }
        }

        // Calculate fee and total
        $fee = (int)round($amount * $paymentFee);
        $total = $amount + $fee;

        // Get sender's account
        $fromAccount = $this->getAccount($fromShipId);
        if (!$fromAccount || $fromAccount['balance'] < $total) {
            return ['success' => false, 'error' => 'Insufficient bank balance (including fee)'];
        }

        // Get recipient's account
        $toAccount = $this->getAccount($toShipId);
        if (!$toAccount) {
            return ['success' => false, 'error' => 'Recipient account not found'];
        }

        // Get recipient name
        $recipient = $this->db->fetchOne(
            'SELECT character_name FROM ships WHERE ship_id = :ship_id',
            ['ship_id' => $toShipId]
        );

        // Perform transaction
        $this->db->beginTransaction();

        try {
            // Lock the sender's account, then check the mule limits, so two requests at once cannot both pass the wait.
            $this->db->fetchOne('SELECT ship_id FROM ibank_accounts WHERE ship_id = :ship_id FOR UPDATE', ['ship_id' => $fromShipId]);
            if ($this->limits) {
                $limit = $this->limits->check($fromShipId, $amount, $toShipId, 0, (string)($recipient['character_name'] ?? ''));
                if (!$limit['allowed']) {
                    $this->db->rollback();
                    return ['success' => false, 'error' => $limit['error'], 'code' => $limit['code']];
                }
            }

            // Deduct from sender (amount + fee)
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance - :total WHERE ship_id = :ship_id',
                ['total' => $total, 'ship_id' => $fromShipId]
            );

            // Add to recipient (amount only, fee goes to the bank)
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance + :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $toShipId]
            );

            $this->db->execute(
                'INSERT INTO igb_transfers (from_ship, to_ship, amount) VALUES (:f, :t, :a)',
                ['f' => $fromShipId, 't' => $toShipId, 'a' => $amount]
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => sprintf(
                    'Transferred %s credits to %s (fee: %s credits)',
                    number_format($amount),
                    $recipient['character_name'],
                    number_format($fee)
                )
            ];
        } catch (\Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Transfer failed'];
        }
    }

    /**
     * Take out a loan
     *
     * @param int $shipId Player's ship ID
     * @param int $amount Loan amount
     * @param float $loanFactor One-time loan fee (0.10 = 10%)
     * @param float $loanLimit Maximum total loan (outstanding plus this one) as a fraction of net worth
     * @param int $minNetWorth Net worth used when the ship's score is lower
     * @return array Result with success/error message
     */
    public function takeLoan(int $shipId, int $amount, float $loanFactor, float $loanLimit, int $minNetWorth = self::DEFAULTS['min_net_worth']): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Invalid loan amount'];
        }

        // Get account
        $account = $this->getAccount($shipId);
        if (!$account) {
            return ['success' => false, 'error' => 'Account not found'];
        }

        // Net worth comes from the ship's score (credits, cargo, upgrades, devices, planets), with a floor for new players.
        $ship = $this->db->fetchOne(
            'SELECT credits, score FROM ships WHERE ship_id = :ship_id',
            ['ship_id' => $shipId]
        );
        if (!$ship) {
            return ['success' => false, 'error' => 'Ship not found'];
        }

        $maxLoan = self::calculateLoanLimit(self::netWorth((int)$ship['score'], $minNetWorth), $loanLimit);
        // The limit covers everything owed, so outstanding loans use part of it up.
        $available = max(0, $maxLoan - (int)$account['loan']);

        if ($amount > $available) {
            return [
                'success' => false,
                'error' => sprintf(
                    'Loan amount exceeds your limit (max: %s credits based on net worth, %s still available)',
                    number_format($maxLoan),
                    number_format($available)
                )
            ];
        }

        // Calculate fee
        $fee = (int)round($amount * $loanFactor);
        $netLoan = $amount - $fee;

        // Perform transaction
        $this->db->beginTransaction();

        try {
            // Add loan to account
            $this->db->execute(
                'UPDATE ibank_accounts SET loan = loan + :amount WHERE ship_id = :ship_id',
                ['amount' => $amount, 'ship_id' => $shipId]
            );

            // Add net amount to balance (after fee)
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance + :net WHERE ship_id = :ship_id',
                ['net' => $netLoan, 'ship_id' => $shipId]
            );

            $this->db->commit();

            return [
                'success' => true,
                'message' => sprintf(
                    'Loan approved! Received %s credits (fee: %s credits, total debt: %s credits)',
                    number_format($netLoan),
                    number_format($fee),
                    number_format($amount)
                )
            ];
        } catch (\Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Loan failed'];
        }
    }

    /**
     * Repay a loan
     *
     * @param int $shipId Player's ship ID
     * @param int $amount Amount to repay
     * @return array Result with success/error message
     */
    public function repayLoan(int $shipId, int $amount): array
    {
        if ($amount <= 0) {
            return ['success' => false, 'error' => 'Invalid repayment amount'];
        }

        // Get account
        $account = $this->getAccount($shipId);
        if (!$account) {
            return ['success' => false, 'error' => 'Account not found'];
        }

        if ($account['loan'] <= 0) {
            return ['success' => false, 'error' => 'No outstanding loan'];
        }

        // Cap repayment at loan amount
        $actualAmount = min($amount, (int)$account['loan']);

        if ($account['balance'] < $actualAmount) {
            return ['success' => false, 'error' => 'Insufficient bank balance'];
        }

        // Perform transaction
        $this->db->beginTransaction();

        try {
            // Deduct from balance
            $this->db->execute(
                'UPDATE ibank_accounts SET balance = balance - :amount WHERE ship_id = :ship_id',
                ['amount' => $actualAmount, 'ship_id' => $shipId]
            );

            // Reduce loan
            $this->db->execute(
                'UPDATE ibank_accounts SET loan = loan - :amount WHERE ship_id = :ship_id',
                ['amount' => $actualAmount, 'ship_id' => $shipId]
            );

            $this->db->commit();

            $remainingLoan = $account['loan'] - $actualAmount;

            return [
                'success' => true,
                'message' => sprintf(
                    'Repaid %s credits (remaining loan: %s credits)',
                    number_format($actualAmount),
                    number_format(max(0, $remainingLoan))
                )
            ];
        } catch (\Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'error' => 'Repayment failed'];
        }
    }

    /**
     * Calculate loan payment limit based on net worth
     *
     * @param int $netWorth Player's net worth
     * @param float $loanLimit Loan limit percentage
     * @return int Maximum loan amount
     */
    public static function calculateLoanLimit(int $netWorth, float $loanLimit): int
    {
        return max(0, (int)floor($netWorth * $loanLimit));
    }
}
