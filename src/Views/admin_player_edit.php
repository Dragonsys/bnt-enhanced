<?php
$title = 'Edit Player - Admin - BlackNova Traders';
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
</style>

<h2 style="color: #e74c3c;">🛡️ Edit Player: <?= htmlspecialchars($player['character_name']) ?></h2>

<div class="admin-nav">
    <a href="/admin">Dashboard</a>
    <a href="/admin/players"><strong>Players</strong></a>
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
</div>

<div style="background: rgba(15, 76, 117, 0.2); padding: 30px; border-radius: 8px; max-width: 800px;">
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/update" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
            <div>
                <h3>Player Information</h3>

                <div style="margin-bottom: 15px;">
                    <label for="f-character-name" style="display: block; margin-bottom: 5px;">Character Name:</label>
                    <input id="f-character-name" type="text"
                           name="character_name"
                           value="<?= htmlspecialchars($player['character_name']) ?>"
                           required>
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-email" style="display: block; margin-bottom: 5px;">Email:</label>
                    <input id="f-email" type="email"
                           name="email"
                           value="<?= htmlspecialchars($player['email']) ?>"
                           required>
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-score" style="display: block; margin-bottom: 5px;">Score:</label>
                    <input id="f-score" type="number"
                           name="score"
                           value="<?= (int)$player['score'] ?>">
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-team" style="display: block; margin-bottom: 5px;">Team ID:</label>
                    <input id="f-team" type="number"
                           name="team"
                           value="<?= (int)$player['team'] ?>"
                           disabled
                           style="background: rgba(127, 140, 141, 0.2);">
                    <small style="color: #7f8c8d; display: block; margin-top: 5px;">
                        Use team management to change teams
                    </small>
                </div>
            </div>

            <div>
                <h3>Resources</h3>

                <div style="margin-bottom: 15px;">
                    <label for="f-credits" style="display: block; margin-bottom: 5px;">Credits:</label>
                    <input id="f-credits" type="number"
                           name="credits"
                           value="<?= (int)$player['credits'] ?>"
                           min="0">
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-turns" style="display: block; margin-bottom: 5px;">Turns:</label>
                    <input id="f-turns" type="number"
                           name="turns"
                           value="<?= (int)$player['turns'] ?>"
                           min="0"
                           max="<?= $config['game']['max_turns'] ?>">
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-ship-fighters" style="display: block; margin-bottom: 5px;">Fighters:</label>
                    <input id="f-ship-fighters" type="number"
                           name="ship_fighters"
                           value="<?= (int)$player['ship_fighters'] ?>"
                           min="0">
                </div>

                <div style="margin-bottom: 15px;">
                    <label for="f-ship-energy" style="display: block; margin-bottom: 5px;">Energy:</label>
                    <input id="f-ship-energy" type="number"
                           name="ship_energy"
                           value="<?= (int)$player['ship_energy'] ?>"
                           min="0">
                </div>
            </div>
        </div>

        <div style="margin-top: 30px; padding-top: 20px; border-top: 1px solid rgba(52, 152, 219, 0.2);">
            <h3>Additional Information</h3>
            <table>
                <tr>
                    <th scope="row"><strong>Ship ID:</strong></th>
                    <td><?= (int)$player['ship_id'] ?></td>
                </tr>
                <tr>
                    <th scope="row"><strong>Current Sector:</strong></th>
                    <td><?= (int)$player['sector'] ?></td>
                </tr>
                <tr>
                    <th scope="row"><strong>Last Login:</strong></th>
                    <td>
                        <?php if ($player['last_login']): ?>
                            <?= date('Y-m-d H:i:s', strtotime($player['last_login'])) ?>
                        <?php else: ?>
                            Never
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><strong>Destroyed:</strong></th>
                    <td>
                        <?php if ($player['ship_destroyed']): ?>
                            <span style="color: #e74c3c;">Yes</span>
                        <?php else: ?>
                            <span style="color: #2ecc71;">No</span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>

        <div style="display: flex; gap: 10px; margin-top: 30px;">
            <button type="submit" class="btn" style="flex: 1; background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;">
                Update Player
            </button>
            <a href="/admin/players" class="btn" style="flex: 1; text-align: center;">
                Cancel
            </a>
        </div>
    </form>
</div>

<div style="margin-top: 30px; padding: 20px; border: 1px solid rgba(52, 152, 219, 0.4); border-radius: 8px;">
    <h3>Password reset</h3>
    <p style="color: #95a5a6;">Create a one-time reset link for this player and send it to them yourself (for example when the server cannot send email).
        Creating a new link cancels any earlier one.</p>
    <?php $link = $session->get('reset_link'); if ($link && (int)$link['ship_id'] === (int)$player['ship_id']): $session->remove('reset_link'); ?>
        <p style="margin: 15px 0 5px;"><strong>Link</strong> (shown once, valid <?= (int)$link['minutes'] ?> minutes):</p>
        <input aria-label="Password reset link" type="text" readonly value="<?= htmlspecialchars($link['url']) ?>" onclick="this.select()" style="width: 100%;">
    <?php endif; ?>
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/reset-link" method="post" style="margin-top: 15px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Create reset link</button>
    </form>
</div>

<div style="margin-top: 30px; padding: 20px; border: 1px solid rgba(231, 76, 60, 0.4); border-radius: 8px;">
    <h3>Ban</h3>
    <p style="color: #95a5a6;">Suspend this player's account, or their sign-up address, for a set time or permanently.</p>
    <a href="/admin/bans?ship=<?= (int)$player['ship_id'] ?>" class="btn" style="margin-top: 10px; display: inline-block;">Ban this player...</a>
</div>

<div style="margin-top: 30px;">
    <a href="/admin/players" class="btn">Back to Players</a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
