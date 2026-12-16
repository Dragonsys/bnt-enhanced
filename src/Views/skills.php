<?php
$title = 'Character Skills';
$showHeader = true;
ob_start();
?>

<h2>Character Skills</h2>

<div class="skills-intro">
    <h3>Available Skill Points: <span class="skills-points"><?= $skills['points'] ?></span></h3>
    <p class="skills-note">
        Earn skill points through gameplay and allocate them to improve your character.
        Higher skill levels cost more points to upgrade.
    </p>
</div>

<?php foreach ($skillDetails as $type => $skill): ?>
<div class="skill-card">
    <div class="skill-head">
        <h3 class="skill-name"><?= htmlspecialchars($skill['name']) ?></h3>
        <div class="skill-status">
            <div class="skill-level">
                Level <?= $skill['level'] ?>
            </div>
            <div class="skill-max">
                <?php if ($skill['level'] < 100): ?>
                    Max Level: 100
                <?php else: ?>
                    MAX LEVEL REACHED
                <?php endif; ?>
            </div>
        </div>
    </div>

    <p class="skill-desc">
        <?= htmlspecialchars($skill['description']) ?>
    </p>

    <div class="skill-bonus">
        <strong>Current Bonus:</strong>
        <span class="skill-bonus-value"><?= htmlspecialchars($skill['bonus_text']) ?></span>
    </div>

    <?php if ($skill['level'] < 100): ?>
    <div class="skill-allocate">
        <form method="post" action="/skills/allocate" class="skill-form">
            <input type="hidden" name="csrf_token" value="<?= $session->getCsrfToken() ?>">
            <input type="hidden" name="skill" value="<?= $type ?>">

            <label>
                Allocate Points:
                <input type="number" name="points" value="1" min="1" max="<?= min($skills['points'], 100 - $skill['level']) ?>"
                       class="skill-points-input">
            </label>

            <div class="skill-cost">
                Next level costs: <strong><?= $skill['next_cost'] ?> points</strong>
            </div>

            <?php if ($skills['points'] >= $skill['next_cost']): ?>
            <button type="submit" class="skill-upgrade">
                Upgrade
            </button>
            <?php else: ?>
            <button type="button" disabled class="skill-upgrade">
                Not Enough Points
            </button>
            <?php endif; ?>
        </form>
    </div>
    <?php endif; ?>

    <!-- Progress bar -->
    <div class="skill-progress">
        <div class="skill-bar">
            <div class="skill-bar-fill" style="width: <?= (int)$skill['level'] ?>%;"></div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<div class="skills-earn-box">
    <h3 class="skills-earn-title">How to Earn Skill Points</h3>
    <ul class="hint-list skills-earn">
        <li><strong>Trading:</strong> Earn 1 point for every <?= number_format(\BNT\Services\TradeService::TRADE_CREDITS_PER_SKILL_POINT) ?> credits a single trade is worth</li>
        <li><strong>Combat Victory:</strong> Earn <?= \BNT\Services\CombatService::KILL_SKILL_POINTS ?> points for each ship you destroy</li>
        <li><strong>Planet Capture:</strong> Earn <?= \BNT\Services\CombatService::CAPTURE_SKILL_POINTS ?> points for capturing a planet</li>
        <li><strong>Upgrades:</strong> Earn 1 point each time a ship component reaches a level that is a multiple of <?= \BNT\Services\TradeService::UPGRADE_LEVELS_PER_SKILL_POINT ?></li>
        <li><strong>Exploration:</strong> Earn 1 point for every <?= \BNT\Services\ExploredSectors::SECTORS_PER_SKILL_POINT ?> different sectors you visit (sectors only seen on a long-range scan do not count)</li>
    </ul>
</div>

<div class="skills-back-row">
    <a href="/main" class="skills-back">« Back to Main</a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
