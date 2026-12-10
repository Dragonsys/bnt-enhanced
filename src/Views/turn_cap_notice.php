<?php
// The stored-turns warning (issue #91), shown on the main and status pages. Needs $turnCap from TurnCap::status().
$turnNotice = isset($turnCap) ? \BNT\Services\TurnCap::notice($turnCap) : null;
if ($turnNotice !== null):
    $turnsFull = $turnCap['state'] === 'full';
?>
<div class="alert <?= $turnsFull ? 'alert-error' : 'alert-info' ?>" id="turn-cap-notice" role="status"
     style="margin-bottom: 20px;<?= $turnsFull ? '' : ' border-color: #f39c12; background: rgba(243, 156, 18, 0.15);' ?>">
    <?= $turnsFull ? '⚠️' : '⏳' ?> <?= htmlspecialchars($turnNotice) ?>
</div>
<?php endif; ?>
