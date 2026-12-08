<?php
/**
 * The web installer (public/setup/, SetupController).
 * @var string $state form | upgrade | manual | done | installed | error
 * @var string $connectError
 * @var bool $dbFromEnvironment
 * @var bool $adminPasswordSet
 * @var array $db the current database settings
 */
$title = $title ?? 'Install - BlackNova Traders';
$showHeader = false;
$error = $error ?? null;
$old = $old ?? [];
$removal = $removal ?? null;
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
$field = fn(string $name, string $fallback) => $e(array_key_exists($name, $old) ? $old[$name] : $fallback);
$removalNote = function (?string $removal) use ($e): string {
    $dir = 'public/setup';
    return match ($removal) {
        'removed' => '<p class="ok">The installer has deleted itself (<code>' . $dir . '/</code>), so it cannot be run again.</p>',
        'failed' => '<div class="alert alert-error"><strong>Delete the <code>' . $dir . '/</code> folder now.</strong> The web server is not '
            . 'allowed to delete it. It will not run against an installed game, but it should not stay on a live server.</div>',
        'kept' => '<p style="color:#95a5a6;">The installer folder was kept (<code>BNT_SETUP_KEEP</code> is set, as for a development checkout).</p>',
        default => '',
    };
};
ob_start();
?>
<style>
    .setup-box { max-width: 680px; margin: 50px auto; background: rgba(15, 76, 117, 0.3); padding: 35px; border-radius: 10px; border: 1px solid rgba(52, 152, 219, 0.5); }
    .setup-box h2 { color: #e74c3c; margin-bottom: 15px; }
    .setup-box h3 { color: #3498db; margin: 22px 0 8px; font-size: 1.05em; }
    .setup-box p, .setup-box li { margin-bottom: 10px; line-height: 1.5; }
    .setup-box ol, .setup-box ul { margin: 0 0 15px 20px; }
    .setup-box label { display: block; margin-top: 8px; }
    .setup-box input[type=password], .setup-box input[type=text], .setup-box input[type=number] { width: 100%; margin: 4px 0 8px; }
    .setup-box .row { display: flex; gap: 12px; }
    .setup-box .row > div { flex: 1; }
    .setup-box .row > div.narrow { flex: 0 0 110px; }
    .setup-box .hint { color: #95a5a6; font-size: 0.9em; }
    .setup-box .ok { color: #2ecc71; }
    .setup-box code { background: rgba(0,0,0,.35); padding: 1px 5px; border-radius: 4px; }
    .setup-box pre { background: rgba(0,0,0,.45); padding: 12px; border-radius: 6px; white-space: pre-wrap; font-size: 12px; overflow-x: auto; }
    .setup-box button { margin-top: 15px; }
</style>
<div class="setup-box">
<?php if ($error): ?>
    <div class="alert alert-error"><?= $e($error) ?></div>
<?php endif; ?>

<?php if ($state === 'error'): ?>
    <h2>Cannot reach the database</h2>
    <p>The game could not connect to the PostgreSQL database named by this server's environment variables
        (<code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code>).
        Environment variables take precedence over the installer, so fix them, or remove them to enter the details here instead.</p>
    <p>The database itself must already exist; your hosting control panel usually creates it.</p>
    <?php if (ini_get('display_errors') && $connectError !== ''): ?>
        <pre><?= $e($connectError) ?></pre>
    <?php endif; ?>

<?php elseif ($state === 'installed'): ?>
    <h2>Already installed</h2>
    <p>This game's database is already set up, so the installer will not run again: loading the schema could damage a running game.</p>
    <?= $removalNote($removal) ?>
    <p>To bring the game up to date after an upgrade, sign in and open <a href="/admin/database">Admin &rarr; Database</a>,
        which applies pending migrations.</p>
    <p><a class="btn" href="/admin/login">Admin sign-in</a></p>

<?php elseif ($state === 'done'): ?>
    <h2><?= $result ? 'Installed' : 'Admin password set' ?></h2>
    <?php if ($result): ?>
        <div class="alert alert-success"><?= $e($result['message']) ?></div>
    <?php endif; ?>
    <?php if ($saved['ok']): ?>
        <p class="ok">Settings saved in <code><?= $e($path) ?></code>.</p>
    <?php else: ?>
        <div class="alert alert-error"><?= $e($saved['error']) ?> Create <code><?= $e($path) ?></code> with exactly this content,
            then delete the <code>public/setup/</code> folder:</div>
        <pre><?= $e($saved['contents']) ?></pre>
    <?php endif; ?>
    <?= $removalNote($removal) ?>
    <?php if ($result): ?>
        <p><strong>Next step:</strong> create the universe. You are signed in as admin already.</p>
        <p><a class="btn" href="/admin/universe#universe-setup">Open Admin &rarr; Universe</a></p>
    <?php else: ?>
        <p>You are signed in as admin with the new password.</p>
        <p><a class="btn" href="/admin">Open the admin panel</a></p>
    <?php endif; ?>

<?php elseif ($state === 'manual'): ?>
    <h2>Save the settings by hand</h2>
    <p>The web server is not allowed to write <code><?= $e($path) ?></code>, so nothing has been installed yet.</p>
    <ol>
        <li>Create that file with exactly this content (or make the <code>config/</code> folder writable by the web server):
            <pre><?= $e($contents) ?></pre></li>
        <li>Open <a href="/setup/">/setup/</a> again and finish the install. It will then ask for the admin password you just chose.</li>
    </ol>

<?php elseif ($state === 'upgrade'): ?>
    <h2>Set an admin password</h2>
    <p>The game is installed, but this server has no admin password of its own: it was still using the old built-in
        password, which no longer works. Enter that old password and choose a new one.</p>
    <form method="POST" action="/setup/" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $e($session->getCsrfToken()) ?>">
        <label for="current_password">Old admin password</label>
        <input type="password" id="current_password" name="current_password" required autofocus>
        <label for="password">New admin password</label>
        <input type="password" id="password" name="password" required minlength="<?= (int)($config['security']['password_min_length'] ?? 8) ?>" autocomplete="new-password">
        <label for="password_confirm">New admin password again</label>
        <input type="password" id="password_confirm" name="password_confirm" required autocomplete="new-password">
        <button class="btn" type="submit">Save the admin password</button>
    </form>

<?php else: ?>
    <h2>Install BlackNova Traders</h2>
    <p>This sets up an empty PostgreSQL database for the game and saves this server's settings. When it has finished,
        the installer deletes itself.</p>
    <?php if ($connectError !== '' && !$error): ?>
        <div class="alert alert-error">The saved database settings did not work: <?= $e($connectError) ?></div>
    <?php endif; ?>
    <form method="POST" action="/setup/" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= $e($session->getCsrfToken()) ?>">

        <h3>1. Database</h3>
        <?php if ($dbFromEnvironment): ?>
            <p>Set by this server's environment variables: <code><?= $e($db['username']) ?>@<?= $e($db['host']) ?>:<?= (int)$db['port'] ?>/<?= $e($db['database']) ?></code>.</p>
        <?php else: ?>
            <p class="hint">The database must already exist and be empty; your hosting control panel usually creates it.</p>
            <div class="row">
                <div><label for="db_host">Host</label>
                    <input type="text" id="db_host" name="db_host" required value="<?= $field('db_host', $db['host']) ?>"></div>
                <div class="narrow"><label for="db_port">Port</label>
                    <input type="number" id="db_port" name="db_port" required min="1" max="65535" value="<?= $field('db_port', (string)$db['port']) ?>"></div>
            </div>
            <label for="db_name">Database name</label>
            <input type="text" id="db_name" name="db_name" required value="<?= $field('db_name', $db['database']) ?>">
            <div class="row">
                <div><label for="db_user">User</label>
                    <input type="text" id="db_user" name="db_user" required value="<?= $field('db_user', $db['username']) ?>"></div>
                <div><label for="db_pass">Password</label>
                    <input type="password" id="db_pass" name="db_pass" autocomplete="new-password"
                        <?= isset(\BNT\Core\LocalConfig::load()['database']['password']) ? 'placeholder="leave blank to keep the saved one"' : '' ?>></div>
            </div>
        <?php endif; ?>

        <h3>2. Admin password</h3>
        <?php if ($adminPasswordSet): ?>
            <p class="hint">An admin password is already set for this server. Enter it to continue.</p>
            <label for="password">Admin password</label>
            <input type="password" id="password" name="password" required>
        <?php else: ?>
            <p class="hint">For the admin panel (Admin sign-in at the bottom of every page). Only its hash is saved.</p>
            <label for="password">Admin password</label>
            <input type="password" id="password" name="password" required minlength="<?= (int)($config['security']['password_min_length'] ?? 8) ?>" autocomplete="new-password">
            <label for="password_confirm">Admin password again</label>
            <input type="password" id="password_confirm" name="password_confirm" required autocomplete="new-password">
        <?php endif; ?>

        <button class="btn" type="submit">Install</button>
    </form>
    <p class="hint" style="margin-top: 20px;">Next, you will create the universe in Admin &rarr; Universe. The full guide is in <code>docs/INSTALL.md</code>.</p>
<?php endif; ?>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
