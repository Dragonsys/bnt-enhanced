<?php
$title = htmlspecialchars($team['team_name']) . ' - BlackNova Traders';
$showHeader = true;
ob_start();
?>

<h2><?= htmlspecialchars($team['team_name']) ?></h2>

<div class="alert alert-info">
    Founded by <?= htmlspecialchars($team['founder_name'] ?? 'Unknown') ?> |
    Created: <?= date('Y-m-d', strtotime($team['created_date'])) ?>
    <?php if ($isMember): ?>
        | <span style="color: #2ecc71;">✓ You are a member</span>
    <?php endif; ?>
</div>

<?php if ($isMember && !empty($team['notes'])): ?>
<div style="background: rgba(241, 196, 15, 0.08); padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid rgba(241, 196, 15, 0.3);">
    <strong style="color: #f1c40f;">Team notes</strong>
    <p style="color: #e0e0e0; margin: 5px 0 0 0;"><?= nl2br(htmlspecialchars($team['notes'])) ?></p>
</div>
<?php endif; ?>

<?php if (!empty($team['description'])): ?>
<div style="background: rgba(15, 76, 117, 0.2); padding: 15px; border-radius: 8px; margin-bottom: 20px;">
    <p style="color: #e0e0e0;"><?= nl2br(htmlspecialchars($team['description'])) ?></p>
</div>
<?php endif; ?>

<!-- Team Statistics -->
<h3>Team Statistics</h3>
<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Members</div>
        <div class="stat-value"><?= number_format((int)$statistics['member_count']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Credits</div>
        <div class="stat-value"><?= number_format((int)$statistics['total_credits']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Fighters</div>
        <div class="stat-value"><?= number_format((int)$statistics['total_fighters']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Planets Owned</div>
        <div class="stat-value"><?= number_format((int)$statistics['planet_count']) ?></div>
    </div>
    <?php if ($isMember && $treasuryOn): ?>
    <div class="stat-card">
        <div class="stat-label">Team Treasury</div>
        <div class="stat-value"><?= number_format((int)$statistics['treasury']) ?></div>
    </div>
    <?php endif; ?>
    <div class="stat-card">
        <div class="stat-label">Average Turns</div>
        <div class="stat-value"><?= number_format((float)$statistics['avg_turns'], 1) ?></div>
    </div>
</div>

<!-- Team Members -->
<h3 style="margin-top: 30px;">Team Members</h3>
<table>
    <thead>
        <tr>
            <th>Name</th>
            <th>Credits</th>
            <th>Fighters</th>
            <th>Turns</th>
            <th>Sector</th>
            <?php if ($isFounder): ?>
            <th>Actions</th>
            <?php endif; ?>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($members as $member): ?>
        <tr>
            <td>
                <?= htmlspecialchars($member['character_name']) ?>
                <?php if ($member['ship_id'] == $team['founder_id']): ?>
                    <span style="color: #f39c12; font-size: 12px;">⭐ Founder</span>
                <?php endif; ?>
                <?php if ($member['ship_id'] == $ship['ship_id']): ?>
                    <span style="color: #2ecc71; font-size: 12px;">(You)</span>
                <?php endif; ?>
            </td>
            <td><?= number_format($member['credits']) ?></td>
            <td><?= number_format($member['ship_fighters']) ?></td>
            <td><?= number_format($member['turns']) ?></td>
            <td><?= (int)$member['sector'] ?></td>
            <?php if ($isFounder && $member['ship_id'] != $ship['ship_id']): ?>
            <td>
                <form action="/teams/members/<?= (int)$member['ship_id'] ?>/kick" method="post"
                      onsubmit="return confirm('Kick <?= htmlspecialchars($member['character_name']) ?> from the team?');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <button type="submit" class="btn" style="padding: 5px 10px; background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">
                        Kick
                    </button>
                </form>
            </td>
            <?php elseif ($isFounder): ?>
            <td>-</td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<?php if ($isMember && $treasuryOn): ?>
<!-- Team Treasury -->
<h3 id="treasury" style="margin-top: 30px;">Team Treasury</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 20px;">
    <p style="margin: 0 0 15px 0;">
        Balance: <strong style="color: #f1c40f; font-size: 20px;"><?= number_format((int)$team['team_credits']) ?></strong> credits.
        You have <?= number_format((int)$ship['credits']) ?> credits on your ship.
    </p>
    <p style="color: #95a5a6; margin: 0 0 15px 0; font-size: 14px;">
        Any member can pay in from the credits on their ship. A deposit counts as a transfer: it meets the same limits as a bank transfer (turns played, a share of your net worth, waits between transfers).
        <?php if ($isFounder): ?>
            As founder you can withdraw any amount.
        <?php elseif ((int)$team['member_withdraw_limit'] > 0): ?>
            Members can withdraw up to <?= number_format((int)$team['member_withdraw_limit']) ?> credits a day; you have <?= number_format($allowance) ?> left today.
        <?php else: ?>
            Only the founder can withdraw.
        <?php endif; ?>
        If the team is disbanded, the balance goes to the founder.
    </p>
    <div style="display: flex; gap: 20px; flex-wrap: wrap;">
        <form action="/teams/treasury/deposit" method="post" style="display: flex; gap: 8px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input aria-label="Credits to deposit" type="number" name="amount" min="1" max="<?= (int)$ship['credits'] ?>" placeholder="Amount" required style="width: 160px;">
            <button type="submit" class="btn">Deposit</button>
        </form>
        <?php if ($allowance > 0): ?>
        <form action="/teams/treasury/withdraw" method="post" style="display: flex; gap: 8px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input aria-label="Credits to withdraw" type="number" name="amount" min="1" max="<?= $allowance ?>" placeholder="Amount" required style="width: 160px;">
            <button type="submit" class="btn">Withdraw</button>
        </form>
        <?php endif; ?>
    </div>
    <?php if ($isFounder): ?>
    <form action="/teams/treasury/limit" method="post" style="display: flex; gap: 8px; align-items: center; margin-top: 15px; flex-wrap: wrap;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <label for="treasury-limit">Daily withdrawal limit for members (0 = founder only):</label>
        <input id="treasury-limit" type="number" name="limit" min="0" value="<?= (int)$team['member_withdraw_limit'] ?>" style="width: 160px;">
        <button type="submit" class="btn">Set limit</button>
    </form>
    <?php endif; ?>

    <?php if ($treasuryTotals): ?>
    <h4 style="margin: 20px 0 10px 0;">Contributions</h4>
    <table>
        <thead><tr><th>Member</th><th>Deposited</th><th>Withdrawn</th></tr></thead>
        <tbody>
        <?php foreach ($members as $member): $t = $treasuryTotals[(int)$member['ship_id']] ?? ['deposited' => 0, 'withdrawn' => 0]; ?>
            <tr>
                <td><?= htmlspecialchars($member['character_name']) ?></td>
                <td><?= number_format($t['deposited']) ?></td>
                <td><?= number_format($t['withdrawn']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <?php if ($treasuryLog): ?>
    <h4 style="margin: 20px 0 10px 0;">Recent activity</h4>
    <table>
        <thead><tr><th>When</th><th>Member</th><th>Action</th><th>Amount</th><th>Balance after</th></tr></thead>
        <tbody>
        <?php foreach ($treasuryLog as $entry): ?>
            <tr>
                <td><?= date('Y-m-d H:i', strtotime((string)$entry['created_at'])) ?></td>
                <td><?= htmlspecialchars((string)($entry['character_name'] ?? 'Former member')) ?></td>
                <td><?= ['deposit' => 'Deposit', 'withdraw' => 'Withdrawal', 'limit' => 'Set member limit', 'disband_payout' => 'Paid out on disband'][$entry['action']] ?? htmlspecialchars($entry['action']) ?></td>
                <td style="color: <?= $entry['action'] === 'deposit' ? '#2ecc71' : ($entry['action'] === 'limit' ? '#95a5a6' : '#e74c3c') ?>;">
                    <?= $entry['action'] === 'deposit' ? '+' : ($entry['action'] === 'limit' ? '' : '-') ?><?= number_format($entry['amount']) ?>
                </td>
                <td><?= number_format($entry['balance_after']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isMember): ?>
<!-- Team Communication -->
<h3 style="margin-top: 30px;">Team Messages</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 20px;">
    <form action="/teams/<?= (int)$team['team_id'] ?>/messages" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <textarea aria-label="Send a message to your team" name="message" rows="3" placeholder="Send a message to your team..." required maxlength="1000" style="margin-bottom: 10px;"></textarea>
        <button type="submit" class="btn">Post Message</button>
    </form>
</div>

<?php if (!empty($messages)): ?>
<div style="background: rgba(22, 33, 62, 0.8); padding: 20px; border-radius: 8px; max-height: 400px; overflow-y: auto;">
    <?php foreach ($messages as $msg): ?>
    <div style="margin-bottom: 15px; padding-bottom: 15px; border-bottom: 1px solid rgba(52, 152, 219, 0.2);">
        <div style="display: flex; justify-content: space-between; margin-bottom: 5px;">
            <strong style="color: #3498db;"><?= htmlspecialchars($msg['character_name']) ?></strong>
            <span style="color: #7f8c8d; font-size: 12px;"><?= date('Y-m-d H:i', strtotime($msg['created_date'])) ?></span>
        </div>
        <div style="color: #e0e0e0;"><?= nl2br(htmlspecialchars($msg['message'])) ?></div>
    </div>
    <?php endforeach; ?>
</div>
<?php else: ?>
<p style="color: #7f8c8d; text-align: center; padding: 20px;">No messages yet. Be the first to post!</p>
<?php endif; ?>
<?php endif; ?>

<?php if ($isFounder): ?>
<!-- Founder Controls -->
<h3 style="margin-top: 30px;">Founder Controls</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 20px;">
    <!-- Invite Player -->
    <h4>Invite Player</h4>
    <form action="/teams/<?= (int)$team['team_id'] ?>/invite" method="post" style="margin-bottom: 30px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <div style="display: flex; gap: 10px;">
            <input aria-label="Player name" type="text" name="player_name" placeholder="Player name" required style="flex: 1;">
            <button type="submit" class="btn">Send Invitation</button>
        </div>
    </form>

    <?php if (!empty($pendingInvitations)): ?>
    <h4>Pending Invitations</h4>
    <table style="margin-bottom: 30px;">
        <thead>
            <tr>
                <th>Player</th>
                <th>Date Sent</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($pendingInvitations as $inv): ?>
            <tr>
                <td><?= htmlspecialchars($inv['invitee_name']) ?></td>
                <td><?= date('Y-m-d H:i', strtotime($inv['created_date'])) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <!-- Update Team Settings -->
    <h4>Update Team Settings</h4>
    <form action="/teams/<?= (int)$team['team_id'] ?>/update" method="post" style="margin-bottom: 30px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <div style="margin-bottom: 15px;">
            <label for="f-description" style="display: block; margin-bottom: 5px;">Description (public):</label>
            <textarea id="f-description" name="description" rows="3"><?= htmlspecialchars($team['description']) ?></textarea>
        </div>
        <div style="margin-bottom: 15px;">
            <label for="f-team-desc" style="display: block; margin-bottom: 5px;">Team Notes (members only):</label>
            <textarea id="f-team-desc" name="team_desc" rows="3"><?= htmlspecialchars($team['notes'] ?? '') ?></textarea>
        </div>
        <button type="submit" class="btn">Update Settings</button>
    </form>

    <!-- Disband Team -->
    <h4 style="color: #e74c3c;">Danger Zone</h4>
    <form action="/teams/<?= (int)$team['team_id'] ?>/disband" method="post"
          onsubmit="return confirm('Are you sure you want to disband this team?<?= (int)$team['team_credits'] > 0 ? ' The treasury (' . number_format((int)$team['team_credits']) . ' credits) will be paid to you.' : '' ?> This action cannot be undone!');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">
            Disband Team
        </button>
    </form>
</div>
<?php endif; ?>

<div style="margin-top: 30px;">
    <a href="/teams" class="btn">Back to Teams</a>
    <?php if ($isMember && !$isFounder): ?>
    <form action="/teams/leave" method="post" style="display: inline;"
          onsubmit="return confirm('Are you sure you want to leave this team?');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">
            Leave Team
        </button>
    </form>
    <?php elseif ($isFounder && count($members) == 1): ?>
    <form action="/teams/leave" method="post" style="display: inline;"
          onsubmit="return confirm('As the only member, leaving will disband the team. Continue?');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">
            Leave &amp; Disband Team
        </button>
    </form>
    <?php endif; ?>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
