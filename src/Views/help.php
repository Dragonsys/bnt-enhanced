<?php
/**
 * /help and /help/<name> (HelpController): the Player Guide or another document from docs/, rendered from Markdown.
 * @var string $guide the rendered HTML
 * @var bool $isGuide whether this is the Player Guide itself
 * @var ?array $ship the signed-in player's ship, or null for a visitor
 */
?>
<style>
    .guide { max-width: 900px; line-height: 1.6; }
    .guide h1 { color: #3498db; margin-bottom: 10px; }
    .guide h2 { color: #3498db; margin: 30px 0 10px; padding-bottom: 5px; border-bottom: 1px solid rgba(52, 152, 219, 0.3); }
    .guide h3 { color: #5dade2; margin: 20px 0 8px; }
    .guide p, .guide li { margin-bottom: 10px; }
    .guide ul, .guide ol { margin: 0 0 15px 25px; }
    .guide table { margin: 10px 0 20px; }
    .guide code { background: rgba(0, 0, 0, 0.35); padding: 1px 5px; border-radius: 4px; }
    .guide pre { background: rgba(0, 0, 0, 0.35); padding: 12px 15px; border-radius: 6px; overflow-x: auto; margin: 0 0 15px; }
    .guide pre code { background: none; padding: 0; }
    .guide hr { border: 0; border-top: 1px solid rgba(52, 152, 219, 0.3); margin: 25px 0; }
    .guide li > ul, .guide li > ol { margin: 8px 0 0 25px; }
    .guide a { color: #5dade2; }
    .guide-nav { margin-bottom: 20px; }
</style>
<div class="guide-nav">
    <?php if ($ship): ?>
        <a href="/main" class="btn">&larr; Back to Main</a>
    <?php else: ?>
        <a href="/" class="btn">&larr; Front page</a>
    <?php endif; ?>
    <?php if (!$isGuide): ?><a href="/help" class="btn">Player Guide</a><?php endif; ?>
    <?php if ($ship && (int)($config['contact']['daily_limit'] ?? 5) > 0): ?><a href="/contact-admin" class="btn">Contact the admin</a><?php endif; ?>
    <a href="/ranking" class="btn">Rankings</a>
</div>
<div class="guide">
    <?php if (trim($guide) === ''): ?>
        <div class="alert alert-error"><?= $isGuide ? 'The Player Guide is missing from this server (docs/PLAYER_GUIDE.md).' : 'There is no such document.' ?></div>
    <?php else: ?>
        <?= $guide ?>
    <?php endif; ?>
</div>
