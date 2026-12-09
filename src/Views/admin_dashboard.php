<?php
$title = 'Admin Dashboard - BlackNova Traders';
$showHeader = false;
ob_start();
?>

<style>
    .admin-nav {
        background: rgba(231, 76, 60, 0.2);
        padding: 15px;
        border-radius: 8px;
        margin-bottom: 20px;
        border: 1px solid rgba(231, 76, 60, 0.5);
    }

    .admin-nav a {
        color: #e74c3c;
        margin-right: 15px;
        text-decoration: none;
        padding: 8px 15px;
        border-radius: 5px;
        transition: background 0.3s;
    }

    .admin-nav a:hover {
        background: rgba(231, 76, 60, 0.3);
    }

    .admin-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 30px;
    }
</style>

<div class="admin-header">
    <h2 style="color: #e74c3c;">🛡️ Admin Dashboard</h2>
    <a href="/admin/logout" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">
        Logout
    </a>
</div>

<div class="admin-nav">
    <a href="/admin"><strong>Dashboard</strong></a>
    <a href="/admin/players">Players</a>
    <a href="/admin/teams">Teams</a>
    <a href="/admin/universe">Universe</a>
    <a href="/admin/npcs">NPCs</a>
    <a href="/admin/news">News</a>
    <a href="/admin/rumours">Rumours</a>
    <a href="/admin/protection">Protection</a>
    <a href="/admin/events">Events</a>
    <a href="/admin/bans">Bans</a>
    <a href="/admin/announcements">Announcements</a>
    <a href="/admin/maintenance">Maintenance</a>
    <a href="/admin/database">Database</a>
    <a href="/admin/performance">Performance</a>
    <a href="/admin/backups">Backups</a>
    <a href="/admin/settings">Settings</a>
    <a href="/admin/logs">Logs</a>
    <a href="/admin/statistics">Statistics</a>
    <a href="/">← Game</a>
</div>

<?php if ((int)$stats['total_sectors'] === 0): ?>
<div class="alert alert-error" style="margin-bottom: 20px;">
    <strong>No universe yet.</strong> Players cannot start until it exists: <a href="/admin/universe#universe-setup">create it on the Universe page</a>.
</div>
<?php endif; ?>
<?php if (!empty($pendingMigrations)): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;">
        <?= (int)$pendingMigrations ?> database migration<?= $pendingMigrations === 1 ? '' : 's' ?> pending. <a href="/admin/database">Apply in Admin &rarr; Database</a>
    </div>
<?php endif; ?>

<?php if ($update['newer']): ?>
    <div class="alert alert-success" style="margin-bottom: 20px;">
        <strong>BlackNova Traders <?= htmlspecialchars($update['last']['latest']) ?> is available</strong> (this server runs <?= htmlspecialchars($update['current']) ?>).
        <a href="<?= htmlspecialchars($update['last']['url']) ?>" rel="noopener">Release notes and download</a>
    </div>
<?php endif; ?>

<h3>System Overview</h3>
<div class="stat-grid">
    <div class="stat-card">
        <div class="stat-label">Total Players</div>
        <div class="stat-value"><?= number_format($stats['total_players']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Active (7 days)</div>
        <div class="stat-value" style="color: #2ecc71;"><?= number_format($stats['active_players']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Teams</div>
        <div class="stat-value"><?= number_format($stats['total_teams']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Sectors</div>
        <div class="stat-value"><?= number_format($stats['total_sectors']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Total Planets</div>
        <div class="stat-value"><?= number_format($stats['total_planets']) ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Claimed Planets</div>
        <div class="stat-value" style="color: #3498db;"><?= number_format($stats['claimed_planets']) ?></div>
    </div>
</div>

<h3 style="margin-top: 30px;">Recent Player Activity</h3>
<table>
    <thead>
        <tr>
            <th>Player</th>
            <th>Email</th>
            <th>Last Login</th>
            <th>Score</th>
            <th>Credits</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($recentPlayers as $player): ?>
        <tr>
            <td><?= htmlspecialchars($player['character_name']) ?></td>
            <td><?= htmlspecialchars($player['email']) ?></td>
            <td>
                <?php if ($player['last_login']): ?>
                    <?= date('Y-m-d H:i', strtotime($player['last_login'])) ?>
                <?php else: ?>
                    <span style="color: #7f8c8d;">Never</span>
                <?php endif; ?>
            </td>
            <td><?= number_format($player['score']) ?></td>
            <td><?= number_format($player['credits']) ?></td>
            <td>
                <a href="/admin/players/<?= (int)$player['ship_id'] ?>/edit" class="btn" style="padding: 5px 10px;">
                    Edit
                </a>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<div style="margin-top: 30px; display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 20px;">
    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
        <h4 style="color: #3498db;">Quick Actions</h4>
        <div style="margin-top: 15px;">
            <a href="/admin/players" class="btn" style="display: block; margin-bottom: 10px;">
                Manage Players
            </a>
            <a href="/admin/teams" class="btn" style="display: block; margin-bottom: 10px;">
                Manage Teams
            </a>
            <a href="/admin/universe" class="btn" style="display: block; margin-bottom: 10px;">
                Universe Tools
            </a>
        </div>
    </div>

    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
        <h4 style="color: #3498db;">Game Information</h4>
        <table style="margin-top: 15px;">
            <tr>
                <th scope="row">Game Name:</th>
                <td><strong><?= htmlspecialchars($config['game']['name']) ?></strong></td>
            </tr>
            <tr>
                <th scope="row">Version:</th>
                <td><?= htmlspecialchars($update['current']) ?></td>
            </tr>
            <tr>
                <th scope="row">Latest release:</th>
                <td>
                    <?php $last = $update['last']; ?>
                    <?php if (!$update['enabled']): ?>
                        update check off
                    <?php elseif ($last === null): ?>
                        not checked yet
                    <?php elseif ($last['latest'] === null): ?>
                        none published<?= $last['ok'] ? '' : ' (last check failed: ' . htmlspecialchars((string)$last['error']) . ')' ?>
                    <?php else: ?>
                        <a href="<?= htmlspecialchars((string)$last['url']) ?>" rel="noopener"><?= htmlspecialchars($last['latest']) ?></a>
                        <?= $update['newer'] ? '(newer)' : '(up to date)' ?>
                        <?= $last['ok'] ? '' : '<br>last check failed: ' . htmlspecialchars((string)$last['error']) ?>
                    <?php endif; ?>
                    <?php if ($last !== null): ?><br><small style="color: #7f8c8d;">checked <?= htmlspecialchars($last['checked_at']) ?></small><?php endif; ?>
                    <?php if ($update['repository'] !== null): ?>
                    <form action="/admin/update-check" method="post" style="margin-top: 6px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <button type="submit" class="btn" style="padding: 3px 10px; font-size: 0.85em;">Check now</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row">Max Turns:</th>
                <td><?= number_format($config['game']['max_turns']) ?></td>
            </tr>
            <tr>
                <th scope="row">Universe Size:</th>
                <td><?= number_format($config['game']['sector_max']) ?> sectors</td>
            </tr>
        </table>
    </div>

    <div style="background: rgba(15, 76, 117, 0.2); padding: 20px; border-radius: 8px;">
        <h4 style="color: #f39c12;">Admin Reminders</h4>
        <ul style="margin-left: 20px; color: #e0e0e0; line-height: 1.8; margin-top: 15px;">
            <li>Change default admin password</li>
            <li>Monitor player activity regularly</li>
            <li>Check logs for abuse</li>
            <li>Backup database periodically</li>
            <li>Review team balance</li>
        </ul>
    </div>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
