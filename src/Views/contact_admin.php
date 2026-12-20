<?php
/**
 * /contact-admin (ContactRequestController)
 * @var array $form @var bool $enabled @var bool $available @var int $limit @var int $sent @var list<array> $requests
 * @var array<string, string> $categories @var int $subjectMax @var int $messageMax @var bool $isNpc
 */
$csrf = htmlspecialchars($session->getCsrfToken());
$when = static fn($t): string => htmlspecialchars(date('M j, Y g:i A', strtotime((string)$t)));
$chosen = (string)($form['category'] ?? '');
?>
<h2>Contact the admin</h2>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Found a bug, want to report a player, or have a question the Player Guide does not answer? Write to the admin here.
    The answer arrives as an in-game message and is shown below. For a report about a player, give the player's name and what happened.
</p>

<?php if (!$enabled): ?>
<div class="alert alert-info">Contacting the admin is switched off on this server.</div>
<?php elseif (!$available): ?>
<div class="alert alert-info">This is not ready yet: the server admin has to apply the database update <code>add_contact_requests</code> in Admin &rarr; Database.</div>
<?php elseif ($isNpc): ?>
<div class="alert alert-info">NPC ships cannot contact the admin.</div>
<?php else: ?>
<h3>New request</h3>
<p style="color:#95a5a6;">You have sent <strong><?= (int)$sent ?></strong> of <?= (int)$limit ?> allowed in the last 24 hours.</p>
<?php if ($sent >= $limit): ?>
<div class="alert alert-info">You have reached the limit. You can send another request when the oldest of the last 24 hours is a day old.</div>
<?php else: ?>
<form method="POST" action="/contact-admin" style="max-width: 640px; margin-bottom: 30px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="contact-category" style="display:block; margin: 10px 0 4px; color:#95a5a6;">What is it about?</label>
    <select id="contact-category" name="category" required style="width:100%;">
        <?php foreach ($categories as $key => $label): ?>
        <option value="<?= htmlspecialchars($key) ?>"<?= $chosen === $key ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
    </select>
    <label for="contact-subject" style="display:block; margin: 10px 0 4px; color:#95a5a6;">Subject</label>
    <input type="text" id="contact-subject" name="subject" maxlength="<?= (int)$subjectMax ?>" required style="width:100%;" value="<?= htmlspecialchars((string)($form['subject'] ?? '')) ?>">
    <label for="contact-message" style="display:block; margin: 10px 0 4px; color:#95a5a6;">Message (up to <?= number_format($messageMax) ?> characters)</label>
    <textarea id="contact-message" name="message" rows="8" maxlength="<?= (int)$messageMax ?>" required style="width:100%;"><?= htmlspecialchars((string)($form['message'] ?? '')) ?></textarea>
    <div style="margin-top: 12px;"><button class="btn" type="submit">Send to the admin</button></div>
</form>
<?php endif; ?>
<?php endif; ?>

<h3>Your requests</h3>
<?php if (!$requests): ?>
<p>You have not sent any requests.</p>
<?php else: ?>
<?php foreach ($requests as $r): ?>
<div style="background: rgba(15, 76, 117, 0.2); padding: 15px 20px; border-radius: 8px; margin-bottom: 15px;">
    <div style="display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap;">
        <strong><?= htmlspecialchars($r['subject']) ?></strong>
        <span style="color:#95a5a6;"><?= htmlspecialchars($categories[$r['category']] ?? $r['category']) ?> &middot; <?= $when($r['created_at']) ?></span>
    </div>
    <p style="white-space: pre-wrap; margin: 10px 0;"><?= htmlspecialchars($r['message']) ?></p>
    <p style="margin: 0 0 8px;">
        <?php if ($r['reply'] !== null && $r['reply'] !== ''): ?>
        <strong style="color:#2ecc71;">Answered</strong> <?= $r['replied_at'] ? '(' . $when($r['replied_at']) . ')' : '' ?><?= $r['status'] === 'done' ? ', closed' : '' ?>
        <?php elseif ($r['status'] === 'done'): ?>
        <strong style="color:#95a5a6;">Closed</strong> without a written answer
        <?php else: ?>
        <strong style="color:#f39c12;">Waiting for the admin</strong>
        <?php endif; ?>
    </p>
    <?php if ($r['reply'] !== null && $r['reply'] !== ''): ?>
    <div style="border-left: 3px solid #3498db; padding-left: 12px;">
        <div style="color:#95a5a6; font-size: 13px;">The admin wrote:</div>
        <p style="white-space: pre-wrap; margin: 4px 0 0;"><?= htmlspecialchars($r['reply']) ?></p>
    </div>
    <?php endif; ?>
</div>
<?php endforeach; ?>
<small style="color:#7f8c8d;">The latest <?= count($requests) ?> request<?= count($requests) === 1 ? '' : 's' ?> are shown.</small>
<?php endif; ?>
