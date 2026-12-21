<?php
// A rate as a percentage without trailing zeros: 0.0003 -> "0.03", 0.1 -> "10".
$pct = static fn(float $rate): string => rtrim(rtrim(number_format($rate * 100, 4, '.', ''), '0'), '.');
?>
<h2>💰 Intergalactic Bank (IGB)</h2>

<div class="stat-grid" style="margin-bottom: 30px;">
    <div class="stat-card">
        <div class="stat-label">Ship Credits</div>
        <div class="stat-value" style="color: #2ecc71;"><?= number_format((int)$ship['credits']) ?></div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Bank Balance</div>
        <div class="stat-value" style="color: #3498db;"><?= number_format((int)$account['balance']) ?></div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Outstanding Loan</div>
        <div class="stat-value" style="color: <?= $account['loan'] > 0 ? '#e74c3c' : '#95a5a6' ?>;">
            <?= number_format((int)$account['loan']) ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Total Assets</div>
        <div class="stat-value" style="color: #f39c12;">
            <?= number_format((int)$ship['credits'] + (int)$account['balance'] - (int)$account['loan']) ?>
        </div>
    </div>
</div>

<div style="margin-bottom: 25px; padding: 15px; background: rgba(52, 152, 219, 0.1); border-left: 4px solid #3498db; border-radius: 5px;">
    <h3 style="color: #3498db; margin: 0 0 10px 0;">Bank Information</h3>
    <ul style="margin: 0; padding-left: 20px; color: #e0e0e0; font-size: 14px;">
        <li style="margin-bottom: 5px;">Interest on deposits: <strong><?= $pct($bank['interest']) ?>%</strong> per tick</li>
        <li style="margin-bottom: 5px;">Interest on loans: <strong><?= $pct($bank['loan_interest']) ?>%</strong> per tick</li>
        <li style="margin-bottom: 5px;">Transfer fee: <strong><?= $pct($bank['transfer_fee']) ?>%</strong> of amount</li>
        <li style="margin-bottom: 5px;">Loan origination fee: <strong><?= $pct($bank['loan_fee']) ?>%</strong> of loan amount</li>
        <li style="margin-bottom: 5px;">Maximum loan: <strong><?= $pct($bank['loan_limit']) ?>%</strong> of net worth</li>
    </ul>
</div>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 30px;">
    <!-- Deposit Form -->
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <h3 style="color: #2ecc71; margin: 0 0 15px 0;">💵 Deposit</h3>
        <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
            Transfer credits from your ship to your bank account to earn interest.
        </p>
        <form action="/ibank/deposit" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <div style="margin-bottom: 15px;">
                <label for="f-amount" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Amount:</label>
                <input id="f-amount"
                    type="number"
                    name="amount"
                    min="1"
                    max="<?= (int)$ship['credits'] ?>"
                    value=""
                    placeholder="Enter amount"
                    required
                    style="width: 100%;"
                >
                <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                    Available: <?= number_format((int)$ship['credits']) ?> CR
                </small>
            </div>
            <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(46, 204, 113, 0.3); border-color: #2ecc71; color: #2ecc71;">
                Deposit Credits
            </button>
        </form>
    </div>

    <!-- Withdraw Form -->
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <h3 style="color: #3498db; margin: 0 0 15px 0;">💳 Withdraw</h3>
        <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
            Transfer credits from your bank account to your ship.
        </p>
        <form action="/ibank/withdraw" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <div style="margin-bottom: 15px;">
                <label for="f-amount-2" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Amount:</label>
                <input id="f-amount-2"
                    type="number"
                    name="amount"
                    min="1"
                    max="<?= (int)$account['balance'] ?>"
                    value=""
                    placeholder="Enter amount"
                    required
                    style="width: 100%;"
                >
                <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                    Available: <?= number_format((int)$account['balance']) ?> CR
                </small>
            </div>
            <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(52, 152, 219, 0.3); border-color: #3498db; color: #3498db;">
                Withdraw Credits
            </button>
        </form>
    </div>

    <!-- Transfer Form -->
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <h3 style="color: #9b59b6; margin: 0 0 15px 0;">📤 Transfer</h3>
        <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
            Transfer credits to another player's bank account.
        </p>
        <form action="/ibank/transfer" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <div style="margin-bottom: 10px;">
                <label for="f-recipient" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">To Player:</label>
                <input id="f-recipient"
                    type="text"
                    name="recipient"
                    placeholder="Player name"
                    required
                    style="width: 100%;"
                >
            </div>
            <div style="margin-bottom: 15px;">
                <label for="f-amount-3" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Amount:</label>
                <input id="f-amount-3"
                    type="number"
                    name="amount"
                    min="1"
                    max="<?= (int)$account['balance'] ?>"
                    value=""
                    placeholder="Enter amount"
                    required
                    style="width: 100%;"
                >
                <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                    Fee: <?= $pct($bank['transfer_fee']) ?>% (deducted from your balance)
                </small>
            </div>
            <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(155, 89, 182, 0.3); border-color: #9b59b6; color: #9b59b6;">
                Transfer Credits
            </button>
        </form>
    </div>
</div>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 30px;">
    <!-- Take Loan Form -->
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(230, 126, 34, 0.5);">
        <h3 style="color: #e67e22; margin: 0 0 15px 0;">💳 Take Loan</h3>
        <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
            Borrow credits from the bank. Interest accrues every tick.
        </p>
        <div style="background: rgba(230, 126, 34, 0.1); padding: 10px; border-radius: 5px; margin-bottom: 15px;">
            <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                <span style="color: #95a5a6; font-size: 12px;">Your Net Worth:</span>
                <span style="color: #e0e0e0; font-size: 12px;"><?= number_format($netWorth) ?> CR</span>
            </div>
            <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                <span style="color: #95a5a6; font-size: 12px;">Maximum Loan:</span>
                <span style="color: #e67e22; font-size: 12px; font-weight: bold;"><?= number_format($loanLimit) ?> CR</span>
            </div>
            <div style="display: flex; justify-content: space-between;">
                <span style="color: #95a5a6; font-size: 12px;">Available:</span>
                <span style="color: #2ecc71; font-size: 12px; font-weight: bold;"><?= number_format($availableLoan) ?> CR</span>
            </div>
        </div>
        <?php if ($availableLoan > 0): ?>
        <form action="/ibank/loan" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <div style="margin-bottom: 15px;">
                <label for="f-amount-4" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Loan Amount:</label>
                <input id="f-amount-4"
                    type="number"
                    name="amount"
                    min="1"
                    max="<?= $availableLoan ?>"
                    value=""
                    placeholder="Enter loan amount"
                    required
                    style="width: 100%;"
                >
                <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                    Origination fee: <?= $pct($bank['loan_fee']) ?>% (deducted from loan)
                </small>
            </div>
            <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(230, 126, 34, 0.3); border-color: #e67e22; color: #e67e22;">
                Request Loan
            </button>
        </form>
        <?php else: ?>
        <div class="alert alert-error" style="margin: 0;">
            You have reached your maximum loan limit.
        </div>
        <?php endif; ?>
    </div>

    <!-- Repay Loan Form -->
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(231, 76, 60, 0.5);">
        <h3 style="color: #e74c3c; margin: 0 0 15px 0;">💸 Repay Loan</h3>
        <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
            Pay down your outstanding loan to reduce interest charges.
        </p>
        <?php if ($account['loan'] > 0): ?>
        <div style="background: rgba(231, 76, 60, 0.1); padding: 10px; border-radius: 5px; margin-bottom: 15px;">
            <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
                <span style="color: #95a5a6; font-size: 12px;">Outstanding Loan:</span>
                <span style="color: #e74c3c; font-size: 12px; font-weight: bold;"><?= number_format((int)$account['loan']) ?> CR</span>
            </div>
            <div style="display: flex; justify-content: space-between;">
                <span style="color: #95a5a6; font-size: 12px;">Interest Rate:</span>
                <span style="color: #e0e0e0; font-size: 12px;"><?= $pct($bank['loan_interest']) ?>% per tick</span>
            </div>
        </div>
        <form action="/ibank/repay" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <div style="margin-bottom: 15px;">
                <label for="f-amount-5" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Repayment Amount:</label>
                <input id="f-amount-5"
                    type="number"
                    name="amount"
                    min="1"
                    max="<?= min((int)$account['balance'], (int)$account['loan']) ?>"
                    value=""
                    placeholder="Enter amount"
                    required
                    style="width: 100%;"
                >
                <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                    Max: <?= number_format(min((int)$account['balance'], (int)$account['loan'])) ?> CR
                </small>
            </div>
            <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(231, 76, 60, 0.3); border-color: #e74c3c; color: #e74c3c;">
                Repay Loan
            </button>
        </form>
        <?php else: ?>
        <div class="alert alert-info" style="margin: 0;">
            You have no outstanding loans.
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($planetCredits)):
    $pc = $planetCredits;
    $basePlanets = array_values(array_filter($pc['planets'], static fn(array $p): bool => $p['base']));
    $turnWord = static fn(int $n): string => $n . ($n === 1 ? ' turn' : ' turns');
?>
<div id="planet-credits" style="margin-bottom: 30px; background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(46, 204, 113, 0.4);">
    <h3 style="color: #2ecc71; margin: 0 0 10px 0;">🪐 Planet credits</h3>
    <p style="color: #95a5a6; font-size: 13px; margin-bottom: 15px;">
        Move credits between your own planets through the bank. Both planets need a base. Nothing goes to or from your bank account.
        The bank keeps <strong><?= $pct($pc['fee_pct'] / 100) ?>%</strong> of the credits moved (the target planet receives the rest), and
        a move costs <strong><?= $turnWord($pc['move_turns']) ?></strong>; a sweep costs <strong><?= $turnWord($pc['sweep_turns_per_10']) ?></strong>
        for every ten planets it takes from. You have <?= number_format($pc['turns']) ?> turns.
        <?php if ($pc['daily_cap'] > 0): ?>
        The bank moves at most <strong><?= number_format($pc['daily_cap']) ?></strong> credits (before the fee) per day for your ship;
        <strong><?= number_format((int)$pc['remaining_today']) ?></strong> left today.
        <?php endif; ?>
    </p>

    <?php if (empty($pc['planets'])): ?>
    <div class="alert alert-info" style="margin: 0;">You do not own any planets yet.</div>
    <?php else: ?>
    <table style="width: 100%; margin-bottom: 20px;">
        <caption style="text-align: left; color: #95a5a6; font-size: 13px; padding-bottom: 5px;">Your planets</caption>
        <thead>
            <tr>
                <th scope="col">Planet</th>
                <th scope="col">Sector</th>
                <th scope="col">Base</th>
                <th scope="col">Credits</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pc['planets'] as $p): ?>
            <tr>
                <th scope="row"><a href="/planet/<?= (int)$p['planet_id'] ?>"><?= htmlspecialchars($p['name']) ?></a></th>
                <td><?= (int)$p['sector'] ?></td>
                <td><?= $p['base'] ? 'Yes' : 'No' ?></td>
                <td><?= number_format($p['credits']) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <?php if (count($basePlanets) < 2): ?>
    <div class="alert alert-info" style="margin: 0;">You need at least two planets with a base to move credits between them.</div>
    <?php else: ?>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px;">
        <!-- Move Form -->
        <div style="padding: 15px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
            <h4 style="color: #2ecc71; margin: 0 0 10px 0;">Move</h4>
            <form action="/ibank/planet-move" method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <div style="margin-bottom: 10px;">
                    <label for="f-pc-from" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">From planet:</label>
                    <select id="f-pc-from" name="from_planet" required style="width: 100%;">
                        <?php foreach ($basePlanets as $p): ?>
                        <option value="<?= (int)$p['planet_id'] ?>"><?= htmlspecialchars($p['name']) ?> (sector <?= (int)$p['sector'] ?>, <?= number_format($p['credits']) ?> CR)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom: 10px;">
                    <label for="f-pc-to" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">To planet:</label>
                    <select id="f-pc-to" name="to_planet" required style="width: 100%;">
                        <?php foreach ($basePlanets as $i => $p): ?>
                        <option value="<?= (int)$p['planet_id'] ?>"<?= $i === 1 ? ' selected' : '' ?>><?= htmlspecialchars($p['name']) ?> (sector <?= (int)$p['sector'] ?>, <?= number_format($p['credits']) ?> CR)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom: 15px;">
                    <label for="f-pc-amount" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Amount (before the fee):</label>
                    <input id="f-pc-amount" type="number" name="amount" min="1" value="" placeholder="Enter amount" required style="width: 100%;">
                    <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                        Fee: <?= $pct($pc['fee_pct'] / 100) ?>% taken out of the amount, rounded up. Costs <?= $turnWord($pc['move_turns']) ?>.
                    </small>
                </div>
                <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(46, 204, 113, 0.3); border-color: #2ecc71; color: #2ecc71;">
                    Move Credits
                </button>
            </form>
        </div>

        <!-- Sweep Form -->
        <div style="padding: 15px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
            <h4 style="color: #3498db; margin: 0 0 10px 0;">Sweep</h4>
            <form action="/ibank/planet-sweep" method="post">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <div style="margin-bottom: 10px;">
                    <label for="f-pc-target" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Into planet:</label>
                    <select id="f-pc-target" name="to_planet" required style="width: 100%;">
                        <?php foreach ($basePlanets as $p): ?>
                        <option value="<?= (int)$p['planet_id'] ?>"><?= htmlspecialchars($p['name']) ?> (sector <?= (int)$p['sector'] ?>, <?= number_format($p['credits']) ?> CR)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="margin-bottom: 10px;">
                    <label for="f-pc-min" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Only planets holding at least (optional):</label>
                    <input id="f-pc-min" type="number" name="min" min="1" value="" placeholder="No minimum" style="width: 100%;">
                </div>
                <div style="margin-bottom: 15px;">
                    <label for="f-pc-max" style="color: #95a5a6; font-size: 13px; display: block; margin-bottom: 5px;">Take at most from each planet (optional):</label>
                    <input id="f-pc-max" type="number" name="max" min="1" value="" placeholder="Take everything" style="width: 100%;">
                    <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                        Takes from every other planet with a base; planets without one are skipped. Fee: <?= $pct($pc['fee_pct'] / 100) ?>%.
                        Costs <?= $turnWord($pc['sweep_turns_per_10']) ?> for every ten planets it takes from.<?= $pc['daily_cap'] > 0 ? ' It takes only what is left of the daily limit.' : '' ?>
                    </small>
                </div>
                <button type="submit" class="btn" style="width: 100%; margin: 0; background: rgba(52, 152, 219, 0.3); border-color: #3498db; color: #3498db;">
                    Sweep Credits
                </button>
            </form>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div style="margin-top: 30px; padding: 20px; background: rgba(230, 126, 34, 0.1); border-left: 4px solid #e67e22; border-radius: 5px;">
    <h3 style="color: #e67e22; margin: 0 0 10px 0;">⚠️ Important Notes</h3>
    <ul style="margin: 0; padding-left: 20px; color: #e0e0e0; font-size: 13px;">
        <li style="margin-bottom: 5px;">Interest on deposits and loans is calculated every game tick (scheduler update)</li>
        <li style="margin-bottom: 5px;">Transfers include a <?= $pct($bank['transfer_fee']) ?>% fee paid by the sender</li>
        <?php if ($bank['transfer_min_turns'] > 0): ?>
        <li style="margin-bottom: 5px;">Your account must have used at least <?= number_format($bank['transfer_min_turns']) ?> turns before it can send transfers</li>
        <?php endif; ?>
        <?php if ($bank['transfer_max_pct'] > 0): ?>
        <li style="margin-bottom: 5px;">One transfer may be at most <?= $pct($bank['transfer_max_pct']) ?>% of your net worth</li>
        <?php endif; ?>
        <?php if ($bank['transfer_wait_minutes'] > 0): ?>
        <li style="margin-bottom: 5px;">Wait <?= number_format($bank['transfer_wait_minutes']) ?> min between transfers<?php if ($bank['transfer_receiver_wait_minutes'] > 0): ?>, and <?= number_format($bank['transfer_receiver_wait_minutes']) ?> min between transfers to the same player<?php endif; ?></li>
        <?php elseif ($bank['transfer_receiver_wait_minutes'] > 0): ?>
        <li style="margin-bottom: 5px;">Wait <?= number_format($bank['transfer_receiver_wait_minutes']) ?> min between transfers to the same player</li>
        <?php endif; ?>
        <?php if (!empty($planetCredits)): ?>
        <li style="margin-bottom: 5px;">Moving credits between your planets costs a <?= $pct($planetCredits['fee_pct'] / 100) ?>% fee and turns, and both planets need a base</li>
        <?php endif; ?>
        <li style="margin-bottom: 5px;">New loans include a <?= $pct($bank['loan_fee']) ?>% origination fee deducted from the loan amount</li>
        <li style="margin-bottom: 5px;">Maximum loan is <?= $pct($bank['loan_limit']) ?>% of your net worth (based on score)</li>
        <li style="margin-bottom: 5px;">Loan interest is added to what you owe each tick, so repay early to keep the debt down</li>
    </ul>
</div>

<div style="margin-top: 20px;">
    <a href="/main" class="btn">← Back to Main</a>
    <a href="/status" class="btn">View Ship Status</a>
</div>
