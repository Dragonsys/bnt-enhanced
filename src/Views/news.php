<?php
/*
 * Galactic News (issue #184): one day's paper. The controller supplies $paper (lead, sections, tally and total: see
 * NewsFront::paper), $columns (the sections spread over the columns: NewsFront::columns), $dateLine, $edition,
 * $roundLine (the game's own date, or null), $dayOffset (0 is today), $older and $newer (how many days back the
 * neighbouring days with news are, or null), $current (the open filter) and $ship (null for a visitor).
 * The look is in space.css and deep-space.css.
 */
$title = 'Galactic News - BlackNova Traders';
$showHeader = true;
$h = static fn(?string $text): string => htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
$when = static fn(array $item): string => preg_replace('/\.\d+$/', '', (string)$item['date']);
// The time of an item in the lists: its Galactic Standard Date, the real time on hover (#226).
$clock = static fn(array $item): string => '<span class="news-time" title="Galactic Standard Date &middot; ' . $h($when($item)) . ' server time">'
    . $h(\BNT\Services\UniverseClock::label($when($item))) . '</span>';
// "By Vex, Galactic Courier · GSD 37.73" (Universe Time, issue #226; the real server time is in the tooltip): the byline only on a Courier story, never on a retraction or a wire report.
$meta = static function (array $item) use ($h, $when): string {
    $by = \BNT\Services\NewsFront::byline($item);
    return ($by !== null ? 'By <span class="news-reporter">' . $h($by) . '</span>, Galactic Courier &middot; ' : '')
        . '<span class="news-date" title="Galactic Standard Date · ' . $h($when($item)) . ' server time">' . $h(\BNT\Services\UniverseClock::label($when($item))) . '</span>';
};
// A Courier story's text, escaped, with the "(NPC)" the Courier puts after a non-player captain drawn as a small tag (#227).
$prose = static fn(string $text): string => implode('', array_map(
    static fn(array $part): string => $part[1] ? '<span class="news-npc" title="A non-player captain">' . $h($part[0]) . '</span>' : $h($part[0]),
    \BNT\Services\NewsFront::withMarkers($text)
));
// A story's paragraphs, escaped.
$paragraphs = static fn(array $parts): string => implode('', array_map(static fn(string $p): string => '<p>' . $prose($p) . '</p>', $parts));
// A name, highlighted.
$who = static fn(string $name): string => '<span class="news-who">' . $h($name) . '</span>';
// A wire report as one sentence with its names highlighted; a type with no known wording keeps its headline and text.
$sentence = static function (array $item) use ($h, $who): string {
    $segments = \BNT\Services\NewsFront::segments($item);
    if ($segments === null) {
        return '<strong class="news-line-headline">' . $h($item['headline']) . '</strong> ' . $h($item['newstext'] ?? '');
    }
    return implode('', array_map(static fn(array $part): string => $part[1] ? $who($part[0]) : $h($part[0]), $segments));
};
// The small icon in front of an item (the stylesheets draw it from the class).
$glyph = static fn(string $kind): string => '<span class="news-glyph news-glyph-' . $h($kind) . '" aria-hidden="true"></span>';

$paper ??= ['lead' => null, 'sections' => [], 'tally' => [], 'total' => 0];
$columns ??= [];
$dayOffset ??= 0;
$older ??= null;
$newer ??= null;
$current ??= '';
$roundLine ??= null;
$lead = $paper['lead'];
ob_start();
?>
<div class="news-paper">
    <div class="news-masthead">
        <p class="news-kicker">Galactic News</p>
        <h2 class="news-name">Galactic Courier</h2>
        <p class="news-dateline"><?= $h($dateLine ?? '') ?></p>
        <p class="news-edition"><?= $h($edition ?? '') ?></p>
    </div>
    <?php if (!$ship): ?>
    <p class="news-guest"><a href="/" class="btn">Sign in or sign up</a> <a href="/ranking" class="btn">View Rankings</a></p>
    <?php endif; ?>
    <div class="news-strip">
        <span class="news-round"><?= $roundLine !== null ? $h($roundLine) : '' ?></span>
        <span class="news-tally">
            <?php foreach ($paper['tally'] as $kind): ?>
            <span class="news-tally-item"><strong class="news-tally-num"><?= (int)$kind['count'] ?></strong> <?= $h($kind['label']) ?></span>
            <?php endforeach; ?>
        </span>
    </div>
<?php if (!$lead): ?>
    <div class="alert alert-info news-empty">The galaxy is quiet. No news was reported this day.</div>
<?php else: ?>
    <?php [$standfirst, $leadText] = \BNT\Services\NewsFront::split((string)($lead['newstext'] ?? '')); ?>
    <?php $leadIsStory = ($lead['source'] ?? 'system') === 'journalist'; ?>
    <?php // The drop cap only on a text that starts with a letter: "[Xenobe] ..." would enlarge "[X" (::first-letter takes leading punctuation too). ?>
    <article class="news-lead<?= $leadIsStory && ($standfirst !== '' || strlen(implode(' ', $leadText)) > 160) && preg_match('/^\p{L}/u', (string)($leadText[0] ?? '')) === 1 ? ' news-lead-long' : '' ?>">
        <h3 class="news-lead-headline"><?= $h($lead['headline']) ?></h3>
        <?php if ($leadIsStory): ?>
        <?php if ($standfirst !== ''): ?><p class="news-standfirst news-quote"><?= $prose($standfirst) ?></p><?php endif; ?>
        <p class="news-byline"><?= $meta($lead) ?></p>
        <?php if ($leadText): ?><div class="news-text"><?= $paragraphs($leadText) ?></div><?php endif; ?>
        <?php else: ?>
        <p class="news-standfirst news-quote"><?= \BNT\Services\NewsFront::segments($lead) !== null ? $sentence($lead) : $h($lead['newstext'] ?? '') ?></p>
        <p class="news-byline"><?= $meta($lead) ?></p>
        <?php endif; ?>
    </article>
<?php endif; ?>
<?php if ($columns): ?>
    <div class="news-columns">
        <?php foreach ($columns as $column): ?>
        <div class="news-column">
            <?php foreach ($column as $block): ?>
            <section class="news-block news-block-<?= $h($block['key']) ?>">
                <h3 class="news-block-title"><?= $h($block['title'] . ($block['cont'] ? " (cont'd)" : '')) ?></h3>
                <?php if ($block['note'] !== null): ?><p class="news-block-note"><?= $h($block['note']) ?></p><?php endif; ?>
                <ul class="news-entries">
                    <?php foreach ($block['entries'] as $entry): ?>
                    <?php if ($entry['type'] === 'story'): ?>
                    <li class="news-entry news-entry-story">
                        <h4 class="news-headline"><?= $glyph($entry['glyph']) ?><?= $h($entry['item']['headline']) ?></h4>
                        <div class="news-text news-quote"><?= $paragraphs(\BNT\Services\NewsFront::paragraphs((string)($entry['item']['newstext'] ?? ''))) ?></div>
                        <p class="news-byline"><?= $meta($entry['item']) ?></p>
                    </li>
                    <?php elseif ($entry['type'] === 'line'): ?>
                    <li class="news-entry">
                        <?= $glyph($entry['glyph']) ?><span class="news-line"><?= $sentence($entry['item']) ?></span>
                        <?= $clock($entry['item']) ?>
                    </li>
                    <?php else: ?>
                    <?php $names = array_map($who, $entry['others']); ?>
                    <li class="news-entry news-entry-group">
                        <?= $glyph($entry['glyph']) ?><span class="news-line">
                        <?php if ($entry['type'] === 'deaths'): ?>
                            <?= $who($entry['name']) ?> was destroyed <?= (int)$entry['count'] ?> times this day, by <?= \BNT\Services\NewsFront::nameList($names) ?>.
                        <?php else: ?>
                            <?= $who($entry['name']) ?> captured <?= (int)$entry['count'] ?> planets this day: <?= \BNT\Services\NewsFront::nameList($names) ?>.
                        <?php endif; ?>
                        </span>
                        <details class="news-details">
                            <summary><?= $entry['type'] === 'deaths' ? 'the gory details' : 'the details' ?></summary>
                            <ul class="news-details-list">
                                <?php foreach ($entry['items'] as $item): ?>
                                <li><?= $clock($item) ?> <?= $sentence($item) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </details>
                    </li>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </ul>
            </section>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
    <p class="news-ornament" aria-hidden="true">&#10022; &#10023; &#10022;</p>
<?php if ($older !== null || $newer !== null): ?>
    <nav class="news-daynav" aria-label="Other days">
        <?php if ($older !== null): ?><a class="news-daynav-link news-daynav-older" rel="prev" href="<?= $h(\BNT\Services\NewsFront::url($current, $older)) ?>">&larr; Previous news</a><?php endif; ?>
        <?php if ($newer !== null): ?><a class="news-daynav-link news-daynav-newer" rel="next" href="<?= $h(\BNT\Services\NewsFront::url($current, $newer)) ?>">Newer news &rarr;</a><?php endif; ?>
    </nav>
<?php endif; ?>
    <nav class="news-filters" aria-label="News filters">
        <?php foreach (\BNT\Services\NewsFront::FILTERS as $query => $label): ?>
        <a class="news-filter" href="<?= $h(\BNT\Services\NewsFront::url($query, $dayOffset)) ?>"<?= $query === $current ? ' aria-current="page"' : '' ?>><?= $h($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <p class="news-actions">
        <?php if ($ship): ?><a href="/main" class="btn">&larr; Back to Main</a><?php else: ?><a href="/" class="btn">&larr; Front page</a><?php endif; ?>
    </p>
</div>
<?php
$content = ob_get_clean();
include __DIR__ . '/layout.php';
