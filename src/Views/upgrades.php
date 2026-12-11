<h2>Ship Upgrades</h2>

<div class="stat-grid" style="margin-bottom: 25px;">
    <div class="stat-card">
        <div class="stat-label">Available Credits</div>
        <div class="stat-value" style="color: #2ecc71;"><?= number_format((int)$ship['credits']) ?></div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Total Ship Level</div>
        <div class="stat-value" style="color: #3498db;"><?= number_format($totalLevel) ?></div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Ship Name</div>
        <div class="stat-value" style="color: #9b59b6; font-size: 18px;">
            <?= htmlspecialchars($ship['character_name']) ?>
        </div>
    </div>
</div>

<div style="margin-bottom: 20px; padding: 15px; background: rgba(52, 152, 219, 0.1); border-left: 4px solid #3498db; border-radius: 5px;">
    <p style="color: #e0e0e0; margin: 0;">
        <strong>Upgrade your ship components to improve performance!</strong><br>
        Each upgrade increases the component level and improves its effectiveness.
        Costs increase exponentially with each level. You can downgrade components for a 50% refund if needed.
        Enter how many levels to buy or sell in one go (up to <?= \BNT\Models\Upgrade::MAX_LEVELS_PER_ORDER ?>).
    </p>
</div>

<?php if (!empty($target)): ?>
<div class="alert <?= $target['ready'] ? 'alert-success' : 'alert-info' ?>" id="upgrade-target" style="margin-bottom: 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
    <span>🎯 Saving for <?= htmlspecialchars(\BNT\Services\UpgradeTarget::describe($target)) ?></span>
    <form method="post" action="/upgrades/target" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <input type="hidden" name="clear" value="1">
        <button class="btn" type="submit">Clear target</button>
    </form>
</div>
<?php endif; ?>

<?php if (!$atStarbase): ?>
<div class="alert alert-error" style="margin-bottom: 20px;">Upgrades are bought and sold at a starbase, such as sector 1. You can check the prices here.</div>
<?php endif; ?>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 30px;">
    <?php foreach ($upgradeInfo as $info): ?>
    <?php $canUp = $info['can_afford'] && $atStarbase; $canDown = $info['current_level'] > 0 && $atStarbase; ?>
    <div style="background: rgba(15, 76, 117, 0.3); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <div style="display: flex; justify-content: space-between; align-items: start; margin-bottom: 15px;">
            <div>
                <h3 style="color: #3498db; margin: 0 0 5px 0; font-size: 18px;">
                    <span style="font-size: 24px; margin-right: 8px;"><?= $info['icon'] ?></span>
                    <?= htmlspecialchars($info['name']) ?>
                </h3>
                <p style="color: #95a5a6; font-size: 13px; margin: 0;">
                    <?= htmlspecialchars($info['description']) ?>
                </p>
            </div>
        </div>

        <div style="background: rgba(22, 33, 62, 0.6); padding: 15px; border-radius: 5px; margin-bottom: 15px;">
            <div style="display: flex; justify-content: space-between; margin-bottom: 8px;">
                <span style="color: #95a5a6;">Current Level:</span>
                <span style="color: #3498db; font-weight: bold; font-size: 18px;">
                    <?= number_format($info['current_level']) ?> <small style="color: #95a5a6; font-size: 12px; font-weight: normal;">of <?= (int)$info['max_level'] ?></small>
                </span>
            </div>
            <?php if ($info['maxed']): ?>
            <div style="display: flex; justify-content: space-between;">
                <span style="color: #95a5a6;">Next Level Cost:</span>
                <span style="color: #f1c40f; font-weight: bold;">Maximum level for your class (<?= (int)$info['max_level'] ?>)</span>
            </div>
            <?php else: ?>
            <div style="display: flex; justify-content: space-between;">
                <span style="color: #95a5a6;">Next Level Cost:</span>
                <span style="color: <?= $info['can_afford'] ? '#2ecc71' : '#e74c3c' ?>; font-weight: bold;">
                    <?= number_format($info['upgrade_cost']) ?> CR
                </span>
            </div>
            <div style="display: flex; justify-content: space-between; margin-top: 8px;">
                <span style="color: #95a5a6;">You Can Afford:</span>
                <span style="color: #e0e0e0;">
                    <?= $info['affordable_levels'] >= \BNT\Models\Upgrade::MAX_LEVELS_PER_ORDER ? number_format(\BNT\Models\Upgrade::MAX_LEVELS_PER_ORDER) . '+' : number_format($info['affordable_levels']) ?>
                    level<?= $info['affordable_levels'] === 1 ? '' : 's' ?>
                </span>
            </div>
            <?php endif; ?>
        </div>

        <div style="display: flex; gap: 10px;">
            <!-- Upgrade Form -->
            <form action="/upgrades/upgrade" method="post" style="flex: 1; display: flex; gap: 6px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="component" value="<?= htmlspecialchars($info['key']) ?>">
                <input aria-label="Levels of <?= htmlspecialchars($info['name']) ?> to buy" type="number" name="levels" min="1"
                       max="<?= max(1, $info['affordable_levels']) ?>" value="1" style="width: 60px;" <?= !$canUp ? 'disabled' : '' ?>>
                <button
                    type="submit"
                    style="width: 100%; padding: 10px; background: <?= $canUp ? 'rgba(46, 204, 113, 0.3)' : 'rgba(127, 140, 141, 0.3)' ?>; color: <?= $canUp ? '#2ecc71' : '#7f8c8d' ?>; border: 1px solid <?= $canUp ? '#2ecc71' : '#7f8c8d' ?>; border-radius: 5px; cursor: <?= $canUp ? 'pointer' : 'not-allowed' ?>; font-weight: bold; transition: all 0.3s;"
                    <?= !$canUp ? 'disabled' : '' ?>
                    <?= $canUp ? 'onmouseover="this.style.background=\'rgba(46, 204, 113, 0.5)\'" onmouseout="this.style.background=\'rgba(46, 204, 113, 0.3)\'"' : '' ?>
                >
                    ↑ Upgrade
                </button>
            </form>

            <!-- Downgrade Form -->
            <form action="/upgrades/downgrade" method="post" style="flex: 1; display: flex; gap: 6px;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="component" value="<?= htmlspecialchars($info['key']) ?>">
                <input aria-label="Levels of <?= htmlspecialchars($info['name']) ?> to sell" type="number" name="levels" min="1"
                       max="<?= max(1, min($info['current_level'], \BNT\Models\Upgrade::MAX_LEVELS_PER_ORDER)) ?>" value="1" style="width: 60px;" <?= !$canDown ? 'disabled' : '' ?>>
                <button
                    type="submit"
                    style="width: 100%; padding: 10px; background: <?= $canDown ? 'rgba(230, 126, 34, 0.3)' : 'rgba(127, 140, 141, 0.3)' ?>; color: <?= $canDown ? '#e67e22' : '#7f8c8d' ?>; border: 1px solid <?= $canDown ? '#e67e22' : '#7f8c8d' ?>; border-radius: 5px; cursor: <?= $canDown ? 'pointer' : 'not-allowed' ?>; font-weight: bold; transition: all 0.3s;"
                    <?= !$canDown ? 'disabled' : '' ?>
                    <?= $canDown ? 'onmouseover="this.style.background=\'rgba(230, 126, 34, 0.5)\'" onmouseout="this.style.background=\'rgba(230, 126, 34, 0.3)\'"' : '' ?>
                    onclick="return confirm('Downgrade <?= htmlspecialchars($info['name']) ?> by ' + this.form.levels.value + ' level(s)? You get back half of what those levels cost.');"
                >
                    ↓ Downgrade
                </button>
            </form>
        </div>
        <?php if (!$info['maxed']): ?>
        <form action="/upgrades/target" method="post" style="display: flex; gap: 6px; align-items: center; margin-top: 10px; font-size: 13px; color: #95a5a6;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input type="hidden" name="component" value="<?= htmlspecialchars($info['key']) ?>">
            <label for="target-<?= htmlspecialchars($info['key']) ?>">Save for level</label>
            <?php $isTarget = !empty($target) && $target['component'] === $info['key']; ?>
            <input id="target-<?= htmlspecialchars($info['key']) ?>" type="number" name="level" min="<?= $info['current_level'] + 1 ?>" max="<?= (int)$info['max_level'] ?>"
                   value="<?= $isTarget ? (int)$target['level'] : $info['current_level'] + 1 ?>" style="width: 60px;">
            <button type="submit" class="btn" style="padding: 4px 10px;"><?= $isTarget ? 'Change target' : 'Set target' ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>

<?php if (!empty($refit)): ?>
<?php $pct = fn(float $m): string => round($m * 100) . '%'; ?>
<div id="refit" style="margin-top: 10px; padding: 20px; background: rgba(15, 76, 117, 0.2); border-radius: 8px;">
    <h3 style="color: #3498db; margin: 0 0 8px 0;">Refit: Change Ship Type</h3>
    <p style="color: #e0e0e0; margin: 0 0 15px 0; font-size: 14px;">
        Your ship is a <strong><?= htmlspecialchars($refit['current_name']) ?></strong>
        (cargo holds <?= number_format($refit['current_holds']) ?>, <?= number_format($refit['used_holds']) ?> in use).
        The starbase shipyard can refit it as another type for
        <strong style="color: #f39c12;"><?= number_format($refit['cost']) ?> credits</strong>; cargo and devices stay as they are, and so do component levels up to the new type's limits (levels
        above them are sold back at the usual half refund). Your cargo must fit the new holds.
        <?php if ($refit['ready_at'] !== null): ?>
        <br><span style="color: #f39c12;">Your ship was refitted recently; the next refit is possible at <?= htmlspecialchars($refit['ready_at']) ?>.</span>
        <?php endif; ?>
    </p>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 15px;">
        <?php foreach ($refit['options'] as $opt): ?>
        <div style="background: rgba(15, 76, 117, 0.3); padding: 15px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
            <h4 style="margin: 0 0 5px 0; color: #ecf0f1;"><?= $opt['icon'] ?> <?= htmlspecialchars($opt['name']) ?></h4>
            <p style="color: #95a5a6; font-size: 13px; margin: 0 0 10px 0;"><?= htmlspecialchars($opt['description']) ?></p>
            <table style="width: 100%; font-size: 13px; color: #bdc3c7;">
                <tr><th scope="row" style="text-align: left; font-weight: normal;">Cargo holds</th><td style="text-align: right;"><?= number_format($opt['holds']) ?> (<?= $pct((float)$opt['cargo_multiplier']) ?>)</td></tr>
                <tr><th scope="row" style="text-align: left; font-weight: normal;">Turns per jump</th><td style="text-align: right;"><?= $pct((float)$opt['turn_cost_multiplier']) ?></td></tr>
                <tr><th scope="row" style="text-align: left; font-weight: normal;">Combat damage</th><td style="text-align: right;"><?= $pct((float)$opt['combat_multiplier']) ?></td></tr>
                <tr><th scope="row" style="text-align: left; font-weight: normal;">Armour and shields</th><td style="text-align: right;"><?= $pct((float)$opt['defense_multiplier']) ?></td></tr>
                <?php if (!empty($opt['cloak_bonus'])): ?><tr><th scope="row" style="text-align: left; font-weight: normal;">Cloak</th><td style="text-align: right;">counts +<?= (int)$opt['cloak_bonus'] ?> levels</td></tr><?php endif; ?>
                <?php if (!empty($opt['sensor_bonus'])): ?><tr><th scope="row" style="text-align: left; font-weight: normal;">Sensors</th><td style="text-align: right;">count +<?= (int)$opt['sensor_bonus'] ?> levels</td></tr><?php endif; ?>
                <tr><th scope="row" style="text-align: left; font-weight: normal;">Level limits</th><td style="text-align: right; font-size: 12px;"><?= htmlspecialchars(implode(', ', array_map(fn($k, $v) => (\BNT\Models\Upgrade::getComponentInfo($k)['name'] ?? $k) . ' ' . $v, array_keys($opt['caps']), $opt['caps']))) ?></td></tr>
            </table>
            <?php if (!empty($opt['trim']['levels'])): ?>
            <p style="color: #e67e22; font-size: 13px; margin: 8px 0 0 0;">Sold back on refit for <?= number_format((int)$opt['trim']['refund']) ?> credits: <?= htmlspecialchars(\BNT\Services\ShipClassCaps::describe($opt['trim'])) ?></p>
            <?php endif; ?>
            <form action="/upgrades/refit" method="post" style="margin-top: 10px;"
                  onsubmit="return confirm('Refit your ship as a <?= htmlspecialchars($opt['name']) ?> for <?= number_format($opt['cost']) ?> credits?<?= !empty($opt['trim']['levels']) ? ' Levels above its limits are sold back for ' . number_format((int)$opt['trim']['refund']) . ' credits.' : '' ?>');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                <input type="hidden" name="ship_type" value="<?= htmlspecialchars($opt['type']) ?>">
                <button type="submit" class="btn" style="width: 100%;"
                    <?= $opt['blocked'] !== null ? 'disabled title="' . htmlspecialchars($opt['blocked']) . '"' : '' ?>>
                    Refit as <?= htmlspecialchars($opt['name']) ?>
                </button>
                <?php if ($opt['blocked'] !== null && $refit['at_starbase']): ?>
                <small style="display: block; color: #e67e22; margin-top: 5px;"><?= htmlspecialchars($opt['blocked']) ?></small>
                <?php endif; ?>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div style="margin-top: 30px; padding: 20px; background: rgba(15, 76, 117, 0.2); border-radius: 8px;">
    <h3 style="color: #3498db; margin-bottom: 15px;">Component Details</h3>
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 15px;">
        <div>
            <h4 style="color: #2ecc71; margin: 0 0 8px 0; font-size: 14px;">Offensive</h4>
            <ul style="list-style: none; padding: 0; color: #95a5a6; font-size: 13px;">
                <li style="margin-bottom: 5px;">⚔️ <strong>Beams:</strong> Direct damage weapons</li>
                <li style="margin-bottom: 5px;">🚀 <strong>Torpedoes:</strong> Long-range missiles</li>
            </ul>
        </div>
        <div>
            <h4 style="color: #3498db; margin: 0 0 8px 0; font-size: 14px;">Defensive</h4>
            <ul style="list-style: none; padding: 0; color: #95a5a6; font-size: 13px;">
                <li style="margin-bottom: 5px;">🛡️ <strong>Shields:</strong> Energy-based protection</li>
                <li style="margin-bottom: 5px;">🔰 <strong>Armor:</strong> Physical damage reduction</li>
                <li style="margin-bottom: 5px;">🛡️ <strong>Hull:</strong> Cargo capacity & structure</li>
            </ul>
        </div>
        <div>
            <h4 style="color: #9b59b6; margin: 0 0 8px 0; font-size: 14px;">Utility</h4>
            <ul style="list-style: none; padding: 0; color: #95a5a6; font-size: 13px;">
                <li style="margin-bottom: 5px;">⚡ <strong>Engines:</strong> Speed & maneuverability</li>
                <li style="margin-bottom: 5px;">🔋 <strong>Power:</strong> Energy generation</li>
                <li style="margin-bottom: 5px;">💻 <strong>Computer:</strong> Targeting systems</li>
                <li style="margin-bottom: 5px;">📡 <strong>Sensors:</strong> Detection range</li>
                <li style="margin-bottom: 5px;">👻 <strong>Cloak:</strong> Stealth capability</li>
            </ul>
        </div>
    </div>
</div>

<div style="margin-top: 20px; padding: 15px; background: rgba(230, 126, 34, 0.1); border-left: 4px solid #e67e22; border-radius: 5px;">
    <p style="color: #e0e0e0; margin: 0; font-size: 14px;">
        <strong>💡 Tips:</strong>
    </p>
    <ul style="color: #95a5a6; font-size: 13px; margin: 10px 0 0 20px;">
        <li>Upgrade costs increase exponentially - plan your build carefully!</li>
        <li>Balanced upgrades are often more effective than specializing too early</li>
        <li>Downgrading refunds 50% - useful for respeccing your ship</li>
        <li>Higher levels provide greater benefits but become very expensive</li>
    </ul>
</div>

<div style="margin-top: 20px;">
    <a href="/main" class="btn">← Back to Main</a>
    <a href="/status" class="btn">View Ship Status</a>
</div>
