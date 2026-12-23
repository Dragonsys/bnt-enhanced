<?php
/** @var list<array<string, mixed>> $slots @var ?string $engine @var string $dir @var ?string $dirError @var string $uploadLimit */

$title = $title ?? 'Images - Admin';
$showHeader = false;
$heading = 'Images';
ob_start();
include __DIR__ . '/admin_npc_nav.php';
$csrf = htmlspecialchars($session->getCsrfToken());
$uploadsOn = $engine !== null && $dirError === null;
$groups = [];
foreach ($slots as $slot) {
    $groups[$slot['group']][] = $slot;
}
$size = fn(?array $s): string => $s ? $s[0] . ' x ' . $s[1] . ' px' : 'unknown';
?>
<style>
    .art-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 16px; margin-bottom: 28px; }
    .art-card { border: 1px solid rgba(149, 165, 166, 0.35); border-radius: 8px; padding: 12px; background: rgba(0, 0, 0, 0.25); }
    .art-card h4 { margin: 0 0 4px; }
    .art-preview { display: flex; align-items: center; justify-content: center; height: 170px; margin: 8px 0; border-radius: 6px;
        background: repeating-conic-gradient(#2a3342 0% 25%, #1b2230 0% 50%) 50% / 20px 20px; overflow: hidden; }
    .art-preview img { max-width: 100%; max-height: 100%; object-fit: contain; }
    .art-tag { display: inline-block; font-size: 12px; padding: 1px 8px; border-radius: 10px; border: 1px solid #95a5a6; color: #95a5a6; }
    .art-tag.art-custom { border-color: #e67e22; color: #e67e22; }
    .art-meta { font-size: 13px; color: #95a5a6; margin: 4px 0; }
    .art-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 8px; }
    .art-actions form { margin: 0; }
    .art-actions input[type=file] { max-width: 100%; }
</style>
<p class="art-meta" style="font-size: 14px; margin-bottom: 15px;">
    Replace any picture the game shows with your own. Each slot keeps its shipped original, which is never changed:
    <strong>Restore original</strong> deletes your upload and the original shows again. A picture is checked by what is in the file (PNG, JPEG or
    WebP, up to <?= htmlspecialchars($uploadLimit) ?>), made into a WebP picture on the server, and scaled down when it is larger than the slot needs.
    It shows at once on every page. Uploads are kept in <code><?= htmlspecialchars($dir) ?></code> (<code>art.dir</code> in <code>config/local.php</code>),
    which updates leave alone; include it when you copy the game to another server.
</p>
<?php if ($engine === null): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;">
        This server cannot write WebP pictures: PHP's GD extension has no WebP support and Imagick is not installed. Uploads are switched off.
        Ask your host to enable WebP in PHP's GD extension (the <code>php-gd</code> package) or install Imagick; the shipped pictures keep showing.
    </div>
<?php elseif ($dirError !== null): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;"><?= htmlspecialchars($dirError) ?>. Uploads are switched off until it is fixed.</div>
<?php endif; ?>

<?php foreach ($groups as $group => $rows): ?>
<h3><?= htmlspecialchars($group) ?></h3>
<div class="art-grid">
    <?php foreach ($rows as $s): $key = htmlspecialchars($s['slot']); ?>
    <section class="art-card" id="slot-<?= $key ?>" aria-label="<?= htmlspecialchars($s['label']) ?>">
        <h4><?= htmlspecialchars($s['label']) ?> <span class="art-tag<?= $s['custom'] ? ' art-custom' : '' ?>"><?= $s['custom'] ? 'Custom upload' : 'Original' ?></span></h4>
        <div class="art-meta"><code><?= $key ?></code> &middot; <?= htmlspecialchars($s['used']) ?></div>
        <div class="art-preview">
            <img src="<?= htmlspecialchars($s['url']) ?>" alt="<?= htmlspecialchars($s['label']) ?>, <?= $s['custom'] ? 'your upload' : 'the original' ?>" loading="lazy">
        </div>
        <div class="art-meta">
            <?= $s['custom'] ? 'Your picture: ' . $size($s['custom_size']) . ', ' . htmlspecialchars(\BNT\Services\PerformanceMetrics::bytes($s['custom_bytes'])) . ', uploaded ' . htmlspecialchars(date('M j, Y g:i A', $s['custom_time'])) : 'Shipped: ' . $size($s['shipped_size']) ?>
            <?php if ($s['custom'] && $s['shipped_size']): ?><br>Original: <?= $size($s['shipped_size']) ?><?php endif; ?>
            <?php if ($s['broken']): ?><br><strong>A damaged file is in the pictures folder and is ignored; upload again or restore.</strong><?php endif; ?>
        </div>
        <div class="art-meta">
            <?php $r = $s['rules']; [$tw, $th] = $s['target']; ?>
            <?= htmlspecialchars($r['summary']) ?>.
            Aim for about <?= $tw ?> x <?= $th ?> px<?= $s['shape'] === 'square' ? ' or smaller' : '' ?>; at least <?= $r['min_side'] ?> px <?= $s['shape'] !== 'square' ? 'wide' : 'on the short side' ?>,
            scaled down past <?= $r['max_side'] ?> px<?= $s['shape'] !== 'square' ? ' wide' : '' ?>.
        </div>
        <form method="POST" action="/admin/images/<?= $key ?>/upload" enctype="multipart/form-data" class="art-actions">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="file" name="picture" accept="image/png,image/jpeg,image/webp" aria-label="Picture file for <?= htmlspecialchars($s['label']) ?>" <?= $uploadsOn ? '' : 'disabled' ?>>
            <button class="btn" type="submit" <?= $uploadsOn ? '' : 'disabled' ?>>Upload</button>
        </form>
        <?php if ($s['custom']): ?>
        <form method="POST" action="/admin/images/<?= $key ?>/restore" class="art-actions">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <button class="btn" type="submit" onclick="return confirm('Restore the original <?= htmlspecialchars($s['label'], ENT_QUOTES) ?> picture? Your upload will be deleted.');">Restore original</button>
        </form>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
</div>
<?php endforeach; ?>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
