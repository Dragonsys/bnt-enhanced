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

                <p style="color: #7f8c8d;">Fighters, energy and the rest of the ship are under <a href="#ship">Ship</a> below.</p>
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

<?php
$limits = $shipHints['limits'];
$cargoUsed = 0;
foreach (\BNT\Services\ShipEditor::CARGO as $col => $label) {
    $cargoUsed += (int)$player[$col];
}
$cargoUsed += (int)($player['ship_contraband'] ?? 0);
$numberField = function (string $name, string $label, $value, int $min, ?int $max, string $hint = ''): string {
    $id = 'ship-' . str_replace('_', '-', $name);
    return '<div class="ship-field"><label for="' . $id . '">' . htmlspecialchars($label) . '</label>'
        . '<input id="' . $id . '" type="number" name="' . $name . '" value="' . htmlspecialchars((string)$value) . '" min="' . $min . '"'
        . ($max !== null ? ' max="' . $max . '"' : '') . ' step="1" required>'
        . ($hint !== '' ? '<small>' . htmlspecialchars($hint) . '</small>' : '') . '</div>';
};
?>
<style>
    .ship-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(170px, 1fr)); gap: 12px 16px; margin-bottom: 10px; }
    .ship-field label { display: block; margin-bottom: 4px; }
    .ship-field input[type=number], .ship-field input[type=text], .ship-field select { width: 100%; box-sizing: border-box; }
    .ship-field small { display: block; color: #7f8c8d; margin-top: 3px; }
    #ship fieldset { border: 1px solid rgba(52, 152, 219, 0.25); border-radius: 6px; padding: 12px 15px; margin: 0 0 15px; }
    #ship legend { padding: 0 6px; font-weight: bold; }
</style>
<div id="ship" style="margin-top: 30px; background: rgba(15, 76, 117, 0.2); padding: 30px; border-radius: 8px; max-width: 800px;">
    <h3 style="margin-top: 0;">Ship</h3>
    <p style="color: #95a5a6;">Change this player's ship. Nothing is saved unless every value is valid and the cargo, energy,
        fighters, torpedoes and armour fit the ship at its new levels; the limits shown are for the levels it has now.
        Moving the ship to another sector takes it off any planet it is on.</p>
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/ship" method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <fieldset>
            <legend>Ship</legend>
            <div class="ship-grid">
                <div class="ship-field">
                    <label for="ship-name">Ship name</label>
                    <input id="ship-name" type="text" name="ship_name" maxlength="50" value="<?= htmlspecialchars((string)($player['ship_name'] ?? '')) ?>">
                </div>
                <div class="ship-field">
                    <label for="ship-type">Ship type</label>
                    <select id="ship-type" name="ship_type">
                        <?php foreach (\BNT\Models\ShipType::getAllTypes() as $key => $info): ?>
                            <option value="<?= htmlspecialchars($key) ?>" <?= ($player['ship_type'] ?? 'balanced') === $key ? 'selected' : '' ?>><?= htmlspecialchars($info['name'] ?? ucfirst($key)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?= $numberField('sector', 'Sector', (int)$player['sector'], 1, null) ?>
            </div>
        </fieldset>

        <fieldset>
            <?php
            // Each ship type has its own highest level per component (issue #84); the limits follow the type picked above.
            $classCaps = [];
            foreach (\BNT\Models\ShipType::TYPES as $t) {
                $classCaps[$t] = \BNT\Models\ShipType::caps($t, $config);
            }
            $shipCaps = $classCaps[$player['ship_type'] ?? 'balanced'] ?? $classCaps['balanced'];
            ?>
            <legend>Component levels (limits depend on the ship type)</legend>
            <div class="ship-grid" id="ship-levels" data-caps="<?= htmlspecialchars(json_encode($classCaps)) ?>">
                <?php foreach (\BNT\Models\Upgrade::getComponents() as $col => $info): ?>
                    <?= $numberField($col, $info['name'], (int)$player[$col], 0, $shipCaps[$col], 'Max ' . $shipCaps[$col]) ?>
                <?php endforeach; ?>
            </div>
            <script>
            (function () {
                var grid = document.getElementById('ship-levels'), type = document.getElementById('ship-type');
                var caps = JSON.parse(grid.getAttribute('data-caps'));
                type.addEventListener('change', function () {
                    var c = caps[type.value] || caps.balanced;
                    Object.keys(c).forEach(function (col) {
                        var input = document.getElementById('ship-' + col.replace(/_/g, '-'));
                        if (!input) { return; }
                        input.max = c[col];
                        var hint = input.parentNode.querySelector('small');
                        if (hint) { hint.textContent = 'Max ' + c[col]; }
                    });
                });
            })();
            </script>
        </fieldset>

        <fieldset>
            <legend>Cargo</legend>
            <p style="margin: 0 0 10px; color: #95a5a6;">Holds: <?= number_format($cargoUsed) ?> of <?= number_format($limits['holds']) ?> used<?php if ((int)($player['ship_contraband'] ?? 0) > 0): ?>, including <?= number_format((int)$player['ship_contraband']) ?> contraband<?php endif; ?>.</p>
            <div class="ship-grid">
                <?php foreach (\BNT\Services\ShipEditor::CARGO as $col => $label): ?>
                    <?= $numberField($col, $label, (int)$player[$col], 0, null, $col === 'ship_energy' ? 'Up to ' . number_format($limits['energy']) . ' (power)' : '') ?>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset>
            <legend>Weapons and armour</legend>
            <div class="ship-grid">
                <?php foreach (\BNT\Services\ShipEditor::WEAPONS as $col => [$label, $limit]): ?>
                    <?= $numberField($col, $label, (int)$player[$col], 0, null, 'Up to ' . number_format($limits[$limit])) ?>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset>
            <legend>Devices</legend>
            <div class="ship-grid">
                <?php foreach ($shipHints['devices'] as $col => $d): ?>
                    <?php if ($d['kind'] === 'flag'): ?>
                        <div class="ship-field">
                            <input type="hidden" name="<?= $col ?>_present" value="1">
                            <label><input type="checkbox" name="<?= $col ?>" value="1" <?= !empty($player[$col]) && $player[$col] !== 'f' ? 'checked' : '' ?>> <?= htmlspecialchars($d['name']) ?></label>
                        </div>
                    <?php else: ?>
                        <?= $numberField($col, $d['name'], (int)($player[$col] ?? 0), 0, $d['max'], 'Up to ' . number_format($d['max'])) ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <button type="submit" class="btn" style="width: 100%; background: rgba(46, 204, 113, 0.3); border-color: #2ecc71;">Save Ship</button>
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
