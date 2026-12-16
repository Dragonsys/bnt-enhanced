<?php
// The hazard banner before a jump (issue #92): what the captain already knows about the sectors ahead. Needs
// $hazardItems, a list of HazardSummary summaries; nothing is shown when the list is empty (or the captain switched it off).
if (!empty($hazardItems)):
?>
<div class="hazard-summary" id="hazard-summary" role="note" aria-label="Known hazards ahead">
    <strong>Known hazards</strong>
    <small class="hazard-source">from what you have seen yourself, so it may be out of date</small>
    <ul class="hazard-list">
        <?php foreach ($hazardItems as $hazard): ?>
        <li data-sector="<?= (int)$hazard['sector_id'] ?>">
            <strong>Sector <?= (int)$hazard['sector_id'] ?>:</strong> <?= htmlspecialchars(\BNT\Services\HazardSummary::line($hazard)) ?>
        </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
