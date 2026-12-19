<?php
/**
 * The one search box (issue #263): players, planets, sectors and the captain's own messages, grouped by kind.
 * $searchQuery is the cleaned query; $results is SearchService::search().
 */
$kinds = ['players' => 'Players', 'planets' => 'Planets', 'sectors' => 'Sectors', 'messages' => 'Messages'];
$min = \BNT\Services\SearchService::MIN_LENGTH;
?>
<h2>Search</h2>

<div style="margin-bottom: 30px;">
    <form action="/player/search" method="get" role="search">
        <div style="display: flex; gap: 10px; align-items: center;">
            <input aria-label="Search"
                type="text"
                name="q"
                maxlength="<?= \BNT\Services\SearchService::MAX_LENGTH ?>"
                value="<?= htmlspecialchars($searchQuery) ?>"
                placeholder="Player, planet, sector or message..."
                style="flex: 1; max-width: 500px;"
            >
            <button type="submit" class="btn" style="margin: 0;">
                🔍 Search
            </button>
        </div>
        <small style="color: #95a5a6; display: block; margin-top: 8px;">
            Finds captains by name, your own planets, your team's shared planets, planets in your sector or ones you have scanned,
            sectors by number or name, and your own messages by subject or the other captain's name. Minimum <?= $min ?> characters
            (one digit finds that sector).
        </small>
    </form>
</div>

<?php if ($searchQuery !== '' && !$results['searched']): ?>
    <div class="alert alert-error">
        Search query must be at least <?= $min ?> characters long.
    </div>
<?php elseif (!$results['searched']): ?>
    <div style="padding: 40px; text-align: center; color: #95a5a6;">
        <p style="font-size: 18px; margin: 0;">
            Enter a player, planet, sector or message to search for
        </p>
    </div>
<?php elseif ($results['total'] === 0): ?>
    <div class="alert alert-info">
        Nothing found matching "<?= htmlspecialchars($searchQuery) ?>".
    </div>
<?php else: ?>
    <p style="color: #95a5a6;">
        Found <?= (int)$results['total'] ?> result<?= $results['total'] !== 1 ? 's' : '' ?> matching
        "<?= htmlspecialchars($searchQuery) ?>"
    </p>
    <?php foreach ($kinds as $kind => $heading): ?>
        <?php if (!$results[$kind]) { continue; } ?>
        <section class="search-group" id="search-<?= $kind ?>" style="margin-bottom: 25px;">
            <h3><?= $heading ?> (<?= count($results[$kind]) ?><?= $results['more'][$kind] ? '+' : '' ?>)</h3>
            <table>
                <thead><tr><th scope="col">Name</th><th scope="col">Details</th></tr></thead>
                <tbody>
                    <?php foreach ($results[$kind] as $row): ?>
                    <tr>
                        <td>
                            <a href="<?= htmlspecialchars($row['url']) ?>" style="color: #3498db; font-weight: bold; text-decoration: none;">
                                <?= htmlspecialchars($row['title']) ?>
                            </a>
                        </td>
                        <td style="color: #95a5a6;"><?= htmlspecialchars($row['detail']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($results['more'][$kind]): ?>
                <small style="color: #95a5a6;">Showing the first <?= \BNT\Services\SearchService::PER_KIND ?>: make the search more specific to narrow it down.</small>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>

<div style="margin-top: 30px;">
    <a href="/ranking" class="btn">← Back to Rankings</a>
    <a href="/main" class="btn">Main Menu</a>
</div>
