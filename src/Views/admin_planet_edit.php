<?php
$title = 'Edit Planet - Admin - BlackNova Traders';
$showHeader = false;
ob_start();
?>

<?php $heading = 'Edit Planet: ' . $planet['planet_name']; include __DIR__ . '/admin_npc_nav.php'; ?>
<?php
// After a refused save the form shows what was typed, not the saved values (the same as the player editor).
$old = $old ?? [];
$typed = static fn(string $name, string $saved): string => htmlspecialchars((string)($old[$name] ?? $saved));
$percent = static fn($v): string => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
$numberField = static function (string $name, string $label, string $value, string $hint = '', string $step = '1') use ($old): string {
    $id = 'pl-' . str_replace('_', '-', $name);
    return '<div class="ship-field"><label for="' . $id . '">' . htmlspecialchars($label) . '</label>'
        . '<input id="' . $id . '" type="number" name="' . $name . '" value="' . htmlspecialchars((string)($old[$name] ?? $value)) . '" min="0" step="' . $step . '">'
        . ($hint !== '' ? '<small>' . htmlspecialchars($hint) . '</small>' : '') . '</div>';
};
$currentOwner = !empty($planet['owner']) ? (string)(int)$planet['owner'] : '';
$chosenOwner = (string)($old['owner'] ?? $currentOwner);
$isTrue = static fn($v): bool => !empty($v) && $v !== 'f';
?>

<div id="planet" class="pe-section">
    <h3>Planet <?= (int)$planet['planet_id'] ?></h3>
    <p class="pe-note">Change this planet. Nothing is saved unless every value is valid. Giving the planet to a different
        owner works like a capture: the planet stops being shared with the old owner's team, is no longer derelict, and is
        no longer defeated (unless you also change the Defeated box in the same save). The six production shares must add up to exactly 100.</p>
    <form action="/admin/planets/<?= (int)$planet['planet_id'] ?>/update" method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">

        <fieldset>
            <legend>Planet</legend>
            <div class="ship-grid">
                <div class="ship-field">
                    <label for="pl-planet-name">Name</label>
                    <input id="pl-planet-name" type="text" name="planet_name" value="<?= $typed('planet_name', (string)$planet['planet_name']) ?>">
                </div>
                <div class="ship-field">
                    <label for="pl-owner">Owner</label>
                    <select id="pl-owner" name="owner">
                        <option value="" <?= $chosenOwner === '' ? 'selected' : '' ?>>Nobody</option>
                        <?php foreach (['Faction holders' => true, 'Players and NPCs' => false] as $groupLabel => $holders): ?>
                            <?php $group = array_filter($owners, static fn(array $o): bool => !empty($o['holder']) === $holders); ?>
                            <?php if ($group): ?>
                            <optgroup label="<?= htmlspecialchars($groupLabel) ?>">
                                <?php foreach ($group as $o): ?>
                                    <option value="<?= (int)$o['ship_id'] ?>" <?= $chosenOwner === (string)$o['ship_id'] ? 'selected' : '' ?>><?= htmlspecialchars(\BNT\Services\PlanetEditor::ownerLabel($o)) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                    <small>Pick a faction holder to give the planet to that faction. Players and NPCs that are not destroyed are listed too, NPCs with their faction.</small>
                </div>
                <?= $numberField('sector', 'Sector', (string)(int)$planet['sector_id'], 'Not sector 1') ?>
            </div>
        </fieldset>

        <fieldset>
            <legend>People and defences</legend>
            <div class="ship-grid">
                <?= $numberField('colonists', 'Colonists', (string)(int)$planet['colonists']) ?>
                <?php foreach (\BNT\Services\PlanetEditor::DEFENCES as $col => $label): ?>
                    <?= $numberField($col, $label, (string)(int)$planet[$col]) ?>
                <?php endforeach; ?>
                <?php foreach (\BNT\Services\PlanetEditor::FLAGS as $col => $label): ?>
                    <div class="ship-field">
                        <input type="hidden" name="<?= $col ?>_present" value="1">
                        <label><input type="checkbox" name="<?= $col ?>" value="1" <?= (isset($old[$col . '_present']) ? !empty($old[$col]) : $isTrue($planet[$col] ?? false)) ? 'checked' : '' ?>> <?= htmlspecialchars($label) ?></label>
                    </div>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <?php $restless = $restless ?? ['shown' => false]; ?>
        <?php if (array_key_exists('unrest_enabled', $planet) || !empty($restless['shown'])): ?>
        <fieldset id="pl-unrest">
            <legend>Unrest</legend>
            <?php if (array_key_exists('unrest_enabled', $planet)): ?>
            <div class="ship-field">
                <input type="hidden" name="unrest_enabled_present" value="1">
                <label><input type="checkbox" name="unrest_enabled" value="1" <?= (isset($old['unrest_enabled_present']) ? !empty($old['unrest_enabled']) : $isTrue($planet['unrest_enabled'])) ? 'checked' : '' ?>> Unrest: can declare independence when neglected</label>
                <small>Untick it and this planet never grows restless: no warnings and no break-away, however long its owner stays away. The game-wide switch and the number of days are in Admin &rarr; Settings &rarr; Planets.</small>
            </div>
            <?php endif; ?>
            <?php if (!empty($restless['shown'])): ?>
            <div class="ship-field">
                <?php if ($restless['blocker'] === null): ?>
                <input type="hidden" name="restless_now_present" value="1">
                <label><input type="checkbox" name="restless_now" value="1" <?= (isset($old['restless_now_present']) ? !empty($old['restless_now']) : $restless['checked']) ? 'checked' : '' ?>> Restless now: skip to the <?= (int)$restless['days'] ?>-day mark</label>
                <small>Tick it and save: the planet jumps to <?= (int)$restless['days'] ?> days untended, its owner gets the "restless" warning at once, and from the next hourly run the planet rolls its daily chance of breaking away. Untick it and save to calm the planet (a fresh clock, as if its owner had just tended it). It shows ticked while the planet is at or past that mark.</small>
                <?php else: ?>
                <label><input type="checkbox" name="restless_now" value="1" disabled> Restless now: skip to the <?= (int)$restless['days'] ?>-day mark</label>
                <small>Not available for this planet: <?= htmlspecialchars((string)$restless['blocker']) ?>.</small>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </fieldset>
        <?php endif; ?>

        <fieldset>
            <legend>Stores</legend>
            <div class="ship-grid">
                <?php foreach (\BNT\Services\PlanetEditor::STORES as $col => $label): ?>
                    <?= $numberField($col, $label, (string)(int)$planet[$col]) ?>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset>
            <legend>Production (percent of the colonists' work; the six must add up to 100)</legend>
            <div class="ship-grid" id="pl-production">
                <?php foreach (\BNT\Services\PlanetEditor::PRODUCTION as $col => $label): ?>
                    <?= $numberField($col, $label, $percent($planet[$col] ?? 0), '0 to 100, up to two decimals', '0.01') ?>
                <?php endforeach; ?>
            </div>
            <p class="pe-note">Total: <strong id="pl-prod-total">&nbsp;</strong></p>
            <script>
            (function () {
                var box = document.getElementById('pl-production'), out = document.getElementById('pl-prod-total');
                function sum() {
                    var cents = 0;
                    box.querySelectorAll('input').forEach(function (i) { cents += Math.round((parseFloat(i.value) || 0) * 100); });
                    out.textContent = (cents / 100) + (cents === 10000 ? ' (ok)' : ' (must be 100)');
                }
                box.addEventListener('input', sum);
                sum();
            })();
            </script>
        </fieldset>

        <button type="submit" class="btn pe-save">Save Planet</button>
    </form>
</div>

<div class="pe-box pe-gap">
    <h3>Not editable here</h3>
    <table>
        <?php foreach ($readOnly as $label => $text): ?>
        <tr>
            <th scope="row"><?= htmlspecialchars($label) ?></th>
            <td><?= htmlspecialchars($text) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
</div>

<div class="pe-gap">
    <a href="/admin/planets" class="btn">Back to Planets</a>
    <a href="/admin/universe/sector/<?= (int)$planet['sector_id'] ?>" class="btn">Sector <?= (int)$planet['sector_id'] ?></a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
