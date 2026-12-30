<?php
$title = 'Port - BlackNova Traders';
$showHeader = true;
ob_start();
?>

<section class="world-banner sector-scene <?= \BNT\Core\GameArtwork::sectorTheme((int)$ship['sector']) ?>">
    <div class="sector-scene-copy"><p class="space-eyebrow"><?= $isStarbase ? 'ORBITAL STARBASE' : 'TRADING STATION' ?></p>
    <h2>Port · Sector <?= (int)$ship['sector'] ?></h2></div>
    <?php if ($isStarbase): ?>
    <img src="<?= \BNT\Core\GameArtwork::starbase() ?>" alt="Orbital starbase" width="1280" height="1280" class="world-art">
    <?php else: ?>
    <img src="<?= \BNT\Core\GameArtwork::station() ?>" alt="Orbital trading station" width="1280" height="1280" class="world-art">
    <?php endif; ?>
</section>

<?php if ($isStarbase): ?>
<div class="alert alert-success" style="background: rgba(46, 204, 113, 0.2); border-color: #2ecc71; margin-bottom: 20px;">
    <strong>🛡️ Starbase Services</strong><br>
    This is a protected starbase sector. Combat is prohibited here, and you can buy ship upgrades and equipment.
    <?php if ((int)$ship['sector'] === 1 && ($towNote = \BNT\Core\SchedulerTasks::towRuleText($config)) !== ''): ?><br><?= htmlspecialchars($towNote) ?><?php endif; ?>
</div>
<?php endif; ?>

<?php if (!empty($rumourOffers) && $rumourOffers['port']): ?>
<div class="alert alert-info" style="margin-bottom: 20px;">
    <strong>🍺 Buy a rumour</strong> (1 turn each, <?= (int)$rumourOffers['bought_today'] ?> of <?= (int)$rumourOffers['daily_limit'] ?> bought here today)<br>
    <small style="color:#95a5a6;">Rumours come from real events but are usually, not always, true. Your status page logs each one and reveals later whether it was.</small>
    <form method="POST" action="/rumours/buy" style="margin-top:10px; display:flex; gap:10px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button class="btn" name="tier" value="tavern" type="submit">Tavern talk &middot; <?= number_format($rumourOffers['tavern']['price']) ?> cr</button>
        <button class="btn" name="tier" value="informant" type="submit">Paid informant &middot; <?= number_format($rumourOffers['informant']['price']) ?> cr</button>
    </form>
    <small style="color:#95a5a6;">Tavern talk names a region of about ten sectors. A paid informant gives the exact sector and is more likely to be right.</small>
</div>
<?php endif; ?>

<?php if (!empty($blackMarket)): ?>
<div class="alert alert-error" style="margin-bottom: 20px; background: rgba(155, 89, 182, 0.2); border-color: #9b59b6;">
    <strong>🕳️ Black Market: <?= htmlspecialchars($blackMarket['name']) ?></strong><br>
    Illegal cargo. Every purchase or sale costs <strong><?= abs((int)$blackMarket['delta']) ?></strong> alignment and earns no trading bonus.
    Starbase inspectors, Federation scanners and police ships may find it, and then customs stops you: submit, bribe or flee.
    If you are destroyed, your killer takes it.<br>
    Dealer stock: <?= number_format($blackMarket['stock']) ?> &middot; you buy at <?= number_format($blackMarket['buy']) ?> &middot;
    you sell at <?= number_format($blackMarket['sell']) ?> &middot; you carry <?= number_format($blackMarket['carried']) ?> / <?= (int)$blackMarket['cap'] ?>
    <form method="POST" action="/port/trade" style="margin-top:10px; display:flex; gap:8px; flex-wrap:wrap;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <input type="hidden" name="commodity" value="contraband">
        <input aria-label="Black market units" type="number" name="amount" min="1" placeholder="Amount" required>
        <button class="btn" name="action" value="buy" onclick="return confirm('This will cost alignment. Continue?');">Buy</button>
        <button class="btn" name="action" value="sell" onclick="return confirm('This will cost alignment. Continue?');">Sell</button>
    </form>
</div>
<?php endif; ?>

<?php if (!empty($refusal)): ?>
<div class="alert alert-error" style="margin-bottom: 20px;"><strong>Service refused.</strong> <?= htmlspecialchars($refusal) ?></div>
<?php endif; ?>

<?php if (!empty($dropOff)): ?>
<div class="alert alert-info" style="margin-bottom: 20px;">
    <strong>🛃 Customs drop-off</strong><br>
    You hold <?= number_format($dropOff['units']) ?> seized <?= htmlspecialchars($dropOff['name']) ?> taken from wrecks and kills.
    <?php if ($dropOff['refusal']): ?>
        <?= htmlspecialchars($dropOff['refusal']) ?>.
    <?php else: ?>
        Customs pays <strong><?= number_format($dropOff['credits']) ?></strong> credits for all of it<?= $dropOff['alignment'] ? ' and raises your alignment by ' . (int)$dropOff['alignment'] : '' ?>.
        <form method="POST" action="/customs/dropoff" style="display:inline-flex; gap:8px; margin-left: 10px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input aria-label="Units to hand over (blank for all)" type="number" name="amount" min="1" max="<?= (int)$dropOff['units'] ?>" placeholder="All" style="width: 90px;">
            <button type="submit" class="btn">Hand in</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($isStarbase && !empty($fineQuote)): ?>
<?php if ($fineQuote['applicable']): ?>
<div class="alert alert-info" style="margin-bottom: 20px;">
    <strong>⚖️ Federation Office</strong><br>
    <?php if ($fineQuote['pirate_blocked']): ?>
        The Federation will not accept a fine from a Pirate. Climb out of the Pirate tier first.
    <?php else: ?>
        Pay a fine of <strong><?= number_format($fineQuote['fine']) ?></strong> credits to clear your Wanted status and restore your alignment to <?= (int)$fineQuote['restores_to'] ?>.
        <form method="POST" action="/port/fine" style="display:inline; margin-left: 10px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <button type="submit" class="btn" onclick="return confirm('Pay the Federation fine?');">Pay fine</button>
        </form>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Credits</div>
        <div class="stat-value"><?= number_format($ship['credits']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Cargo Space</div>
        <div class="stat-value"><?= number_format($usedHolds) ?> / <?= number_format($maxHolds) ?></div>
        <div class="stat-label" style="margin-top: 5px; font-size: 11px; color: #bbb;">
            Ore: <?= number_format($ship['ship_ore']) ?> | 
            Org: <?= number_format($ship['ship_organics']) ?> | 
            Goods: <?= number_format($ship['ship_goods']) ?> | 
            Energy: <?= number_format($ship['ship_energy']) ?>
            <?php if ($ship['ship_colonists'] > 0): ?>
            | Colonists: <?= number_format($ship['ship_colonists']) ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!empty($refill)): ?>
<div id="refill" style="margin: 20px 0; padding: 15px 20px; background: rgba(46, 204, 113, 0.08); border-left: 4px solid #2ecc71; border-radius: 5px;">
    <h3 style="margin: 0 0 10px 0;">Sell All and Refill</h3>
    <?php if ($refill['nothing_to_do']): ?>
    <p style="margin: 0 0 10px 0; color: #bbb;">Nothing to sell or buy here right now, with what you keep.</p>
    <?php else: ?>
    <table style="margin-bottom: 10px; border-collapse: collapse; min-width: 340px;">
        <caption style="text-align: left; color: #bbb; padding-bottom: 5px;">One order at today's prices: all of it happens or none of it.</caption>
        <tbody>
        <?php foreach ($refill['sell'] as $s): ?>
        <tr><th scope="row" style="text-align: left; font-weight: normal; padding: 2px 12px 2px 0;">Sell <?= number_format($s['amount']) ?> <?= htmlspecialchars($s['commodity']) ?></th>
            <td style="text-align: right; padding: 2px 12px;">@ <?= number_format($s['unit_price']) ?></td>
            <td style="text-align: right; color: #2ecc71;">+<?= number_format($s['credits']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($refill['buy'] !== null): ?>
        <tr><th scope="row" style="text-align: left; font-weight: normal; padding: 2px 12px 2px 0;">Buy <?= number_format($refill['buy']['amount']) ?> <?= htmlspecialchars($refill['buy']['commodity']) ?>
            <small style="color: #999;">(as much as your <?= ['holds' => 'free holds', 'stock' => 'the port\'s stock', 'credits' => 'credits', 'quota' => 'the port\'s trade limit'][$refill['buy_limited_by']] ?? 'free holds' ?> allow)</small></th>
            <td style="text-align: right; padding: 2px 12px;">@ <?= number_format($refill['buy']['unit_price'], 2) ?></td>
            <td style="text-align: right; color: #e74c3c;">-<?= number_format($refill['buy']['credits']) ?></td></tr>
        <?php endif; ?>
        <tr><th scope="row" style="text-align: left; padding: 2px 12px 2px 0;"><?= $refill['profit'] >= 0 ? 'Profit' : 'Spent' ?></th><td></td>
            <td style="text-align: right; font-weight: bold;"><?= number_format(abs($refill['profit'])) ?> cr</td></tr>
        </tbody>
    </table>
    <form action="/port/refill" method="post" style="margin-bottom: 10px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <input type="hidden" name="expect" value="<?= htmlspecialchars($refill['signature']) ?>">
        <button type="submit" class="btn btn-primary">Sell all and refill</button>
    </form>
    <?php endif; ?>
    <details>
        <summary style="cursor: pointer; color: #3498db;">What to keep<?= $refill['buy_choices'] !== [] ? ' and refill with' : '' ?></summary>
        <form action="/port/refill-keep" method="post" style="display: flex; gap: 12px; flex-wrap: wrap; align-items: end; margin-top: 10px;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <?php foreach ($refill['keep'] as $c => $k): ?>
            <label style="display: flex; flex-direction: column; font-size: 12px; color: #bbb;">Keep <?= htmlspecialchars($c) ?>
                <input type="number" name="keep[<?= htmlspecialchars($c) ?>]" value="<?= (int)$k ?>" min="0" style="width: 110px;"></label>
            <?php endforeach; ?>
            <?php if ($refill['buy_choices'] !== []): ?>
            <label style="display: flex; flex-direction: column; font-size: 12px; color: #bbb;">Refill with
                <select name="buy">
                    <option value="">nothing</option>
                    <?php foreach ($refill['buy_choices'] as $c): ?>
                    <option value="<?= htmlspecialchars($c) ?>" <?= $refill['buy_choice'] === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <?php endif; ?>
            <button type="submit" class="btn">Update preview</button>
        </form>
        <p style="font-size: 12px; color: #999; margin: 8px 0 0 0;">By default all your energy is kept (it powers shields and beams). Colonists are never sold.</p>
    </details>
</div>
<?php endif; ?>

<?php $quotaLeft = \BNT\Services\TradeService::quotaLeft($sector); ?>
<h3>Trading</h3>
<?php if ($quotaLeft !== null): ?>
<p style="margin: -5px 0 12px 0; color: <?= $quotaLeft === 0 ? '#e74c3c' : '#f39c12' ?>;">
    <strong>Scarcity:</strong>
    <?= $quotaLeft === 0 ? 'this port has reached its trade limit for this round.'
        : 'this port can trade ' . number_format($quotaLeft) . ' more units this round (of ' . number_format((int)$sector['trade_quota']) . ', bought and sold together).' ?>
</p>
<?php endif; ?>

<?php
$tradeCommodities = ['ore', 'organics', 'goods', 'energy'];
$portSelling = [];
$portBuying = [];
foreach ($tradeCommodities as $c) {
    if ($prices[$c]['canSell']) {
        $portSelling[] = $c;
    }
    if ($prices[$c]['canBuy']) {
        $portBuying[] = $c;
    }
}
$commodityList = static function (array $list): string {
    if ($list === []) {
        return 'nothing';
    }
    return count($list) === 1 ? $list[0] : implode(', ', array_slice($list, 0, -1)) . ' and ' . end($list);
};
?>
<p style="margin: 0 0 12px 0;">
    <?php if ($portType === 'none'): ?>
    <strong>No trade port:</strong> nothing is bought or sold here.
    <?php elseif ($portSelling === [] && $portBuying === []): ?>
    <strong><?= htmlspecialchars(ucfirst($portType)) ?> port:</strong> nothing is bought or sold here.
    <?php else: ?>
    <strong><?= htmlspecialchars(ucfirst($portType)) ?> port:</strong>
    selling <?= htmlspecialchars($commodityList($portSelling)) ?>; buying <?= htmlspecialchars($commodityList($portBuying)) ?>.
    <?php endif; ?>
</p>

<table>
    <thead>
        <tr>
            <th scope="col">Commodity</th>
            <th scope="col">Port Status</th>
            <th scope="col">Price</th>
            <th scope="col">Port stock</th>
            <th scope="col">In your holds</th>
            <th scope="col">Trade</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($tradeCommodities as $commodity): ?>
        <?php
        $row = $prices[$commodity];
        $held = (int)$ship["ship_$commodity"];
        ?>
        <tr>
            <th scope="row" style="text-transform: capitalize;"><?= htmlspecialchars($commodity) ?></th>
            <td>
                <?php if ($row['canSell'] && $row['canBuy']): ?>
                    Selling and buying
                <?php elseif ($row['canSell']): ?>
                    Selling
                <?php elseif ($row['canBuy']): ?>
                    Buying
                <?php else: ?>
                    <span style="color: #888;">Not traded here</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($row['canSell'] && $row['canBuy']): ?>
                    costs <?= number_format($row['buy']) ?> cr each; pays <?= number_format($row['sell']) ?> cr each
                <?php elseif ($row['canSell']): ?>
                    costs <?= number_format($row['buy']) ?> cr each
                <?php elseif ($row['canBuy']): ?>
                    pays <?= number_format($row['sell']) ?> cr each
                <?php else: ?>
                    <span style="color: #888;">n/a</span>
                <?php endif; ?>
            </td>
            <td><?= number_format($row['stock']) ?></td>
            <td><?= number_format($held) ?></td>
            <td>
                <?php if ($row['canSell']): ?>
                <form action="/port/trade" method="post" style="display: inline-block; margin-right: 10px;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <input type="hidden" name="action" value="buy">
                    <input type="hidden" name="commodity" value="<?= htmlspecialchars($commodity) ?>">
                    <input aria-label="Units of <?= htmlspecialchars($commodity) ?> to buy" type="number" name="amount" min="1" max="<?= max(1, min(10000, $freeHolds)) ?>" value="<?= max(1, min(100, $freeHolds)) ?>" style="width: 80px; display: inline-block;" <?= $freeHolds < 1 ? 'disabled' : '' ?>>
                    <button type="submit" class="btn" <?= $freeHolds < 1 ? 'disabled title="Your cargo holds are full" style="opacity: 0.5; cursor: not-allowed;"' : '' ?>>Buy</button>
                </form>
                <?php endif; ?>

                <?php if ($row['canBuy'] && $held > 0): ?>
                <form action="/port/trade" method="post" style="display: inline-block;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <input type="hidden" name="action" value="sell">
                    <input type="hidden" name="commodity" value="<?= htmlspecialchars($commodity) ?>">
                    <input aria-label="Units of <?= htmlspecialchars($commodity) ?> to sell" type="number" name="amount" min="1" max="<?= $held ?>" value="<?= $held ?>" style="width: 80px; display: inline-block;">
                    <button type="submit" class="btn">Sell</button>
                </form>
                <?php elseif ($row['canBuy']): ?>
                <span style="color: #888; font-size: 12px;">You have no <?= htmlspecialchars($commodity) ?> to sell</span>
                <?php endif; ?>

                <?php if (!$row['canBuy'] && !$row['canSell']): ?>
                    <span style="color: #888; font-size: 12px;">Not available</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<div style="margin-top: 30px;">
    <h3>Colonists</h3>
    <div style="background: rgba(46, 204, 113, 0.2); padding: 20px; border-radius: 8px; margin-top: 15px;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
            <div>
                <strong>Port Colonists:</strong> <?= number_format($sector['port_colonists'] ?? 0) ?>
            </div>
            <div>
                <strong>Your Colonists:</strong> <?= number_format($ship['ship_colonists']) ?>
            </div>
        </div>
        
        <div style="display: flex; gap: 15px; flex-wrap: wrap;">
            <?php if (($sector['port_colonists'] ?? 0) > 0): ?>
            <form action="/port/colonists" method="post" style="display: inline-block;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="action" value="load">
                <label for="f-amount" style="display: block; margin-bottom: 5px; color: #2ecc71;">Load Colonists from Port</label>
                <div style="display: flex; gap: 10px; align-items: center;">
                    <?php $colonistRoom = min(10000, (int)($sector['port_colonists'] ?? 0), $freeHolds); ?>
                    <input id="f-amount" type="number" name="amount" min="1" max="<?= max(1, $colonistRoom) ?>" value="<?= max(1, min(100, $colonistRoom)) ?>" style="width: 100px; display: inline-block;" <?= $freeHolds < 1 ? 'disabled' : '' ?>>
                    <button type="submit" class="btn" style="background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;<?= $freeHolds < 1 ? ' opacity: 0.5; cursor: not-allowed;' : '' ?>" <?= $freeHolds < 1 ? 'disabled title="Your cargo holds are full"' : '' ?>>Load</button>
                </div>
            </form>
            <?php endif; ?>
            
            <?php if ($ship['ship_colonists'] > 0): ?>
            <form action="/port/colonists" method="post" style="display: inline-block;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="action" value="unload">
                <label for="f-amount-2" style="display: block; margin-bottom: 5px; color: #3498db;">Unload Colonists to Port</label>
                <div style="display: flex; gap: 10px; align-items: center;">
                    <input id="f-amount-2" type="number" name="amount" min="1" max="<?= (int)$ship['ship_colonists'] ?>" value="<?= min(100, (int)$ship['ship_colonists']) ?>" style="width: 100px; display: inline-block;">
                    <button type="submit" class="btn">Unload</button>
                </div>
            </form>
            <?php endif; ?>
        </div>
        
        <p style="margin-top: 15px; color: #7f8c8d; font-size: 12px;">
            Colonists can be transported to colonize planets or transferred to other ports. Each colonist takes 1 cargo space.
        </p>
    </div>
</div>

<?php if ($isStarbase): ?>
<div style="margin-top: 30px;">
    <h3>🛡️ Starbase Services</h3>
    
    <div style="background: rgba(46, 204, 113, 0.2); padding: 20px; border-radius: 8px; margin-top: 15px;">
        <h4>Ship Upgrades</h4>
        <p style="margin-bottom: 15px;">Upgrade your ship components to improve performance.</p>
        <a href="/upgrades" class="btn" style="background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;">
            Go to Ship Upgrades
        </a>
    </div>
    
    <div style="background: rgba(52, 152, 219, 0.2); padding: 20px; border-radius: 8px; margin-top: 15px;">
        <h4>Equipment Purchase</h4>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px; margin-top: 15px;">
            <div style="background: rgba(22, 33, 62, 0.6); padding: 15px; border-radius: 8px;">
                <strong>Fighters</strong>
                <div style="margin: 10px 0;">
                    <div>Your Stock: <?= number_format($ship['ship_fighters']) ?> of <?= number_format($maxFighters) ?></div>
                    <div style="color: #2ecc71;">Price: <?= number_format($config['starbase']['fighter_price'] ?? 50) ?> cr each</div>
                </div>
                <form action="/port/purchase" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <input type="hidden" name="item" value="fighters">
                    <div style="display: flex; gap: 10px; align-items: center; margin-top: 10px;">
                        <?php $fighterRoom = max(0, $maxFighters - (int)$ship['ship_fighters']); ?>
                        <input aria-label="Fighters amount" type="number" name="amount" min="1" max="<?= max(1, $fighterRoom) ?>" value="<?= max(1, min(10, $fighterRoom)) ?>" style="width: 100px;" <?= $fighterRoom < 1 ? 'disabled' : '' ?>>
                        <button type="submit" class="btn" <?= $fighterRoom < 1 ? 'disabled title="Your ship carries all the fighters it can hold" style="opacity: 0.5; cursor: not-allowed;"' : '' ?>>Buy Fighters</button>
                    </div>
                </form>
            </div>
            
            <div style="background: rgba(22, 33, 62, 0.6); padding: 15px; border-radius: 8px;">
                <strong>Torpedoes</strong>
                <div style="margin: 10px 0;">
                    <div>Your Stock: <?= number_format($ship['torps']) ?> of <?= number_format($maxTorps) ?></div>
                    <div style="color: #2ecc71;">Price: <?= number_format($config['starbase']['torpedo_price'] ?? 100) ?> cr each</div>
                </div>
                <form action="/port/purchase" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                    <input type="hidden" name="item" value="torpedoes">
                    <div style="display: flex; gap: 10px; align-items: center; margin-top: 10px;">
                        <?php $torpRoom = max(0, $maxTorps - (int)$ship['torps']); ?>
                        <input aria-label="Torpedoes amount" type="number" name="amount" min="1" max="<?= max(1, $torpRoom) ?>" value="<?= max(1, min(10, $torpRoom)) ?>" style="width: 100px;" <?= $torpRoom < 1 ? 'disabled' : '' ?>>
                        <button type="submit" class="btn" <?= $torpRoom < 1 ? 'disabled title="Your ship carries all the torpedoes it can hold" style="opacity: 0.5; cursor: not-allowed;"' : '' ?>>Buy Torpedoes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <div style="background: rgba(155, 89, 182, 0.2); padding: 20px; border-radius: 8px; margin-top: 15px;">
        <h4>Special Devices</h4>
        <p style="font-size: 12px; color: #95a5a6; margin: 5px 0 0;">Use space beacons, warp editors and genesis torpedoes from the <a href="/devices" style="color:#3498db;">Devices</a> page.</p>
        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 15px;">
        <?php foreach ($devices as $dev): ?>
        <div style="background: rgba(22, 33, 62, 0.6); padding: 15px; border-radius: 8px; margin-top: 15px;">
            <strong><?= htmlspecialchars($dev['name']) ?></strong>
            <div style="margin: 10px 0;">
                <?php if ($dev['kind'] === 'flag'): ?>
                    <div>Installed: <?= $dev['owned'] ? '<span style="color:#2ecc71;">Yes</span>' : 'No' ?></div>
                <?php else: ?>
                    <div>Your Stock: <?= number_format((int)$dev['owned']) ?><?= $dev['max'] !== null ? ' of ' . number_format((int)$dev['max']) : '' ?></div>
                <?php endif; ?>
                <div style="color: #9b59b6;">Price: <?= number_format((int)$dev['price']) ?> cr</div>
                <div style="font-size: 12px; color: #95a5a6; margin-top: 5px;"><?= htmlspecialchars($dev['description']) ?></div>
            </div>
            <?php if ($dev['can_buy']): ?>
            <form action="/port/purchase-device" method="post" style="margin-top: 10px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="device" value="<?= htmlspecialchars($dev['device']) ?>">
                <button type="submit" class="btn" style="background: rgba(155, 89, 182, 0.3); border-color: #9b59b6;">
                    Purchase <?= htmlspecialchars($dev['name']) ?>
                </button>
            </form>
            <?php else: ?>
            <div style="font-size: 12px; color: #95a5a6;"><?= htmlspecialchars($dev['unavailable'] ?? ($dev['kind'] === 'flag' ? 'Already installed' : 'You are carrying the most allowed')) ?></div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div style="margin-top: 30px;">
    <h3>Quick Trade</h3>
    <p>Enter the amount and click Buy or Sell to trade.</p>

    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; margin-top: 15px;">
        <h4>Trade Formula</h4>
        <p>Prices fluctuate based on port inventory. Buy low, sell high!</p>
        <ul class="hint-list">
            <li>Buying here costs more when the port's stock is low</li>
            <li>Selling here pays less when the port's stock is high</li>
            <li>Find profitable trade routes between ports</li>
        </ul>
    </div>
</div>

<div style="margin-top: 30px;">
    <form action="/port/exit" method="post" style="display: inline;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Exit Port</button>
    </form>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
