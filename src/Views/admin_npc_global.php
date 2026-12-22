<?php
$title = $title ?? 'NPC Controls - Admin';
$showHeader = false;
$heading = 'NPC Controls';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$pct = $settings['global_daily_budget_usd'] > 0 ? min(100, 100 * $spend['global'] / $settings['global_daily_budget_usd']) : 0;
?>
<div class="npc-grid">
    <div class="stat-card">
        <div class="stat-label">LLM control</div>
        <div class="stat-value" style="color: <?= $llmEnabled ? '#2ecc71' : '#e74c3c' ?>;"><?= $llmEnabled ? 'ENABLED' : 'DISABLED' ?></div>
        <form method="POST" action="/admin/npcs/global" style="margin-top:10px;">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <?php if ($llmEnabled): ?>
                <button class="btn" name="action" value="kill_switch" style="background: rgba(231,76,60,.4);" onclick="return confirm('Stop all LLM wakes? NPCs continue on scripted behaviour.');">⛔ Kill switch</button>
            <?php else: ?>
                <button class="btn" name="action" value="enable_llm">Enable LLM control</button>
            <?php endif; ?>
        </form>
    </div>
    <div class="stat-card">
        <div class="stat-label">Worker heartbeat</div>
        <div class="stat-value" style="color: <?= $workerAlive ? '#2ecc71' : '#e74c3c' ?>;">
            <?= $heartbeatAge === null ? 'never' : number_format($heartbeatAge, 1) . ' min ago' ?>
        </div>
        <small><?= $workerAlive ? 'Worker is checking in.' : 'LLM NPCs are on scripted fallback.' ?></small>
    </div>
    <div class="stat-card">
        <div class="stat-label">Spend today (global)</div>
        <div class="stat-value">$<?= number_format($spend['global'], 4) ?></div>
        <small>of $<?= number_format($settings['global_daily_budget_usd'], 2) ?> (<?= number_format($pct, 0) ?>%)</small>
    </div>
    <div class="stat-card">
        <div class="stat-label">OpenRouter error rate (1 h)</div>
        <div class="stat-value" style="color: <?= ($errorRate ?? 0) > 0.2 ? '#e74c3c' : '#2ecc71' ?>;">
            <?= $errorRate === null ? '—' : number_format($errorRate * 100, 0) . '%' ?>
        </div>
        <small><?= $calls ?> calls</small>
    </div>
</div>

<h3>LLM worker</h3>
<p style="color:#95a5a6; margin-bottom:10px;">The worker plays the LLM-controlled NPCs and writes the Courier's stories, calling an
    <a href="https://openrouter.ai/models">OpenRouter</a> model. It runs from webcron, no shell needed: the
    <code>llm_worker</code> task wakes NPCs for up to <?= (int)($config['npc']['webcron_seconds'] ?? 40) ?> seconds each minute.</p>
<?php
$checks = [
    ['OpenRouter API key', $worker['keySet'], $worker['keySet'] ? 'Set (' . $worker['keyHint'] . ')' : 'Not set: add it below'],
    ['Webcron', $worker['cronKeySet'] && $worker['cronAge'] !== null && $worker['cronAge'] < 300,
        !$worker['cronKeySet'] ? 'No cron key: set scheduler.cron_key (16+ characters) in config/local.php, then call the address below every minute'
        : ($worker['cronAge'] === null ? 'Never called: call the address below every minute' : 'Last called ' . number_format($worker['cronAge'] / 60, 1) . ' minutes ago')],
    ['Courier token', $worker['courierToken'], $worker['courierToken'] ? 'Valid' . ($worker['soonestExpiry'] ? ', renewed by the worker before ' . date('M j', strtotime($worker['soonestExpiry'])) : '')
        : 'None yet: the worker issues it on its first run, or use Issue tokens'],
];
?>
<table style="margin-bottom: 12px;">
    <tbody>
    <?php foreach ($checks as [$label, $ok, $text]): ?>
        <tr><th scope="row"><?= htmlspecialchars($label) ?></th>
            <td style="color: <?= $ok ? '#2ecc71' : '#e67e22' ?>;"><?= $ok ? '✓' : '!' ?> <?= htmlspecialchars($text) ?></td></tr>
    <?php endforeach; ?>
    <tr><th scope="row">Webcron address</th><td><code><?= htmlspecialchars($worker['webcronUrl']) ?>YOUR-CRON-KEY</code>
        <small style="color:#95a5a6;">(any cron service or your host's cron can call it; see docs/SCHEDULER.md)</small></td></tr>
    <tr><th scope="row">Game API the worker calls</th><td><code><?= htmlspecialchars($worker['effectiveApiUrl']) ?></code></td></tr>
    <tr><th scope="row">Token file</th><td><code><?= htmlspecialchars($worker['tokensFile']) ?></code> (<?= (int)$worker['tokensInFile'] ?> token<?= $worker['tokensInFile'] === 1 ? '' : 's' ?>)</td></tr>
    </tbody>
</table>
<form method="POST" action="/admin/npcs/global" class="npc-form" style="margin-bottom: 10px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="action" value="save_worker">
    <label for="f-openrouter-api-key">OpenRouter API key <?= $worker['keySet'] ? '(leave empty to keep the current one)' : '' ?></label>
    <input id="f-openrouter-api-key" type="password" name="openrouter_api_key" value="" autocomplete="off" placeholder="<?= $worker['keySet'] ? htmlspecialchars($worker['keyHint']) : 'sk-or-...' ?>">
    <?php if ($worker['keySet']): ?>
        <label style="display:block; margin-top:6px;"><input type="checkbox" name="clear_key" value="1"> Remove the saved key</label>
    <?php endif; ?>
    <label for="f-api-base-url">Game API address (empty: the address webcron is called on)</label>
    <input id="f-api-base-url" type="text" name="api_base_url" value="<?= htmlspecialchars($worker['apiBaseUrl']) ?>" placeholder="https://your-game.example.com/api/v1">
    <p style="margin-top:12px;"><button class="btn" type="submit">Save worker settings</button></p>
</form>
<form method="POST" action="/admin/npcs/global" style="margin-bottom: 30px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <button class="btn" name="action" value="issue_tokens" onclick="return confirm('Issue new tokens for the Courier and every LLM-controlled NPC? The old ones stop working.');">Issue tokens now</button>
    <small style="color:#95a5a6; margin-left:8px;">Only needed to replace them early: the worker issues and renews tokens by itself.</small>
</form>

<h3>Settings</h3>
<form method="POST" action="/admin/npcs/global" class="npc-form" style="margin-bottom: 30px;">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="action" value="save">
    <label for="f-default-model">Default OpenRouter model id (routine NPCs)</label>
    <input id="f-default-model" type="text" name="default_model" value="<?= htmlspecialchars($settings['default_model']) ?>" placeholder="provider/model-name">
    <label for="f-daily-budget-usd">Daily budget per NPC (USD)</label>
    <input id="f-daily-budget-usd" type="number" step="0.01" min="0" name="daily_budget_usd" value="<?= htmlspecialchars((string)$settings['daily_budget_usd']) ?>">
    <label for="f-global-daily-budget-usd">Global daily budget (USD)</label>
    <input id="f-global-daily-budget-usd" type="number" step="0.01" min="0" name="global_daily_budget_usd" value="<?= htmlspecialchars((string)$settings['global_daily_budget_usd']) ?>">
    <label for="f-wake-interval-min">Regular wake interval (minutes)</label>
    <input id="f-wake-interval-min" type="number" min="1" name="wake_interval_min" value="<?= (int)$settings['wake_interval_min'] ?>">
    <p style="margin-top:12px;"><button class="btn" type="submit">Save</button></p>
</form>
<p style="color:#95a5a6;">Also set a spending limit on the OpenRouter key itself as a backstop.</p>

<h3 style="margin-top:25px;">NPC framework</h3>
<form method="POST" action="/admin/npcs/global">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <button class="btn" name="action" value="toggle_npcs">
        <?= $npcEnabled ? 'Disable' : 'Enable' ?> all NPC activity (scripted + LLM)
    </button>
    <span style="margin-left:10px; color:#95a5a6;">Right now it is <?= $npcEnabled ? 'enabled' : 'disabled' ?>.</span>
</form>
<p style="color:#95a5a6;">Each round sets this, and LLM control, from the <a href="/admin/universe">Living Galaxy</a> modifier when the
    universe is created or reset. The buttons here are for emergencies during the round.</p>

<h3 style="margin-top:25px;">Alerts</h3>
<?php if (!$alerts): ?>
    <p style="color:#95a5a6;">No open alerts.</p>
<?php else: ?>
<table>
    <thead><tr><th>When</th><th>Kind</th><th>Ship</th><th>Detail</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($alerts as $a): ?>
        <tr>
            <td><?= htmlspecialchars(date('M j H:i', strtotime((string)$a['created_at']))) ?></td>
            <td><?= htmlspecialchars($a['kind']) ?></td>
            <td><?= $a['ship_id'] ? '<a style="color:#3498db" href="/admin/npcs/' . (int)$a['ship_id'] . '">' . (int)$a['ship_id'] . '</a>' : '—' ?></td>
            <td><code><?= htmlspecialchars(mb_substr((string)$a['detail'], 0, 200)) ?></code></td>
            <td>
                <form method="POST" action="/admin/npcs/global">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="alert_id" value="<?= (int)$a['id'] ?>">
                    <button class="btn" name="action" value="ack">Acknowledge</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
