<?php
/**
 * /settings/self-destruct (SelfDestructController)
 * @var array $ship @var array $info SelfDestructService::status() @var \BNT\Core\Session $session
 */
$csrf = htmlspecialchars($session->getCsrfToken());
$n = static fn($v): string => number_format((int)$v);
$hours = (int)$info['combat_lockout_hours'];
$days = (int)$info['cooldown_days'];
?>
<h2>Self-destruct</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    If your game has gone badly wrong, with debt you cannot pay off, a Wanted status you cannot shake or a ship that cannot move,
    you can scuttle your ship and start over. You stay the same captain on the same account; the ship does not.
</p>

<h3>What happens</h3>
<ul>
    <li>You get a brand-new ship of your type, just like a new captain's: the starting credits and turns, every part at level 0, no cargo, devices or skills, in sector 1.</li>
    <li>Your Intergalactic Bank account is emptied. The balance goes, and so does any loan<?= $info['loan'] > 0 ? ' (you owe ' . $n($info['loan']) . ' credits now)' : '' ?>.</li>
    <li>Your alignment, Wanted status and infamy start again from a new captain's.</li>
    <li>Bounties on you are cancelled and nobody collects them<?= $info['open_bounties'] > 0 ? ' (there ' . ($info['open_bounties'] === 1 ? 'is 1 open bounty' : 'are ' . $n($info['open_bounties']) . ' open bounties') . ' on you now)' : '' ?>.
        Whoever placed one gets part of the credits back, as when a bounty runs out.</li>
    <li>Your planets break away and declare independence<?= $info['planets'] > 0 ? ' (you own ' . $n($info['planets']) . ' now)' : '' ?>. Each keeps most of its defences and nobody owns it until someone claims it.</li>
    <li>The fighters and mines you left in sectors are removed, and your trade routes are deleted.</li>
    <li>There is no free rebuild and no respawn shield afterwards, and the news reports it.</li>
    <li>You keep your account, name, team, messages, contacts, mission progress, the map you have explored and your Hall of Fame records.</li>
</ul>
<?php
$limits = [];
if ($hours > 0) {
    $limits[] = 'You cannot do it within ' . $hours . ' hour' . ($hours === 1 ? '' : 's') . ' of a fight, whether you attacked or were attacked';
}
if ($days > 0) {
    $limits[] = ($limits ? 'and once' : 'Once') . ' you have, you wait ' . $days . ' day' . ($days === 1 ? '' : 's') . ' before you can do it again';
}
if ($limits): ?>
<p><?= htmlspecialchars(implode(', ', $limits)) ?>.</p>
<?php endif; ?>

<?php if (!$info['allowed']): ?>
<div class="alert alert-info" id="self-destruct-refused"><?= htmlspecialchars((string)$info['reason']) ?></div>
<?php else: ?>
<div class="alert alert-error" role="alert">
    <strong>This cannot be undone.</strong> Everything above happens at once.
</div>
<form method="POST" action="/settings/self-destruct" autocomplete="off" style="max-width: 460px;" id="self-destruct-form">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <div style="margin-bottom: 15px;">
        <label for="f-confirm-ship">To confirm, type the name of your ship: <strong><?= htmlspecialchars((string)$info['confirm_name']) ?></strong></label>
        <input id="f-confirm-ship" type="text" name="confirm" required autocomplete="off" maxlength="100">
    </div>
    <button class="btn" type="submit">Scuttle my ship and start over</button>
</form>
<?php endif; ?>

<div style="margin-top: 30px;">
    <a href="/status" class="btn">Back to Status</a>
</div>
