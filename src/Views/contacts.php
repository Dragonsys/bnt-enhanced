<?php
/** @var array $contacts @var array $blocks @var int $maxContacts @var int $maxBlocks */
$csrf = htmlspecialchars($session->getCsrfToken());
$fmt = static fn($t): string => htmlspecialchars(date('M j, Y', strtotime((string)$t)));
?>
<h2>Contacts</h2>

<div style="display: flex; gap: 15px; margin-bottom: 20px; flex-wrap: wrap;">
    <a href="/messages" class="btn">📥 Inbox</a>
    <a href="/messages/sent" class="btn">📤 Sent</a>
    <a href="/messages/compose" class="btn" style="background: rgba(52, 152, 219, 0.3); border-color: #3498db;">✉️ Compose</a>
    <a href="/contacts" class="btn" style="background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;">👥 Contacts</a>
</div>

<?php if (!$available): ?>
<div class="alert alert-info">Contacts and blocking are not ready yet: the server admin has to apply the database update <code>add_contacts_blocks</code> in Admin &rarr; Database. Messages work as usual meanwhile.</div>
<?php return; endif; ?>

<p style="color:#95a5a6; margin-bottom: 20px;">
    Contacts are captains you saved so you can pick them when you write a message. You can also add or block a captain
    from their profile. When you block a captain, their messages no longer reach you and they are not told; messages from
    the game and the admin always arrive.
</p>

<h3 id="contacts">Your contacts (<?= count($contacts) ?> of <?= (int)$maxContacts ?>)</h3>
<?php if (!$contacts): ?>
    <p>You have no contacts yet.</p>
<?php else: ?>
<div class="table-wrapper">
<table>
    <thead><tr><th>Captain</th><th>Added</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($contacts as $c): ?>
        <tr>
            <td>
                <a href="/player/<?= (int)$c['ship_id'] ?>"><?= htmlspecialchars($c['character_name']) ?></a>
                <?php if ($c['destroyed']): ?><span style="color:#e74c3c;">(destroyed)</span><?php endif; ?>
            </td>
            <td><?= $fmt($c['since']) ?></td>
            <td style="white-space: nowrap;">
                <?php if (!$c['destroyed']): ?>
                <a class="btn" href="/messages/compose?to=<?= urlencode($c['character_name']) ?>">Message</a>
                <?php endif; ?>
                <form method="POST" action="/contacts/remove" style="display:inline; margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="ship_id" value="<?= (int)$c['ship_id'] ?>">
                    <button class="btn" type="submit">Remove</button>
                </form>
                <form method="POST" action="/contacts/block" style="display:inline; margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="ship_id" value="<?= (int)$c['ship_id'] ?>">
                    <button class="btn" type="submit">Block</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>

<h3 style="margin-top: 30px;">Add a contact or block a captain</h3>
<form method="POST" action="/contacts/add" style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="contact-name">Captain's name</label>
    <input type="text" id="contact-name" name="name" maxlength="50" required placeholder="Exact character name">
    <button class="btn" type="submit">Add contact</button>
    <button class="btn" type="submit" formaction="/contacts/block">Block</button>
</form>

<h3 id="blocked" style="margin-top: 30px;">Blocked captains (<?= count($blocks) ?> of <?= (int)$maxBlocks ?>)</h3>
<?php if (!$blocks): ?>
    <p>You have not blocked anyone.</p>
<?php else: ?>
<div class="table-wrapper">
<table>
    <thead><tr><th>Captain</th><th>Blocked</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($blocks as $b): ?>
        <tr>
            <td>
                <a href="/player/<?= (int)$b['ship_id'] ?>"><?= htmlspecialchars($b['character_name']) ?></a>
                <?php if ($b['destroyed']): ?><span style="color:#e74c3c;">(destroyed)</span><?php endif; ?>
            </td>
            <td><?= $fmt($b['since']) ?></td>
            <td>
                <form method="POST" action="/contacts/unblock" style="margin:0;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="ship_id" value="<?= (int)$b['ship_id'] ?>">
                    <button class="btn" type="submit">Unblock</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<small style="color:#7f8c8d;">Blocking only stops messages. A blocked captain can still see your profile and is not told they are blocked.</small>
<?php endif; ?>
