<?php
/** @var array $ship @var ?array $plot @var ?int $target @var int $maxHops */
$csrf = htmlspecialchars($session->getCsrfToken());
$kind = fn(array $s) => $s['starbase'] ? 'Starbase' : ($s['port_type'] !== 'none' ? ucfirst($s['port_type']) . ' port' : 'Empty space');
ob_start();
?>
<h2>Navigation Computer</h2>
<p style="color:#95a5a6; margin-bottom: 20px;">
    Plots the shortest warp route from your sector (<?= (int)$ship['sector'] ?>) to any sector up to <?= $maxHops ?> jumps away
    and flies it for you. The autopilot drops out of warp early if sector defences hit you, a hostile ship is waiting
    on the way, or you run out of turns. You have <?= number_format((int)$ship['turns']) ?> turns.
</p>

<form method="get" action="/navigation" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 25px;">
    <label for="nav-to" style="align-self:center;">Destination sector</label>
    <input id="nav-to" type="number" name="to" min="1" required value="<?= $target !== null ? (int)$target : '' ?>" style="width: 140px;">
    <button type="submit" class="btn">Plot course</button>
</form>

<?php if ($plot && !$plot['success']): ?>
    <div class="alert alert-error"><?= htmlspecialchars($plot['error']) ?></div>
<?php elseif ($plot): ?>
    <?php if ($plot['hops'] === 0): ?>
        <div class="alert alert-info">You are already in sector <?= (int)$plot['target'] ?>.</div>
    <?php else: ?>
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 20px;">
        <h3 style="margin-top:0;">Course to sector <?= (int)$plot['target'] ?></h3>
        <p>
            <strong><?= $plot['hops'] ?></strong> <?= $plot['hops'] === 1 ? 'jump' : 'jumps' ?> ·
            <strong><?= number_format($plot['turns_needed']) ?></strong> turns
            (<?= $plot['turns_per_hop'] ?> per jump for your ship) ·
            you have <?= number_format($plot['turns_available']) ?>
        </p>
        <?php if (!$plot['enough_turns']): ?>
            <p style="color:#e67e22;">You do not have enough turns for the whole trip; the autopilot will stop when they run out.</p>
        <?php endif; ?>
        <div class="table-wrapper">
        <table style="margin-bottom: 15px;">
            <thead><tr><th>Jump</th><th>Sector</th><th>Name</th><th>What is there</th></tr></thead>
            <tbody>
            <?php foreach ($plot['path'] as $i => $step): ?>
                <tr<?= $i === 0 ? ' style="opacity:.7"' : '' ?>>
                    <td><?= $i === 0 ? 'Start' : $i ?></td>
                    <td><a href="/galaxy?sector=<?= (int)$step['sector_id'] ?>"><?= (int)$step['sector_id'] ?></a></td>
                    <td><?= htmlspecialchars($step['name']) ?></td>
                    <td><?= htmlspecialchars($kind($step)) ?><?= $step['federation'] ? ' · <span style="color:#2ecc71;">Federation space</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <form method="post" action="/navigation/go">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="target" value="<?= (int)$plot['target'] ?>">
            <button type="submit" class="btn" <?= (int)$ship['turns'] < $plot['turns_per_hop'] ? 'disabled' : '' ?>>Engage autopilot</button>
        </form>
    </div>
    <?php endif; ?>
<?php endif; ?>

<div style="margin-top: 20px; display:flex; gap:10px; flex-wrap:wrap;">
    <a href="/main" class="btn">← Main</a>
    <a href="/galaxy" class="btn">Galaxy map</a>
    <a href="/scan/long-range" class="btn">Long-range scan</a>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
