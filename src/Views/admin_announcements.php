<?php
/** @var array $recent @var array $levels @var int $maxLength */
$title = $title ?? 'Announcements - Admin';
$showHeader = false;
$heading = 'Announcements';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, g:i A', strtotime($t))) : '';
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    Running announcements show as a banner at the top of every game page (the newest <?= (int)($config['admin_tools']['banner_limit'] ?? 3) ?>)
    and in <code>GET /api/v1/announcements</code>. An "Important" one is shown in red.
</p>

<h3>New announcement</h3>
<form method="POST" action="/admin/announcements" class="npc-form" style="margin-bottom: 25px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="f-message">Message</label>
    <textarea id="f-message" name="message" rows="3" maxlength="<?= $maxLength ?>" required></textarea>
    <label for="f-level">Level</label>
    <select id="f-level" name="level">
        <?php foreach ($levels as $value => $label): ?><option value="<?= $value ?>"><?= $label ?></option><?php endforeach; ?>
    </select>
    <label for="f-hours">Show for</label>
    <select id="f-hours" name="hours">
        <option value="0">Until I end it</option>
        <option value="1">1 hour</option>
        <option value="6">6 hours</option>
        <option value="24" selected>1 day</option>
        <option value="72">3 days</option>
        <option value="168">7 days</option>
    </select>
    <label style="display:flex; gap:8px; align-items:center;"><input type="checkbox" name="post_news" value="1"> Also post it to the news</label>
    <div style="margin-top: 12px;"><button class="btn" type="submit">Post</button></div>
</form>

<h3>Recent</h3>
<table>
    <thead><tr><th>Message</th><th>Level</th><th>Posted</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($recent as $a): ?>
        <tr>
            <td><?= htmlspecialchars($a['message']) ?></td>
            <td><?= htmlspecialchars($levels[$a['level']] ?? $a['level']) ?></td>
            <td><?= $when($a['created_at']) ?></td>
            <td><?php if ($a['running']): ?><strong style="color:#2ecc71;">Showing</strong><?= $a['expires_at'] ? ' until ' . $when($a['expires_at']) : '' ?>
                <?php elseif ($a['ended_at']): ?>Ended <?= $when($a['ended_at']) ?><?php else: ?>Expired <?= $when($a['expires_at']) ?><?php endif; ?></td>
            <td><?php if ($a['running']): ?>
                <form method="POST" action="/admin/announcements/<?= (int)$a['id'] ?>/end">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <button class="btn" type="submit" style="padding: 4px 10px;">End now</button>
                </form>
            <?php endif; ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$recent): ?><tr><td colspan="5" style="color:#95a5a6;">No announcements yet.</td></tr><?php endif; ?>
    </tbody>
</table>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
