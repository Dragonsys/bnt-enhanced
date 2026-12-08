<?php
/**
 * @var string $state empty | installed | error
 * @var ?array $result
 * @var string $connectError
 */
$title = $title ?? 'Database setup - BlackNova Traders';
$showHeader = false;
$result = $result ?? null;
ob_start();
?>
<style>
    .setup-box { max-width: 640px; margin: 50px auto; background: rgba(15, 76, 117, 0.3); padding: 35px; border-radius: 10px; border: 1px solid rgba(52, 152, 219, 0.5); }
    .setup-box h2 { color: #e74c3c; margin-bottom: 15px; }
    .setup-box p, .setup-box li { margin-bottom: 10px; line-height: 1.5; }
    .setup-box ol, .setup-box ul { margin: 0 0 15px 20px; }
    .setup-box input[type=password] { width: 100%; margin: 6px 0 15px; }
    .setup-box code { background: rgba(0,0,0,.35); padding: 1px 5px; border-radius: 4px; }
</style>
<div class="setup-box">
<?php if ($state === 'error'): ?>
    <h2>Cannot reach the database</h2>
    <p>The game could not connect to its PostgreSQL database, so setup cannot continue.</p>
    <p>Check the database settings: <code>DB_HOST</code>, <code>DB_PORT</code>, <code>DB_NAME</code>, <code>DB_USER</code> and
        <code>DB_PASS</code> (environment variables, or the <code>database</code> section of <code>config/config.php</code>).
        The database itself must already exist; your hosting control panel usually creates it.</p>
    <?php if (ini_get('display_errors') && $connectError !== ''): ?>
        <pre style="white-space: pre-wrap; font-size: 12px;"><?= htmlspecialchars($connectError) ?></pre>
    <?php endif; ?>

<?php elseif ($state === 'installed'): ?>
    <?php if ($result && $result['success']): ?>
        <h2>Database ready</h2>
        <div class="alert alert-success"><?= htmlspecialchars($result['message']) ?></div>
        <p><strong>Next step:</strong> create the universe. Go to <a href="/admin/universe#universe-setup">Admin &rarr; Universe</a> and use
            <strong>Create universe</strong>. You are signed in as admin already.</p>
        <p><a class="btn" href="/admin/universe#universe-setup">Open Admin &rarr; Universe</a></p>
    <?php else: ?>
        <h2>Already set up</h2>
        <p>This database already has tables, so the setup page will not load the schema again: doing so could damage a running game.</p>
        <p>To bring an existing game up to date after an upgrade, sign in and open
            <a href="/admin/database">Admin &rarr; Database</a>, which applies pending migrations.</p>
        <p><a class="btn" href="/admin/database">Admin &rarr; Database</a></p>
    <?php endif; ?>

<?php else: ?>
    <h2>Set up the database</h2>
    <?php if ($result && !$result['success']): ?>
        <div class="alert alert-error"><?= htmlspecialchars($result['error']) ?></div>
    <?php endif; ?>
    <p>The database is empty. This creates all of the game's tables from <code>database/schema.sql</code> in one step;
        if anything fails, nothing is changed.</p>
    <ol>
        <li>Enter the admin password and install the schema (below).</li>
        <li>Then create the universe in Admin &rarr; Universe &rarr; Create universe.</li>
    </ol>
    <p style="color:#95a5a6;">This page only works while the database is empty. Change the admin password first if it is still the
        default (<code>ADMIN_PASSWORD_HASH</code>, see docs/INSTALL.md).</p>
    <form method="POST" action="/setup">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <label for="password">Admin password</label>
        <input type="password" id="password" name="password" required autofocus>
        <button class="btn" type="submit">Install database schema</button>
    </form>
<?php endif; ?>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
