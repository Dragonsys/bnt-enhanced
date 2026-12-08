<?php
$title = 'Galactic News - BlackNova Traders';
$showHeader = true;
ob_start();
?>
<h2>Galactic News</h2>
<p>Battles, captures, milestones and events from across the galaxy.</p>
<?php if (!$ship): ?>
<p style="margin-bottom: 15px;"><a href="/" class="btn">Sign in or sign up</a> <a href="/ranking" class="btn">View Rankings</a></p>
<?php endif; ?>
<p style="margin-bottom: 15px; display: flex; gap: 8px; flex-wrap: wrap;">
    <?php
    $filters = ['' => 'All', 'source=journalist' => 'From the Courier', 'source=system' => 'Wire reports', 'type=combat' => 'Combat',
        'type=milestones' => 'Milestones', 'type=events' => 'Events', 'type=federation' => 'Federation'];
    $current = isset($category) && $category ? 'type=' . $category : (isset($source) && $source ? 'source=' . $source : '');
    foreach ($filters as $q => $label): ?>
        <a class="btn" href="/news<?= $q !== '' ? '?' . $q : '' ?>"<?= $q === $current ? ' style="border-color:#f1c40f;" aria-current="page"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
</p>
<?php if (!$items): ?>
<div class="alert alert-info">The galaxy is quiet. No news has been reported yet.</div>
<?php else: ?>
<?php foreach ($items as $item): ?>
<article style="margin: 20px 0; padding: 16px; border: 1px solid #3282b8; border-radius: 8px;">
    <h3><?= htmlspecialchars($item['headline'], ENT_QUOTES, 'UTF-8') ?></h3>
    <p><?= htmlspecialchars($item['newstext'] ?? '', ENT_QUOTES, 'UTF-8') ?></p>
    <small>
        <?php if (($item['source'] ?? 'system') === 'journalist' && !empty($item['byline']) && ($item['news_type'] ?? '') !== 'retraction'): ?>
            By <?= htmlspecialchars(preg_replace('/^\[[^\]]*\]\s*/', '', $item['byline']), ENT_QUOTES, 'UTF-8') ?>, Galactic Courier &middot;
        <?php endif; ?>
        <?= htmlspecialchars($item['date'], ENT_QUOTES, 'UTF-8') ?> (server time)
    </small>
</article>
<?php endforeach; ?>
<?php endif; ?>
<div style="margin-top: 20px;">
    <?php if ($ship): ?><a href="/main" class="btn">← Back to Main</a><?php else: ?><a href="/" class="btn">← Front page</a><?php endif; ?>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
