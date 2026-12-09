<?php
/** @var array $state */
$title = $title ?? 'Maintenance - Admin';
$showHeader = false;
$heading = 'Maintenance mode';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    While maintenance mode is on, every game page shows your message (HTTP 503) and every API call fails with
    <code>MAINTENANCE</code>. Admin pages keep working, and while you are signed in as admin you can still play to check the game.
    Scheduled tasks (turns, production, NPCs) are paused until it is switched off.
</p>

<?php if ($state['enabled']): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;">
        <strong>Maintenance mode is ON</strong><?= $state['since'] ? ' since ' . htmlspecialchars(date('M j, g:i A', strtotime((string)$state['since']))) : '' ?>.
        Players see: <?= htmlspecialchars($state['message']) ?><?= $state['until'] !== '' ? ' Expected back: ' . htmlspecialchars($state['until']) . '.' : '' ?>
    </div>
    <form method="POST" action="/admin/maintenance">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="enabled" value="0">
        <button class="btn" type="submit">Turn off and reopen the game</button>
    </form>
<?php else: ?>
    <p style="margin-bottom: 15px;">Maintenance mode is <strong style="color:#2ecc71;">off</strong>: the game is open.</p>
    <form method="POST" action="/admin/maintenance" class="npc-form">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="enabled" value="1">
        <label for="f-message">Message for players</label>
        <textarea id="f-message" name="message" rows="3" maxlength="500" placeholder="<?= htmlspecialchars($state['message']) ?>"></textarea>
        <label for="f-until">Expected back (optional, free text)</label>
        <input id="f-until" type="text" name="until" maxlength="100" placeholder="e.g. 18:00 UTC, or about an hour">
        <div style="margin-top: 12px;">
            <button class="btn" type="submit" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;"
                    onclick="return confirm('Lock players out now?');">Turn on maintenance mode</button>
        </div>
    </form>
<?php endif; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
