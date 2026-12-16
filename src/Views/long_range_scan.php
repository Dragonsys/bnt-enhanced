<?php
/** @var array $ship @var ?array $scan @var int $range @var int $cost */
$csrf = htmlspecialchars($session->getCsrfToken());
ob_start();
?>
<h2>Long-Range Scan</h2>
<p style="color:#95a5a6; margin-bottom: 20px;">
    Sweeps every sector up to <?= $range ?> <?= $range === 1 ? 'jump' : 'jumps' ?> from your position for ports, planets, ships
    and deployed defences. Better sensors reach further, and ships cloaked beyond your sensors stay hidden.
    A scan costs <?= $cost ?> <?= $cost === 1 ? 'turn' : 'turns' ?>; you have <?= number_format((int)$ship['turns']) ?>.
</p>
<?php if (!empty($scan['blind'])): ?>
<p class="scan-blind-note">Blind Navigation: your scanner reaches one jump less, and shows no ports in sectors you have not charted. Visit a sector, or launch a survey probe, to chart it.</p>
<?php endif; ?>
<form method="post" action="/scan/long-range" style="margin-bottom: 25px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <button type="submit" class="btn">Run long-range scan</button>
</form>

<?php if ($scan): ?>
    <h3>Scan from sector <?= (int)$scan['origin'] ?></h3>
    <p style="color:#95a5a6;">
        <?= count($scan['sectors']) ?> sectors within <?= (int)$scan['range'] ?> jumps ·
        taken <?= htmlspecialchars(date('M j, H:i', strtotime($scan['at']))) ?> (<?= htmlspecialchars(\BNT\Services\KnownPorts::ago($scan['at'])) ?>)
        <?= (int)$scan['origin'] !== (int)$ship['sector'] ? ' · <span style="color:#e67e22;">you have moved since</span>' : '' ?>
    </p>
    <?php if (!$scan['sectors']): ?>
        <p>No sectors in range.</p>
    <?php else: ?>
    <div class="table-wrapper">
    <table>
        <thead><tr><th>Jumps</th><th>Sector</th><th>Port</th><th>Planets</th><th>Ships</th><th>Defences</th><th>Links</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($scan['sectors'] as $s): ?>
            <tr>
                <td><?= (int)$s['jumps'] ?></td>
                <td>
                    <a href="/galaxy?sector=<?= (int)$s['sector_id'] ?>"><?= (int)$s['sector_id'] ?></a>
                    <?php if ($s['name'] !== ''): ?><small style="opacity:.7"><?= htmlspecialchars($s['name']) ?></small><?php endif; ?>
                    <?php if ($s['federation']): ?><br><small style="color:#2ecc71;">Federation space</small><?php endif; ?>
                    <?php if ($s['beacon'] !== ''): ?><br><small title="Beacon">📡 <?= htmlspecialchars($s['beacon']) ?></small><?php endif; ?>
                </td>
                <td><?= isset($s['charted']) && !$s['charted'] ? '<span class="nav-unexplored">unknown</span>' : ($s['starbase'] ? '<span style="color:#2ecc71;">Starbase</span>' : ($s['port_type'] !== 'none' ? htmlspecialchars(ucfirst($s['port_type'])) : '-')) ?>
                    <?php if ($s['port_type'] !== 'none' || $s['starbase']): ?><br><small style="color:<?= !empty($s['prices_stale']) ? '#7f8c8d' : '#95a5a6' ?>;"><?= !empty($s['prices_ago'])
                        ? '<a href="/known-ports#port-' . (int)$s['sector_id'] . '">your prices ' . htmlspecialchars($s['prices_ago']) . '</a>' : 'no prices yet' ?></small><?php endif; ?></td>
                <td><?= $s['planets'] ?: '-' ?></td>
                <td><?= $s['ships'] ? '<strong>' . $s['ships'] . '</strong>' : '-' ?></td>
                <td><?= $s['defended'] ? '<span style="color:#e74c3c;">Yes</span>' : '-' ?></td>
                <td><?= (int)$s['links'] ?></td>
                <td><a href="/navigation?to=<?= (int)$s['sector_id'] ?>">Plot course</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
<?php endif; ?>

<div style="margin-top: 20px; display:flex; gap:10px; flex-wrap:wrap;">
    <a href="/scan" class="btn">← Sector scan</a>
    <a href="/navigation" class="btn">Navigation computer</a>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
