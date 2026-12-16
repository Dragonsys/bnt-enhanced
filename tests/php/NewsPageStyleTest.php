<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\NewsFront;

/**
 * Issue #184: the Galactic News page is one day's newspaper. Its look lives in classes: space.css has the classic
 * paper, deep-space.css puts the same classes on the theme's panels and colours. The view keeps no inline styles and
 * escapes everything it prints.
 */
final class NewsPageStyleTest extends TestCase
{
    /** Every class the paper uses for its look. */
    private const CLASSES = [
        'news-paper', 'news-masthead', 'news-name', 'news-dateline', 'news-edition', 'news-strip', 'news-round',
        'news-tally', 'news-tally-item', 'news-tally-num', 'news-lead', 'news-lead-headline',
        'news-standfirst', 'news-quote', 'news-byline', 'news-columns', 'news-column', 'news-block', 'news-block-title',
        'news-block-note', 'news-entries', 'news-entry', 'news-headline', 'news-glyph', 'news-glyph-big',
        'news-glyph-death', 'news-glyph-promo', 'news-glyph-fed', 'news-who', 'news-line', 'news-time', 'news-details',
        'news-details-list', 'news-ornament', 'news-daynav', 'news-daynav-link', 'news-filters', 'news-filter', 'news-actions',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function item(string $headline, string $source, string $type, string $text = 'First sentence. Second sentence.', string $time = '10:00:00'): array
    {
        return ['headline' => $headline, 'newstext' => $text, 'date' => '2026-12-14 ' . $time, 'news_type' => $type,
            'source' => $source, 'byline' => $source === 'journalist' ? '[Guild] Vex' : null];
    }

    private function death(string $killer, string $victim, string $time = '10:00:00'): array
    {
        return $this->item('Ship destroyed', 'system', 'ship_destroyed', "$killer destroyed the ship of $victim.", $time);
    }

    /** A busy day: every section, a grouped death, a grouped capture. Newest first. */
    private function busyDay(): array
    {
        return [
            $this->item('Lead headline', 'journalist', 'journalist', 'Opening line. More follows here, and enough of it to need a drop cap on the lead story of the day.'),
            $this->item('Second headline', 'journalist', 'journalist'),
            $this->death('Vex', 'Rook', '15:00:00'), $this->death('Ana', 'Rook', '13:00:00'), $this->death('Zed', 'Moss', '12:00:00'),
            $this->item('Planet captured', 'system', 'planet_capture', 'Ana captured Haven.', '11:30:00'),
            $this->item('Planet captured', 'system', 'planet_capture', 'Vex captured Rest.', '11:00:00'),
            $this->item('Planet captured', 'system', 'planet_capture', 'Vex captured Hold.', '10:30:00'),
            $this->item('Vex reaches a score of 2,500', 'system', 'player_milestone', 'Vex reached 2,500.', '10:00:00'),
            $this->item('Federation declares ship Wanted', 'system', 'wanted', 'Rook is now wanted by the Federation. Reason: piracy.', '09:00:00'),
        ];
    }

    /** Renders the view with stub data, as a guest or a signed-in player. */
    private function render(array $items, bool $signedIn = false, ?string $category = null, int $dayOffset = 0, ?int $older = null, ?int $newer = null, ?string $roundLine = null): string
    {
        $ship = $signedIn ? ['ship_id' => 1] : null;
        $paper = NewsFront::paper($items);
        $columns = NewsFront::columns($paper['sections']);
        $dateLine = NewsFront::dateLine($paper['total']);
        $edition = NewsFront::edition($dayOffset);
        $current = NewsFront::filterKey(null, $category);
        $session = new class {
            public function getCsrfToken(): string { return 'test'; }
            public function get(string $key): mixed { return null; }
            public function remove(string $key): void {}
        };
        ob_start();
        try {
            include $this->root() . '/src/Views/news.php';
        } finally {
            $html = (string)ob_get_clean();
        }
        return $html;
    }

    public function testNoInlineStylesLeftInTheView(): void
    {
        $view = (string)file_get_contents($this->root() . '/src/Views/news.php');
        $this->assertSame(0, preg_match('/\bstyle\s*=/i', $view), 'colours and layout belong in the stylesheets');
    }

    public function testTheViewUsesEveryClass(): void
    {
        $html = $this->render($this->busyDay(), false, null, 2, 5, 0, 'Round 3, Standard · Day 5');
        foreach (self::CLASSES as $class) {
            $this->assertSame(1, preg_match('/class="[^"]*\b' . preg_quote($class, '/') . '\b/', $html), "the page uses $class");
        }
    }

    public function testTheClassicStyleHasARuleForEveryClass(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        foreach (self::CLASSES as $class) {
            $this->assertSame(1, preg_match('/\.' . preg_quote($class, '/') . '\b[^{]*\{/', $css), "space.css styles $class");
        }
    }

    public function testTheClassicPaperHasASerifMastheadThreeColumnsADropCapAndNoExternalFonts(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        $this->assertSame(1, preg_match('/\.news-lead[^{]*::first-letter\s*\{/', $css), 'a drop cap on the lead');
        $this->assertSame(1, preg_match('/\.news-name[^{]*\{[^}]*font-family:[^;}]*(Georgia|serif)/', $css), 'a serif masthead');
        $this->assertSame(1, preg_match('/\.news-lead-headline[^{]*\{[^}]*font-family:[^;}]*serif/', $css), 'a serif lead headline');
        $this->assertSame(1, preg_match('/\.news-columns[^{]*\{[^}]*grid-template-columns:\s*repeat\(3,/', $css), 'three columns');
        $this->assertSame(1, preg_match('/\.news-column\s*\+?[^{]*\{[^}]*border-left:\s*1px/', $css), 'thin vertical rules between the columns');
        $this->assertSame(1, preg_match('/\.news-strip[^{]*\{[^}]*border-top:[^}]*border-bottom:/', $css), 'the strip sits between two rules');
        $this->assertSame(1, preg_match('/\.news-masthead[^{]*\{/', $css));
        $this->assertSame(0, preg_match('/@import|url\(\s*[\'"]?https?:/i', $css), 'no external fonts or CDNs');
    }

    public function testOnAPhoneTheColumnsFoldIntoOne(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        $this->assertSame(1, preg_match('/@media[^{]*max-width[^{]*\{[^@]*\.news-columns[^{]*\{[^}]*grid-template-columns:\s*1fr/s', $css), 'one column on a phone');
    }

    public function testEachIconHasItsGlyph(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        foreach (['big' => '2726', 'death' => '00d7', 'promo' => '\^', 'fed' => '!'] as $kind => $content) {
            $this->assertSame(1, preg_match('/\.news-glyph-' . $kind . '::before\s*\{[^}]*content:\s*"[^"]*' . $content . '/', $css), "the $kind icon");
        }
    }

    public function testDeepSpaceRestylesThePaperWithTheThemeColours(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/deep-space.css');
        foreach (['news-paper', 'news-name', 'news-strip', 'news-lead', 'news-column', 'news-entry', 'news-block-title', 'news-byline', 'news-who',
            'news-tally-num', 'news-quote', 'news-filter', 'news-daynav'] as $class) {
            $this->assertSame(1, preg_match('/\.ds [^{]*\.' . preg_quote($class, '/') . '\b[^{]*\{/', $css), "deep-space.css restyles $class");
        }
        preg_match_all('/\.ds [^{]*\.news-[^{]*\{[^}]*\}/', $css, $m);
        $rules = implode("\n", $m[0]);
        $this->assertContains('var(--ds-accent)', $rules, 'the accent colour');
        $this->assertContains('var(--ds-line)', $rules, 'the theme lines');
        $this->assertContains('var(--ds-text)', $rules, 'the theme text');
        $this->assertContains('var(--ds-muted)', $rules, 'muted dates and bylines');
        $this->assertFalse(preg_match('/background(-color)?:\s*(#fff\b|#ffffff|white|#f[0-9a-f]{5}\b)/i', $rules) === 1, 'not a white page');
    }

    public function testTheMastheadStripAndTallyOfAGuestPage(): void
    {
        $html = $this->render($this->busyDay(), false, null, 0, 3, null, 'Round 3, Standard · Day 5');
        $this->assertContains('Galactic Courier', $html);
        $this->assertContains('<p class="news-dateline">10 happenings</p>', $html, 'the line under the name counts the day\'s happenings');
        $this->assertSame(1, preg_match('/<div class="news-masthead">.*?<\/div>/s', $html, $mast), 'the masthead is there');
        $this->assertSame(0, preg_match('/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun|Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)\b|\b20\d\d\b/', $mast[0]), 'the masthead shows no weekday, month or year (#226)');
        $this->assertContains('Today&#039;s edition', $html);
        $this->assertContains('Round 3, Standard · Day 5', $html, 'the game\'s own date on the left of the strip');
        $this->assertSame(1, preg_match('/news-tally-num">3<\/strong> ships destroyed/', $html), 'the tally names the kinds, numbers highlighted');
        $this->assertSame(1, preg_match('/news-tally-num">3<\/strong> planets captured/', $html));
        $this->assertSame(1, preg_match('/news-tally-num">1<\/strong> wanted notice</', $html), 'a single one is singular');
        $this->assertSame(1, preg_match('/news-tally-num">2<\/strong> Courier stories/', $html));
        $this->assertNotContains('galaxy event', $html, 'only the kinds that happened');
        $this->assertContains('Sign in or sign up', $html);
        $this->assertContains('Front page', $html);
        $this->assertNotContains('Back to Main', $html);
        $this->assertTrue(strpos($html, 'news-masthead') < strpos($html, 'news-strip') && strpos($html, 'news-strip') < strpos($html, 'news-lead'), 'masthead, strip, lead');
        $this->assertTrue(strpos($html, 'news-lead') < strpos($html, 'news-columns'), 'the lead comes before the columns (also on a phone)');
        $this->assertSame(1, preg_match('/<h3[^>]*class="[^"]*news-lead-headline[^"]*"[^>]*>\s*Lead headline/', $html), 'the lead headline is the big one');
        $this->assertContains('By <span class="news-reporter">Vex</span>, Galactic Courier', $html);
        $this->assertSame(1, preg_match('/<span class="news-date" title="Galactic Standard Date · 2026-12-14 \d\d:\d\d:\d\d server time">GSD \d+\.\d\d<\/span>/', $html), 'the byline shows the GSD, the real time is the tooltip (#226)');
        $this->assertNotContains('(server time)', $html);
        $this->assertNotContains('news-lead-icon', $html, 'the lead has no icon (#226)');
        $this->assertContains('news-lead-long', $html, 'a long lead gets a drop cap');
        $this->assertContains('&#10022; &#10023; &#10022;', $html, 'the ornament at the bottom');
        $this->assertTrue(strpos($html, 'news-columns') < strpos($html, 'news-ornament'));
    }

    public function testNoDropCapWhenTheLeadTextStartsWithPunctuation(): void
    {
        $items = $this->busyDay();
        $items[0] = $this->item('Lead headline', 'journalist', 'journalist', 'Opening line. [Xenobe] Kraal Yarrow was a pirate xenobe, and enough text follows here to make the lead story long.');
        $html = $this->render($items);
        $this->assertContains('[Xenobe] Kraal Yarrow', $html);
        $this->assertNotContains('news-lead-long', $html, 'a lead text starting with "[" gets no drop cap, so "[X" is not enlarged (#226)');
    }

    public function testTheSectionsAreThreeColumnsOfHeadedBlocks(): void
    {
        $html = $this->render($this->busyDay());
        $this->assertSame(3, preg_match_all('/<div class="news-column">/', $html), 'three columns');
        foreach (['Front Page', 'Obituaries', 'Honours Board', 'Federation Bulletin'] as $title) {
            $this->assertSame(1, preg_match('/<h3 class="news-block-title">' . $title . '/', $html), "the $title section");
        }
        $this->assertContains('Ships lost in the lanes', $html, 'the obituaries have a note');
        $this->assertSame(1, preg_match('/news-glyph-death[^>]*><\/span><span class="news-line">/', $html), 'a death starts with its icon');
        $this->assertContains('news-glyph-promo', $html);
        $this->assertContains('news-glyph-fed', $html);
        $this->assertSame(1, preg_match('/<span class="news-who">Zed<\/span> destroyed the ship of <span class="news-who">Moss<\/span>\./', $html), 'names are highlighted');
        $this->assertSame(1, preg_match('/<span class="news-time" title="Galactic Standard Date &middot; \d{4}-\d\d-\d\d 12:00:00 server time">GSD \d+\.\d\d<\/span>/', $html), 'list times are GSDs, the real time on hover (#226)');
    }

    public function testASectionThatRunsLongContinuesInTheNextColumn(): void
    {
        $items = [$this->item('Lead', 'journalist', 'journalist')];
        for ($i = 1; $i <= 12; $i++) {
            $items[] = $this->death("Killer$i", "Victim$i", sprintf('%02d:00:00', $i));
        }
        $html = $this->render($items);
        $this->assertContains("Obituaries (cont&#039;d)", $html);
    }

    public function testAShipDestroyedSeveralTimesIsOneLineWithTheDetailsFolded(): void
    {
        $html = $this->render($this->busyDay());
        $this->assertSame(1, preg_match('/<span class="news-who">Rook<\/span> was destroyed 2 times this day, by <span class="news-who">Ana<\/span> and <span class="news-who">Vex<\/span>\./', $html), 'one line for two deaths');
        $this->assertSame(1, preg_match('/<details class="news-details">\s*<summary>the gory details<\/summary>/', $html));
        $this->assertSame(1, preg_match('/<details[^>]*>.*?Ana<\/span> destroyed the ship of <span class="news-who">Rook<\/span>.*?Vex<\/span> destroyed the ship of <span class="news-who">Rook<\/span>.*?<\/details>/s', $html), 'the single stories are inside, oldest first');
        $this->assertSame(1, substr_count($html, 'destroyed the ship of <span class="news-who">Moss'), 'a ship lost once is a plain line');
        $this->assertSame(1, preg_match('/<span class="news-who">Vex<\/span> captured 2 planets this day: <span class="news-who">Hold<\/span> and <span class="news-who">Rest<\/span>\./', $html), 'repeated captures are grouped too');
    }

    public function testEverythingIsEscaped(): void
    {
        $html = $this->render([
            $this->item('<b>Lead</b>', 'journalist', 'journalist', '<script>alert(1)</script> story. More <i>text</i>.'),
            $this->death('<img src=x>', 'Ro"ok'),
            $this->item('<u>Wire</u>', 'system', 'player_milestone', 'x <em>y</em>'),
        ]);
        $this->assertNotContains("<script>alert(1)", $html);
        $this->assertNotContains('<img src=x>', $html);
        $this->assertNotContains('<b>Lead</b>', $html);
        $this->assertNotContains('<u>Wire</u>', $html);
        $this->assertNotContains('<em>y</em>', $html);
        $this->assertContains('&lt;img src=x&gt;', $html);
        $this->assertContains('Ro&quot;ok', $html);
    }

    public function testTheDayLinksAndTheFilterBar(): void
    {
        $html = $this->render($this->busyDay(), false, 'combat', 2, 5, 1);
        $this->assertSame(1, preg_match('/<a class="news-daynav-link news-daynav-older" rel="prev" href="\/news\?type=combat&amp;day=5">&larr; Previous news<\/a>/', $html), 'previous news is the older day');
        $this->assertSame(1, preg_match('/<a class="news-daynav-link news-daynav-newer" rel="next" href="\/news\?type=combat&amp;day=1">Newer news &rarr;<\/a>/', $html), 'newer news is the newer day');
        $this->assertContains("Back edition, 2 days ago", $html);
        $this->assertSame(1, preg_match('/<a [^>]*href="\/news\?type=combat&amp;day=2"[^>]*aria-current="page"/', $html), 'Combat is marked and keeps the day');
        $this->assertSame(1, substr_count($html, 'aria-current'), 'only one filter is marked');
        foreach (['From the Courier', 'Wire reports', 'Combat', 'Milestones', 'Events', 'Federation'] as $label) {
            $this->assertContains($label, $html);
        }
        $today = $this->render($this->busyDay(), false, null, 0, 3, null);
        $this->assertContains('Previous news', $today);
        $this->assertNotContains('Newer news', $today, 'nothing is newer than today');
        $this->assertContains('href="/news?day=3"', $today);
        $back = $this->render($this->busyDay(), false, null, 3, null, 0);
        $this->assertNotContains('Previous news', $back, 'no older news');
        $this->assertSame(1, preg_match('/rel="next" href="\/news">Newer news/', $back), 'newer news can lead back to today');
        $none = $this->render($this->busyDay());
        $this->assertNotContains('news-daynav"', $none, 'no day links when there is no other day');
    }

    public function testAnEmptyDayStillHasTheMastheadAndTheNavigation(): void
    {
        $html = $this->render([], false, null, 4, 9, 2);
        $this->assertContains('The galaxy is quiet. No news was reported this day.', $html);
        $this->assertContains('0 happenings', $html);
        $this->assertContains('Previous news', $html);
        $this->assertContains('Newer news', $html);
        $this->assertNotContains('news-lead-headline', $html);
        $this->assertNotContains('news-columns', $html);
        $this->assertContains('news-ornament', $html);
    }

    public function testRetractionsShowWithoutABylineAndAPlayerGetsTheMenuLink(): void
    {
        $html = $this->render([$this->item('Courier retraction', 'journalist', 'retraction', 'We withdraw it.'), $this->item('Courier tale', 'journalist', 'journalist')], true);
        $this->assertContains('Courier retraction', $html);
        $this->assertSame(1, substr_count($html, 'By <span class="news-reporter">Vex</span>, Galactic Courier'), 'only the real story has a byline');
        $this->assertContains('Back to Main', $html);
        $this->assertNotContains('Sign in or sign up', $html);
    }

    public function testTheFrontPageBoxIsStyledInBothStylesWithoutInlineStyles(): void
    {
        $login = (string)file_get_contents($this->root() . '/src/Views/login.php');
        $this->assertSame(1, preg_match('/<div class="front-courier">(.*?)<\/div>/s', $login, $m), 'the From the Courier box');
        $this->assertSame(0, preg_match('/\bstyle\s*=/i', $m[1]), 'its look is in the stylesheets');
        $space = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        $deep = (string)file_get_contents($this->root() . '/public/assets/css/deep-space.css');
        foreach (['front-courier', 'front-courier-title', 'front-courier-list', 'front-courier-more'] as $class) {
            $this->assertSame(1, preg_match('/\.' . preg_quote($class, '/') . '\b[^{]*\{/', $space), "space.css styles $class");
        }
        $this->assertSame(1, preg_match('/\.ds \.front-courier\b[^{]*\{/', $deep), 'deep-space.css restyles the box');
    }

    public function testAnNpcQuoteShowsTheMarkerAsAStyledTagInBothStyles(): void
    {
        $story = $this->item('NPC story', 'journalist', 'journalist',
            'Raiders strike. "Weakness is a debt," said [Xenobe] Kor (NPC) with a sneer.' . "\n\n" . 'Later, "No comment," replied [Fed] Ward (NPC) <b>quickly</b>.');
        $html = $this->render([$story, $this->item('Other', 'journalist', 'journalist', 'Plain. Nothing marked here.')]);
        $this->assertSame(2, substr_count($html, '<span class="news-npc"'), 'each marker is a tag, in the lead story as well as in the columns');
        $this->assertContains('Kor <span class="news-npc" title="A non-player captain">(NPC)</span> with a sneer', $html);
        $this->assertNotContains('Kor (NPC)', $html, 'the plain text marker is not left behind');
        $this->assertNotContains('<b>quickly</b>', $html, 'the rest of the text is still escaped');
        $this->assertSame(0, preg_match('/<span class="news-npc"[^>]*\bstyle\s*=/i', $html), 'the tag carries no inline style');
        $this->assertSame(1, preg_match('/(?<![.\w-])\.news-npc\b[^{]*\{/', (string)file_get_contents($this->root() . '/public/assets/css/space.css')), 'space.css styles the tag');
        $this->assertSame(1, preg_match('/\.ds \.news-npc\b[^{]*\{/', (string)file_get_contents($this->root() . '/public/assets/css/deep-space.css')), 'deep-space.css restyles it');
        $this->assertSame([['Plain.', false]], NewsFront::withMarkers('Plain.'));
        $this->assertSame([['Kor ', false], ['(NPC)', true], [' won.', false]], NewsFront::withMarkers('Kor (NPC) won.'));
    }
}
