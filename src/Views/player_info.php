<h2>Player Information</h2>

<?php if ($isOwnProfile): ?>
<div class="alert alert-info" style="margin-bottom: 20px;">
    <strong>ℹ️ Viewing your own profile.</strong> This is how other players see your public information.
</div>
<?php endif; ?>

<div style="background: rgba(15, 76, 117, 0.3); padding: 30px; border-radius: 10px; margin-bottom: 30px;">
    <div style="display: flex; justify-content: space-between; align-items: start; flex-wrap: wrap; gap: 20px;">
        <div>
            <h1 style="color: #3498db; margin: 0 0 10px 0; font-size: 32px;">
                <?= \BNT\Core\ViewHelper::shipName($targetPlayer, $alignmentService ?? null) ?>
            </h1>
            <?php if (!empty($targetPlayer['is_npc'])): ?>
                <p style="margin: 0 0 10px 0;">
                    <span style="padding:3px 10px;border:1px solid #7f8c8d;border-radius:12px;">NPC<?php
                        $factionLabel = $config['npc']['factions'][$targetPlayer['faction'] ?? '']['label'] ?? null;
                        echo $factionLabel ? ' &middot; ' . htmlspecialchars($factionLabel) : '';
                    ?></span>
                </p>
            <?php endif; ?>
            <?php if (!empty($alignmentService) && $alignmentService->enabled()): ?>
                <p style="margin: 0 0 10px 0;">
                    Alignment: <strong><?= htmlspecialchars(\BNT\Core\ViewHelper::tierLabel($targetPlayer, $alignmentService)) ?></strong>
                    <?php if ($isOwnProfile): ?>(<?= number_format((int)$targetPlayer['alignment']) ?>) &middot; <a href="/alignment">details</a><?php endif; ?>
                    <?php if ($openBounty > 0): ?> &middot; <a href="/bounties" style="color:#e74c3c;">Bounty: <?= number_format($openBounty) ?> cr</a><?php endif; ?>
                    <?php if (!$isOwnProfile): ?> &middot; <a href="/bounties?target=<?= urlencode((string)$targetPlayer['character_name']) ?>#place">Place a bounty</a><?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($targetPlayer['ship_name']): ?>
                <p style="color: #95a5a6; font-size: 18px; margin: 0 0 15px 0;">
                    Ship: <span style="color: #e0e0e0;"><?= htmlspecialchars($targetPlayer['ship_name']) ?></span>
                </p>
            <?php endif; ?>

            <?php if ($targetPlayer['is_online']): ?>
                <div style="display: inline-block; padding: 5px 15px; background: rgba(46, 204, 113, 0.2); border: 1px solid #2ecc71; border-radius: 20px; margin-bottom: 10px;">
                    <span style="color: #2ecc71; font-weight: bold;">● Online</span>
                </div>
            <?php else: ?>
                <div style="display: inline-block; padding: 5px 15px; background: rgba(127, 140, 141, 0.2); border: 1px solid #7f8c8d; border-radius: 20px; margin-bottom: 10px;">
                    <span style="color: #7f8c8d;">○ Offline</span>
                </div>
            <?php endif; ?>

            <?php if ($targetPlayer['ship_destroyed']): ?>
                <div style="display: inline-block; padding: 5px 15px; background: rgba(231, 76, 60, 0.2); border: 1px solid #e74c3c; border-radius: 20px; margin-left: 10px;">
                    <span style="color: #e74c3c; font-weight: bold;">💀 Destroyed</span>
                </div>
            <?php endif; ?>
        </div>

        <div style="text-align: right;">
            <?php if (!$isOwnProfile && $canMessage): ?>
                <a href="/messages/compose?recipient=<?= urlencode($targetPlayer['character_name']) ?>"
                   class="btn"
                   style="background: rgba(52, 152, 219, 0.3); margin-bottom: 10px; display: inline-block;">
                    ✉️ Send Message
                </a>
            <?php endif; ?>
            <?php if (!$isOwnProfile && !$targetPlayer['ship_destroyed'] && $contactsAvailable): ?>
                <div style="display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap;" id="contact-actions">
                    <?php if (!$isBlocked): ?>
                    <form method="POST" action="/contacts/<?= $isContact ? 'remove' : 'add' ?>" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="ship_id" value="<?= (int)$targetPlayer['ship_id'] ?>">
                        <input type="hidden" name="return_to" value="profile">
                        <button type="submit" class="btn"><?= $isContact ? 'Remove contact' : 'Add contact' ?></button>
                    </form>
                    <?php endif; ?>
                    <form method="POST" action="/contacts/<?= $isBlocked ? 'unblock' : 'block' ?>" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="ship_id" value="<?= (int)$targetPlayer['ship_id'] ?>">
                        <input type="hidden" name="return_to" value="profile">
                        <button type="submit" class="btn"><?= $isBlocked ? 'Unblock' : 'Block' ?></button>
                    </form>
                </div>
                <?php if ($isBlocked): ?>
                    <small style="color: #e67e22;">You have blocked this captain. Their messages do not reach you.</small>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="stat-grid" style="margin-bottom: 30px;">
    <div class="stat-card">
        <div class="stat-label">Rank</div>
        <div class="stat-value" style="color: #f39c12;">
            #<?= $rank ? number_format($rank) : 'Unranked' ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Score</div>
        <div class="stat-value" style="color: #2ecc71;">
            <?= number_format((int)$targetPlayer['score']) ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Ship Level</div>
        <div class="stat-value" style="color: #3498db;">
            <?= number_format($shipLevel) ?>
        </div>
    </div>

    <div class="stat-card">
        <div class="stat-label">Rating</div>
        <div class="stat-value" style="color: <?= $formattedRating > 0 ? '#2ecc71' : ($formattedRating < 0 ? '#e74c3c' : '#95a5a6') ?>;">
            <?= $formattedRating > 0 ? '+' : '' ?><?= number_format($formattedRating) ?>
        </div>
        <div class="stat-label" style="margin-top: 5px; font-size: 11px;">
            <?= $formattedRating > 0 ? 'Good' : ($formattedRating < 0 ? 'Evil' : 'Neutral') ?>
        </div>
    </div>
</div>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 30px;">
    <!-- Ship Components -->
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <h3 style="color: #3498db; margin: 0 0 15px 0;">Ship Components</h3>
        <table style="width: 100%; margin: 0;">
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">🛡️ Hull</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['hull']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">⚡ Engines</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['engines']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">🔋 Power</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['power']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">💻 Computer</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['computer']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">📡 Sensors</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['sensors']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">⚔️ Beams</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['beams']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">🚀 Torpedoes</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['torp_launchers']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">🛡️ Shields</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['shields']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">🔰 Armor</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['armor']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 5px 0; color: #95a5a6;">👻 Cloak</th>
                <td style="border: none; padding: 5px 0; text-align: right; color: #3498db; font-weight: bold;">
                    Level <?= number_format((int)$targetPlayer['cloak']) ?>
                </td>
            </tr>
        </table>
    </div>

    <!-- Statistics -->
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <h3 style="color: #3498db; margin: 0 0 15px 0;">Statistics</h3>
        <table style="width: 100%; margin: 0;">
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Turns Used</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;">
                    <?= number_format((int)$targetPlayer['turns_used']) ?>
                </td>
            </tr>
            <?php if ($efficiency > 0): ?>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Efficiency</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #3498db; font-weight: bold;">
                    <?= number_format($efficiency) ?>
                </td>
            </tr>
            <?php endif; ?>
            <?php if (!empty($damage)): ?>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;" title="Ships and fighters destroyed, planet fighters shot down and planets captured this round, added up with the weights set by the admin">Damage Score</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e74c3c; font-weight: bold;">
                    <?= number_format($damage['score']) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0 8px 12px; color: #7f8c8d;">Ships destroyed</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;"><?= number_format($damage['ships_destroyed']) ?></td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0 8px 12px; color: #7f8c8d;">Fighters destroyed</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;"><?= number_format($damage['fighters_destroyed']) ?></td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0 8px 12px; color: #7f8c8d;">Planet damage</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;"><?= number_format($damage['planet_damage']) ?></td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0 8px 12px; color: #7f8c8d;">Planets taken</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;"><?= number_format($damage['planets_taken']) ?></td>
            </tr>
            <?php endif; ?>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Planets Owned</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e67e22;">
                    <?= number_format($planetCount) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Account Age</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0;">
                    <?= number_format($activitySummary['days_active']) ?> days
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Last Login</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0; font-size: 12px;">
                    <?= date('M j, Y g:i A', strtotime($targetPlayer['last_login'])) ?>
                </td>
            </tr>
            <tr>
                <th scope="row" style="border: none; padding: 8px 0; color: #95a5a6;">Joined</th>
                <td style="border: none; padding: 8px 0; text-align: right; color: #e0e0e0; font-size: 12px;">
                    <?= date('M j, Y', strtotime($targetPlayer['created_at'])) ?>
                </td>
            </tr>
        </table>
    </div>
</div>

<?php if (!empty($milestones)): ?>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3); margin-bottom: 30px;">
    <h3 style="color: #f1c40f; margin: 0 0 15px 0;">Milestones</h3>
    <div style="display: flex; flex-wrap: wrap; gap: 10px;">
        <?php foreach ($milestones as $m): ?>
            <span title="<?= htmlspecialchars(date('M j, Y', strtotime((string)$m['achieved_at']))) ?>" style="padding: 6px 12px; background: rgba(241, 196, 15, 0.15); border: 1px solid rgba(241, 196, 15, 0.5); border-radius: 5px; font-size: 13px;">
                <?= htmlspecialchars($milestoneService->label($m['kind'], $m['level'])) ?>
            </span>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php
// The badge case (issue #267): the captain sees every badge, lit when earned and dimmed when not; anyone else sees the earned ones only.
$badgeList = $badges ?? null;
if ($badgeList !== null && !$isOwnProfile) {
    $badgeList = array_values(array_filter($badgeList, fn($b) => $b['earned']));
}
?>
<?php if (!empty($badgeList)): ?>
<div class="badge-panel">
    <h3 class="badge-title">Badges</h3>
    <ul class="badge-case">
        <?php foreach ($badgeList as $b): ?>
            <?php
            $ring = !$b['earned'] ? 'locked' : ($b['tiered'] ? (string)min(4, $b['tier']) : 'once');
            $tip = $b['name'] . ': ' . $b['description'];
            if ($b['earned'] && $b['earned_at']) {
                $tip .= ' Earned ' . date('M j, Y', strtotime($b['earned_at'])) . '.';
            }
            if ($b['goal'] && $isOwnProfile) {
                $tip .= ($b['earned'] ? ' Next: ' : ' ') . $b['goal'];
            }
            ?>
            <li class="badge-item badge-ring-<?= htmlspecialchars($ring) ?> <?= $b['earned'] ? 'is-earned' : 'is-locked' ?>" title="<?= htmlspecialchars($tip) ?>">
                <?php if ($b['image']): ?>
                    <img class="badge-art" src="<?= htmlspecialchars($b['image']) ?>" alt="" width="72" height="72" loading="lazy">
                <?php else: ?>
                    <span class="badge-art badge-fallback" aria-hidden="true"><?= htmlspecialchars(mb_substr($b['name'], 0, 1)) ?></span>
                <?php endif; ?>
                <span class="badge-name"><?= htmlspecialchars($b['name']) ?></span>
                <span class="badge-tier"><?php
                    if (!$b['earned']) {
                        echo 'Not earned yet';
                    } elseif ($b['tiered']) {
                        echo htmlspecialchars($b['tier_name']), $b['max_tier'] > 1 ? ' (' . (int)$b['tier'] . ' of ' . (int)$b['max_tier'] . ')' : '';
                    } else {
                        echo 'Earned';
                    }
                ?></span>
                <?php if ($b['earned'] && $b['earned_at']): ?>
                    <span class="badge-date"><?= htmlspecialchars(date('M j, Y', strtotime($b['earned_at']))) ?></span>
                <?php elseif ($isOwnProfile && $b['goal']): ?>
                    <span class="badge-goal"><?= htmlspecialchars($b['goal']) ?></span>
                <?php endif; ?>
                <?php if ($b['earned'] && $isOwnProfile && $b['tiered'] && $b['goal']): ?>
                    <span class="badge-goal">Next: <?= htmlspecialchars($b['goal']) ?></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<!-- Team Information -->
<?php if ($targetPlayer['team_id']): ?>
<div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px; border: 1px solid rgba(52, 152, 219, 0.3); margin-bottom: 30px;">
    <h3 style="color: #9b59b6; margin: 0 0 15px 0;">Team Affiliation</h3>
    <div style="margin-bottom: 15px;">
        <a href="/teams/<?= (int)$targetPlayer['team_id'] ?>" style="color: #9b59b6; font-size: 20px; font-weight: bold; text-decoration: none;">
            <?= htmlspecialchars($targetPlayer['team_name']) ?>
        </a>
        <?php if ($targetPlayer['team_description']): ?>
            <p style="color: #95a5a6; margin: 10px 0 0 0; font-size: 14px;">
                <?= htmlspecialchars($targetPlayer['team_description']) ?>
            </p>
        <?php endif; ?>
    </div>

    <?php if (!empty($teamMilestones)): ?>
        <p style="color: #95a5a6; margin: 0 0 10px 0; font-size: 13px;">Team milestones:
            <?= htmlspecialchars(implode(' · ', array_map(fn($m) => $milestoneService->label($m['kind'], $m['level']), array_slice($teamMilestones, 0, 8)))) ?></p>
    <?php endif; ?>
    <?php if (!empty($teamMembers)): ?>
        <h4 style="color: #95a5a6; margin: 20px 0 10px 0; font-size: 14px;">Team Members:</h4>
        <div style="display: flex; flex-wrap: wrap; gap: 10px;">
            <?php foreach ($teamMembers as $member): ?>
                <a href="/player/<?= (int)$member['ship_id'] ?>"
                   style="padding: 8px 15px; background: rgba(155, 89, 182, 0.2); border: 1px solid rgba(155, 89, 182, 0.5); border-radius: 5px; color: #9b59b6; text-decoration: none; font-size: 13px; transition: all 0.3s;"
                   onmouseover="this.style.background='rgba(155, 89, 182, 0.4)'"
                   onmouseout="this.style.background='rgba(155, 89, 182, 0.2)'">
                    <?= htmlspecialchars($member['character_name']) ?>
                    <?php if ($member['is_online']): ?>
                        <span style="color: #2ecc71;">●</span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php else: ?>
<div style="background: rgba(127, 140, 141, 0.1); padding: 20px; border-radius: 8px; border: 1px solid rgba(127, 140, 141, 0.3); margin-bottom: 30px;">
    <p style="color: #95a5a6; margin: 0; text-align: center;">
        This player is not in a team.
    </p>
</div>
<?php endif; ?>

<div style="margin-top: 20px; display: flex; gap: 10px; flex-wrap: wrap;">
    <a href="/ranking" class="btn">← Back to Rankings</a>
    <?php if ($isOwnProfile): ?>
        <a href="/upgrades" class="btn">Upgrade Ship</a>
        <a href="/status" class="btn">View Full Status</a>
    <?php endif; ?>
</div>
