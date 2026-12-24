<?php
/**
 * @var array $ship @var ?string $closedReason @var bool $isNpc @var ?array $overview @var \DateTimeImmutable $now
 */
$csrf = htmlspecialchars($session->getCsrfToken());
$until = static function (\DateTimeImmutable $at) use ($now): string {
    $secs = max(0, $at->getTimestamp() - $now->getTimestamp());
    $days = intdiv($secs, 86400);
    $hours = intdiv($secs % 86400, 3600);
    $mins = intdiv($secs % 3600, 60);
    if ($days > 0) {
        return $days . ' day' . ($days === 1 ? '' : 's') . ($hours > 0 ? ' ' . $hours . ' h' : '');
    }
    return $hours > 0 ? $hours . ' h ' . $mins . ' min' : max(1, $mins) . ' min';
};
$myId = (int)$ship['ship_id'];
?>
<h2>Lottery</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    The galaxy lottery has two draws: a weekly one every Monday at midnight and a mega draw at midnight on the 1st of each month
    (server time). A ticket costs a share of your score, so the richer you are, the more it costs; a mega ticket costs
    more than a weekly one. Most of what is paid goes into that draw's pot<?= $overview ? ' (' . (int)$overview['payout_pct'] . '%)' : '' ?>
    and the rest is gone from the economy. When a draw falls due, one sold ticket is picked at random and its captain takes the
    whole pot. Sometimes nobody wins, and then the pot is kept for the next draw of the same kind.
</p>

<?php if ($closedReason !== null): ?>
<div class="alert alert-info"><?= htmlspecialchars($closedReason) ?></div>
<?php elseif ($isNpc): ?>
<div class="alert alert-info">NPC ships take no part in the lottery.</div>
<?php else: ?>
<p style="margin-bottom: 20px;">You have <strong><?= number_format((int)$ship['credits']) ?></strong> credits. Ticket prices follow your score of
    <strong><?= number_format((int)($ship['score'] ?? 0)) ?></strong>.</p>

<div class="upgrade-grid">
<?php foreach ($overview['kinds'] as $kind => $d): ?>
    <div class="upgrade-card">
        <div class="upgrade-head">
            <h3 class="upgrade-name"><?= htmlspecialchars($d['label']) ?></h3>
            <p class="upgrade-desc"><?= $kind === 'mega' ? 'Drawn on the 1st of every month.' : 'Drawn every Monday.' ?></p>
        </div>
        <p style="margin: 0 0 6px;">Pot: <strong><?= number_format($d['pot']) ?> credits</strong></p>
        <p style="margin: 0 0 6px;">Next draw: <strong><?= htmlspecialchars($d['draws_at']->format('D j M Y, H:i')) ?></strong>
            (in <?= htmlspecialchars($until($d['draws_at'])) ?>)</p>
        <p style="margin: 0 0 6px;">Ticket price for you: <strong><?= number_format($d['price']) ?> credits</strong></p>
        <p style="margin: 0 0 6px;">Your tickets: <strong><?= (int)$d['held'] ?></strong> of <?= (int)$d['max'] ?> allowed
            (<?= number_format($d['tickets_sold']) ?> sold so far)</p>
        <?php if ($d['room'] > 0): ?>
        <form method="post" action="/lottery/buy" style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin: 0;">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="kind" value="<?= htmlspecialchars($kind) ?>">
            <input aria-label="Number of <?= htmlspecialchars(strtolower($d['label'])) ?> tickets" type="number" name="quantity" value="1" min="1" max="<?= (int)$d['room'] ?>" required style="width: 80px;">
            <button type="submit" class="btn">Buy tickets</button>
        </form>
        <?php else: ?>
        <p style="margin: 0;"><strong>You hold the most tickets allowed in this draw.</strong></p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>

<h3>Recent draws</h3>
<?php if (!$overview['recent']): ?>
<div class="alert alert-info">No draw with tickets sold has been held yet.</div>
<?php else: ?>
<table>
    <thead><tr><th scope="col">Draw</th><th scope="col">Date</th><th scope="col">Tickets sold</th><th scope="col">Result</th></tr></thead>
    <tbody>
    <?php foreach ($overview['recent'] as $r): ?>
        <tr>
            <td><?= htmlspecialchars($r['label']) ?></td>
            <td><?= htmlspecialchars($r['drawn_at']->format('j M Y')) ?></td>
            <td><?= number_format($r['tickets_sold']) ?></td>
            <td>
            <?php if ($r['winner_name'] !== null): ?>
                <?= htmlspecialchars($r['winner_name']) ?><?= $r['winner_ship_id'] === $myId ? ' (you)' : '' ?> won <?= number_format($r['prize']) ?> credits
            <?php else: ?>
                No winner; the pot of <?= number_format($r['pot']) ?> credits carries over
            <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php endif; ?>
