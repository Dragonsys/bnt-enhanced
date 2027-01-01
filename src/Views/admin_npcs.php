<?php
$title = $title ?? 'NPCs - Admin';
$showHeader = false;
$heading = 'NPCs';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
?>
<p style="margin-bottom:15px;">
    LLM control: <strong style="color: <?= $llmEnabled ? '#2ecc71' : '#e74c3c' ?>;"><?= $llmEnabled ? 'ENABLED' : 'DISABLED' ?></strong>
    &middot; <a href="/admin/npcs/global">Kill switch, budgets &amp; worker status →</a>
</p>

<h3>Faction advantages</h3>
<p style="color:#95a5a6; margin-bottom:10px;">NPCs follow player rules. Advantages are configured explicitly and listed here.</p>
<table style="margin-bottom: 25px;">
    <thead><tr><th>Faction</th><th>Role</th><th>Default alignment</th><th>Turn multiplier</th><th>Home repair</th><th>Trading skill</th><th>Credit cap</th><th>Count / 1,000 sectors</th></tr></thead>
    <tbody>
    <?php foreach ($factions as $key => $f): ?>
        <tr>
            <td><?= htmlspecialchars($f['label']) ?></td>
            <td><?= htmlspecialchars($f['archetype']) ?></td>
            <td><?= number_format((int)$f['alignment']) ?></td>
            <td><?= number_format((float)($f['turn_multiplier'] ?? 1.0), 2) ?>×</td>
            <td><?= !empty($config['npc']['repair_at_home']) ? 'Yes (home zone)' : 'No' ?></td>
            <td><?= (int)($f['loadout']['skill_trading'] ?? 0) ?></td>
            <td><?= (float)($config['npc']['credit_cap_multiplier'] ?? 0) > 0 ? number_format((int)round(($f['loadout']['credits'] ?? 0) * $config['npc']['credit_cap_multiplier'])) : 'none' ?></td>
            <td><?= (float)$f['count_per_1000'] ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<h3>Spawn NPCs</h3>
<p style="color:#95a5a6; margin-bottom:10px;">The scheduler (<code>npc_population</code>) keeps each faction topped up by itself. Add more here,
    for example an LLM-controlled captain (it gets its API token straight away; it plays once
    <a href="/admin/npcs/global">LLM control and the worker</a> are on, and on scripted behaviour until then).</p>
<form method="POST" action="/admin/npcs/spawn" class="npc-form" style="margin-bottom: 25px; display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end;">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
    <div><label for="f-faction">Faction</label>
        <select id="f-faction" name="faction">
            <?php foreach ($factions as $key => $f): if ($key === 'press') continue; ?>
                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($f['label']) ?></option>
            <?php endforeach; ?>
        </select></div>
    <div><label for="f-count">How many</label><input id="f-count" type="number" name="count" value="1" min="1" max="10" style="width:70px;"></div>
    <div><label for="f-controller">Controller</label>
        <select id="f-controller" name="controller"><option value="scripted">Scripted</option><option value="llm">LLM</option></select></div>
    <div><label for="f-model">Model (LLM, optional)</label><input id="f-model" type="text" name="model" placeholder="default model" style="width:200px;"></div>
    <div><label for="f-name">Name (one NPC, optional)</label><input id="f-name" type="text" name="name" maxlength="30" placeholder="random" style="width:150px;"></div>
    <div><button class="btn" type="submit">Spawn</button></div>
</form>

<h3>NPCs (<?= count($npcs) ?>)</h3>
<?php if (!$npcs): ?>
    <div class="alert alert-info">No NPCs yet. The scheduler (<code>npc_population</code>) spawns them, or use the form above.</div>
<?php else: ?>
<div style="overflow-x:auto;">
<table class="sortable">
    <thead>
        <tr><th>Name</th><th>Faction</th><th>Controller</th><th>State</th><th>Sector</th><th>Alignment</th><th>Turns</th><th>Spend today</th><th>Last wake</th></tr>
    </thead>
    <tbody>
    <?php foreach ($npcs as $n): ?>
        <tr>
            <td><a href="/admin/npcs/<?= (int)$n['ship_id'] ?>" style="color:#3498db;"><?= htmlspecialchars($n['character_name']) ?></a></td>
            <td><?= htmlspecialchars($factions[$n['faction']]['label'] ?? $n['faction']) ?></td>
            <td>
                <?= htmlspecialchars($n['controller']) ?>
                <?php if ($n['controller'] === 'llm'): ?>
                    <small style="color: <?= $n['effective'] === 'llm' ? '#2ecc71' : '#e67e22' ?>;">
                        (<?= $n['effective'] === 'llm' ? 'active' : 'fallback: ' . htmlspecialchars((string)$n['fallback_reason']) ?>)
                    </small>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($n['ship_destroyed']): ?>
                    <span style="color:#e74c3c;">dead<?= $n['respawn_at'] ? ', respawn ' . htmlspecialchars(date('H:i', strtotime((string)$n['respawn_at']))) : '' ?></span>
                <?php else: ?>
                    <?= htmlspecialchars((string)$n['script_state']) ?: 'idle' ?>
                <?php endif; ?>
            </td>
            <td><?= (int)$n['sector'] ?></td>
            <td style="color: <?= $rules->color((int)$n['alignment']) ?>;" data-sort-value="<?= (int)$n['alignment'] ?>"><?= htmlspecialchars($rules->label((int)$n['alignment'])) ?> (<?= number_format((int)$n['alignment']) ?>)</td>
            <td><?= number_format((int)$n['turns']) ?></td>
            <td>$<?= number_format((float)$n['spend_today'], 4) ?></td>
            <td data-sort-value="<?= $n['last_wake_at'] ? (int)strtotime((string)$n['last_wake_at']) : '' ?>"><?= $n['last_wake_at'] ? htmlspecialchars(date('M j H:i', strtotime((string)$n['last_wake_at']))) : '—' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<?php endif; ?>
<?= \BNT\Core\Html::sortableScript() ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
