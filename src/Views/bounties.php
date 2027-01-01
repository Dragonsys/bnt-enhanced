<?php
/** @var array $ship @var array $board @var array $onMe @var array $mine @var \BNT\Services\AlignmentRules $rules @var \BNT\Services\BountyService $bountyService @var ?int $igbBalance @var string $prefill */
$csrf = htmlspecialchars($session->getCsrfToken());
$min = (int)$rules->config('player_bounty_minimum', 10000);
$days = $bountyService->lifetimeDays();
$refund = $bountyService->refundPct();
$feePct = $bountyService->anonymousFeePct();
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, Y', strtotime($t))) : '';
?>
<h2>Bounty Board</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Bounties are paid to whoever destroys the target, if they are Neutral or better and not on the target's team.
    The Federation posts bounties on Wanted captains itself; those last as long as the captain stays Wanted.
</p>

<?php if ($onMe): ?>
<div class="alert alert-error" style="margin-bottom: 20px;">
    <strong>There is a price on your head:</strong> <?= number_format(array_sum(array_column($onMe, 'amount'))) ?> credits.
    <ul style="margin: 8px 0 0 18px;">
    <?php foreach ($onMe as $b): ?>
        <li><?= number_format($b['amount']) ?> cr from
            <?= $b['source'] === 'havens' ? 'the Havens (it grows with their score)' : ($b['source'] === 'federation' ? 'the Federation' : ($b['anonymous'] ? 'an anonymous captain' : htmlspecialchars((string)$b['placed_by_name']))) ?>
            <?= $b['expires_at'] ? ' &middot; expires ' . $when($b['expires_at']) : '' ?></li>
    <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<h3>Most wanted</h3>
<?php if (!$board): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">No open bounties. The galaxy is quiet, for now.</p>
<?php else: ?>
<div class="table-wrapper">
<table class="sortable" style="margin-bottom: 25px;">
    <thead><tr><th>Captain</th><th>Tier</th><th>Total</th><th>Federation</th><th>Players</th><th>Placed by</th><th>Last seen</th><th>Next expiry</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($board as $row): ?>
        <tr>
            <td><a href="/player/<?= (int)$row['target_id'] ?>"><?= htmlspecialchars($row['character_name']) ?></a>
                <?php if ($row['ship_name']): ?><small style="opacity:.7">(<?= htmlspecialchars((string)$row['ship_name']) ?>)</small><?php endif; ?></td>
            <td><?= htmlspecialchars($row['tier']) ?></td>
            <td style="color:#e74c3c;"><strong><?= number_format($row['total']) ?></strong></td>
            <td><?= $row['federation'] ? number_format($row['federation']) : '-' ?></td>
            <td><?= $row['player'] ? number_format($row['player']) : '-' ?></td>
            <td style="font-size: 13px;">
                <?php
                $who = array_map('htmlspecialchars', $row['placers']);
                if ($row['anonymous']) {
                    $who[] = $row['anonymous'] . ' anonymous';
                }
                if ($row['federation']) {
                    array_unshift($who, 'Federation');
                }
                echo implode(', ', $who);
                ?>
            </td>
            <td style="font-size: 13px;" data-sort-value="<?= $row['last_seen_at'] ? (int)strtotime((string)$row['last_seen_at']) : '' ?>"><?php if ($row['last_seen_sector'] !== null): ?>Sector <?= (int)$row['last_seen_sector'] ?>, <?= htmlspecialchars(date('M j H:i', strtotime((string)$row['last_seen_at']))) ?><?php else: ?>-<?php endif; ?></td>
            <td data-sort-value="<?= $row['expires_at'] ? (int)strtotime((string)$row['expires_at']) : '' ?>"><?= $row['expires_at'] ? $when($row['expires_at']) : '-' ?></td>
            <td><?php if ((int)$row['target_id'] !== (int)$ship['ship_id']): ?><a href="/bounties?target=<?= urlencode($row['character_name']) ?>#place">Add</a><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<h3 id="place">Place a bounty</h3>
<p style="color:#95a5a6; margin-bottom:10px;">
    Paid from your Intergalactic Bank balance<?= $igbBalance !== null ? ' (' . number_format($igbBalance) . ' cr)' : ' (you have no IGB account yet)' ?>.
    Minimum <?= number_format($min) ?> credits.
    <?php if ($days > 0): ?>
        A bounty that nobody claims expires after <?= $days ?> days and <?= $refund > 0 ? $refund . '% of it is paid back to your IGB account' : 'is not refunded' ?>.
    <?php else: ?>
        Bounties do not expire and are not refundable.
    <?php endif; ?>
    An anonymous bounty hides your name from everyone, the target included<?= $feePct > 0 ? ', for a ' . $feePct . '% fee on top' : '' ?>.
</p>
<form method="POST" action="/bounties" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 30px; align-items: center;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input aria-label="Captain name" type="text" name="target" placeholder="Captain name" required maxlength="50" value="<?= htmlspecialchars($prefill) ?>">
    <input aria-label="Bounty in credits" type="number" name="amount" placeholder="Amount" min="<?= $min ?>" required>
    <label><input type="checkbox" name="anonymous" value="1"> Anonymous<?= $feePct > 0 ? " (+{$feePct}%)" : '' ?></label>
    <button type="submit" class="btn" onclick="return confirm('Place this bounty? The credits leave your IGB account now<?= $days > 0 ? ($refund > 0 ? " and only {$refund}% comes back if it expires" : ' and do not come back if it expires') : ' and are not refundable' ?>.');">Place bounty</button>
</form>

<h3>Bounties you placed</h3>
<?php if (!$mine): ?>
    <p style="color:#95a5a6; margin-bottom: 25px;">You have not placed any bounties.</p>
<?php else: ?>
<div class="table-wrapper">
<table class="sortable" style="margin-bottom: 25px;">
    <thead><tr><th>Target</th><th>Amount</th><th>Placed</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($mine as $b): ?>
        <tr>
            <td><?= htmlspecialchars((string)$b['target_name']) ?><?= $b['anonymous'] ? ' <small style="opacity:.7">(anonymous)</small>' : '' ?></td>
            <td><?= number_format($b['amount']) ?></td>
            <td data-sort-value="<?= (int)strtotime((string)$b['created_at']) ?>"><?= $when($b['created_at']) ?></td>
            <td>
                <?php if ($b['state'] === 'claimed'): ?>
                    <span style="color:#2ecc71;">Claimed</span> by <?= htmlspecialchars((string)$b['claimed_by_name']) ?> on <?= $when($b['claimed_at']) ?>
                <?php elseif ($b['state'] === 'expired'): ?>
                    <span style="color:#95a5a6;">Expired</span><?= $b['expired_at'] ? ' on ' . $when($b['expired_at']) . ($b['refunded'] > 0 ? ', ' . number_format($b['refunded']) . ' cr refunded' : '') : ', refund pending' ?>
                <?php else: ?>
                    Open<?= $b['expires_at'] ? ' until ' . $when($b['expires_at']) : '' ?>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?= \BNT\Core\Html::sortableScript() ?>
<div style="margin-top: 20px;"><a href="/alignment" class="btn">← Alignment</a></div>
