<?php
/** Ironman: the page an eliminated player sees instead of the game. @var array $state @var string $name @var \BNT\Core\Session $session */
ob_start();
$csrf = htmlspecialchars($session->getCsrfToken());
$when = fn(?string $t) => $t === null ? '' : htmlspecialchars(substr($t, 0, 16));
?>
<div style="max-width: 680px; margin: 30px auto; text-align: center;">
    <h2>Fallen Commander</h2>
    <p style="margin: 15px 0; font-size: 1.1em;">
        <?= htmlspecialchars($name) ?>, your ship was destroyed at <?= $when($state['eliminated_at']) ?>.
        This universe is played <strong>Sudden Death / Ironman</strong>: there are no escape pods.
    </p>
    <p style="color:#95a5a6; margin-bottom: 20px;">Your planets are derelict now: anyone who fights through their defences can claim them, you included.</p>

    <?php if ($state['penalty'] === 'permadeath_spectator'): ?>
        <div class="alert alert-info">You are out for the rest of this round. You can still follow the news and the rankings.</div>
    <?php elseif ($state['ready']): ?>
        <form action="/fallen/restart" method="post">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <p style="margin-bottom: 12px;">Your cooldown is over. Start again from scratch: a new ship with the starting credits and
                equipment in sector 1. Your skills and IGB account start from zero; your name, team and alignment stay.</p>
            <button type="submit" class="btn">Start over</button>
        </form>
    <?php else: ?>
        <div class="alert alert-info">You can start over with a new ship at <?= $when($state['respawn_at']) ?>.</div>
    <?php endif; ?>

    <p style="margin-top: 25px;">
        <a href="/news" class="btn">News</a>
        <a href="/ranking" class="btn">Rankings</a>
        <a href="/logout" class="btn">Log out</a>
    </p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
