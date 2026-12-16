<?php
$title = 'My Planets - BlackNova Traders';
$showHeader = true;
ob_start();
?>

<h2>My Planets</h2>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Total Planets</div>
        <div class="stat-value"><?= count($planets) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Colonists</div>
        <div class="stat-value"><?= number_format($totals['colonists']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Fighters</div>
        <div class="stat-value"><?= number_format($totals['fighters']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Planets with Bases</div>
        <div class="stat-value"><?= number_format($totals['bases']) ?></div>
    </div>
</div>

<div style="margin-top: 30px;">
    <h3>Resource Overview</h3>
    <table>
        <tr>
            <th>Resource</th>
            <th>Total</th>
        </tr>
        <tr>
            <td>Credits</td>
            <td><?= number_format($totals['credits']) ?></td>
        </tr>
        <tr>
            <td>Ore</td>
            <td><?= number_format($totals['ore']) ?></td>
        </tr>
        <tr>
            <td>Organics</td>
            <td><?= number_format($totals['organics']) ?></td>
        </tr>
        <tr>
            <td>Goods</td>
            <td><?= number_format($totals['goods']) ?></td>
        </tr>
        <tr>
            <td>Energy</td>
            <td><?= number_format($totals['energy']) ?></td>
        </tr>
    </table>
</div>

<?php if (empty($planets)): ?>
<div style="margin-top: 30px; text-align: center; padding: 40px;">
    <p style="color: #7f8c8d; font-size: 18px;">You don't own any planets yet.</p>
    <p style="color: #7f8c8d;">Explore the universe to find unclaimed planets or conquer existing ones!</p>
</div>
<?php else: ?>
<?php
$tr = $triage ?? null;
$link = function (array $change) use ($tr): string {
    $q = array_filter(['filter' => $tr['filter'] ?? null, 'sort' => $tr['sort'] ?? 'name', 'dir' => $tr['dir'] ?? 'asc'] , fn($v) => $v !== null);
    return '/planets?' . http_build_query(array_merge($q, $change)) . '#triage';
};
$sortHead = function (string $key, string $label) use ($tr, $link): string {
    $active = ($tr['sort'] ?? 'name') === $key;
    $dir = $active && ($tr['dir'] ?? 'asc') === 'asc' ? 'desc' : 'asc';
    $arrow = $active ? (($tr['dir'] ?? 'asc') === 'asc' ? ' ▲' : ' ▼') : '';
    return '<th scope="col"' . ($active ? ' aria-sort="' . (($tr['dir'] ?? 'asc') === 'asc' ? 'ascending' : 'descending') . '"' : '') . '><a href="'
        . htmlspecialchars($link(['sort' => $key, 'dir' => $dir])) . '" style="color: inherit;">' . htmlspecialchars($label) . $arrow . '</a></th>';
};
$flagLabels = ['idle' => ['Idle', '#e67e22'], 'storage' => ['Full', '#f39c12'], 'starving' => ['Starving', '#e74c3c'],
    'undefended' => ['Undefended', '#e74c3c'], 'no_base' => ['No base', '#7f8c8d'], 'attacked' => ['Attacked', '#c0392b']];
$badges = function (array $row) use ($flagLabels): string {
    $out = '';
    foreach ($row['flags'] as $f) {
        [$label, $colour] = $flagLabels[$f];
        $out .= ' <span style="font-size: 11px; padding: 1px 6px; border-radius: 8px; background: ' . $colour . '33; color: ' . $colour . ';">' . $label . '</span>';
    }
    return $out;
};
?>
<?php if ($tr !== null): ?>
<div id="triage" style="margin-top: 30px;">
    <h3>Planet Triage</h3>
    <p style="color: #bbb; font-size: 13px; margin: 0 0 10px 0;">What needs attention. Click a heading to sort; pick a check to show only those planets.</p>
    <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 12px;">
        <a href="<?= htmlspecialchars($link(['filter' => null])) ?>" class="btn" style="padding: 4px 10px;<?= $tr['filter'] === null ? ' background: rgba(52, 152, 219, 0.4);' : '' ?>">All (<?= count($planets) ?>)</a>
        <?php foreach (\BNT\Services\PlanetTriageService::FILTERS as $key => $label): ?>
        <a href="<?= htmlspecialchars($link(['filter' => $key])) ?>" class="btn" style="padding: 4px 10px;<?= $tr['filter'] === $key ? ' background: rgba(52, 152, 219, 0.4);' : '' ?>"><?= htmlspecialchars($label) ?> (<?= (int)$tr['counts'][$key] ?>)</a>
        <?php endforeach; ?>
    </div>
    <?php if ($tr['planets'] === []): ?>
    <p style="color: #2ecc71;">No planet matches this check.</p>
    <?php else: ?>
    <div style="overflow-x: auto;">
    <table style="font-size: 13px;">
        <caption style="text-align: left; color: #999; padding-bottom: 6px;">Production is per tick; storage shows the fullest store (credits count against the planet's credit limit).</caption>
        <thead>
            <tr>
                <?= $sortHead('name', 'Planet') ?><?= $sortHead('sector', 'Sector') ?><?= $sortHead('colonists', 'Colonists') ?>
                <?= $sortHead('production', 'Production') ?><?= $sortHead('idle', 'Idle %') ?>
                <th scope="col">Ore</th><th scope="col">Organics</th><th scope="col">Goods</th><th scope="col">Energy</th>
                <?= $sortHead('credits', 'Credits') ?><?= $sortHead('fighters', 'Fighters') ?><?= $sortHead('torps', 'Torps') ?>
                <th scope="col">Base</th><?= $sortHead('storage', 'Storage') ?><?= $sortHead('attacked', 'Last attack') ?>
                <th scope="col">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($tr['planets'] as $r): ?>
            <tr>
                <th scope="row" style="text-align: left;"><a href="/planet/<?= $r['planet_id'] ?>" style="color: #ecf0f1;"><?= htmlspecialchars($r['name']) ?></a><?= $badges($r) ?></th>
                <td class="planet-sector"><?= $r['sector'] ?><?= $r['sector'] === (int)$ship['sector'] ? ' <span style="color: #2ecc71;">(here)</span>' : ' <a href="/navigation?to=' . (int)$r['sector'] . '" class="btn btn-compact">Plot course</a>' ?></td>
                <td><?= number_format($r['colonists']) ?></td>
                <td title="<?= htmlspecialchars(implode(', ', array_map(fn($k, $v) => "$k " . (float)$v . '%', array_keys($r['production_mix']), $r['production_mix']))) ?>"><?= number_format($r['production']) ?></td>
                <td style="color: <?= $r['idle_percent'] > 0 ? '#e67e22' : 'inherit' ?>;"><?= $r['idle_percent'] > 0 ? $r['idle_percent'] . '%' : '-' ?></td>
                <td><?= number_format($r['ore']) ?></td><td><?= number_format($r['organics']) ?></td>
                <td><?= number_format($r['goods']) ?></td><td><?= number_format($r['energy']) ?></td>
                <td><?= number_format($r['credits']) ?></td>
                <td><?= number_format($r['fighters']) ?></td><td><?= number_format($r['torps']) ?></td>
                <td style="text-align: center;"><?= $r['base'] ? '<span style="color: #2ecc71;">Yes</span>' : '<span style="color: #7f8c8d;">No</span>' ?></td>
                <td style="color: <?= $r['storage_percent'] >= \BNT\Services\PlanetTriageService::FULL_PERCENT ? '#f39c12' : 'inherit' ?>;"><?= $r['storage_percent'] ?>% <small style="color: #999;"><?= htmlspecialchars($r['fullest']) ?></small></td>
                <td><?= $r['attacked_at'] !== null ? htmlspecialchars($r['attacked_at']) : '-' ?></td>
                <td style="white-space: nowrap;">
                    <a href="/planet/<?= $r['planet_id'] ?>" class="btn" style="padding: 3px 8px;">View</a>
                    <a href="/planet/manage/<?= $r['planet_id'] ?>" class="btn" style="padding: 3px 8px;">Manage</a>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    <details style="margin-top: 10px; font-size: 13px; color: #bbb;">
        <summary style="cursor: pointer; color: #3498db;">What the checks mean</summary>
        <ul style="margin: 8px 0 0 20px;">
            <li><strong>Idle production:</strong> part of the production mix goes to a store that is already full, so it is lost. Change the mix on the planet.</li>
            <li><strong>Storage nearly full:</strong> a store or the planet's credits are at <?= \BNT\Services\PlanetTriageService::FULL_PERCENT ?>% or more of the limit.</li>
            <li><strong>Starving:</strong> the planet's organics and this tick's harvest do not feed its colonists; they will start to die.</li>
            <li><strong>No fighters or torpedoes</strong>, <strong>no base</strong>, and <strong>attacked</strong> (a planet attack in the last 24 hours).</li>
        </ul>
    </details>
</div>
<?php endif; ?>

<?php if ($tr !== null && $tr['team_planets'] !== []): ?>
<div style="margin-top: 30px;">
    <h3>Team Planets</h3>
    <p style="color: #bbb; font-size: 13px; margin: 0 0 10px 0;">Planets your teammates share with the team (same check and sort).</p>
    <div style="overflow-x: auto;">
    <table style="font-size: 13px;">
        <thead>
            <tr><th scope="col">Planet</th><th scope="col">Owner</th><th scope="col">Sector</th><th scope="col">Colonists</th>
                <th scope="col">Fighters</th><th scope="col">Torps</th><th scope="col">Base</th><th scope="col">Storage</th><th scope="col">Last attack</th></tr>
        </thead>
        <tbody>
            <?php foreach ($tr['team_planets'] as $r): ?>
            <tr>
                <th scope="row" style="text-align: left;"><a href="/planet/<?= $r['planet_id'] ?>" style="color: #ecf0f1;"><?= htmlspecialchars($r['name']) ?></a><?= $badges($r) ?></th>
                <td><?= htmlspecialchars((string)$r['owner_name']) ?></td>
                <td><?= $r['sector'] ?></td><td><?= number_format($r['colonists']) ?></td>
                <td><?= number_format($r['fighters']) ?></td><td><?= number_format($r['torps']) ?></td>
                <td style="text-align: center;"><?= $r['base'] ? 'Yes' : 'No' ?></td>
                <td><?= $r['storage_percent'] ?>% <small style="color: #999;"><?= htmlspecialchars($r['fullest']) ?></small></td>
                <td><?= $r['attacked_at'] !== null ? htmlspecialchars($r['attacked_at']) : '-' ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php if ($tr === null): ?>
<div style="margin-top: 30px;">
    <h3>Planet List</h3>
    <ul>
        <?php foreach ($planets as $planet): ?>
        <li><a href="/planet/<?= (int)$planet['planet_id'] ?>"><?= htmlspecialchars($planet['planet_name']) ?></a> (sector <?= (int)$planet['sector_id'] ?>)</li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
<?php endif; ?>

<div style="margin-top: 30px; background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
    <h3>Planet Management Tips</h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
        <div>
            <h4>Colonization</h4>
            <ul style="margin-left: 20px; color: #e0e0e0;">
                <li>Transfer 100+ colonists to claim planets</li>
                <li>Colonists enable production</li>
                <li>More colonists = faster production</li>
                <li>Must be on planet surface to manage</li>
            </ul>
        </div>
        <div>
            <h4>Production</h4>
            <ul style="margin-left: 20px; color: #e0e0e0;">
                <li>Set production percentages (must = 100%)</li>
                <li>Ore, organics, goods for trading</li>
                <li>Energy powers your production</li>
                <li>Fighters and torpedoes for defense</li>
            </ul>
        </div>
        <div>
            <h4>Bases</h4>
            <ul style="margin-left: 20px; color: #e0e0e0;">
                <li>Bases claim sector ownership</li>
                <li>Cost: 10M credits + resources</li>
                <li>Requires 100+ colonists</li>
                <li>Increases production efficiency</li>
                <li>Protects your territory</li>
            </ul>
        </div>
    </div>
</div>

<div style="margin-top: 30px;">
    <a href="/main" class="btn">Back to Main</a>
    <a href="/scan" class="btn">Scan for Planets</a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
