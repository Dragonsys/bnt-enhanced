<h2>Player Rankings</h2>

<div style="margin-bottom: 20px;">
    <?php if ($ship): ?><a href="/player/search" class="btn">🔍 Search Players</a><?php endif; ?>
    <a href="/ranking/teams" class="btn">👥 Team Rankings</a>
    <a href="/ranking/factions" class="btn">🏴 Faction Rankings</a>
    <?php if (!$ship): ?><a href="/" class="btn">Sign in or sign up</a><?php endif; ?>
</div>

<?php
// The damage ranking (issue #319): a second tab beside Score while it is switched on and its database update is applied.
$damageView = !empty($damageRanking) && $sortBy === 'damage';
$tabStyle = 'border-color: #f39c12; color: #f39c12; font-weight: bold;';
?>
<?php if (!empty($damageRanking)): ?>
<div style="margin-bottom: 20px;">
    <a href="/ranking?sort=score" class="btn" style="<?= $damageView ? '' : $tabStyle ?>"<?= $damageView ? '' : ' aria-current="page"' ?>>Score</a>
    <a href="/ranking?sort=damage" class="btn" style="<?= $damageView ? $tabStyle : '' ?>"<?= $damageView ? ' aria-current="page"' : '' ?>>Damage</a>
</div>
<?php endif; ?>

<div class="stat-grid" style="margin-bottom: 25px;">
    <div class="stat-card">
        <div class="stat-label">Total Players</div>
        <div class="stat-value"><?= number_format($playerCount) ?></div>
    </div>

    <?php if ($ship): ?>
    <div class="stat-card">
        <div class="stat-label"><?= $damageView ? 'Your Score Rank' : 'Your Rank' ?></div>
        <div class="stat-value" style="color: #f39c12;">
            <?= $currentPlayerRank ? '#' . number_format($currentPlayerRank) : 'Unranked' ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="stat-card">
        <div class="stat-label">Displaying</div>
        <div class="stat-value"><?= number_format(min(count($rankings), $maxRank)) ?></div>
    </div>
</div>

<div style="margin-bottom: 20px;">
    <p style="color: #95a5a6; font-size: 14px;">
        Showing the top <?= number_format($maxRank) ?> ships. A destroyed ship stays on the list, marked Destroyed, with the score it had when it was lost.<?= $damageView ? ' Ranked by damage score for this round.' : ' Click column headers to sort.' ?>
    </p>
</div>

<?php if (empty($rankings)): ?>
    <div class="alert alert-info">
        No players found.
    </div>
<?php else: ?>
    <?php if ($damageView): $weights = $damageRanking->weights(); ?>
    <div style="overflow-x: auto;">
        <table>
            <thead>
                <tr>
                    <th style="width: 60px;">Rank</th>
                    <th style="width: 120px;">Damage score ▼</th>
                    <th>Player</th>
                    <th style="width: 110px;" title="Ships destroyed, <?= number_format($weights['weight_ship']) ?> points each">Ships</th>
                    <th style="width: 110px;" title="Enemy fighters destroyed, <?= number_format($weights['weight_fighter']) ?> per fighter">Fighters</th>
                    <th style="width: 130px;" title="Planet fighters destroyed, <?= number_format($weights['weight_planet_damage']) ?> per fighter">Planet damage</th>
                    <th style="width: 110px;" title="Planets captured, <?= number_format($weights['weight_planet_taken']) ?> points each">Planets taken</th>
                    <th style="width: 150px;">Team</th>
                    <th style="width: 80px;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rankings as $player): ?>
                <tr style="<?= $ship && $player['ship_id'] == $ship['ship_id'] ? 'background: rgba(52, 152, 219, 0.2); font-weight: bold;' : '' ?>">
                    <td style="text-align: center;">
                        <span style="color: <?= $player['rank'] <= 3 ? '#f39c12' : '#95a5a6' ?>;">#<?= number_format($player['rank']) ?></span>
                    </td>
                    <td style="text-align: right; color: #e74c3c; font-weight: bold;"><?= number_format((int)$player['damage_score']) ?></td>
                    <td>
                        <?php if ($ship): ?>
                        <a href="/player/<?= (int)$player['ship_id'] ?>" style="color: #3498db; font-weight: bold; text-decoration: none;">
                            <?= htmlspecialchars($player['character_name']) ?>
                        </a><?php else: ?><span style="color: #3498db; font-weight: bold;"><?= htmlspecialchars($player['character_name']) ?></span><?php endif; ?><?= (!empty($alignmentService) && $alignmentService->isProtectedRow($player)) ? ' <span title="Under newbie protection">🛡️</span>' : '' ?><?= !empty($player['ship_destroyed']) ? ' <span class="rank-destroyed" title="This ship was destroyed. Its score stays as it was.">Destroyed</span>' : '' ?>
                    </td>
                    <td style="text-align: right;"><?= number_format((int)$player['round_ships_destroyed']) ?></td>
                    <td style="text-align: right;"><?= number_format((int)$player['round_fighters_destroyed']) ?></td>
                    <td style="text-align: right;"><?= number_format((int)$player['round_planet_damage']) ?></td>
                    <td style="text-align: right;"><?= number_format((int)$player['round_planets_taken']) ?></td>
                    <td>
                        <?php if ($player['team_name']): ?>
                            <span style="color: #9b59b6;"><?= htmlspecialchars($player['team_name']) ?></span>
                        <?php else: ?>
                            <span style="color: #7f8c8d; font-style: italic;">None</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: center;">
                        <?php if ($player['is_online']): ?>
                            <span style="color: #2ecc71; font-weight: bold;" title="Online in last 5 minutes">● Online</span>
                        <?php else: ?>
                            <span style="color: #7f8c8d;">Offline</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div style="margin-top: 20px; padding: 15px; background: rgba(15, 76, 117, 0.2); border-radius: 5px;">
        <h3 style="color: #3498db; margin-bottom: 10px;">How the damage score adds up</h3>
        <p style="color: #95a5a6; font-size: 14px;">
            <?= number_format($weights['weight_ship']) ?> for every ship you destroy,
            <?= number_format($weights['weight_fighter']) ?> for every enemy fighter,
            <?= number_format($weights['weight_planet_damage']) ?> for every planet fighter you shoot down and
            <?= number_format($weights['weight_planet_taken']) ?> for every planet you capture.
            The totals start over when a new universe is created. Scuttling your ship does not clear them.
        </p>
    </div>
    <?php else: ?>
    <div style="overflow-x: auto;">
        <table>
            <thead>
                <tr>
                    <th style="width: 60px;">Rank</th>
                    <th style="width: 120px;">
                        <a href="/ranking?sort=score" style="color: inherit; text-decoration: none;">
                            Score <?= $sortBy === 'score' ? '▼' : '' ?>
                        </a>
                    </th>
                    <th>Player</th>
                    <th style="width: 100px;">
                        <a href="/ranking?sort=turns" style="color: inherit; text-decoration: none;">
                            Turns <?= $sortBy === 'turns' ? '▼' : '' ?>
                        </a>
                    </th>
                    <th style="width: 180px;">
                        <a href="/ranking?sort=login" style="color: inherit; text-decoration: none;">
                            Last Login <?= $sortBy === 'login' ? '▼' : '' ?>
                        </a>
                    </th>
                    <th style="width: 100px;">
                        <a href="/ranking?sort=alignment" style="color: inherit; text-decoration: none;">
                            Alignment <?= in_array($sortBy, ['good', 'bad', 'alignment']) ? '▼' : '' ?>
                        </a>
                    </th>
                    <th style="width: 150px;">
                        <a href="/ranking?sort=alliance" style="color: inherit; text-decoration: none;">
                            Team <?= $sortBy === 'alliance' ? '▼' : '' ?>
                        </a>
                    </th>
                    <th style="width: 80px;">Status</th>
                    <th style="width: 100px;">
                        <a href="/ranking?sort=efficiency" style="color: inherit; text-decoration: none;">
                            Efficiency <?= $sortBy === 'efficiency' ? '▼' : '' ?>
                        </a>
                    </th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rankings as $player): ?>
                <tr style="<?= $ship && $player['ship_id'] == $ship['ship_id'] ? 'background: rgba(52, 152, 219, 0.2); font-weight: bold;' : '' ?>">
                    <td style="text-align: center;">
                        <span style="color: <?= $player['rank'] <= 3 ? '#f39c12' : '#95a5a6' ?>;">
                            #<?= number_format($player['rank']) ?>
                        </span>
                    </td>
                    <td style="text-align: right; color: #2ecc71; font-weight: bold;">
                        <?= number_format((int)$player['score']) ?>
                    </td>
                    <td>
                        <?php if ($ship): ?>
                        <a href="/player/<?= (int)$player['ship_id'] ?>" style="color: #3498db; font-weight: bold; text-decoration: none;">
                            <?= htmlspecialchars($player['character_name']) ?>
                        </a><?php else: ?><span style="color: #3498db; font-weight: bold;"><?= htmlspecialchars($player['character_name']) ?></span><?php endif; ?><?= (!empty($alignmentService) && $alignmentService->isProtectedRow($player)) ? ' <span title="Under newbie protection">🛡️</span>' : '' ?><?= !empty($player['ship_destroyed']) ? ' <span class="rank-destroyed" title="This ship was destroyed. Its score stays as it was.">Destroyed</span>' : '' ?>
                    </td>
                    <td style="text-align: right;">
                        <?= number_format((int)$player['turns_used']) ?>
                    </td>
                    <td style="font-size: 12px; color: #95a5a6;">
                        <?= $player['last_login'] ? date('M j, Y g:i A', strtotime($player['last_login'])) : 'Never' ?>
                    </td>
                    <td style="text-align: right;">
                        <?php if (!empty($alignmentService) && $alignmentService->enabled()): ?>
                            <span style="color: <?= $alignmentService->rules()->color((int)$player['alignment']) ?>;">
                                <?= htmlspecialchars($alignmentService->rules()->label((int)$player['alignment'])) ?>
                            </span>
                            <?php if ($alignmentService->isWanted($player)): ?><small style="color:#e74c3c">WANTED</small><?php endif; ?>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                    <td>
                        <?php if ($player['team_name']): ?>
                            <span style="color: #9b59b6;">
                                <?= htmlspecialchars($player['team_name']) ?>
                            </span>
                        <?php else: ?>
                            <span style="color: #7f8c8d; font-style: italic;">None</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: center;">
                        <?php if ($player['is_online']): ?>
                            <span style="color: #2ecc71; font-weight: bold;" title="Online in last 5 minutes">
                                ● Online
                            </span>
                        <?php else: ?>
                            <span style="color: #7f8c8d;">Offline</span>
                        <?php endif; ?>
                    </td>
                    <td style="text-align: right;">
                        <?php if ((int)$player['efficiency'] > 0): ?>
                            <span style="color: #3498db;">
                                <?= number_format((int)$player['efficiency']) ?>
                            </span>
                        <?php else: ?>
                            <span style="color: #7f8c8d;">-</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div style="margin-top: 20px; padding: 15px; background: rgba(15, 76, 117, 0.2); border-radius: 5px;">
        <h3 style="color: #3498db; margin-bottom: 10px;">Legend:</h3>
        <ul style="list-style: none; padding: 0; color: #95a5a6; font-size: 14px;">
            <li style="margin-bottom: 5px;"><strong>Score:</strong> Total points accumulated</li>
            <li style="margin-bottom: 5px;"><strong>Turns:</strong> Total number of turns used</li>
            <li style="margin-bottom: 5px;"><strong>Alignment:</strong> Paragon, Lawful, Neutral, Outlaw or Pirate, based on how a captain treats lawful traders</li>
            <li style="margin-bottom: 5px;"><strong>Status:</strong> Online if active within last 5 minutes</li>
            <li style="margin-bottom: 5px;"><strong>Destroyed:</strong> The ship was lost. Its score stays as it was until the captain starts over with a new ship</li>
            <li style="margin-bottom: 5px;"><strong>Efficiency:</strong> Score per turn (only shown if turns > 150)</li>
        </ul>
    </div>
    <?php endif; ?>
<?php endif; ?>

<div style="margin-top: 20px;">
    <?php if ($ship): ?><a href="/main" class="btn">← Back to Main</a><?php else: ?><a href="/" class="btn">← Front page</a><?php endif; ?>
</div>
