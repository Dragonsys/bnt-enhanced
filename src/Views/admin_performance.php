<?php
/** @var array $report PerformanceMetrics::report() */
use BNT\Services\PerformanceMetrics;

$title = $title ?? 'Performance - Admin';
$showHeader = false;
$heading = 'Server performance';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$b = fn($n) => htmlspecialchars(PerformanceMetrics::bytes($n));
$ms = fn($v) => $v === null ? '-' : number_format((float)$v, 1) . ' ms';
$when = fn($t) => $t ? htmlspecialchars(date('M j, g:i A', strtotime((string)$t))) : 'never';
$srv = $report['server'];
$db = $report['database'];
$req = $report['requests'];
$sch = $report['scheduler'];
?>
<style>
    .perf-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 25px; }
    .perf-card { background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); border-radius: 8px; padding: 12px; }
    .perf-card .label { color: #95a5a6; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; }
    .perf-card .value { font-size: 22px; font-weight: bold; margin-top: 4px; }
    .perf-card .sub { color: #95a5a6; font-size: 12px; margin-top: 2px; }
    .perf-bars { display: flex; align-items: flex-end; gap: 3px; height: 120px; margin: 10px 0 4px; }
    .perf-bars div { flex: 1; background: #3498db; min-height: 1px; border-radius: 2px 2px 0 0; position: relative; }
    .perf-bars div.err { background: #e74c3c; }
    .perf-hours { display: flex; gap: 3px; font-size: 10px; color: #95a5a6; margin-bottom: 25px; }
    .perf-hours span { flex: 1; text-align: center; overflow: hidden; }
    table.perf td.num, table.perf th.num { text-align: right; }
    table.perf td.task-result { font-size: 0.85em; opacity: 0.85; max-width: 420px; }
    .warn { color: #f39c12; }
    .bad { color: #e74c3c; }
</style>

<p style="color:#95a5a6; margin-bottom: 15px;">
    How the server is doing. Every page and API request is timed and added to an hourly total for its route; totals and the
    scheduler's log are kept for <?= (int)$report['keep_days'] ?> days. A request slower than <?= number_format((int)$report['slow_ms']) ?> ms counts as slow.
    <?php if (!$report['enabled']): ?><strong class="warn">Request timing is switched off (<code>metrics.enabled</code>).</strong><?php endif; ?>
</p>

<h3>Requests</h3>
<?php if (isset($req['error'])): ?>
    <p class="bad">Request totals are not available: <?= htmlspecialchars($req['error']) ?> (apply the migrations on Admin -> Database).</p>
<?php else: ?>
<div class="perf-grid">
    <?php foreach (['hour' => 'This hour and the last', 'day' => 'Last 24 hours', 'week' => 'Last 7 days'] as $k => $label): $p = $req['periods'][$k]; ?>
    <div class="perf-card">
        <div class="label"><?= $label ?></div>
        <div class="value"><?= number_format($p['requests']) ?></div>
        <div class="sub">requests · average <?= $ms($p['avg_ms']) ?> · slowest <?= $ms($p['max_ms']) ?></div>
        <div class="sub"><span class="<?= $p['errors'] ? 'bad' : '' ?>"><?= number_format($p['errors']) ?> errors</span> · <span class="<?= $p['slow'] ? 'warn' : '' ?>"><?= number_format($p['slow']) ?> slow</span> · peak memory <?= $b($p['max_memory']) ?></div>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($req['hourly']):
    $peak = max(array_column($req['hourly'], 'requests')) ?: 1; ?>
<div style="color:#95a5a6; font-size: 13px;">Requests per hour, last 24 hours (red: hours with errors). Hover a bar for its numbers.</div>
<div class="perf-bars">
    <?php foreach ($req['hourly'] as $h): ?>
    <div class="<?= $h['errors'] ? 'err' : '' ?>" style="height: <?= max(1, (int)round($h['requests'] * 100 / $peak)) ?>%;"
         title="<?= htmlspecialchars($h['bucket']) ?>: <?= number_format($h['requests']) ?> requests, average <?= $ms($h['avg_ms']) ?>, slowest <?= $ms($h['max_ms']) ?>, <?= number_format($h['errors']) ?> errors"></div>
    <?php endforeach; ?>
</div>
<div class="perf-hours"><?php foreach ($req['hourly'] as $h): ?><span><?= htmlspecialchars($h['hour']) ?></span><?php endforeach; ?></div>
<?php endif; ?>

<?php foreach (['slowest' => 'Slowest routes (last 24 hours, by average)', 'busiest' => 'Busiest routes (last 24 hours)'] as $k => $label): ?>
<h3><?= $label ?></h3>
<?php if ($req[$k]): ?>
<table class="perf perf-<?= $k ?>" style="margin-bottom: 25px;">
    <thead><tr><th>Route</th><th class="num">Requests</th><th class="num">Average</th><th class="num">Slowest</th><th class="num">Slow</th><th class="num">Errors</th><th class="num">Peak memory</th></tr></thead>
    <tbody>
    <?php foreach ($req[$k] as $r): ?>
        <tr><td><code><?= htmlspecialchars($r['method'] . ' ' . $r['route']) ?></code></td><td class="num"><?= number_format($r['requests']) ?></td>
            <td class="num"><?= $ms($r['avg_ms']) ?></td><td class="num"><?= $ms($r['max_ms']) ?></td>
            <td class="num <?= $r['slow'] ? 'warn' : '' ?>"><?= number_format($r['slow']) ?></td><td class="num <?= $r['errors'] ? 'bad' : '' ?>"><?= number_format($r['errors']) ?></td>
            <td class="num"><?= $b($r['max_memory']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p style="color:#95a5a6; margin-bottom: 25px;">No requests recorded yet.</p>
<?php endif; ?>
<?php endforeach; ?>
<?php endif; ?>

<h3>Scheduled tasks (last 24 hours)</h3>
<?php if (isset($sch['error'])): ?>
    <p class="bad"><?= htmlspecialchars($sch['error']) ?></p>
<?php else: ?>
<p style="margin-bottom: 10px;">
    <?php if ($sch['cron_age'] === null): ?>The cron runner (<code>bin/scheduler.php</code> or <code>/webcron.php</code>) has never run: page loads run the tasks.
    <?php else: ?>The cron runner last ran <?= $sch['cron_age'] < 120 ? $sch['cron_age'] . ' seconds' : number_format($sch['cron_age'] / 60, 1) . ' minutes' ?> ago<?= $sch['cron_age'] > 600 ? ' <strong class="warn">(it may have stopped)</strong>' : '' ?>.<?php endif; ?>
</p>
<table class="perf perf-tasks" style="margin-bottom: 15px;">
    <thead><tr><th>Task</th><th class="num">Every</th><th>Last run</th><th class="num">Runs</th><th class="num">Failed</th><th class="num">Average</th><th class="num">Slowest</th><th>Last result</th></tr></thead>
    <tbody>
    <?php foreach ($sch['tasks'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td class="num"><?= $t['interval'] >= 60 && $t['interval'] % 60 === 0 ? ($t['interval'] / 60) . ' h' : $t['interval'] . ' min' ?></td>
            <td><?= $when($t['last_run']) ?></td><td class="num"><?= number_format($t['runs']) ?></td>
            <td class="num <?= $t['failures'] ? 'bad' : '' ?>"><?= number_format($t['failures']) ?></td>
            <td class="num"><?= $ms($t['avg_ms']) ?></td><td class="num"><?= $ms($t['max_ms']) ?></td>
            <td class="task-result <?= $t['last_ok'] ? '' : 'bad' ?>"><?= $t['last_result'] === null ? '-' : htmlspecialchars(mb_substr($t['last_result'], 0, 200)) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php if ($sch['failed']): ?>
<details style="margin-bottom: 25px;"><summary>Latest failures</summary>
    <ul style="margin-left: 20px;"><?php foreach ($sch['failed'] as $f): ?><li><?= $when($f['run_time']) ?> <strong><?= htmlspecialchars($f['task_name']) ?></strong>: <?= htmlspecialchars(mb_substr((string)$f['result'], 0, 300)) ?></li><?php endforeach; ?></ul>
</details>
<?php else: ?><div style="margin-bottom: 25px;"></div><?php endif; ?>
<?php endif; ?>

<h3>Database</h3>
<?php if (isset($db['error'])): ?>
    <p class="bad"><?= htmlspecialchars($db['error']) ?></p>
<?php else: ?>
<div class="perf-grid">
    <div class="perf-card"><div class="label">Size</div><div class="value"><?= $b($db['size']) ?></div><div class="sub"><?= htmlspecialchars($db['version']) ?></div></div>
    <div class="perf-card"><div class="label">Connections</div><div class="value"><?= (int)$db['connections'] ?></div>
        <div class="sub"><?= (int)$db['active'] ?> busy now · <?= (int)$db['max_connections'] ?> allowed (whole server)</div></div>
    <div class="perf-card"><div class="label">Cache hits</div>
        <div class="value <?= $db['cache_hit'] !== null && $db['cache_hit'] < 95 ? 'warn' : '' ?>"><?= $db['cache_hit'] === null ? '-' : $db['cache_hit'] . '%' ?></div>
        <div class="sub">reads served from memory (aim for 99%)</div></div>
    <div class="perf-card"><div class="label">Transactions</div><div class="value"><?= number_format($db['commits']) ?></div>
        <div class="sub"><?= number_format($db['rollbacks']) ?> rolled back · <span class="<?= $db['deadlocks'] ? 'bad' : '' ?>"><?= number_format($db['deadlocks']) ?> deadlocks</span><?= $db['since'] ? ' · since ' . $when($db['since']) : '' ?></div></div>
</div>
<table class="perf perf-tables" style="margin-bottom: 25px;">
    <thead><tr><th>Largest tables</th><th class="num">Rows (estimate)</th><th class="num">Dead rows</th><th class="num">Size</th><th class="num">Full scans</th><th class="num">Index scans</th><th>Last vacuum</th></tr></thead>
    <tbody>
    <?php foreach ($db['tables'] as $t): ?>
        <tr><td><?= htmlspecialchars($t['name']) ?></td><td class="num"><?= number_format($t['rows']) ?></td>
            <td class="num <?= $t['dead'] > max(1000, $t['rows'] / 5) ? 'warn' : '' ?>"><?= number_format($t['dead']) ?></td><td class="num"><?= $b($t['size']) ?></td>
            <td class="num"><?= number_format($t['seq_scan']) ?></td><td class="num"><?= number_format($t['idx_scan']) ?></td><td><?= $when($t['vacuumed']) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h3>PHP and the machine</h3>
<div class="perf-grid">
    <div class="perf-card"><div class="label">PHP</div><div class="value"><?= htmlspecialchars($srv['php']) ?></div><div class="sub"><?= htmlspecialchars($srv['sapi'] . ' · ' . $srv['os']) ?></div></div>
    <div class="perf-card"><div class="label">Memory</div><div class="value"><?= $b($srv['memory_peak']) ?></div>
        <div class="sub">this page's peak · limit <?= $srv['memory_limit'] === '-1' ? 'none' : htmlspecialchars($srv['memory_limit']) ?> · time limit <?= $srv['max_execution_time'] ? (int)$srv['max_execution_time'] . ' s' : 'none' ?></div></div>
    <div class="perf-card"><div class="label">Load</div>
        <div class="value <?= $srv['load'] && $srv['cpus'] && $srv['load'][0] > $srv['cpus'] ? 'warn' : '' ?>"><?= $srv['load'] ? htmlspecialchars(implode(' / ', $srv['load'])) : '-' ?></div>
        <div class="sub"><?= $srv['load'] ? '1, 5 and 15 minutes' : 'not available on this system' ?><?= $srv['cpus'] ? ' · ' . (int)$srv['cpus'] . ' CPUs' : '' ?></div></div>
    <div class="perf-card"><div class="label">Disk</div>
        <?php $low = $srv['disk_free'] !== null && $srv['disk_total'] && $srv['disk_free'] < $srv['disk_total'] * 0.1; ?>
        <div class="value <?= $low ? 'bad' : '' ?>"><?= $b($srv['disk_free']) ?></div><div class="sub">free of <?= $b($srv['disk_total']) ?> where the game is installed</div></div>
    <div class="perf-card"><div class="label">OPcache</div>
        <?php $oc = $srv['opcache']; ?>
        <div class="value <?= !$oc || !$oc['enabled'] ? 'warn' : '' ?>"><?= !$oc || !$oc['enabled'] ? 'off' : ($oc['hit_rate'] !== null ? $oc['hit_rate'] . '%' : 'on') ?></div>
        <div class="sub"><?= $oc && $oc['enabled'] ? number_format($oc['scripts']) . ' scripts · ' . $b($oc['memory_used']) . ' used, ' . $b($oc['memory_free']) . ' free' : 'turning it on makes every page faster' ?></div></div>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
