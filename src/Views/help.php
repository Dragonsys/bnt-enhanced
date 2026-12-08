<?php
/**
 * /help (HelpController): the Player Guide, rendered from docs/PLAYER_GUIDE.md.
 * @var string $guide the rendered HTML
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
    .guide a { color: #5dade2; }
    .guide-nav { margin-bottom: 20px; }
</style>
<div class="guide-nav">
    <?php if ($ship): ?>
        <a href="/main" class="btn">&larr; Back to Main</a>
    <?php else: ?>
        <a href="/" class="btn">&larr; Front page</a>
    <?php endif; ?>
    <a href="/ranking" class="btn">Rankings</a>
</div>
<div class="guide">
    <?php if (trim($guide) === ''): ?>
        <div class="alert alert-error">The Player Guide is missing from this server (docs/PLAYER_GUIDE.md).</div>
    <?php else: ?>
        <?= $guide ?>
    <?php endif; ?>
</div>
