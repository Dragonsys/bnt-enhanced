<?php
/** @var array $active @var array $history @var ?array $prefill @var array $durations */
$title = $title ?? 'Bans - Admin';
$showHeader = false;
$heading = 'Bans';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$when = fn(?string $t) => $t ? htmlspecialchars(date('M j, Y g:i A', strtotime($t))) : '';
$target = function (array $b): string {
    $parts = [];
    if ($b['ship_id']) {
        $parts[] = '<a href="/admin/players/' . (int)$b['ship_id'] . '/edit">' . htmlspecialchars((string)($b['character_name'] ?? '#' . $b['ship_id'])) . '</a>';
    }
    if ($b['ip_address']) {
        $parts[] = 'IP ' . htmlspecialchars((string)$b['ip_address']);
    }
    return implode(' + ', $parts);
};
?>
<p style="color:#95a5a6; margin-bottom: 15px;">
    A banned player is signed out and cannot log in on the web or over the API until the ban expires or is lifted.
    An IP ban (a single address, or a range such as <code>10.0.0.0/24</code>) shuts that network out of every game page,
    sign-up included. Admin pages are never blocked.
</p>

<h3>Ban a player or address</h3>
<form method="POST" action="/admin/bans" class="npc-form" style="margin-bottom: 25px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <label for="f-player">Player (name or ship id)</label>
    <input id="f-player" type="text" name="player" value="<?= htmlspecialchars((string)($prefill['character_name'] ?? '')) ?>" placeholder="leave empty for an IP-only ban">
    <label for="f-ip">IP address or range (optional)</label>
    <input id="f-ip" type="text" name="ip" placeholder="203.0.113.7 or 203.0.113.0/24">
    <?php if (!empty($prefill['signup_ip'])): ?>
        <div style="color:#95a5a6; font-size: 13px; margin-top: 4px;">Sign-up address of <?= htmlspecialchars($prefill['character_name']) ?>: <code><?= htmlspecialchars($prefill['signup_ip']) ?></code></div>
    <?php endif; ?>
    <label for="f-reason">Reason (shown to the player)</label>
    <input id="f-reason" type="text" name="reason" maxlength="500" required>
    <label for="f-duration">Length</label>
    <select id="f-duration" name="duration">
        <?php foreach ($durations as $value => $label): ?>
            <option value="<?= htmlspecialchars((string)$value) ?>"<?= (string)$value === '72' ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
        <?php endforeach; ?>
    </select>
    <div style="margin-top: 12px;"><button class="btn" type="submit">Ban</button></div>
</form>

<h3>Active bans (<?= count($active) ?>)</h3>
<table>
    <thead><tr><th>Banned</th><th>Reason</th><th>Since</th><th>Until</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($active as $b): ?>
        <tr>
            <td><?= $target($b) ?></td>
            <td><?= htmlspecialchars($b['reason']) ?></td>
            <td><?= $when($b['created_at']) ?></td>
            <td><?= $b['expires_at'] ? $when($b['expires_at']) : '<strong>Permanent</strong>' ?></td>
            <td>
                <form method="POST" action="/admin/bans/<?= (int)$b['id'] ?>/lift" style="display:flex; gap:6px;">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input aria-label="note (optional)" type="text" name="note" placeholder="note (optional)" style="width: 140px;">
                    <button class="btn" type="submit" style="padding: 4px 10px;">Lift</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$active): ?><tr><td colspan="5" style="color:#95a5a6;">No active bans.</td></tr><?php endif; ?>
    </tbody>
</table>

<h3>Past bans</h3>
<table>
    <thead><tr><th>Banned</th><th>Reason</th><th>Since</th><th>Ended</th></tr></thead>
    <tbody>
    <?php foreach ($history as $b): ?>
        <tr>
            <td><?= $target($b) ?></td>
            <td><?= htmlspecialchars($b['reason']) ?></td>
            <td><?= $when($b['created_at']) ?></td>
            <td><?= $b['lifted_at'] ? 'Lifted ' . $when($b['lifted_at']) . ($b['lift_reason'] ? ': ' . htmlspecialchars($b['lift_reason']) : '') : 'Expired ' . $when($b['expires_at']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$history): ?><tr><td colspan="4" style="color:#95a5a6;">None yet.</td></tr><?php endif; ?>
    </tbody>
</table>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
