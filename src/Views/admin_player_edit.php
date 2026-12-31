<?php
$title = 'Edit Player - Admin - BlackNova Traders';
$showHeader = false;
ob_start();
?>

<?php $heading = 'Edit Player: ' . $player['character_name']; include __DIR__ . '/admin_npc_nav.php'; ?>
<?php if (!empty($movedTo)): ?>
<div class="pe-box pe-gap">
    <p class="pe-note"><strong>Retired ship.</strong> This captain's account moved to
        <a href="/admin/players/<?= (int)$movedTo['ship_id'] ?>/edit"><?= htmlspecialchars($movedTo['character_name']) ?></a>
        when they started over after losing this ship. The old ship stays in the rankings as it was, but nobody can sign in to it.
        Bans, and anything else about the account, belong on the new ship.</p>
</div>
<?php endif; ?>
<?php
// After a refused save the form shows what was typed, not the saved values (issue #215).
$oldPlayer = $oldPlayer ?? [];
$oldShip = $oldShip ?? [];
$typed = static fn(array $old, string $name, string $saved): string => htmlspecialchars((string)($old[$name] ?? $saved));
?>

<div class="pe-section">
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/update" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <div class="pe-columns">
            <div>
                <h3>Player Information</h3>

                <div class="pe-field">
                    <label for="f-character-name">Character Name:</label>
                    <input id="f-character-name" type="text"
                           name="character_name"
                           value="<?= $typed($oldPlayer, 'character_name', (string)$player['character_name']) ?>"
                           required>
                </div>

                <div class="pe-field">
                    <label for="f-email">Email:</label>
                    <input id="f-email" type="email"
                           name="email"
                           value="<?= $typed($oldPlayer, 'email', (string)$player['email']) ?>"
                           required>
                </div>

                <div class="pe-field">
                    <label for="f-score">Score:</label>
                    <input id="f-score" type="number"
                           name="score"
                           value="<?= $typed($oldPlayer, 'score', (string)(int)$player['score']) ?>">
                </div>

                <div class="pe-field">
                    <label for="f-team">Team ID:</label>
                    <input id="f-team" type="number"
                           name="team"
                           value="<?= (int)$player['team'] ?>"
                           disabled>
                    <small>
                        Use team management to change teams
                    </small>
                </div>

                <div class="pe-field">
                    <?php $mustChange = isset($oldPlayer['must_change_password']) ? $oldPlayer['must_change_password'] === '1' : !empty($player['must_change_password']); ?>
                    <?php if (!empty($forcedAvailable) && empty($player['is_npc'])): ?>
                    <input type="hidden" name="must_change_password" value="0">
                    <label for="f-must-change-password">
                        <input id="f-must-change-password" type="checkbox" name="must_change_password" value="1"<?= $mustChange ? ' checked' : '' ?>>
                        Must change password at next login
                    </label>
                    <small>
                        Saving this switched on revokes the player's API tokens at once. After signing in, the player can open only the
                        change-password page (and sign out) until the password is changed.
                    </small>
                    <?php elseif (empty($player['is_npc'])): ?>
                    <small>
                        The "must change password" switch needs the database update <code>add_forced_password_reset</code>
                        (Admin -&gt; Database).
                    </small>
                    <?php endif; ?>
                </div>
            </div>

            <div>
                <h3>Resources</h3>

                <div class="pe-field">
                    <label for="f-credits">Credits:</label>
                    <input id="f-credits" type="number"
                           name="credits"
                           value="<?= $typed($oldPlayer, 'credits', (string)(int)$player['credits']) ?>"
                           min="0">
                </div>

                <div class="pe-field">
                    <label for="f-turns">Turns:</label>
                    <input id="f-turns" type="number"
                           name="turns"
                           value="<?= $typed($oldPlayer, 'turns', (string)(int)$player['turns']) ?>"
                           min="0"
                           max="<?= $config['game']['max_turns'] ?>">
                </div>

                <p class="pe-hint">Fighters, energy and the rest of the ship are under <a href="#ship">Ship</a> below.</p>
            </div>

            <div>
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
                                <span class="pe-bad">Yes</span>
                            <?php else: ?>
                                <span class="pe-good">No</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                </table>
            </div>
        </div>

        <div class="pe-actions">
            <button type="submit" class="btn pe-save">
                Update Player
            </button>
            <a href="/admin/players" class="btn pe-cancel">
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
$numberField = function (string $name, string $label, $value, int $min, ?int $max, string $hint = '') use ($oldShip): string {
    $id = 'ship-' . str_replace('_', '-', $name);
    $value = $oldShip[$name] ?? $value;
    return '<div class="ship-field"><label for="' . $id . '">' . htmlspecialchars($label) . '</label>'
        . '<input id="' . $id . '" type="number" name="' . $name . '" value="' . htmlspecialchars((string)$value) . '" min="' . $min . '"'
        . ($max !== null ? ' max="' . $max . '"' : '') . ' step="1" required>'
        . ($hint !== '' ? '<small>' . htmlspecialchars($hint) . '</small>' : '') . '</div>';
};
?>
<div id="ship" class="pe-section pe-gap">
    <h3>Ship</h3>
    <p class="pe-note">Change this player's ship. Nothing is saved unless every value is valid and the cargo, energy,
        fighters, torpedoes and armour fit the ship at its new levels; the limits shown are for the levels it has now.
        Moving the ship to another sector takes it off any planet it is on.</p>
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/ship" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <fieldset>
            <legend>Ship</legend>
            <div class="ship-grid">
                <div class="ship-field">
                    <label for="ship-name">Ship name</label>
                    <input id="ship-name" type="text" name="ship_name" value="<?= $typed($oldShip, 'ship_name', (string)($player['ship_name'] ?? '')) ?>">
                </div>
                <div class="ship-field">
                    <label for="ship-type">Ship type</label>
                    <select id="ship-type" name="ship_type">
                        <?php foreach (\BNT\Models\ShipType::getAllTypes() as $key => $info): ?>
                            <option value="<?= htmlspecialchars($key) ?>" <?= ($oldShip['ship_type'] ?? $player['ship_type'] ?? 'balanced') === $key ? 'selected' : '' ?>><?= htmlspecialchars($info['name'] ?? ucfirst($key)) ?></option>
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
            $shipCaps = $classCaps[$oldShip['ship_type'] ?? $player['ship_type'] ?? 'balanced'] ?? $classCaps['balanced'];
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
            <p class="pe-note pe-holds">Holds: <?= number_format($cargoUsed) ?> of <?= number_format($limits['holds']) ?> used<?php if ((int)($player['ship_contraband'] ?? 0) > 0): ?>, including <?= number_format((int)$player['ship_contraband']) ?> contraband<?php endif; ?>.</p>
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
                            <label><input type="checkbox" name="<?= $col ?>" value="1" <?= (isset($oldShip[$col . '_present']) ? !empty($oldShip[$col]) : (!empty($player[$col]) && $player[$col] !== 'f')) ? 'checked' : '' ?>> <?= htmlspecialchars($d['name']) ?></label>
                        </div>
                    <?php else: ?>
                        <?= $numberField($col, $d['name'], (int)($player[$col] ?? 0), 0, $d['max'], 'Up to ' . number_format($d['max'])) ?>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <button type="submit" class="btn pe-save">Save Ship</button>
    </form>
</div>

<div id="damage" class="pe-box pe-gap">
    <h3>Component damage</h3>
    <?php if (!$damageAvailable): ?>
        <p class="pe-note">The database update <code>add_component_damage</code> is not applied yet, so nothing can be damaged. <a href="/admin/database">Apply it in Admin &rarr; Database</a>.</p>
    <?php elseif (!$damageRows): ?>
        <p class="pe-note">No component is damaged. A damaged component works at its level minus the damage until the captain repairs it at a starbase or, slowly, on their own planet.</p>
    <?php else: ?>
        <p class="pe-note">A damaged component works at its level minus the damage. Clearing the damage repairs it at once and for free.</p>
        <table>
            <tr><th>Component</th><th>Level</th><th>Damage</th><th>Works at</th><th></th></tr>
            <?php foreach ($damageRows as $component => $d): ?>
            <tr>
                <td><?= htmlspecialchars(\BNT\Models\Upgrade::getComponentInfo($component)['name']) ?></td>
                <td><?= (int)$d['level'] ?></td>
                <td><?= (int)$d['damage'] ?></td>
                <td><?= (int)$d['effective'] ?></td>
                <td>
                    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/damage" method="post">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
                        <input type="hidden" name="component" value="<?= htmlspecialchars($component) ?>">
                        <button type="submit" class="btn">Clear</button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
        </table>
        <form action="/admin/players/<?= (int)$player['ship_id'] ?>/damage" method="post" class="pe-reset-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <button type="submit" class="btn">Clear all damage</button>
        </form>
    <?php endif; ?>
</div>

<div class="pe-box pe-gap">
    <h3>Password reset</h3>
    <p class="pe-note">Create a one-time reset link for this player and send it to them yourself (for example when the server cannot send email).
        Creating a new link cancels any earlier one.</p>
    <?php $link = $session->get('reset_link'); if ($link && (int)$link['ship_id'] === (int)$player['ship_id']): $session->remove('reset_link'); ?>
        <p class="pe-link-label"><strong>Link</strong> (shown once, valid <?= (int)$link['minutes'] ?> minutes):</p>
        <input aria-label="Password reset link" type="text" readonly value="<?= htmlspecialchars($link['url']) ?>" onclick="this.select()" class="pe-link">
    <?php endif; ?>
    <form action="/admin/players/<?= (int)$player['ship_id'] ?>/reset-link" method="post" class="pe-reset-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
        <button type="submit" class="btn">Create reset link</button>
    </form>
</div>

<div class="pe-box pe-box-danger pe-gap">
    <h3>Ban</h3>
    <p class="pe-note">Suspend this player's account, or their sign-up address, for a set time or permanently.<?= !empty($movedTo) ? ' The ban goes on ' . htmlspecialchars($movedTo['character_name']) . ', this captain\'s live ship.' : '' ?></p>
    <a href="/admin/bans?ship=<?= (int)($movedTo['ship_id'] ?? $player['ship_id']) ?>" class="btn pe-ban">Ban this player...</a>
</div>

<div class="pe-gap">
    <a href="/admin/players" class="btn">Back to Players</a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
