<?php
/** @var bool $forced @var int $minLength @var int $maxLength */
$csrf = htmlspecialchars($session->getCsrfToken());
?>
<h2>Change password</h2>

<?php if ($forced): ?>
<div class="alert alert-error">
    <strong>You have to choose a new password.</strong>
    The game administrator has asked you to change your password. Nothing else in the game opens until you have done it;
    <a href="/logout">sign out</a> if you would rather come back later.
</div>
<?php endif; ?>

<form method="POST" action="/settings/password" autocomplete="off" style="max-width: 460px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <div style="margin-bottom: 15px;">
        <label for="f-current-password">Current password:</label>
        <input id="f-current-password" type="password" name="current_password" required autocomplete="current-password">
    </div>
    <div style="margin-bottom: 15px;">
        <label for="f-new-password">New password (<?= (int)$minLength ?> to <?= (int)$maxLength ?> characters):</label>
        <input id="f-new-password" type="password" name="new_password" required minlength="<?= (int)$minLength ?>" maxlength="<?= (int)$maxLength ?>" autocomplete="new-password">
    </div>
    <div style="margin-bottom: 20px;">
        <label for="f-confirm-password">Repeat the new password:</label>
        <input id="f-confirm-password" type="password" name="confirm_password" required minlength="<?= (int)$minLength ?>" maxlength="<?= (int)$maxLength ?>" autocomplete="new-password">
    </div>
    <button class="btn" type="submit">Change password</button>
</form>
<small style="color:#7f8c8d;">Changing your password signs out every app that uses one of your API tokens; make a new token afterwards.
If you have forgotten the current password, sign out and use "Forgot password" on the front page.</small>

<?php if (!$forced): ?>
<div style="margin-top: 30px;">
    <a href="/status" class="btn">Back to Status</a>
</div>
<?php endif; ?>
