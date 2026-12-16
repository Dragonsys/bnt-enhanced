<?php
/*
 * The admin page heading and menu, the same on every admin page (issue #171). Set $heading before including it.
 * The links come from PageStyle::ADMIN_MENU. In the Deep Space style the layout shows them as a sidebar ($adminMenu),
 * so the row of links here is left out.
 */
$adminMenu = true;
$adminHere = \BNT\Services\PageStyle::current(\BNT\Services\PageStyle::ADMIN_MENU, \BNT\Services\PageStyle::path($_SERVER['REQUEST_URI'] ?? '/'));
?>
<style>
    .admin-nav { background: rgba(231, 76, 60, 0.2); padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid rgba(231, 76, 60, 0.5); line-height: 2.2; }
    .admin-nav a { color: #e74c3c; margin-right: 15px; text-decoration: none; padding: 8px 15px; border-radius: 5px; transition: background 0.3s; white-space: nowrap; }
    .admin-nav a:hover { background: rgba(231, 76, 60, 0.3); }
    .admin-nav a[aria-current="page"] { font-weight: 700; background: rgba(231, 76, 60, 0.25); }
    .admin-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px; }
    .npc-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; margin-bottom: 20px; }
    .npc-form label { display: block; margin: 10px 0 4px; color: #95a5a6; font-size: 13px; }
    .npc-form input[type=text], .npc-form input[type=number], .npc-form textarea, .npc-form select { width: 100%; max-width: 640px; }
    pre.json { background: rgba(0,0,0,.35); padding: 10px; border-radius: 6px; overflow-x: auto; max-height: 260px; font-size: 12px; white-space: pre-wrap; }
</style>
<div class="admin-header">
    <h2 style="color: #e74c3c;">🛡️ <?= htmlspecialchars($heading ?? 'Admin') ?></h2>
    <?php if (!\BNT\Services\PageStyle::$deepSpace): ?>
    <a href="/admin/logout" class="btn" style="background: rgba(231, 76, 60, 0.3); border-color: #e74c3c;">Logout</a>
    <?php endif; ?>
</div>
<?php if (!\BNT\Services\PageStyle::$deepSpace): ?>
<nav class="admin-nav" aria-label="Admin menu">
    <?php foreach (\BNT\Services\PageStyle::ADMIN_MENU as $adminLinks): ?>
    <?php foreach ($adminLinks as $adminHref => $adminLabel): ?>
    <?php if ($adminHref === '/admin/logout') { continue; } ?>
    <a href="<?= $adminHref ?>"<?= $adminHref === $adminHere ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($adminLabel) ?></a>
    <?php endforeach; ?>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
