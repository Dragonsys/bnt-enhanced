<?php
$title = 'Galaxy Map - BlackNova Traders';
$showHeader = true;
ob_start();
?>
<div class="galaxy-heading">
    <div><p class="space-eyebrow">NAVIGATION COMPUTER</p><h2>Galaxy map</h2></div>
    <span class="map-position">You are in sector <?= $currentSector ?></span>
</div>
<?php $positioned = $galaxy['sectors'] && isset($galaxy['sectors'][0]['x']); ?>
<?php $blind = !empty($galaxy['blind']); $state = $selected['state'] ?? 'charted'; ?>
<p class="map-intro"><?= $blind ? 'Blind Navigation: you have charted ' . (int)$galaxy['charted'] . ' of ' . count($galaxy['sectors']) . ' sectors. Sectors you have not explored are dim and show no ports or links; visit them, scan them or launch a survey probe to chart them. ' : 'Explore ' . count($galaxy['sectors']) . ' sectors and their warp links. ' ?><?= $positioned ? 'Sectors are drawn where they are in space, seen from above; lines show the warp routes.' : 'Positions are schematic; lines show actual routes.' ?></p>
<div class="galaxy-layout" id="galaxy-app">
    <div class="galaxy-chart">
        <div class="map-controls" aria-label="Map controls" hidden>
            <button type="button" data-map-action="in" aria-label="Zoom in">+</button>
            <button type="button" data-map-action="out" aria-label="Zoom out">−</button>
            <button type="button" data-map-action="home">My sector</button>
            <button type="button" data-map-action="fit">Fit galaxy</button>
            <label><input type="checkbox" id="map-all-links"> All links</label>
        </div>
        <canvas id="galaxy-canvas" tabindex="0" role="application" aria-roledescription="galaxy map" aria-label="Interactive galaxy map. Drag to pan, use zoom buttons, or select a sector using the search form. Arrow keys pan; plus and minus zoom; Home returns to your sector."></canvas>
        <div class="map-legend"><span class="legend-current">● Your sector</span><span class="legend-base">◆ Starbase</span><span class="legend-port">● Trading port</span><span>● Empty sector</span><?php if ($blind): ?><span class="legend-scanned">● Seen by scan</span><span class="legend-unknown">● Unexplored</span><?php endif; ?></div>
        <noscript><p class="map-noscript">Enable JavaScript for the interactive map. Sector search and linked-sector movement below still work.</p></noscript>
    </div>
    <aside class="map-panel" aria-label="Sector details">
        <form method="get" action="/galaxy" id="map-search">
            <label for="map-sector">Find a sector</label>
            <div class="map-search-row"><input id="map-sector" name="sector" type="number" min="1" value="<?= $selected['id'] ?? $currentSector ?>" required><button class="btn" type="submit">Find</button></div>
        </form>
        <p id="map-feedback" role="status" aria-live="polite"><?= $state === 'unknown' ? 'Sector ' . (int)$selected['id'] . ' is uncharted.' : '' ?></p>
        <div id="map-details" aria-live="polite">
            <p class="space-eyebrow" id="map-sector-label">SECTOR <?= $selected['id'] ?? '—' ?></p>
            <h3 id="map-sector-name"><?= htmlspecialchars($selected['name'] ?? 'No sectors available') ?></h3>
            <p id="map-sector-kind"><?= $selected ? ($state === 'unknown' ? 'Unexplored sector' : ($state === 'scanned' ? 'Seen by long-range scan only' . (isset($selected['link_count']) ? ': ' . (int)$selected['link_count'] . ' links' : '') : ($selected['starbase'] ? 'Protected starbase' : ($selected['port'] === 'none' ? 'Empty space' : ucfirst($selected['port']) . ' port')))) : 'Create a universe to get started.' ?></p>
            <?php
            $kn = $selected ? ($galaxy['known'][$selected['id']] ?? null) : null;
            $knownText = !$selected || $selected['port'] === 'none' || $state !== 'charted' ? ''
                : ($selected['id'] === $currentSector ? 'Live prices at the port: you are here.'
                : ($kn && $kn['priced'] !== null ? 'Your prices from ' . $kn['priced'] . ($kn['stale'] ? ' (old)' : '') . '.'
                : ($kn ? 'Seen ' . $kn['seen'] . '; no prices yet (dock there to see them).' : 'Not visited yet.')));
            ?>
            <p id="map-sector-known"><?= htmlspecialchars($knownText) ?><?= $kn && $kn['priced'] !== null && $selected['id'] !== $currentSector ? ' <a href="/known-ports#port-' . (int)$selected['id'] . '">Known ports</a>' : '' ?></p>
            <p id="map-route-note"><?= $selected && $selected['id'] === $currentSector ? 'You are here.' : 'Warp directly along an outgoing link, or let the navigation computer plot a course.' ?></p>
        </div>
        <form id="map-move" action="/move/<?= $selected['id'] ?? $currentSector ?>" method="post" <?= !$selected || !in_array($selected['id'], $linkedIds, true) ? 'hidden' : '' ?>>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <button class="btn" type="submit">Warp to selected sector</button>
        </form>
        <?php if (!empty($galaxy['realspace'])): ?>
        <p id="map-realspace" hidden></p>
        <form id="map-jump" action="/navigation/realspace" method="post" hidden>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($session->getCsrfToken()) ?>">
            <input type="hidden" name="target" id="map-jump-target" value="">
            <button class="btn" type="submit">Jump through realspace</button>
        </form>
        <?php endif; ?>
        <a id="map-plot" class="btn" href="/navigation?to=<?= (int)($selected['id'] ?? $currentSector) ?>" <?= !$selected || $selected['id'] === $currentSector ? 'hidden' : '' ?>>Plot course to selected sector</a>
        <h4>Outgoing links from your sector</h4>
        <div class="map-neighbors">
        <?php foreach ($links as $link): ?>
            <a href="/galaxy?sector=<?= (int)$link['sector_id'] ?>" data-select-sector="<?= (int)$link['sector_id'] ?>">Sector <?= (int)$link['sector_id'] ?><?= $link['is_starbase'] && ($sectorsById[(int)$link['sector_id']]['state'] ?? 'charted') === 'charted' ? ' · Starbase' : '' ?></a>
        <?php endforeach; ?>
        <?php if (!$links): ?><p>No outgoing warp links.</p><?php endif; ?>
        </div>
        <p class="map-help">Drag to pan. Scroll or use +/− to zoom. Select a dot to inspect a sector. Arrows show outgoing routes from your selection.</p>
    </aside>
</div>
<script type="application/json" id="galaxy-data"><?= json_encode($galaxy + ['current' => $currentSector, 'selected' => $selected['id'] ?? null], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
<script src="/assets/js/galaxy.js" defer></script>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
