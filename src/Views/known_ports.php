<?php
/**
 * Known ports (GitHub issue #88): what this ship saw at each port, with how old it is.
 * @var array $ship @var list<array> $ports @var int $staleHours
 */
ob_start();
$here = (int)$ship['sector'];
$commodities = \BNT\Services\TradeService::COMMODITIES;
?>
<h2>Known Ports</h2>
<p style="color:#95a5a6; margin-bottom: 20px;">
    The ports your ship has seen, with the prices and stock as they were when you last docked there or traded. Prices
    change as other captains trade, so each one shows how old it is. Ports seen only from a distance (a scan, or passing
    through) have no prices yet.<?php if ($staleHours > 0): ?> Prices older than <?= $staleHours ?> hours are greyed out.<?php endif; ?>
    The port in your own sector shows its live prices.
</p>
<p style="color:#95a5a6; margin: -10px 0 20px 0;">
    <strong>Selling</strong> means the port sells that commodity to you (you buy it, at the "costs" price).
    <strong>Buying</strong> means the port buys it from you (you sell it, at the "pays" price).
</p>

<?php if (!$ports): ?>
    <p>You have not seen any ports yet. Fly around or run a long-range scan.</p>
<?php else: ?>
<div class="table-wrapper">
<table class="sortable">
    <thead>
        <tr>
            <th>Sector</th><th>Port</th>
            <?php foreach ($commodities as $c): ?><th><?= htmlspecialchars(ucfirst($c)) ?></th><?php endforeach; ?>
            <th>Prices seen</th><th></th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($ports as $k): ?>
        <?php $live = !empty($k['live']); $dim = !$live && ($k['stale'] || $k['prices'] === null); ?>
        <tr id="port-<?= (int)$k['sector_id'] ?>"<?= $dim ? ' style="opacity:.55;"' : '' ?>>
            <td data-sort-value="<?= (int)$k['sector_id'] ?>">
                <a href="/galaxy?sector=<?= (int)$k['sector_id'] ?>"><?= (int)$k['sector_id'] ?></a>
                <?php if ($k['name'] !== ''): ?><small style="opacity:.7"><?= htmlspecialchars($k['name']) ?></small><?php endif; ?>
            </td>
            <td data-sort-value="<?= htmlspecialchars($k['port_type']) ?>"><?= $k['starbase'] ? '<span style="color:#2ecc71;">Starbase</span> ' : '' ?><?= htmlspecialchars(ucfirst($k['port_type'])) ?></td>
            <?php foreach ($commodities as $c): ?>
                <?php
                $pr = $k['prices'][$c] ?? null;
                // Sorts by the price shown: what the port charges (cheapest first), then what it pays (lowest first), so the
                // highest payers head the list when it runs downwards. A commodity the port does not trade has no value.
                $priceKey = $pr === null ? '' : ((int)$pr['buy'] > 0 ? (string)(int)$pr['buy'] : ((int)$pr['sell'] > 0 ? (string)(1000000000 + (int)$pr['sell']) : ''));
                ?>
                <td data-sort-value="<?= $priceKey ?>">
                    <?php if ($pr === null): ?>
                        <span style="color:#7f8c8d;">?</span>
                    <?php elseif ((int)$pr['buy'] > 0): ?>
                        <span title="The port is selling: you can buy it here">Selling</span><br>
                        costs <?= number_format((int)$pr['buy']) ?> cr each<br>
                        <small style="color:#95a5a6;">stock <?= number_format((int)$pr['stock']) ?></small>
                    <?php elseif ((int)$pr['sell'] > 0): ?>
                        <span title="The port is buying: you can sell it here">Buying</span><br>
                        pays <?= number_format((int)$pr['sell']) ?> cr each
                    <?php else: ?>
                        <span style="color:#7f8c8d;">-</span>
                    <?php endif; ?>
                </td>
            <?php endforeach; ?>
            <td data-sort-value="<?= $live ? 0 : ($k['priced_at'] !== null ? max(0, time() - (int)strtotime($k['priced_at'])) : '') ?>">
                <?php if ($live): ?>
                    <strong style="color:#2ecc71;">You are here</strong><br><small style="color:#95a5a6;">live prices</small>
                <?php elseif ($k['priced_at'] !== null): ?>
                    <span title="<?= htmlspecialchars(date('M j, H:i', (int)strtotime($k['priced_at']))) ?>"><?= htmlspecialchars($k['priced_ago']) ?></span>
                    <?php if ($k['stale']): ?><br><small style="color:#e67e22;">old</small><?php endif; ?>
                <?php else: ?>
                    <small style="color:#95a5a6;">never docked<br>seen <?= htmlspecialchars($k['seen_ago']) ?></small>
                <?php endif; ?>
            </td>
            <td><?php if ($k['sector_id'] !== $here): ?><a href="/navigation?to=<?= (int)$k['sector_id'] ?>">Plot course</a><?php else: ?><a href="/port">Dock</a><?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<?= \BNT\Core\Html::sortableScript() ?>
<div style="margin-top: 20px; display:flex; gap:10px; flex-wrap:wrap;">
    <a href="/scan/long-range" class="btn">Long-range scan</a>
    <a href="/traderoutes" class="btn">Trade routes</a>
    <a href="/galaxy" class="btn">Galaxy map</a>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
