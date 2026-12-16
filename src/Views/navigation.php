<?php
/** @var array $ship @var ?array $plot @var ?int $target @var int $maxHops @var bool $realspaceOn @var ?array $jump */
$csrf = htmlspecialchars($session->getCsrfToken());
$kind = fn(array $s) => $s['starbase'] ? 'Starbase' : ($s['port_type'] !== 'none' ? ucfirst($s['port_type']) . ' port' : 'Empty space');
ob_start();
?>
<h2>Navigation Computer</h2>
<p style="color:#95a5a6; margin-bottom: 20px;">
    Plots the shortest warp route from your sector (<?= (int)$ship['sector'] ?>) to any sector up to <?= $maxHops ?> jumps away
    and flies it for you. The autopilot drops out of warp early if sector defences hit you, a hostile ship is waiting
    on the way, or you run out of turns. You have <?= number_format((int)$ship['turns']) ?> turns.
    <?php if ($realspaceOn): ?>
    Or skip the warp links: a <strong>realspace jump</strong> flies straight to any sector, for turns set by the distance
    and your engines, paid up front. You arrive to whatever waits there, exactly as by warp.
    <?php endif; ?>
</p>

<form method="get" action="/navigation" style="display:flex; gap:10px; flex-wrap:wrap; margin-bottom: 25px;">
    <label for="nav-to" style="align-self:center;">Destination sector</label>
    <input id="nav-to" type="number" name="to" min="1" required value="<?= $target !== null ? (int)$target : '' ?>" style="width: 140px;">
    <button type="submit" class="btn">Plot course</button>
</form>

<?php if ($jump && $jump['success']): ?>
    <div style="background: rgba(142, 68, 173, 0.18); padding: 20px; border-radius: 8px; margin-bottom: 20px;" id="realspace-quote">
        <h3 style="margin-top:0;">Realspace jump to sector <?= (int)$jump['target'] ?></h3>
        <p>
            <strong><?= number_format($jump['distance'], 1) ?></strong> light-years ·
            <strong><?= number_format($jump['turns_needed']) ?></strong> turns
            (your engines make <?= number_format($jump['speed'], 1) ?> light-years a turn) ·
            you have <?= number_format($jump['turns_available']) ?>
            <?php if ($jump['scoop_energy'] > 0): ?>· your fuel scoop gathers up to <?= number_format($jump['scoop_energy']) ?> energy<?php endif; ?>
        </p>
        <?php if ($plot && $plot['success'] && $plot['hops'] > 0): ?>
            <p style="color:#95a5a6;"><?= $jump['turns_needed'] < $plot['turns_needed'] ? 'Cheaper than' : ($jump['turns_needed'] === $plot['turns_needed'] ? 'The same as' : 'Dearer than') ?>
                the warp route below (<?= number_format($plot['turns_needed']) ?> turns).</p>
        <?php endif; ?>
        <?php if (!$jump['enough_turns']): ?>
            <p style="color:#e67e22;">You do not have enough turns for this jump.</p>
        <?php endif; ?>
        <?php $hazardItems = !empty($jump['hazards']) ? \BNT\Services\HazardSummary::banner([$jump['hazards']], (int)$jump['target']) : []; include __DIR__ . '/hazard_summary.php'; ?>
        <form method="post" action="/navigation/realspace">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="target" value="<?= (int)$jump['target'] ?>">
            <button type="submit" class="btn" <?= $jump['enough_turns'] ? '' : 'disabled' ?>>Jump through realspace</button>
        </form>
    </div>
<?php elseif ($jump): ?>
    <div class="alert alert-error"><?= htmlspecialchars($jump['error']) ?></div>
<?php endif; ?>

<?php if ($plot && !$plot['success'] && !($jump && $jump['success'])): ?>
    <div class="alert alert-error"><?= htmlspecialchars($plot['error']) ?></div>
<?php elseif ($plot && !$plot['success']): ?>
    <div class="alert alert-info"><?= htmlspecialchars($plot['error']) ?>; a realspace jump still gets you there.</div>
<?php elseif ($plot): ?>
    <?php if ($plot['hops'] === 0): ?>
        <div class="alert alert-info">You are already in sector <?= (int)$plot['target'] ?>.</div>
    <?php else: ?>
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 20px;">
        <h3 style="margin-top:0;">Course to sector <?= (int)$plot['target'] ?></h3>
        <p>
            <strong><?= $plot['hops'] ?></strong> <?= $plot['hops'] === 1 ? 'jump' : 'jumps' ?> ·
            <strong><?= number_format($plot['turns_needed']) ?></strong> turns
            (<?= rtrim(rtrim(number_format((float)$plot['turns_per_hop'], 2), '0'), '.') ?> per jump for your ship) ·
            you have <?= number_format($plot['turns_available']) ?>
        </p>
        <?php if (!empty($plot['blind'])): ?>
            <p class="nav-unexplored">Blind Navigation: this course uses only the warp links you know<?= array_filter($plot['path'], fn($step) => !empty($step['unexplored'])) ? '; the last sector is one you have not explored yet' : '' ?>.</p>
        <?php endif; ?>
        <?php if (!$plot['enough_turns']): ?>
            <p style="color:#e67e22;">You do not have enough turns for the whole trip; the autopilot will stop when they run out.</p>
        <?php endif; ?>
        <?php
        // The hazards on the way (a hazard anywhere on the route, or a note about the destination).
        $routeHazards = array_filter(array_map(fn($step) => $step['hazards'] ?? null, $plot['path']));
        $hazardItems = \BNT\Services\HazardSummary::banner($routeHazards, (int)$plot['target']);
        include __DIR__ . '/hazard_summary.php';
        ?>
        <div class="table-wrapper">
        <table style="margin-bottom: 15px;">
            <thead><tr><th>Jump</th><th>Sector</th><th>Name</th><th>What is there</th></tr></thead>
            <tbody>
            <?php foreach ($plot['path'] as $i => $step): ?>
                <tr<?= $i === 0 ? ' style="opacity:.7"' : '' ?>>
                    <td><?= $i === 0 ? 'Start' : $i ?></td>
                    <td><a href="/galaxy?sector=<?= (int)$step['sector_id'] ?>"><?= (int)$step['sector_id'] ?></a></td>
                    <td><?= htmlspecialchars($step['name']) ?></td>
                    <td><?= !empty($step['unexplored']) ? '<span class="nav-unexplored">Unexplored</span>' : htmlspecialchars($kind($step)) ?><?= $step['federation'] ? ' · <span style="color:#2ecc71;">Federation space</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <form method="post" action="/navigation/go">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="target" value="<?= (int)$plot['target'] ?>">
            <button type="submit" class="btn" <?= (int)$ship['turns'] < $plot['turns_first_hop'] ? 'disabled' : '' ?>>Engage autopilot</button>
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
