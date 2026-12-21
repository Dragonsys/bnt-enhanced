<?php
/**
 * @var array<string, array> $effective @var array<string, array> $defaults @var bool $available @var bool $settingsAvailable
 * @var bool $missionsOn @var int $traderMinimum @var int $traderMinimumDefault @var array{name: int, text: int} $limits
 */
$title = $title ?? 'Missions - Admin';
$showHeader = false;
$heading = 'Missions';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$plain = static fn(array $list): string => implode(' / ', array_map(static fn(int $n): string => number_format($n), $list));
?>
<style>
    .mission-admin { border: 1px solid rgba(231, 76, 60, 0.35); border-radius: 8px; padding: 15px; margin-bottom: 20px; }
    .mission-admin h3 { margin: 0 0 4px; }
    .mission-admin table { margin: 10px 0; }
    .mission-admin td input[type=text] { width: 100%; max-width: 180px; }
    .mission-admin .defaults { color: #95a5a6; font-size: 13px; }
</style>
<p style="color:#95a5a6; margin-bottom: 15px;">
    Each mission has three tiers. For every mission you can switch it off, set the goal and the reward of each tier, and change
    the name and the text players see. A mission you have not changed here plays on the built-in defaults, so a game that never
    uses this page is unchanged. Progress players already earned is kept: lowering a goal lets them claim that tier at once, and
    raising it never takes back a tier already claimed. The unit (trades, credits traded, and so on) is fixed.
</p>

<?php if (!$missionsOn): ?>
<div class="alert alert-info">Missions are switched off for the whole game in <a href="/admin/settings#Missions">Admin &rarr; Settings &rarr; Missions</a>. These settings apply once they are switched on again.</div>
<?php endif; ?>
<?php if (!$available): ?>
<div class="alert alert-error">The database update <code>add_missions</code> is not applied yet, so players cannot use missions: <a href="/admin/database">apply it in Admin &rarr; Database</a>.</div>
<?php endif; ?>
<?php if (!$settingsAvailable): ?>
<div class="alert alert-error">The database update <code>add_mission_settings</code> is not applied yet: <a href="/admin/database">apply it in Admin &rarr; Database</a>
    to change missions here. Until then every mission plays on its defaults and the missions below cannot be saved (the Trader minimum can).</div>
<?php endif; ?>

<form method="POST" action="/admin/missions/settings" class="npc-form mission-admin">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <h3>Trader mission: smallest trade that counts</h3>
    <p class="defaults">A port trade adds to the Trader mission only when it moves at least this many credits (buying and selling count alike),
        so tiny trades cannot pad the total. Default <?= number_format($traderMinimumDefault) ?>. Trades already counted stay counted. The same setting is in Admin &rarr; Settings &rarr; Missions.</p>
    <label for="f-trader-min">Credits a trade must move</label>
    <input id="f-trader-min" type="text" inputmode="numeric" name="trader_min_value" value="<?= (int)$traderMinimum ?>" style="max-width: 200px;" autocomplete="off">
    <div style="margin-top: 12px;"><button class="btn" type="submit">Save</button></div>
</form>

<?php foreach ($effective as $key => $m): ?>
<?php $d = $defaults[$key]; $id = htmlspecialchars($key); ?>
<section class="mission-admin" id="mission-<?= $id ?>" aria-labelledby="mission-h-<?= $id ?>">
    <h3 id="mission-h-<?= $id ?>"><?= htmlspecialchars($m['name']) ?>
        <?php if (!$m['enabled']): ?><span style="color:#e74c3c; font-size: 14px;">(off: hidden from players and the API)</span>
        <?php elseif ($m['custom']): ?><span style="color:#f39c12; font-size: 14px;">(changed)</span><?php endif; ?></h3>
    <p class="defaults">Counts <?= htmlspecialchars($m['unit']) ?>.
        Defaults: goals <?= $plain($d['goals']) ?>; rewards <?= $plain($d['rewards']) ?> credits.</p>

    <form method="POST" action="/admin/missions/<?= $id ?>" class="npc-form">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="enabled" value="0">
        <label style="display:inline-block; color: inherit; font-size: inherit;">
            <input type="checkbox" name="enabled" value="1"<?= $m['enabled'] ? ' checked' : '' ?><?= $settingsAvailable ? '' : ' disabled' ?>> Switched on
        </label>

        <label for="f-name-<?= $id ?>">Name (blank = <?= htmlspecialchars($d['name']) ?>)</label>
        <input id="f-name-<?= $id ?>" type="text" name="name" maxlength="<?= (int)$limits['name'] ?>" value="<?= htmlspecialchars($m['name'] === $d['name'] ? '' : $m['name']) ?>" placeholder="<?= htmlspecialchars($d['name']) ?>"<?= $settingsAvailable ? '' : ' disabled' ?>>

        <label for="f-text-<?= $id ?>">Text players see (blank = the default, up to <?= (int)$limits['text'] ?> characters)</label>
        <textarea id="f-text-<?= $id ?>" name="text" rows="2" maxlength="<?= (int)$limits['text'] ?>" placeholder="<?= htmlspecialchars($d['text']) ?>"<?= $settingsAvailable ? '' : ' disabled' ?>><?= htmlspecialchars($m['text'] === $d['text'] ? '' : $m['text']) ?></textarea>

        <table>
            <thead><tr><th scope="col">Tier</th><th scope="col">Goal (<?= htmlspecialchars($m['unit']) ?>)</th><th scope="col">Reward (credits)</th></tr></thead>
            <tbody>
            <?php for ($i = 0; $i < 3; $i++): ?>
                <tr>
                    <th scope="row"><?= $i + 1 ?></th>
                    <td><input type="text" inputmode="numeric" name="goals[]" value="<?= (int)$m['goals'][$i] ?>" aria-label="<?= htmlspecialchars($m['name']) ?> tier <?= $i + 1 ?> goal" autocomplete="off"<?= $settingsAvailable ? '' : ' disabled' ?>></td>
                    <td><input type="text" inputmode="numeric" name="rewards[]" value="<?= (int)$m['rewards'][$i] ?>" aria-label="<?= htmlspecialchars($m['name']) ?> tier <?= $i + 1 ?> reward" autocomplete="off"<?= $settingsAvailable ? '' : ' disabled' ?>></td>
                </tr>
            <?php endfor; ?>
            </tbody>
        </table>
        <p class="defaults">Each goal must be higher than the one before. A reward of 0 still completes the tier.</p>
        <?php if ($settingsAvailable): ?><button class="btn" type="submit">Save <?= htmlspecialchars($m['name']) ?></button><?php endif; ?>
    </form>
    <?php if ($settingsAvailable && $m['custom']): ?>
    <form method="POST" action="/admin/missions/<?= $id ?>/reset" style="margin-top: 8px;">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <button class="btn" type="submit" onclick="return confirm('Put <?= htmlspecialchars(addslashes($d['name']), ENT_QUOTES) ?> back on its defaults?');">Reset to defaults</button>
    </form>
    <?php endif; ?>
</section>
<?php endforeach; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
