<?php
/**
 * @var array $groups    GameSettings::GROUPS
 * @var array $overrides key => [value, updated_at] for settings changed here
 * @var array $defaults  the config file's values
 * @var array $config    the values in force
 */
use BNT\Services\GameSettings;

$title = $title ?? 'Settings - Admin';
$showHeader = false;
$heading = 'Game Settings';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
?>
<style>
    .settings-jump a { margin-right: 12px; font-size: 13px; }
    .settings-group { background: rgba(0, 0, 0, .25); border: 1px solid rgba(255, 255, 255, .08); border-radius: 8px; padding: 15px; margin-bottom: 20px; }
    .settings-group h3 { margin-top: 0; }
    .settings-group table { width: 100%; }
    .settings-group td { vertical-align: middle; }
    .settings-group input[type=text] { width: 160px; text-align: right; }
    .settings-default { color: #95a5a6; font-size: 13px; }
    .settings-changed { color: #f39c12; font-size: 12px; }
    .settings-reset { background: none; border: none; color: #3498db; cursor: pointer; padding: 0 0 0 6px; font-size: 12px; text-decoration: underline; }
</style>

<p style="color:#95a5a6; margin-bottom: 10px;">
    Changes take effect on the next page load and are kept in the database, so they survive code updates.
    <code>config/config.php</code> holds the defaults; putting a value back to its default (or "reset") removes the change.
    NPC settings are under <a href="/admin/npcs/global">NPC Controls</a>; database, mail, universe size and the other
    start-up settings stay in <code>config/config.php</code>.
</p>
<p class="settings-jump">
    <?php foreach (array_keys($groups) as $group): ?>
        <a href="#<?= htmlspecialchars(rawurlencode($group)) ?>"><?= htmlspecialchars($group) ?></a>
    <?php endforeach; ?>
    <a href="#admin-password">Admin password</a>
    <span class="settings-changed"><?= count($overrides) ?> changed from the defaults</span>
</p>

<?php foreach ($groups as $group => $items): ?>
    <form method="POST" action="/admin/settings" class="settings-group" id="<?= htmlspecialchars(rawurlencode($group)) ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="group" value="<?= htmlspecialchars($group) ?>">
        <!-- Enter in a field saves: the first submit button is the form's default -->
        <button type="submit" tabindex="-1" aria-hidden="true" style="position:absolute; left:-9999px;">Save</button>
        <h3><?= htmlspecialchars($group) ?></h3>
        <table>
            <tr><th>Setting</th><th>Value</th><th>Default</th></tr>
            <?php foreach ($items as $key => $spec):
                $type = $spec[0];
                $value = GameSettings::get($config, $key);
                $unit = $type === 'pct' ? '%' : '';
                $changed = $overrides[$key] ?? null;
                $field = 's[' . htmlspecialchars($key) . ']';
                ?>
                <tr>
                    <td>
                        <label for="set-<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($spec[1]) ?></label>
                        <div class="settings-default"><code><?= htmlspecialchars($key) ?></code></div>
                    </td>
                    <td>
                        <?php if ($type === 'bool'): ?>
                            <select name="<?= $field ?>" id="set-<?= htmlspecialchars($key) ?>">
                                <option value="1"<?= $value ? ' selected' : '' ?>>On</option>
                                <option value="0"<?= $value ? '' : ' selected' ?>>Off</option>
                            </select>
                        <?php else: ?>
                            <input type="text" inputmode="decimal" name="<?= $field ?>" id="set-<?= htmlspecialchars($key) ?>"
                                   value="<?= htmlspecialchars(GameSettings::display($key, $value)) ?>"> <?= $unit ?>
                        <?php endif; ?>
                    </td>
                    <td class="settings-default">
                        <?= htmlspecialchars(GameSettings::display($key, GameSettings::get($defaults, $key)) . $unit) ?>
                        <?php if ($changed): ?>
                            <div class="settings-changed">
                                changed <?= htmlspecialchars(date('M j, g:i A', strtotime($changed['updated_at']))) ?>
                                <button type="submit" class="settings-reset" formaction="/admin/settings/reset" name="reset"
                                        value="<?= htmlspecialchars($key) ?>">reset</button>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <button class="btn" type="submit" style="margin-top: 10px;">Save <?= htmlspecialchars(strtolower($group)) ?></button>
    </form>
<?php endforeach; ?>

<div class="settings-group" id="admin-password">
    <h3>Admin password</h3>
    <?php if (\BNT\Controllers\AdminToolsController::passwordFromEnvironment()): ?>
        <p class="settings-default">This server sets the admin password with the <code>ADMIN_PASSWORD_HASH</code> environment variable,
            which wins over anything saved here, so change it there.</p>
    <?php else: ?>
        <p class="settings-default" style="margin-bottom: 10px;">Saved in <code>config/local.php</code>. You stay signed in;
            the new password is needed from the next sign-in.</p>
        <form method="POST" action="/admin/settings/password" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <table>
                <tr><th scope="row"><label for="pw-current">Current password</label></th>
                    <td><input type="password" id="pw-current" name="current_password" required autocomplete="current-password"></td></tr>
                <tr><th scope="row"><label for="pw-new">New password</label></th>
                    <td><input type="password" id="pw-new" name="new_password" required autocomplete="new-password"
                               minlength="<?= (int)($config['security']['password_min_length'] ?? 8) ?>" maxlength="<?= (int)($config['security']['password_max_length'] ?? 72) ?>">
                        <span class="settings-default"><?= (int)($config['security']['password_min_length'] ?? 8) ?> to <?= (int)($config['security']['password_max_length'] ?? 72) ?> characters</span></td></tr>
                <tr><th scope="row"><label for="pw-confirm">New password again</label></th>
                    <td><input type="password" id="pw-confirm" name="confirm_password" required autocomplete="new-password"></td></tr>
            </table>
            <button class="btn" type="submit" style="margin-top: 10px;">Change admin password</button>
        </form>
    <?php endif; ?>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
