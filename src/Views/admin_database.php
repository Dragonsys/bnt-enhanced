<?php
/**
 * @var list<array{name:string,applied:bool,applied_at:?string,changed:bool,description:string}> $status
 * @var int $pending
 * @var bool $untracked
 * @var list<array{name:string,ok:bool,ms:int,error?:string}> $results
 * @var list<array{pid:int,state:string,application_name:string,client_addr:string,age:int,query:string}> $openTransactions
 */
$title = $title ?? 'Database - Admin';
$showHeader = false;
$heading = 'Database';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
?>
<style>
    .mig-table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
    .mig-table th, .mig-table td { text-align: left; padding: 8px 10px; border-bottom: 1px solid rgba(52, 152, 219, 0.25); vertical-align: top; }
    .mig-table th { color: #95a5a6; font-weight: normal; font-size: 13px; }
    .mig-ok { color: #2ecc71; }
    .mig-pending { color: #f39c12; font-weight: bold; }
    .mig-fail { color: #e74c3c; }
    .mig-desc { color: #95a5a6; font-size: 13px; }
    .mig-inline-form { margin: 0; }
    .mig-heading, .mig-note { margin-bottom: 10px; }
    .mig-query { font-size: 12px; word-break: break-all; }
</style>

<p style="color:#95a5a6; margin-bottom: 15px;">
    Migrations update the database after you install a new version of the game. Each file in <code>database/migrations/</code>
    runs in its own transaction: if one fails it is rolled back, the ones after it are not run, and the error is shown here.
    Every migration is safe to run again. Consider turning on <a href="/admin/maintenance">maintenance mode</a> while you apply them.
</p>

<p style="color:#95a5a6; margin-bottom: 15px;" id="db-server">
    Database server: PostgreSQL <?= htmlspecialchars((string)($serverVersion ?? 'unknown')) ?>
    (the game needs <?= \BNT\Services\Migrator::MIN_POSTGRES_NAME ?> or newer); PHP <?= htmlspecialchars(PHP_VERSION) ?>.
</p>
<?php if (!empty($serverTooOld)): ?>
    <p class="mig-fail" style="margin-bottom: 15px;"><strong><?= htmlspecialchars($serverTooOld) ?></strong> Migrations are not applied until then.</p>
<?php endif; ?>

<?php if ($results): ?>
    <h3 style="margin-bottom: 10px;">Last run</h3>
    <table class="mig-table" id="migration-results">
        <tr><th>Migration</th><th>Result</th><th>Time</th></tr>
        <?php foreach ($results as $r): ?>
            <tr>
                <td><code><?= htmlspecialchars($r['name']) ?></code></td>
                <td class="<?= $r['ok'] ? 'mig-ok' : 'mig-fail' ?>"><?= $r['ok'] ? 'Applied' : 'Failed: ' . htmlspecialchars($r['error'] ?? '') ?></td>
                <td><?= (int)$r['ms'] ?> ms</td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<?php if (!empty($openTransactions)): ?>
    <h3 class="mig-heading">Open transactions</h3>
    <p class="mig-desc mig-note">
        These connections to the database have had a transaction open for a while. One that touches a game table can make a
        migration wait for a lock; it is then stopped after <?= (int)($config['database']['migration_lock_timeout'] ?? \BNT\Services\Migrator::LOCK_TIMEOUT) ?>
        seconds and rolled back. Ending a connection rolls its transaction back. Players' own requests last only a moment, so
        a connection listed here for minutes is stuck.
    </p>
    <table class="mig-table" id="open-transactions">
        <tr><th>Connection</th><th>State</th><th>Open for</th><th>From</th><th>Last query</th><th></th></tr>
        <?php foreach ($openTransactions as $t): ?>
            <tr>
                <td><code><?= (int)$t['pid'] ?></code></td>
                <td><?= htmlspecialchars($t['state']) ?></td>
                <td><?= (int)$t['age'] ?> s</td>
                <td><?= htmlspecialchars(trim($t['application_name'] . ' ' . $t['client_addr'])) ?></td>
                <td class="mig-query"><code><?= htmlspecialchars($t['query']) ?></code></td>
                <td>
                    <form method="POST" action="/admin/database/terminate" class="mig-inline-form">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="pid" value="<?= (int)$t['pid'] ?>">
                        <button class="btn" type="submit" onclick="return confirm('End connection <?= (int)$t['pid'] ?>? Its open transaction is rolled back.');">End connection</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
<?php endif; ?>

<?php if ($untracked && $pending > 0): ?>
    <div class="alert alert-info" style="margin-bottom: 15px;">
        This database has no record of applied migrations yet (it was set up before tracking was added, or from the command line).
        Applying all of them is safe: files already applied change nothing, and each is recorded so only new ones show up from now on.
    </div>
<?php endif; ?>

<?php if ($pending > 0): ?>
    <form method="POST" action="/admin/database/migrate" style="margin-bottom: 20px;">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <button class="btn" type="submit" onclick="return confirm('Apply <?= $pending ?> pending migration<?= $pending === 1 ? '' : 's' ?> now?');">
            Apply <?= $pending ?> pending migration<?= $pending === 1 ? '' : 's' ?>
        </button>
    </form>
<?php else: ?>
    <p style="margin-bottom: 15px;"><strong class="mig-ok">Up to date:</strong> every migration has been applied.</p>
<?php endif; ?>

<table class="mig-table" id="migrations">
    <tr><th>#</th><th>Migration</th><th>Status</th><th></th></tr>
    <?php foreach ($status as $i => $m): ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td>
                <code><?= htmlspecialchars($m['name']) ?>.sql</code>
                <?php if ($m['description'] !== ''): ?><div class="mig-desc"><?= htmlspecialchars($m['description']) ?></div><?php endif; ?>
            </td>
            <td>
                <?php if ($m['applied']): ?>
                    <span class="mig-ok">Applied</span>
                    <span class="mig-desc"><?= htmlspecialchars(date('M j Y, g:i A', strtotime((string)$m['applied_at']))) ?></span>
                    <?php if ($m['changed']): ?><div class="mig-desc">The file has changed since it was applied.</div><?php endif; ?>
                <?php else: ?>
                    <span class="mig-pending">Pending</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!$m['applied'] || $m['changed']): ?>
                    <form method="POST" action="/admin/database/migrate" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                        <input type="hidden" name="name" value="<?= htmlspecialchars($m['name']) ?>">
                        <button class="btn" type="submit" style="padding: 4px 10px; font-size: 12px;"><?= $m['applied'] ? 'Run again' : 'Apply' ?></button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
</table>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
