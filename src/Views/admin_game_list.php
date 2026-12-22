<?php
/**
 * @var array $values @var ?string $error @var bool $listed @var array{url: ?string, source: string, reason: ?string} $address
 * @var ?string $listingUrl @var ?string $listingJson @var ?string $listingBlocked @var ?array $result @var ?string $resultText
 * @var ?string $resultLink @var string $listUrl @var string $defaultList @var string $configAddress @var array{description: int} $limits
 */
$title = $title ?? 'Game list - Admin';
$showHeader = false;
$heading = 'Game list';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$joinUrl = $listingUrl !== null ? $listUrl . '/join?url=' . rawurlencode($listingUrl) : null;
$leaveUrl = $listingUrl !== null ? $listUrl . '/leave?url=' . rawurlencode($listingUrl) : null;
?>
<style>
    .gl-box { border: 1px solid rgba(231, 76, 60, 0.35); border-radius: 8px; padding: 15px; margin-bottom: 20px; }
    .gl-box h3 { margin: 0 0 8px; }
    .gl-hint { color: #95a5a6; font-size: 13px; margin: 2px 0 8px; }
    .gl-form label.gl-check { display: block; color: inherit; font-size: inherit; margin: 12px 0 2px; }
</style>
<p style="color:#95a5a6; margin-bottom: 15px;">
    The game list is a public directory of running games (<a href="<?= $h($defaultList) ?>" rel="noopener"><?= $h(preg_replace('#^https?://#', '', $defaultList)) ?></a>)
    where players can find a game to join. It is off until you turn it on. While it is on, this game publishes a small file about itself
    at <code>/.well-known/game-listing.json</code>, and tells the list where to read it. Turning it off makes the file answer 404 and tells
    the list to remove the game.
</p>
<div class="alert alert-info" style="margin-bottom: 15px;">
    <strong>What becomes public.</strong> The description you write, the game's name and address, the game mode and round dates, and (unless you
    switch them off below) the number of players and of active players (each can be switched off). It never names players or admins.
</div>

<?php if ($error !== null): ?>
<div class="alert alert-error" role="alert"><?= $h($error) ?></div>
<?php endif; ?>

<section class="gl-box" aria-labelledby="gl-addr">
    <h3 id="gl-addr">The game's address</h3>
    <?php if ($address['url'] !== null): ?>
        <p>The list is told <strong><?= $h($address['url']) ?></strong><?= $address['source'] === 'page' ? ' (set below)' : ' (<code>app_url</code> in config/local.php)' ?>,
            and the listing file gives the same as <code>url</code>.</p>
    <?php elseif ($address['source'] === 'none'): ?>
        <div class="alert alert-info"><?= $h((string)$address['reason']) ?>
            Until it is set, nothing is sent to the list<?= $listingUrl !== null ? ', and the listing file gives the address this request came in on (' . $h($listingUrl) . ')' : ', and the listing file answers 404 unless this request came in over https on a plain host name' ?>.</div>
    <?php else: ?>
        <div class="alert alert-error"><?= $h((string)$address['reason']) ?> Until it is fixed nothing is sent to the list, and the listing file answers 404.</div>
    <?php endif; ?>
</section>

<form method="POST" action="/admin/game-list" class="npc-form gl-box gl-form">
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <h3>Settings</h3>

    <input type="hidden" name="enabled" value="0">
    <label class="gl-check"><input type="checkbox" name="enabled" value="1"<?= !empty($values['enabled']) ? ' checked' : '' ?>> List this game</label>
    <p class="gl-hint">Off by default. While off, the listing file answers 404.</p>

    <label for="gl-description">Description (1 to <?= (int)$limits['description'] ?> characters, plain text; line breaks are kept; needed while the game is listed)</label>
    <textarea id="gl-description" name="description" rows="4" maxlength="<?= (int)$limits['description'] ?>"><?= $h((string)($values['description'] ?? '')) ?></textarea>

    <input type="hidden" name="show_players" value="0">
    <label class="gl-check"><input type="checkbox" name="show_players" value="1"<?= !empty($values['show_players']) ? ' checked' : '' ?>> Show the number of players</label>
    <input type="hidden" name="show_active" value="0">
    <label class="gl-check"><input type="checkbox" name="show_active" value="1"<?= !empty($values['show_active']) ? ' checked' : '' ?>> Show the number of active players (last 7 days)</label>
    <p class="gl-hint">Both on by default. Each is its own choice: a count you switch off is hidden from the list, the other can still show.</p>

    <label for="gl-list-url">The list's address (empty = <?= $h($defaultList) ?>)</label>
    <input id="gl-list-url" type="text" name="list_url" maxlength="255" value="<?= $h((string)($values['list_url'] ?? '')) ?>" placeholder="<?= $h($defaultList) ?>" autocomplete="off">
    <p class="gl-hint">An https:// address (a port is fine) with no path, query or sign-in details. Plain http:// is only for a test list on this
        computer (localhost, *.localhost, *.test or 127.x.x.x). To leave a list you were on, turn the listing off first and change the address afterwards.</p>

    <label for="gl-app-url">The game's public address (empty = <code>app_url</code> from config/local.php<?= $configAddress !== '' ? ': ' . $h($configAddress) : ', which is not set' ?>)</label>
    <input id="gl-app-url" type="text" name="app_url" maxlength="255" value="<?= $h((string)($values['app_url'] ?? '')) ?>" placeholder="https://bnt.example.com" autocomplete="off">
    <p class="gl-hint">The address players use: https:// with a lower-case host, no port and no trailing slash (a game in a sub-folder may add a path of letters, digits and . _ ~ - only). Only the game list uses this setting here.</p>

    <div style="margin-top: 12px;"><button class="btn" type="submit">Save</button></div>
    <p class="gl-hint">Saving while the listing is on tells the list to read the game again. If the list cannot be reached the settings are still saved.</p>
</form>

<section class="gl-box" aria-labelledby="gl-status">
    <h3 id="gl-status">Registration with the list</h3>
    <?php if ($resultText === null): ?>
        <p class="gl-hint">Nothing has been sent to the list yet.</p>
    <?php else: ?>
        <p role="status"><?= $h($resultText) ?>
            <?php if ($resultLink !== null): ?> <a href="<?= $h($resultLink) ?>" rel="noopener">See the game on the list</a><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($listed): ?>
    <form method="POST" action="/admin/game-list/register">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <button class="btn" type="submit">Register again</button>
    </form>
    <?php else: ?>
        <p class="gl-hint">The game is not listed. Turn on "List this game" and write a description to list it.</p>
    <?php endif; ?>
</section>

<?php if ($listingJson !== null): ?>
<section class="gl-box" aria-labelledby="gl-listing">
    <h3 id="gl-listing">The listing as it is published</h3>
    <p class="gl-hint">This is what <code>/.well-known/game-listing.json</code> answers right now. It is built fresh on every request.</p>
    <pre class="json"><?= $h($listingJson) ?></pre>
</section>
<?php elseif ($listingBlocked !== null): ?>
<div class="alert alert-error">The game is set to be listed, but the listing file answers 404 because <?= $h($listingBlocked) ?>.</div>
<?php endif; ?>

<section class="gl-box" aria-labelledby="gl-hand">
    <h3 id="gl-hand">By hand</h3>
    <?php if ($joinUrl !== null): ?>
        <p><a href="<?= $h($joinUrl) ?>" rel="noopener">Join the game list</a> (the list reads the listing and shows you the entry before it adds it)
            &middot; <a href="<?= $h($leaveUrl) ?>" rel="noopener">Leave the game list</a> (the list removes the game once the listing answers 404)</p>
    <?php else: ?>
        <p class="gl-hint">Set the game's public address to get these links.</p>
    <?php endif; ?>
</section>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
