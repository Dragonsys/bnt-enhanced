<?php
/** @var array $request @var array<string, string> $categories @var int $messageMax */
$title = $title ?? 'Contact request - Admin';
$showHeader = false;
$heading = 'Contact request';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, Y g:i A', strtotime($t))) : '';
$id = (int)$request['id'];
$done = $request['status'] === 'done';
?>
<p><a href="/admin/contact">&larr; All requests</a></p>

<div style="background: rgba(15, 76, 117, 0.2); padding: 15px 20px; border-radius: 8px; margin-bottom: 20px;">
    <h3 style="margin-top:0;"><?= htmlspecialchars($request['subject']) ?></h3>
    <p style="color:#95a5a6;">
        From <a href="/admin/players/<?= (int)$request['ship_id'] ?>/edit"><?= htmlspecialchars($request['character_name']) ?></a>
        (ship <?= (int)$request['ship_id'] ?>) &middot; <?= htmlspecialchars($categories[$request['category']] ?? $request['category']) ?>
        &middot; sent <?= $when($request['created_at']) ?> &middot; <strong><?= $done ? 'Done' : 'Open' ?></strong>
    </p>
    <p style="white-space: pre-wrap;"><?= htmlspecialchars($request['message']) ?></p>
    <p>
        <a href="/admin/bans?ship=<?= (int)$request['ship_id'] ?>" class="btn">Ban this player...</a>
    </p>
</div>

<?php if ($request['reply'] !== null && $request['reply'] !== ''): ?>
<h3>Replies sent <?= $request['replied_at'] ? '(last ' . $when($request['replied_at']) . ')' : '' ?></h3>
<div style="border-left: 3px solid #3498db; padding-left: 12px; margin-bottom: 20px;">
    <p style="white-space: pre-wrap;"><?= htmlspecialchars($request['reply']) ?></p>
</div>
<?php endif; ?>

<h3>Reply</h3>
<form method="POST" action="/admin/contact/<?= $id ?>/reply" class="npc-form" style="margin-bottom: 20px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="reply">Sent to the player as an in-game message and kept with the request (up to <?= number_format($messageMax) ?> characters)</label>
    <textarea id="reply" name="reply" rows="6" maxlength="<?= (int)$messageMax ?>" required></textarea>
    <label style="display:flex; gap:8px; align-items:center;"><input type="checkbox" name="close" value="1"<?= $done ? '' : ' checked' ?>> Mark the request done after sending</label>
    <div style="margin-top: 12px;"><button class="btn" type="submit">Send reply</button></div>
</form>

<form method="POST" action="/admin/contact/<?= $id ?>/<?= $done ? 'reopen' : 'done' ?>">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <button class="btn" type="submit"><?= $done ? 'Open again' : 'Mark done without a reply' ?></button>
</form>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
