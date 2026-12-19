<?php
/** @var array $tokens @var int $cap @var ?array $newToken @var int $nameMax */
$csrf = htmlspecialchars($session->getCsrfToken());
$fmt = static fn($t): string => htmlspecialchars(date('M j, Y g:i A', strtotime((string)$t)));
?>
<h2>API Tokens</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    An API token lets an app or script play your ship without your password. Make one for each app, name it, and revoke
    it here when you no longer use that app. See the API documentation for how to send it.
</p>

<?php if ($newToken): ?>
<div class="alert alert-success" id="new-token">
    <strong>Your new token "<?= htmlspecialchars((string)$newToken['token_name']) ?>"</strong>
    <p>Copy it now. It is shown only this once and cannot be looked up again; if you lose it, revoke it and make another.</p>
    <p><code id="new-token-value" style="word-break: break-all; user-select: all;"><?= htmlspecialchars((string)$newToken['token']) ?></code></p>
    <small>It stops working on <?= $fmt($newToken['expires_at']) ?>.</small>
</div>
<?php endif; ?>

<h3>Your tokens (<?= count($tokens) ?> of <?= (int)$cap ?>)</h3>
<?php if (!$tokens): ?>
    <p>You have no API tokens.</p>
<?php else: ?>
<div class="table-wrapper">
<table>
    <thead><tr><th>Name</th><th>Created</th><th>Last used</th><th>Expires</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($tokens as $t): ?>
        <tr>
            <td><?= htmlspecialchars((string)$t['token_name']) ?></td>
            <td><?= $fmt($t['created_at']) ?></td>
            <td><?= $t['last_used_at'] ? $fmt($t['last_used_at']) : '<span style="color:#95a5a6;">Never</span>' ?></td>
            <td><?= $fmt($t['expires_at']) ?></td>
            <td>
                <form method="POST" action="/settings/api-tokens/<?= (int)$t['token_id'] ?>/revoke" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button class="btn" type="submit">Revoke</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<small style="color:#7f8c8d;">"Last used" is accurate to about a minute. Tokens made by signing in through an app are listed here too.</small>

<form method="POST" action="/settings/api-tokens/revoke-all" style="margin-top: 15px;" onsubmit="return confirm('Revoke every API token? All your apps will be signed out.');">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <button class="btn" type="submit">Revoke all tokens</button>
</form>
<?php endif; ?>

<h3 style="margin-top: 30px;">Make a token</h3>
<?php if (count($tokens) >= $cap): ?>
    <p>You have the most tokens allowed (<?= (int)$cap ?>). Revoke one to make another.</p>
<?php else: ?>
<form method="POST" action="/settings/api-tokens" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="token-name">Name</label>
    <input type="text" id="token-name" name="name" maxlength="<?= (int)$nameMax ?>" required placeholder="e.g. My trading script">
    <button class="btn" type="submit">Make token</button>
</form>
<small style="color:#7f8c8d;">A token works for 90 days. Requests made with it count against the usual API rate limit.</small>
<?php endif; ?>

<div style="margin-top: 30px;">
    <a href="/status" class="btn">Back to Status</a>
</div>
