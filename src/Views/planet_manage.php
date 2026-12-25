<?php
$title = 'Manage Planet - BlackNova Traders';
$showHeader = true;
ob_start();
?>

<section class="world-banner sector-scene <?= \BNT\Core\GameArtwork::sectorTheme((int)$planet['sector_id']) ?>">
    <div class="sector-scene-copy"><p class="space-eyebrow">PLANETARY OPERATIONS</p><h2>Manage <?= htmlspecialchars($planet['planet_name']) ?></h2></div>
    <?php $art = \BNT\Core\GameArtwork::planetPicture($planet['owner_faction'] ?? null); ?>
    <img src="<?= $art['src'] ?>" alt="<?= htmlspecialchars($art['alt']) ?>" width="1280" height="1280" class="world-art">
</section>

<div class="alert alert-info">
    Sector <?= (int)$planet['sector_id'] ?> |
    <?= $onSurface ? '<span style="color: #2ecc71;">✓ On Surface</span>' : '<span style="color: #e74c3c;">✗ In Orbit</span>' ?>
</div>

<?php if (!empty($config['planet_independence']['enabled'] ?? true) && array_key_exists('last_tended_at', $planet)
    && (!array_key_exists('unrest_enabled', $planet) || (!empty($planet['unrest_enabled']) && $planet['unrest_enabled'] !== 'f'))):   // an admin can switch unrest off for one planet
    $neglectDays = max(1, min(365, (int)($config['planet_independence'][!empty($planet['base']) ? 'days_with_base' : 'days_without_base'] ?? (!empty($planet['base']) ? 30 : 14)))); ?>
<p style="color: #7f8c8d; font-size: 14px;" id="planet-neglect-note">
    Tended just now. A planet nobody tends for <?= $neglectDays ?> days<?= !empty($planet['base']) ? ' (it has a base)' : '' ?> may declare independence and break away, with a chance every day after that. Landing on it, opening this page, moving cargo or credits, changing production, building and keeping your ship on it all count as tending.
</p>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Colonists</div>
        <div class="stat-value"><?= number_format($planet['colonists']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Fighters</div>
        <div class="stat-value"><?= number_format($planet['fighters']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Credits</div>
        <div class="stat-value"><?= number_format($planet['credits']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Base</div>
        <div class="stat-value" style="font-size: 18px;"><?= $planet['base'] ? '✓ Yes' : '✗ No' ?></div>
    </div>
</div>

<h3>Economy forecast</h3>
<p>Expected change next cycle (every <?= (int)$economyInterval ?> minutes), at current population and production settings.</p>
<div class="stat-grid">
<?php foreach (['colonists' => 'Population', 'organics' => 'Food reserves', 'credits' => 'Credits'] as $field => $label):
    $change = $forecast['planet'][$field] - $planet[$field]; ?>
    <div class="stat-card">
        <div class="stat-label"><?= $label ?></div>
        <div class="stat-value"><?= $change > 0 ? '+' : '' ?><?= number_format($change) ?></div>
    </div>
<?php endforeach; ?>
</div>
<p>Food needed: <?= number_format($forecast['report']['food_required']) ?> organics.
Tax income: <?= number_format($forecast['report']['tax']) ?> credits.
Interest: <?= number_format($forecast['report']['interest']) ?> credits.
Credit growth stops at <?= number_format($forecast['report']['credit_limit']) ?> credits; existing savings are kept.</p>
<?php if ($forecast['report']['starving']): ?>
<div class="alert alert-warning">Food shortage: this colony will lose population and earn no tax next cycle.
Deliver organics or increase organic production.</div>
<?php endif; ?>

<?php if (!$onSurface): ?>
<div class="alert alert-warning">
    <strong>Warning:</strong> You must land on the planet to manage resources and production.
    <form action="/land/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline; margin-left: 15px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn" style="padding: 5px 15px;">Land on Planet</button>
    </form>
</div>
<?php else: ?>

<!-- Resource Transfer Section -->
<h3>Resource Transfer</h3>
<div style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-bottom: 30px;">
    <!-- Ship to Planet -->
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
        <h4>Transfer to Planet</h4>
        <table style="width: 100%;">
            <tr>
                <th>Resource</th>
                <th>Ship Has</th>
                <th>Amount</th>
                <th>Action</th>
            </tr>
            <tr>
                <td>Colonists</td>
                <td><?= number_format($ship['ship_colonists']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="colonists">
                        <input aria-label="Colonists amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_colonists'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Fighters</td>
                <td><?= number_format($ship['ship_fighters']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="fighters">
                        <input aria-label="Fighters amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_fighters'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Ore</td>
                <td><?= number_format($ship['ship_ore']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="ore">
                        <input aria-label="Ore amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_ore'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Organics</td>
                <td><?= number_format($ship['ship_organics']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="organics">
                        <input aria-label="Organics amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_organics'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Goods</td>
                <td><?= number_format($ship['ship_goods']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="goods">
                        <input aria-label="Goods amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_goods'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Energy</td>
                <td><?= number_format($ship['ship_energy']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="energy">
                        <input aria-label="Energy amount" type="number" name="amount" min="0" max="<?= (int)$ship['ship_energy'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Credits</td>
                <td><?= number_format($ship['credits']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_planet">
                        <input type="hidden" name="resource_type" value="credits">
                        <input aria-label="Credits amount" type="number" name="amount" min="0" max="<?= (int)$ship['credits'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
        </table>
    </div>

    <!-- Planet to Ship -->
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
        <h4>Transfer to Ship</h4>
        <table style="width: 100%;">
            <tr>
                <th>Resource</th>
                <th>Planet Has</th>
                <th>Amount</th>
                <th>Action</th>
            </tr>
            <tr>
                <td>Colonists</td>
                <td><?= number_format($planet['colonists']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="colonists">
                        <input aria-label="Colonists amount" type="number" name="amount" min="0" max="<?= (int)$planet['colonists'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Fighters</td>
                <td><?= number_format($planet['fighters']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="fighters">
                        <input aria-label="Fighters amount" type="number" name="amount" min="0" max="<?= (int)$planet['fighters'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Ore</td>
                <td><?= number_format($planet['ore']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="ore">
                        <input aria-label="Ore amount" type="number" name="amount" min="0" max="<?= (int)$planet['ore'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Organics</td>
                <td><?= number_format($planet['organics']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="organics">
                        <input aria-label="Organics amount" type="number" name="amount" min="0" max="<?= (int)$planet['organics'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Goods</td>
                <td><?= number_format($planet['goods']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="goods">
                        <input aria-label="Goods amount" type="number" name="amount" min="0" max="<?= (int)$planet['goods'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Energy</td>
                <td><?= number_format($planet['energy']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="energy">
                        <input aria-label="Energy amount" type="number" name="amount" min="0" max="<?= (int)$planet['energy'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
            <tr>
                <td>Credits</td>
                <td><?= number_format($planet['credits']) ?></td>
                <td>
                    <form action="/planet/transfer/<?= (int)$planet['planet_id'] ?>" method="post" style="display: inline;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="direction" value="to_ship">
                        <input type="hidden" name="resource_type" value="credits">
                        <input aria-label="Credits amount" type="number" name="amount" min="0" max="<?= (int)$planet['credits'] ?>" value="0" style="width: 100px;">
                        <button type="submit" class="btn" style="padding: 5px 10px; margin-left: 5px;">Transfer</button>
                    </form>
                </td>
                <td></td>
            </tr>
        </table>
    </div>
</div>

<!-- Production Allocation -->
<h3>Production Allocation</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 30px;">
    <form action="/planet/production/<?= (int)$planet['planet_id'] ?>" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <div class="alert alert-info" style="margin-bottom: 20px;">
            Production percentages must total exactly 100%. Current total:
            <span id="total-production"><?= number_format($planet['prod_ore'] + $planet['prod_organics'] + $planet['prod_goods'] + $planet['prod_energy'] + $planet['prod_fighters'] + $planet['prod_torp'], 1) ?></span>%
        </div>

        <table>
            <tr>
                <th>Type</th>
                <th>Current</th>
                <th>New Allocation (%)</th>
            </tr>
            <tr>
                <td>Ore</td>
                <td><?= number_format($planet['prod_ore'], 1) ?>%</td>
                <td><input aria-label="Ore production (%)" type="number" name="prod_ore" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_ore'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
            <tr>
                <td>Organics</td>
                <td><?= number_format($planet['prod_organics'], 1) ?>%</td>
                <td><input aria-label="Organics production (%)" type="number" name="prod_organics" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_organics'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
            <tr>
                <td>Goods</td>
                <td><?= number_format($planet['prod_goods'], 1) ?>%</td>
                <td><input aria-label="Goods production (%)" type="number" name="prod_goods" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_goods'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
            <tr>
                <td>Energy</td>
                <td><?= number_format($planet['prod_energy'], 1) ?>%</td>
                <td><input aria-label="Energy production (%)" type="number" name="prod_energy" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_energy'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
            <tr>
                <td>Fighters</td>
                <td><?= number_format($planet['prod_fighters'], 1) ?>%</td>
                <td><input aria-label="Fighters production (%)" type="number" name="prod_fighters" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_fighters'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
            <tr>
                <td>Torpedoes</td>
                <td><?= number_format($planet['prod_torp'], 1) ?>%</td>
                <td><input aria-label="Torpedoes production (%)" type="number" name="prod_torp" min="0" max="100" step="0.1" value="<?= number_format($planet['prod_torp'], 1) ?>" style="width: 100px;" class="prod-input"></td>
            </tr>
        </table>

        <div style="margin-top: 15px;">
            <button type="submit" class="btn">Update Production</button>
        </div>
    </form>
</div>

<!-- Team sharing -->
<h3>Share with your team</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 30px;">
    <?php if (!$teamName): ?>
        <p style="margin: 0; color: #95a5a6;">Join a team to share this planet with it. Teammates can then use a shared planet as an end of their trade routes.</p>
    <?php else: ?>
        <p style="margin: 0 0 12px 0;">
            <?php if ($isShared): ?>
                <strong style="color: #2ecc71;">Shared with <?= htmlspecialchars($teamName) ?>.</strong>
                Teammates can use this planet as an end of their trade routes: their runs load its ore, organics, goods and energy
                for sale and can unload supplies here.
            <?php else: ?>
                Not shared. Sharing lets members of <?= htmlspecialchars($teamName) ?> use this planet as an end of their trade routes,
                loading its goods for sale and unloading supplies here. It stops if you leave the team or lose the planet.
            <?php endif; ?>
        </p>
        <form action="/planet/share/<?= (int)$planet['planet_id'] ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input type="hidden" name="shared" value="<?= $isShared ? '0' : '1' ?>">
            <button type="submit" class="btn"><?= $isShared ? 'Stop sharing' : 'Share with ' . htmlspecialchars($teamName) ?></button>
        </form>
    <?php endif; ?>
</div>

<!-- Planet market (issue #158) -->
<h3>Market</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 30px;" id="planet-market-settings">
    <?php if ($market === null): ?>
        <p style="margin: 0; color: #95a5a6;"><?= htmlspecialchars((string)($marketClosedReason ?? 'Planet markets are not available.')) ?></p>
    <?php else: ?>
        <p style="margin-top: 0;">
            Open this planet as a market and ships in sector <?= (int)$planet['sector_id'] ?> can buy its ore, organics, goods and energy from you.
            The credits go into the planet. You are told about each sale. A price of 0, or none, keeps that good off the shelf, and the
            reserve is the amount you keep back, which is never sold. The market closes by itself if the planet changes hands.
        </p>
        <form action="/planet/market/<?= (int)$planet['planet_id'] ?>" method="post">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <p><label><input type="checkbox" name="market_open" value="1" <?= $market['open'] ? 'checked' : '' ?>> Market open</label></p>
            <table>
                <tr><th>Good</th><th>On the planet</th><th>Price per unit (credits)</th><th>Reserve (units kept back)</th></tr>
                <?php foreach ($market['goods'] as $good => $g): ?>
                <tr>
                    <td><?= htmlspecialchars(ucfirst($good)) ?></td>
                    <td><?= number_format((int)$planet[$good]) ?></td>
                    <td><input aria-label="<?= htmlspecialchars(ucfirst($good)) ?> price per unit" type="number" name="price_<?= $good ?>" min="0" max="<?= (int)$market['max_price'] ?>" step="1"
                               value="<?= $g['price'] > 0 ? (int)$g['price'] : '' ?>" placeholder="not for sale" style="width: 130px;"></td>
                    <td><input aria-label="<?= htmlspecialchars(ucfirst($good)) ?> reserve" type="number" name="reserve_<?= $good ?>" min="0" step="1"
                               value="<?= (int)$g['reserve'] ?>" style="width: 130px;"></td>
                </tr>
                <?php endforeach; ?>
            </table>
            <p style="color: #7f8c8d; font-size: 14px;">
                The prices start at what a port charges a unit (<?= implode(', ', array_map(fn($good, $g) => $good . ' ' . (int)$g['suggested'], array_keys($market['goods']), $market['goods'])) ?>). You can ask up to <?= number_format((int)$market['max_price']) ?> credits a unit.
            </p>
            <p style="margin-bottom: 5px;"><strong>Who may buy</strong></p>
            <p style="margin-top: 0;">
                <label><input type="radio" name="access" value="all" <?= $market['access'] === 'all' ? 'checked' : '' ?>> Everyone</label>
                &nbsp;
                <label><input type="radio" name="access" value="team" <?= $market['access'] === 'team' ? 'checked' : '' ?>> My team only<?= $teamName ? ' (' . htmlspecialchars($teamName) . ')' : '' ?></label>
                <?php if (!$teamName): ?><span style="color: #7f8c8d; font-size: 14px;"> You are not in a team, so nobody else could buy.</span><?php endif; ?>
            </p>
            <p><label><input type="checkbox" name="refuse_bounty" value="1" <?= $market['refuse_bounty'] ? 'checked' : '' ?>> Refuse ships that have a bounty on them</label></p>
            <button type="submit" class="btn">Save market</button>
        </form>
    <?php endif; ?>
</div>

<!-- Base Construction -->
<?php if (!$planet['base']): ?>
<h3>Build Planetary Base</h3>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 30px;">
    <p style="margin-bottom: 15px;">
        A planetary base increases production and lets you own the sector.
        Building one takes a lot of resources, and the planet needs at least 100 colonists.
    </p>

    <table style="margin-bottom: 15px;">
        <tr>
            <th>Requirement</th>
            <th>Needed</th>
            <th>Available</th>
            <th>Status</th>
        </tr>
        <tr>
            <td>Colonists</td>
            <td>100</td>
            <td><?= number_format($planet['colonists']) ?></td>
            <td style="color: <?= $planet['colonists'] >= 100 ? '#2ecc71' : '#e74c3c' ?>;">
                <?= $planet['colonists'] >= 100 ? '✓' : '✗' ?>
            </td>
        </tr>
        <tr>
            <td>Credits</td>
            <td><?= number_format($config['game']['base_credits']) ?></td>
            <td><?= number_format($planet['credits']) ?></td>
            <td style="color: <?= $planet['credits'] >= $config['game']['base_credits'] ? '#2ecc71' : '#e74c3c' ?>;">
                <?= $planet['credits'] >= $config['game']['base_credits'] ? '✓' : '✗' ?>
            </td>
        </tr>
        <tr>
            <td>Ore</td>
            <td><?= number_format($config['game']['base_ore']) ?></td>
            <td><?= number_format($planet['ore']) ?></td>
            <td style="color: <?= $planet['ore'] >= $config['game']['base_ore'] ? '#2ecc71' : '#e74c3c' ?>;">
                <?= $planet['ore'] >= $config['game']['base_ore'] ? '✓' : '✗' ?>
            </td>
        </tr>
        <tr>
            <td>Organics</td>
            <td><?= number_format($config['game']['base_organics']) ?></td>
            <td><?= number_format($planet['organics']) ?></td>
            <td style="color: <?= $planet['organics'] >= $config['game']['base_organics'] ? '#2ecc71' : '#e74c3c' ?>;">
                <?= $planet['organics'] >= $config['game']['base_organics'] ? '✓' : '✗' ?>
            </td>
        </tr>
        <tr>
            <td>Goods</td>
            <td><?= number_format($config['game']['base_goods']) ?></td>
            <td><?= number_format($planet['goods']) ?></td>
            <td style="color: <?= $planet['goods'] >= $config['game']['base_goods'] ? '#2ecc71' : '#e74c3c' ?>;">
                <?= $planet['goods'] >= $config['game']['base_goods'] ? '✓' : '✗' ?>
            </td>
        </tr>
    </table>

    <?php
    $canBuild = $planet['colonists'] >= 100 &&
                $planet['credits'] >= $config['game']['base_credits'] &&
                $planet['ore'] >= $config['game']['base_ore'] &&
                $planet['organics'] >= $config['game']['base_organics'] &&
                $planet['goods'] >= $config['game']['base_goods'];
    ?>

    <?php if ($canBuild): ?>
    <form action="/planet/base/<?= (int)$planet['planet_id'] ?>" method="post"
          onsubmit="return confirm('Build planetary base for <?= number_format($config['game']['base_credits']) ?> credits?');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Build Base</button>
    </form>
    <?php else: ?>
    <p style="color: #e74c3c;">Insufficient resources to build base.</p>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="alert alert-success">
    <strong>✓ Planetary Base Active</strong> - This planet has a base and claims ownership of Sector <?= (int)$planet['sector_id'] ?>.
</div>
<?php endif; ?>

<?php if (!empty($gate)): ?>
<h3>Stellar Gate</h3>
<div class="stellar-gate" style="background: rgba(142, 68, 173, 0.2); padding: 20px; border-radius: 8px; margin-bottom: 30px;">
    <p style="margin-bottom: 15px;">
        Tier <strong><?= (int)$gate['tier'] ?></strong> of <?= \BNT\Services\StellarGate::TIERS ?> finished. The first team to finish tier
        <?= \BNT\Services\StellarGate::TIERS ?> wins the round. Each tier is paid from this planet's stock, takes
        <?= (int)$gate['hours'] ?> hours, and is announced in the news with this sector.
    </p>
    <?php if ($gate['building']): ?>
    <p>Tier <?= (int)$gate['building'] ?> is being built: done in <?= htmlspecialchars((string)$gate['time_left']) ?>.</p>
    <?php elseif ($gate['next'] === null): ?>
    <p><strong>The Stellar Gate is finished.</strong></p>
    <?php else: ?>
    <table style="margin-bottom: 15px;">
        <tr><th>Tier <?= (int)$gate['next'] ?> needs</th><th>Needed</th><th>On the planet</th></tr>
        <?php foreach ($gate['cost'] as $res => $need): ?>
        <tr><td><?= ucfirst($res) ?></td><td><?= number_format($need) ?></td>
            <td style="color: <?= (int)$planet[$res] >= $need ? '#2ecc71' : '#e74c3c' ?>;"><?= number_format((int)$planet[$res]) ?></td></tr>
        <?php endforeach; ?>
    </table>
    <?php if ($gate['affordable']): ?>
    <form action="/planet/gate/<?= (int)$planet['planet_id'] ?>" method="post"
          onsubmit="return confirm('Start tier <?= (int)$gate['next'] ?> of the Stellar Gate? Everyone will learn this sector.');">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Start tier <?= (int)$gate['next'] ?></button>
    </form>
    <?php else: ?>
    <p style="color: #e74c3c;">The planet does not have enough for the next tier.</p>
    <?php endif; ?>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php endif; // end onSurface check ?>

<div style="margin-top: 30px;">
    <a href="/planets" class="btn">View All Planets</a>
    <a href="/main" class="btn">Back to Main</a>
</div>

<script>
// Calculate total production percentage
document.querySelectorAll('.prod-input').forEach(input => {
    input.addEventListener('input', () => {
        let total = 0;
        document.querySelectorAll('.prod-input').forEach(i => {
            total += parseFloat(i.value) || 0;
        });
        const totalSpan = document.getElementById('total-production');
        totalSpan.textContent = total.toFixed(1);
        totalSpan.style.color = Math.abs(total - 100) < 0.1 ? '#2ecc71' : '#e74c3c';
    });
});
</script>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
