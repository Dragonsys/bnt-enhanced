<?php
$title = 'Planet - BlackNova Traders';
$showHeader = true;
ob_start();
// Another player's planet shows only its name, owner and base until it is scanned (issue #159); "???" marks what is unknown.
$scanView = $scanView ?? null;
$marketOffer = $marketOffer ?? null;   // what this ship can buy at the planet's market (issue #158)
$scanOpen = $scanView === null || $scanView['open'];
$pick = fn(string $k) => $scanOpen ? ($planet[$k] ?? null) : ($scanView['values'][$k] ?? null);
$pickProd = fn(string $col) => $scanOpen ? ($planet[$col] ?? null) : ($scanView['values']['production'][$col] ?? null);
$fmt = fn($v, int $dec = 0) => $v === null ? '???' : number_format($dec > 0 ? (float)$v : (int)$v, $dec);
$fmtPct = fn($v) => $v === null ? '???' : number_format((float)$v, 1) . '%';
?>

<section class="world-banner sector-scene <?= \BNT\Core\GameArtwork::sectorTheme((int)$planet['sector_id']) ?>">
    <div class="sector-scene-copy"><p class="space-eyebrow">PLANETARY OPERATIONS</p><h2><?= htmlspecialchars($planet['planet_name']) ?></h2></div>
    <?php $art = \BNT\Core\GameArtwork::planetPicture($planet['owner_faction'] ?? null); ?>
    <img src="<?= $art['src'] ?>" alt="<?= htmlspecialchars($art['alt']) ?>" width="1280" height="1280" class="world-art">
</section>

<div class="alert alert-info">
    Sector <?= (int)$planet['sector_id'] ?> |
    Owner: <?= $planet['owner'] == 0 ? (!empty($planet['independent_since']) ? 'Independent: it broke away from its owner; defeat its fighters to claim it' : (!empty($planet['derelict']) ? 'Derelict: its owner was knocked out of the game; defeat its fighters to claim it' : 'Unclaimed')) : ($planet['owner'] == $ship['ship_id'] ? 'You' : htmlspecialchars((string)($ownerName ?? 'Other Player'))) ?>
</div>

<?php if (!$scanOpen): ?>
<p style="color: #7f8c8d; font-size: 14px;" id="planet-scan-note">
    <?php if ($scanView['scan']): ?>
    Last scan: <?= htmlspecialchars($scanView['scan']['ago']) ?> (each value had a <?= (int)$scanView['scan']['chance'] ?>% chance of being found). Values it missed show ???, and the planet may have changed since.
    <?php else: ?>
    Not scanned yet: only the name, owner and base are known. Scan the planet to try to learn the rest.
    <?php endif; ?>
</p>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Colonists</div>
        <div class="stat-value"><?= $fmt($pick('colonists')) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Fighters</div>
        <div class="stat-value"><?= $fmt($pick('fighters')) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Torpedoes</div>
        <div class="stat-value"><?= $fmt($pick('torps')) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Credits</div>
        <div class="stat-value"><?= $fmt($pick('credits')) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Base</div>
        <div class="stat-value" style="font-size: 18px;"><?= $planet['base'] ? '✓ Yes' : '✗ No' ?></div>
    </div>
</div>

<h3>Resources</h3>
<table>
    <tr>
        <th>Resource</th>
        <th>Quantity</th>
    </tr>
    <tr>
        <td>Ore</td>
        <td><?= $fmt($pick('ore')) ?></td>
    </tr>
    <tr>
        <td>Organics</td>
        <td><?= $fmt($pick('organics')) ?></td>
    </tr>
    <tr>
        <td>Goods</td>
        <td><?= $fmt($pick('goods')) ?></td>
    </tr>
    <tr>
        <td>Energy</td>
        <td><?= $fmt($pick('energy')) ?></td>
    </tr>
</table>

<?php if ($planet['owner'] > 0): ?>
<h3 style="margin-top: 30px;">Production Allocation</h3>
<table>
    <tr>
        <th>Type</th>
        <th>Allocation</th>
    </tr>
    <tr>
        <td>Ore</td>
        <td><?= $fmtPct($pickProd('prod_ore')) ?></td>
    </tr>
    <tr>
        <td>Organics</td>
        <td><?= $fmtPct($pickProd('prod_organics')) ?></td>
    </tr>
    <tr>
        <td>Goods</td>
        <td><?= $fmtPct($pickProd('prod_goods')) ?></td>
    </tr>
    <tr>
        <td>Energy</td>
        <td><?= $fmtPct($pickProd('prod_energy')) ?></td>
    </tr>
    <tr>
        <td>Fighters</td>
        <td><?= $fmtPct($pickProd('prod_fighters')) ?></td>
    </tr>
    <tr>
        <td>Torpedoes</td>
        <td><?= $fmtPct($pickProd('prod_torp')) ?></td>
    </tr>
</table>

<?php if ($planet['owner'] == $ship['ship_id']): ?>
<div style="margin-top: 20px;">
    <p style="color: #7f8c8d; font-size: 14px;">
        Total production: 100% | Managed planets produce resources each game tick
    </p>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if (!empty($marketOffer) && $planet['owner'] > 0 && $planet['owner'] != $ship['ship_id']): ?>
<h3 style="margin-top: 30px;" id="planet-market">Market</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
    <?php if (!$marketOffer['allowed']): ?>
    <p style="margin: 0;" id="planet-market-refused"><?= htmlspecialchars((string)$marketOffer['reason']) ?></p>
    <?php elseif (!$marketOffer['goods']): ?>
    <p style="margin: 0;">The owner has opened this planet to visitors, but has nothing priced for sale yet.</p>
    <?php else: ?>
    <p style="margin-top: 0;">
        <?= htmlspecialchars((string)($ownerName ?? 'The owner')) ?> sells these goods to visitors. What you pay goes to the planet.
        You have <?= number_format((int)$ship['credits']) ?> credits.
    </p>
    <table>
        <tr><th>Good</th><th>Price per unit</th><th>For sale</th><th>You can buy</th><th></th></tr>
        <?php foreach ($marketOffer['goods'] as $g): ?>
        <tr>
            <td><?= htmlspecialchars(ucfirst($g['commodity'])) ?></td>
            <td><?= number_format($g['price']) ?> cr</td>
            <td><?= number_format($g['available']) ?></td>
            <td><?= number_format($g['max']) ?></td>
            <td>
                <?php if ($g['max'] > 0): ?>
                <form action="/planet/<?= (int)$planet['planet_id'] ?>/buy" method="post" style="display: inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <input type="hidden" name="commodity" value="<?= htmlspecialchars($g['commodity']) ?>">
                    <input aria-label="Units of <?= htmlspecialchars($g['commodity']) ?> to buy" type="number" name="amount" min="1" max="<?= (int)$g['max'] ?>" value="<?= (int)$g['max'] ?>" style="width: 110px; display: inline-block;">
                    <button type="submit" class="btn" style="padding: 5px 10px;">Buy</button>
                </form>
                <?php else: ?>
                <span style="color: #7f8c8d; font-size: 14px;"><?= $g['available'] <= 0 ? 'Sold out' : 'Not enough credits or cargo room' ?></span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </table>
    <p style="color: #7f8c8d; font-size: 14px; margin-bottom: 0;">Buying costs no turns. The amount is limited by what the planet has to spare, your free cargo holds and your credits.</p>
    <?php endif; ?>
</div>
<?php endif; ?>

<div style="margin-top: 30px;">
    <?php if (!$isOnPlanet): ?><a href="/main" class="btn">Back to Main</a><?php endif; ?>

    <?php if ($planet['owner'] == 0): ?>
    <!-- Unclaimed Planet -->
    <?php if ($isOnPlanet): ?>
    <form action="/leave" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(52, 152, 219, 0.3); border-color: #3498db;">Leave Planet</button>
    </form>
    <?php else: ?>
    <form action="/land/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Land on Planet</button>
    </form>
    <?php endif; ?>
    <?php if ($ship['ship_colonists'] >= 100): ?>
    <form action="/planet/colonize/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;"
          onsubmit="return confirm('Colonize this planet? This will transfer 100 colonists to claim it.');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;">
            Colonize Planet (100 colonists)
        </button>
    </form>
    <?php else: ?>
    <span style="color: #7f8c8d; font-size: 14px;">(Need 100 colonists to colonize)</span>
    <?php endif; ?>

    <?php elseif ($planet['owner'] == $ship['ship_id']): ?>
    <!-- Your Planet -->
    <?php if (!$isOnPlanet): ?>
    <form action="/land/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Land on Planet</button>
    </form>
    <?php else: ?>
    <div style="background: rgba(46, 204, 113, 0.2); padding: 15px; border-radius: 8px; margin-bottom: 15px;">
        <strong>✓ On Planet Surface</strong>
        <div style="margin-top: 10px; display: flex; gap: 10px; align-items: center;">
            <span>Quick Transfer Colonists:</span>
            <?php if ($ship['ship_colonists'] > 0): ?>
            <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="direction" value="to_planet">
                <input type="hidden" name="resource_type" value="colonists">
                <input aria-label="Colonists to drop off" type="number" name="amount" min="1" max="<?= (int)$ship['ship_colonists'] ?>" value="100" style="width: 80px; display: inline-block;">
                <button type="submit" class="btn" style="padding: 5px 10px;">Drop Off</button>
            </form>
            <?php endif; ?>
            <?php if ($planet['colonists'] > 0): ?>
            <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="direction" value="to_ship">
                <input type="hidden" name="resource_type" value="colonists">
                <input aria-label="Colonists to pick up" type="number" name="amount" min="1" max="<?= (int)$planet['colonists'] ?>" value="100" style="width: 80px; display: inline-block;">
                <button type="submit" class="btn" style="padding: 5px 10px;">Pick Up</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <form action="/leave" method="post" style="display: inline; margin-bottom: 15px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(52, 152, 219, 0.3); border-color: #3498db;">
            Leave Planet
        </button>
    </form>
    <?php endif; ?>
    <a href="/planet/manage/<?= (int)$planet['planet_id'] ?>" class="btn" style="background: rgba(52, 152, 219, 0.3); border-color: #3498db;">
        Manage Planet
    </a>

    <?php else: ?>
    <!-- Another player's planet -->
    <?php if ($scanView !== null && !$scanView['open']): ?>
    <?php if ($scanView['available']): ?>
    <form action="/planet/<?= (int)$planet['planet_id'] ?>/scan" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="background: rgba(52, 152, 219, 0.3); border-color: #3498db;">
            Scan planet (<?= (int)$scanView['cost'] ?> turn<?= (int)$scanView['cost'] === 1 ? '' : 's' ?>)
        </button>
    </form>
    <?php else: ?>
    <span style="color: #7f8c8d; font-size: 14px;">(Planet scans need a database update: ask the admin)</span>
    <?php endif; ?>
    <?php endif; ?>
    <a href="/combat" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">Attack Planet</a>
    <?php endif; ?>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
