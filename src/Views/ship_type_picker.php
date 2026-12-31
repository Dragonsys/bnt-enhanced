<?php
/** The ship type radio buttons: the front page's registration form, and the start-over page for a captain whose ship was destroyed. */
?>
<div role="radiogroup" aria-labelledby="ship-type-label" style="margin-bottom: 20px;">
    <div id="ship-type-label" style="margin-bottom: 10px; color: #3498db; font-weight: bold;">Choose Your Ship Type:</div>
    <?php
    $shipTypes = [
        'scout' => ['name' => 'Scout', 'icon' => '🚀', 'desc' => 'Fast & efficient - 50% cheaper turns, 70% cargo'],
        'merchant' => ['name' => 'Merchant', 'icon' => '🚢', 'desc' => 'Huge cargo - 200% cargo capacity, weak in combat'],
        'warship' => ['name' => 'Warship', 'icon' => '⚔️', 'desc' => 'Combat focused - 150% damage, expensive turns'],
        'balanced' => ['name' => 'Balanced', 'icon' => '🛸', 'desc' => 'Well-rounded - Average in all aspects'],
        'phantom' => ['name' => 'Phantom', 'icon' => '👻', 'desc' => 'Stealth - cloak counts 5 levels higher, 80% cargo, weak in combat'],
        'seeker' => ['name' => 'Seeker', 'icon' => '🔭', 'desc' => 'Detection - sensors count 5 levels higher, sees cloaked ships'],
    ];
    foreach ($shipTypes as $type => $info): ?>
        <label style="display: block; padding: 12px; margin-bottom: 8px; background: rgba(52, 152, 219, 0.1); border: 2px solid rgba(52, 152, 219, 0.3); border-radius: 5px; cursor: pointer; transition: all 0.3s;">
            <input type="radio" name="ship_type" value="<?= $type ?>" <?= $type === 'balanced' ? 'checked' : '' ?> style="margin-right: 10px;">
            <span style="font-size: 18px;"><?= $info['icon'] ?></span>
            <strong><?= $info['name'] ?></strong>
            <div style="font-size: 12px; color: #bbb; margin-left: 30px;"><?= $info['desc'] ?></div>
        </label>
    <?php endforeach; ?>
</div>
