<?php
$title = 'Manage Planets - Admin - BlackNova Traders';
$showHeader = false;
ob_start();
$pageUrl = static fn(int $n): string => $sort->url('/admin/planets', ['search' => $search, 'page' => $n > 1 ? $n : null]);
?>

<?php $heading = 'Planet Management'; include __DIR__ . '/admin_npc_nav.php'; ?>

<form action="/admin/planets" method="get" class="pl-search">
    <input aria-label="Search by planet name, owner or sector number" type="text" name="search"
           value="<?= htmlspecialchars($search) ?>" placeholder="Search by planet name, owner or sector number...">
    <button type="submit" class="btn">Search</button>
    <?php if ($search !== ''): ?>
    <a href="/admin/planets" class="btn">Clear</a>
    <?php endif; ?>
</form>

<p class="pe-hint">
    <?= number_format($total) ?> planet(s)<?php if ($search !== ''): ?> matching "<?= htmlspecialchars($search) ?>"<?php endif; ?>
    <?php if ($pages > 1): ?>&middot; page <?= $page ?> of <?= $pages ?><?php endif; ?>
    &middot; Planets are created and deleted on the <a href="/admin/universe">Universe</a> page.
</p>

<?php if ($planets): ?>
<table>
    <thead>
        <tr>
            <?php $keep = $search !== '' ? ['search' => $search] : []; ?>
            <?= $sort->header('ID', 'id', '/admin/planets', $keep) ?>
            <?= $sort->header('Name', 'name', '/admin/planets', $keep) ?>
            <?= $sort->header('Sector', 'sector', '/admin/planets', $keep) ?>
            <?= $sort->header('Owner', 'owner', '/admin/planets', $keep) ?>
            <?= $sort->header('Colonists', 'colonists', '/admin/planets', $keep) ?>
            <?= $sort->header('Base', 'base', '/admin/planets', $keep) ?>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($planets as $planet): ?>
        <tr>
            <td><?= (int)$planet['planet_id'] ?></td>
            <td><?= htmlspecialchars((string)$planet['planet_name']) ?></td>
            <td><a href="/admin/universe/sector/<?= (int)$planet['sector_id'] ?>"><?= (int)$planet['sector_id'] ?></a></td>
            <td>
                <?php if (!empty($planet['owner'])): ?>
                    <?= htmlspecialchars((string)($planet['owner_name'] ?? 'Unknown')) ?><?php if (!empty($planet['owner_is_npc']) && $planet['owner_is_npc'] !== 'f'): ?> <span class="pe-hint">(NPC)</span><?php endif; ?>
                <?php else: ?>
                    <span class="pe-hint">nobody</span>
                <?php endif; ?>
            </td>
            <td><?= number_format((int)$planet['colonists']) ?></td>
            <td><?php if (!empty($planet['base']) && $planet['base'] !== 'f'): ?><span class="pe-good">Yes</span><?php else: ?><span class="pe-hint">No</span><?php endif; ?></td>
            <td><a href="/admin/planets/<?= (int)$planet['planet_id'] ?>/edit" class="btn btn-compact">Edit</a></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<?php else: ?>
<p class="pl-empty">No planets found.</p>
<?php endif; ?>

<?php if ($pages > 1): ?>
<nav class="pl-pages" aria-label="Planet pages">
    <?php if ($page > 1): ?><a href="<?= htmlspecialchars($pageUrl($page - 1)) ?>" class="btn">Previous</a><?php endif; ?>
    <?php if ($page < $pages): ?><a href="<?= htmlspecialchars($pageUrl($page + 1)) ?>" class="btn">Next</a><?php endif; ?>
</nav>
<?php endif; ?>

<div class="pe-gap">
    <a href="/admin" class="btn">Back to Dashboard</a>
</div>

<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
?>
