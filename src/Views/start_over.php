<?php
/**
 * /start-over (StartOverController): the page a captain sees when the ship was destroyed and cannot be rebuilt (no escape
 * pod, no free rebuild due). They choose a new name and ship and play on as a brand-new captain on the same login (issue #328).
 * @var string $name @var string $note @var \BNT\Core\Session $session
 */
ob_start();
$csrf = htmlspecialchars($session->getCsrfToken());
?>
<div style="max-width: 680px; margin: 30px auto;">
    <h2 style="text-align: center;">Your ship was destroyed</h2>
    <p style="margin: 15px 0; font-size: 1.1em; text-align: center;">
        <?= htmlspecialchars($name) ?>, your ship is gone, and there was no escape pod or free rebuild to bring it back.
        Your account is still yours: choose a new name and a new ship and start again.
    </p>
    <?php if ($note !== ''): ?>
        <div class="alert alert-info"><?= htmlspecialchars($note) ?></div>
    <?php endif; ?>

    <form action="/start-over" method="post" style="background: rgba(15, 76, 117, 0.3); padding: 25px; border-radius: 10px; border: 1px solid rgba(52, 152, 219, 0.3);">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <p style="margin-bottom: 15px;">You start over as a brand-new captain, with a new name and a new ship: the starting credits and turns,
            every part at level 0, no cargo, devices or skills, in sector 1. Nothing carries over except your login, so your team,
            messages, contacts, missions, explored map and Intergalactic Bank account start empty too. <?= htmlspecialchars($name) ?> stays in the
            rankings with the score they had, your planets break away for anyone who beats their fighters, and the fighters and mines
            you left in sectors and your trade routes are removed.</p>
        <div style="margin-bottom: 15px;">
            <label for="f-character-name">New character name:</label>
            <input id="f-character-name" type="text" name="character_name" required minlength="3" maxlength="50">
        </div>
        <?php include __DIR__ . '/ship_type_picker.php'; ?>
        <input type="submit" value="Start over">
    </form>

    <p style="margin-top: 25px; text-align: center;">
        <a href="/news" class="btn">News</a>
        <a href="/ranking" class="btn">Rankings</a>
        <a href="/logout" class="btn">Log out</a>
    </p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
