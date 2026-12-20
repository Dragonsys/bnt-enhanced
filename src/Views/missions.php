<?php
/**
 * @var array $ship @var bool $enabled @var bool $available @var list<array> $missions @var bool $isNpc @var int[] $multipliers
 */
$csrf = htmlspecialchars($session->getCsrfToken());
$claimable = 0;
foreach ($missions as $m) {
    foreach ($m['tiers'] as $t) {
        $claimable += $t['claimable'] ? 1 : 0;
    }
}
?>
<h2>Missions</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Long-term goals that pay credits once. Every mission has three tiers: the first pays the amount shown, the second
    <?= (int)($multipliers[1] ?? 3) ?> times it and the third <?= (int)($multipliers[2] ?? 10) ?> times it. The next tier opens when you have claimed the one before it,
    and your progress carries over, so you may be able to claim it at once. Missions start over with every new round.
</p>

<?php if (!$enabled): ?>
<div class="alert alert-info">Missions are switched off on this server.</div>
<?php elseif (!$available): ?>
<div class="alert alert-info">Missions are not ready yet: the server admin has to apply the database update <code>add_missions</code> in Admin &rarr; Database.</div>
<?php elseif ($isNpc): ?>
<div class="alert alert-info">NPC ships take no part in missions.</div>
<?php else: ?>
<p style="margin-bottom: 20px;"><?= $claimable > 0
    ? '<strong>' . $claimable . '</strong> ' . ($claimable === 1 ? 'reward is' : 'rewards are') . ' ready to claim.'
    : 'Nothing to claim right now.' ?></p>

<div class="upgrade-grid">
<?php foreach ($missions as $m): ?>
    <?php $open = null; foreach ($m['tiers'] as $t) { if ($t['state'] === 'open') { $open = $t; } } ?>
    <div class="upgrade-card">
        <div class="upgrade-head">
            <h3 class="upgrade-name"><?= htmlspecialchars($m['name']) ?></h3>
            <p class="upgrade-desc"><?= htmlspecialchars($m['text']) ?></p>
        </div>

        <?php if ($open !== null): ?>
        <p style="margin: 0 0 6px;">
            Tier <?= (int)$open['tier'] ?> of <?= count($m['tiers']) ?>:
            <strong><?= number_format($m['value']) ?></strong> of <strong><?= number_format($open['goal']) ?></strong> <?= htmlspecialchars($m['unit']) ?>
        </p>
        <progress value="<?= (int)$open['progress'] ?>" max="<?= (int)$open['goal'] ?>" style="width: 100%;"
            aria-label="<?= htmlspecialchars($m['name']) ?> tier <?= (int)$open['tier'] ?> progress"><?= (int)$open['progress'] ?> of <?= (int)$open['goal'] ?></progress>
        <p style="margin: 8px 0;">Reward: <strong><?= number_format($open['reward']) ?> credits</strong></p>
        <?php if ($open['claimable']): ?>
        <form method="post" action="/missions/claim" style="margin: 0 0 10px;">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="mission" value="<?= htmlspecialchars($m['key']) ?>">
            <button type="submit" class="btn">Claim <?= number_format($open['reward']) ?> credits</button>
        </form>
        <?php endif; ?>
        <?php else: ?>
        <p style="margin: 0 0 10px;"><strong>All tiers claimed.</strong> <?= number_format($m['value']) ?> <?= htmlspecialchars($m['unit']) ?> so far.</p>
        <?php endif; ?>

        <table style="margin-top: 6px;">
            <thead><tr><th scope="col">Tier</th><th scope="col">Goal</th><th scope="col">Reward</th><th scope="col">Status</th></tr></thead>
            <tbody>
            <?php foreach ($m['tiers'] as $t): ?>
                <tr>
                    <th scope="row"><?= (int)$t['tier'] ?></th>
                    <td><?= number_format($t['goal']) ?></td>
                    <td><?= number_format($t['reward']) ?></td>
                    <td><?= $t['state'] === 'claimed' ? 'Claimed' : ($t['state'] === 'open' ? ($t['claimable'] ? 'Ready to claim' : 'In progress') : 'Locked') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endforeach; ?>
</div>
<?php endif; ?>
