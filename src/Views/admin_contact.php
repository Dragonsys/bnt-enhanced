<?php
/** @var bool $available @var string $show @var list<array> $requests @var array $counts @var array<string, string> $categories */
$title = $title ?? 'Contact - Admin';
$showHeader = false;
$heading = 'Contact';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, g:i A', strtotime($t))) : '';
$tabs = ['open' => 'Open', 'done' => 'Done', 'all' => 'All'];
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    Requests players send from the Contact the admin page. Unread ones are listed first. Open one to read it, answer it
    (the answer goes to the player as an in-game message) and mark it done.
</p>

<?php if (!$available): ?>
<div class="alert alert-error">The database update <code>add_contact_requests</code> is not applied yet: <a href="/admin/database">apply it in Admin &rarr; Database</a>.</div>
<?php else: ?>
<p><strong><?= (int)$counts['open'] ?></strong> open, <strong><?= (int)$counts['unread'] ?></strong> unread.</p>
<p style="margin-bottom: 15px;">
    <?php foreach ($tabs as $key => $label): ?>
    <a class="btn" href="/admin/contact?show=<?= $key ?>"<?= $show === $key ? ' aria-current="page" style="font-weight:700;"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
</p>
<table>
    <thead><tr><th>Player</th><th>Category</th><th>Subject</th><th>Sent</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($requests as $r): ?>
        <?php $unread = $r['status'] === 'open' && $r['admin_read_at'] === null; ?>
        <tr>
            <td><a href="/admin/players/<?= (int)$r['ship_id'] ?>/edit"><?= htmlspecialchars($r['character_name']) ?></a></td>
            <td><?= htmlspecialchars($categories[$r['category']] ?? $r['category']) ?></td>
            <td><a href="/admin/contact/<?= (int)$r['id'] ?>"<?= $unread ? ' style="font-weight:700;"' : '' ?>><?= htmlspecialchars($r['subject']) ?></a></td>
            <td><?= $when($r['created_at']) ?></td>
            <td><?php if ($r['status'] === 'done'): ?>Done
                <?php elseif ($unread): ?><strong style="color:#f39c12;">Unread</strong>
                <?php elseif ($r['replied_at']): ?>Answered, open
                <?php else: ?>Read<?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$requests): ?><tr><td colspan="5" style="color:#95a5a6;">Nothing here.</td></tr><?php endif; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
