<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\News;
use BNT\Services\NewsFront;

/**
 * Issue #184: the Galactic News page is one day's newspaper. NewsFront holds the choices the view should not make
 * itself: which story leads, which section a news type belongs to, the tally of the day, the grouping of repeated
 * deaths and captures, how the sections spread over the columns, and the day navigation.
 */
final class NewsFrontTest extends TestCase
{
    private function item(string $headline, string $source, string $type, string $text = 'A story.', string $time = '10:00:00'): array
    {
        return ['headline' => $headline, 'newstext' => $text, 'date' => '2026-12-14 ' . $time, 'news_type' => $type,
            'source' => $source, 'byline' => $source === 'journalist' ? '[Guild] Vex' : null];
    }

    private function courier(string $headline): array
    {
        return $this->item($headline, 'journalist', 'journalist');
    }

    private function wire(string $headline, string $type = 'trade_milestone'): array
    {
        return $this->item($headline, 'system', $type);
    }

    private function death(string $killer, string $victim, string $time = '10:00:00'): array
    {
        return $this->item('Ship destroyed', 'system', 'ship_destroyed', "$killer destroyed the ship of $victim.", $time);
    }

    private function capture(string $captor, string $planet, string $time = '10:00:00'): array
    {
        return $this->item('Planet captured', 'system', 'planet_capture', "$captor captured $planet.", $time);
    }

    /** The section blocks of a paper, by key. */
    private function section(array $paper, string $key): ?array
    {
        foreach ($paper['sections'] as $section) {
            if ($section['key'] === $key) {
                return $section;
            }
        }
        return null;
    }

    public function testTheNewestCourierStoryLeads(): void
    {
        $items = [$this->wire('Milestone'), $this->courier('Courier one'), $this->courier('Courier two')];
        $this->assertSame(1, NewsFront::leadIndex($items));
    }

    public function testAnOlderBigEventDoesNotTakeTheLead(): void
    {
        $items = [$this->courier('Courier'), $this->wire('Planet captured', 'planet_capture')];
        $this->assertSame(0, NewsFront::leadIndex($items));
    }

    public function testANewerBigEventTakesTheLead(): void
    {
        foreach (['planet_capture', 'ship_destroyed', 'event'] as $type) {
            $items = [$this->wire('Milestone'), $this->wire('Big one', $type), $this->courier('Courier')];
            $this->assertSame(1, NewsFront::leadIndex($items), "a $type newer than the Courier story leads");
        }
    }

    public function testTheNewestOfSeveralBigEventsLeads(): void
    {
        $items = [$this->wire('Ship destroyed', 'ship_destroyed'), $this->wire('Planet captured', 'planet_capture'), $this->courier('Courier')];
        $this->assertSame(0, NewsFront::leadIndex($items));
    }

    public function testSmallerWireReportsNeverBeatACourierStory(): void
    {
        $items = [$this->wire('Wanted', 'wanted'), $this->wire('Round', 'round'), $this->wire('Milestone', 'player_milestone'), $this->courier('Courier')];
        $this->assertSame(3, NewsFront::leadIndex($items));
    }

    public function testARetractionNeverLeads(): void
    {
        $retraction = $this->item('Courier retraction', 'journalist', 'retraction');
        $this->assertSame(1, NewsFront::leadIndex([$retraction, $this->courier('Courier')]));
        $this->assertSame(0, NewsFront::leadIndex([$retraction, $this->wire('Milestone')]), 'with nothing else the newest item leads');
    }

    public function testWithoutACourierStoryTheNewestBigEventThenTheNewestItemLeads(): void
    {
        $this->assertSame(1, NewsFront::leadIndex([$this->wire('Milestone'), $this->wire('Captured', 'planet_capture')]));
        $this->assertSame(0, NewsFront::leadIndex([$this->wire('Milestone'), $this->wire('Wanted', 'wanted')]));
        $this->assertNull(NewsFront::leadIndex([]));
    }

    public function testEveryNewsTypeInTheGameHasASection(): void
    {
        $listed = [];
        foreach (NewsFront::SECTIONS as $section) {
            $listed = array_merge($listed, $section['types']);
        }
        $types = ['journalist', 'retraction', 'announcement', 'round', 'event'];
        foreach (News::CATEGORIES as $category) {
            $types = array_merge($types, $category);
        }
        foreach (array_unique($types) as $type) {
            $this->assertTrue(in_array($type, $listed, true), "$type is placed in a section on purpose");
        }
        $this->assertSame(count($listed), count(array_unique($listed)), 'no type is in two sections');
    }

    public function testNewsTypesMapToTheirSections(): void
    {
        foreach (['journalist', 'retraction', 'planet_capture', 'event', 'round', 'announcement'] as $type) {
            $this->assertSame('front', NewsFront::sectionOf($type), $type);
        }
        $this->assertSame('obituaries', NewsFront::sectionOf('ship_destroyed'));
        foreach (['trade_milestone', 'player_milestone', 'team_milestone'] as $type) {
            $this->assertSame('honours', NewsFront::sectionOf($type), $type);
        }
        foreach (['wanted', 'mismatch', 'protection'] as $type) {
            $this->assertSame('federation', NewsFront::sectionOf($type), $type);
        }
        $this->assertSame('front', NewsFront::sectionOf('general'), 'an unknown type goes on the front page');
        $this->assertSame('death', NewsFront::glyphOf('ship_destroyed'));
        $this->assertSame('promo', NewsFront::glyphOf('player_milestone'));
        $this->assertSame('fed', NewsFront::glyphOf('wanted'));
        $this->assertSame('big', NewsFront::glyphOf('event'));
    }

    public function testTheTallyCountsTheDaysHappeningsByKind(): void
    {
        $items = [$this->death('A', 'B'), $this->death('C', 'D'), $this->capture('A', 'Haven'), $this->wire('Wanted', 'wanted'),
            $this->wire('M1', 'player_milestone'), $this->wire('M2', 'trade_milestone'), $this->wire('M3', 'team_milestone'),
            $this->courier('Tale'), $this->wire('Bully', 'mismatch'), $this->wire('Rookie', 'protection')];
        $tally = NewsFront::tally($items);
        $this->assertSame(
            [[2, 'ships destroyed'], [1, 'planet captured'], [1, 'wanted notice'], [3, 'milestones'], [1, 'Courier story'], [2, 'Federation rulings']],
            array_map(static fn(array $k): array => [$k['count'], $k['label']], $tally),
            'in a fixed order, singular for one, only the kinds that happened'
        );
        $this->assertSame([], NewsFront::tally([]));
    }

    public function testThePaperTakesTheLeadOutOfTheSectionsAndKeepsOnlySectionsWithNews(): void
    {
        $items = [$this->wire('Milestone'), $this->courier('Courier one'), $this->courier('Courier two'),
            $this->item('Courier retraction', 'journalist', 'retraction'), $this->death('A', 'B')];
        $paper = NewsFront::paper($items);
        $this->assertSame('Courier one', $paper['lead']['headline']);
        $this->assertSame(5, $paper['total'], 'the lead counts as a happening');
        $this->assertSame(['front', 'obituaries', 'honours'], array_column($paper['sections'], 'key'), 'in paper order, no empty federation section');
        $this->assertSame(['Courier two', 'Courier retraction'], array_map(static fn(array $e): string => $e['item']['headline'], $this->section($paper, 'front')['entries']));
        $this->assertSame(['story', 'story'], array_column($this->section($paper, 'front')['entries'], 'type'));
        $this->assertSame('line', $this->section($paper, 'obituaries')['entries'][0]['type']);
        $this->assertNull($this->section($paper, 'federation'));
    }

    public function testAQuietDayHasNoLeadAndNoSections(): void
    {
        $this->assertSame(['lead' => null, 'sections' => [], 'tally' => [], 'total' => 0], NewsFront::paper([]));
        $this->assertSame([], NewsFront::columns([]));
    }

    public function testAShipDestroyedSeveralTimesBecomesOneObituary(): void
    {
        // Newest first, as the model returns them: Rook is destroyed by Vex, Ana and Vex again; Moss once.
        $items = [$this->capture('Vex', 'Haven'), $this->death('Vex', 'Rook', '15:00:00'), $this->death('Zed', 'Moss', '14:00:00'),
            $this->death('Ana', 'Rook', '12:00:00'), $this->death('Vex', 'Rook', '09:00:00')];
        $paper = NewsFront::paper($items);
        $this->assertSame('Planet captured', $paper['lead']['headline'], 'the newest big event leads');
        $entries = $this->section($paper, 'obituaries')['entries'];
        $this->assertCount(2, $entries, 'Rook is one entry, Moss another');
        $this->assertSame('deaths', $entries[0]['type']);
        $this->assertSame('Rook', $entries[0]['name']);
        $this->assertSame(3, $entries[0]['count']);
        $this->assertSame(['Vex', 'Ana'], $entries[0]['others'], 'each killer once, in the order they struck');
        $this->assertSame(['09:00:00', '12:00:00', '15:00:00'], array_map(static fn(array $i): string => substr($i['date'], 11), $entries[0]['items']), 'the stories unfold oldest first');
        $this->assertSame('line', $entries[1]['type'], 'a ship destroyed once stays a single line');
    }

    public function testTheSameKillerDestroyingDifferentShipsIsNotGrouped(): void
    {
        $paper = NewsFront::paper([$this->wire('Wanted', 'wanted'), $this->death('Vex', 'Rook'), $this->death('Vex', 'Moss'), $this->death('Vex', 'Ana')]);
        $this->assertSame(['line', 'line'], array_column($this->section($paper, 'obituaries')['entries'], 'type'), 'two deaths left after the lead, both singles');
    }

    public function testSeveralCapturesByOneCaptainAreGrouped(): void
    {
        $items = [$this->wire('Milestone'), $this->capture('Vex', 'Haven', '12:00:00'), $this->capture('Ana', 'Rest', '11:00:00'),
            $this->capture('Vex', 'Outpost', '10:00:00'), $this->capture('Vex', 'Hold', '09:00:00')];
        $entries = $this->section(NewsFront::paper($items), 'front')['entries'];
        $this->assertCount(2, $entries);
        $this->assertSame('line', $entries[0]['type'], 'Ana took one planet');
        $this->assertSame('captures', $entries[1]['type']);
        $this->assertSame('Vex', $entries[1]['name']);
        $this->assertSame(2, $entries[1]['count'], 'the newest capture leads the paper, the other two are grouped');
        $this->assertSame(['Hold', 'Outpost'], $entries[1]['others']);
    }

    public function testNamesAreFoundInTheKnownWordings(): void
    {
        $this->assertSame([['Vex', true], [' destroyed the ship of ', false], ['Rook', true], ['.', false]], NewsFront::segments($this->death('Vex', 'Rook')));
        $this->assertSame([['Vex', true], [' captured ', false], ['Haven', true], ['.', false]], NewsFront::segments($this->capture('Vex', 'Haven')));
        $wanted = $this->item('Federation declares ship Wanted', 'system', 'wanted', 'Rook is now wanted by the Federation. Reason: piracy.');
        $this->assertSame([['Rook', true], [' is now wanted by the Federation. ', false], ['Reason: piracy.', false]], NewsFront::segments($wanted));
        $this->assertNull(NewsFront::segments($this->wire('Vex reaches a score of 2,500')), 'a milestone has no known wording');
        $this->assertNull(NewsFront::segments($this->item('Ship destroyed', 'system', 'ship_destroyed', 'Something else happened')));
        $this->assertNull(NewsFront::segments($this->courier('Vex destroyed the ship of Rook.')), 'Courier stories are never taken apart');
    }

    public function testColumnsKeepEverythingInOrderAndContinueALongSection(): void
    {
        $deaths = [];
        for ($i = 1; $i <= 12; $i++) {
            $deaths[] = $this->death("Killer$i", "Victim$i", sprintf('%02d:00:00', $i));
        }
        $paper = NewsFront::paper(array_merge([$this->courier('Lead')], $deaths, [$this->wire('Milestone')], [$this->courier('Second')]));
        $columns = NewsFront::columns($paper['sections']);
        $this->assertCount(3, $columns);
        $titles = [];
        $entries = 0;
        foreach ($columns as $column) {
            foreach ($column as $block) {
                $titles[] = $block['title'] . ($block['cont'] ? ' (cont)' : '');
                $entries += count($block['entries']);
            }
        }
        $this->assertSame(1 + 12 + 1, $entries, 'no entry is lost or doubled (the lead is above the columns)');
        $this->assertSame('Front Page', $titles[0]);
        $this->assertContains('Obituaries', implode('|', $titles));
        $this->assertContains('Obituaries (cont)', implode('|', $titles), 'a long section goes on in the next column');
        // The order inside the obituaries is kept across the break.
        $victims = [];
        foreach ($columns as $column) {
            foreach ($column as $block) {
                if ($block['key'] === 'obituaries') {
                    foreach ($block['entries'] as $entry) {
                        $victims[] = $entry['item']['newstext'];
                    }
                }
            }
        }
        $this->assertSame(array_column($deaths, 'newstext'), $victims);
        // The continued heading has no note again.
        foreach ($columns as $column) {
            foreach ($column as $block) {
                $this->assertSame($block['cont'], $block['note'] === null, 'only the first part of a section carries its note');
            }
        }
    }

    public function testSectionsThatFitAColumnAreNotSplit(): void
    {
        $items = [$this->courier('Lead'), $this->courier('Storm'), $this->capture('Ana', 'Haven'),
            $this->item('Announcement: restart', 'system', 'announcement'), $this->death('Zed', 'Moss'),
            $this->death('Vex', 'Rook'), $this->death('Ana', 'Rook'), $this->wire('M1', 'player_milestone'), $this->wire('M2', 'trade_milestone'),
            $this->wire('Wanted', 'wanted')];
        $columns = NewsFront::columns(NewsFront::paper($items)['sections']);
        $this->assertSame([['front'], ['obituaries', 'honours'], ['federation']], array_map(static fn(array $c): array => array_column($c, 'key'), $columns));
        foreach ($columns as $column) {
            foreach ($column as $block) {
                $this->assertFalse($block['cont'], 'nothing is continued when each section fits a column');
            }
        }
    }

    public function testAQuietDayStaysInOneColumn(): void
    {
        $paper = NewsFront::paper([$this->courier('Lead'), $this->death('A', 'B'), $this->wire('Milestone'), $this->wire('Wanted', 'wanted')]);
        $columns = NewsFront::columns($paper['sections']);
        $this->assertCount(1, $columns, 'a few entries are not spread thin');
        $this->assertCount(3, $columns[0]);
    }

    /** Issue #228: the sections of a busy day (a Courier lead, 6 more stories, 5 galaxy events, 14 deaths, 3 milestones, 9 Federation notices). */
    private function busyDayColumns(): array
    {
        $items = [$this->courier('Lead')];
        for ($i = 1; $i <= 6; $i++) {
            $items[] = $this->courier("Story $i");
        }
        for ($i = 1; $i <= 5; $i++) {
            $items[] = $this->item("Event $i", 'system', 'event');
        }
        for ($i = 1; $i <= 13; $i++) {
            $items[] = $this->death('Hale', "Victim$i", sprintf('%02d:00:00', $i));
        }
        $items[] = $this->death('Lund', 'Victim1', '13:00:00');   // Victim1 dies twice: one grouped entry
        for ($i = 1; $i <= 3; $i++) {
            $items[] = $this->wire("Milestone $i", 'player_milestone');
        }
        $items[] = $this->wire('Wanted', 'wanted');
        for ($i = 1; $i <= 7; $i++) {
            $items[] = $this->wire("Mismatch $i", 'mismatch');
        }
        $items[] = $this->wire('Protection', 'protection');
        return NewsFront::columns(NewsFront::paper($items)['sections']);
    }

    /** The room a column takes: a heading and the entries' weights, as columns() counts them. */
    private function columnWeight(array $column): int
    {
        $weight = 0;
        foreach ($column as $block) {
            $weight += 1;
            foreach ($block['entries'] as $entry) {
                $weight += $entry['type'] === 'story' ? 4 : 1;
            }
        }
        return $weight;
    }

    public function testABusyDayFillsAllThreeColumnsInOrder(): void
    {
        $columns = $this->busyDayColumns();
        $this->assertCount(3, $columns, 'a busy day uses all three columns (#228)');
        $weights = array_map(fn(array $c): int => $this->columnWeight($c), $columns);
        $average = array_sum($weights) / 3;
        foreach ($weights as $weight) {
            $this->assertGreaterThan(0, $weight);
            $this->assertTrue($weight <= $average * 1.5, 'no column is much taller than the rest: ' . implode('/', $weights));
            $this->assertTrue($weight >= $average * 0.5, 'no column is left thin: ' . implode('/', $weights));
        }
        // Reading left to right, top to bottom gives the paper's own order; nothing is lost or doubled.
        $order = [];
        $entries = 0;
        foreach ($columns as $column) {
            foreach ($column as $block) {
                $order[] = $block['key'];
                $entries += count($block['entries']);
            }
        }
        $this->assertSame(6 + 5 + 13 + 3 + 9, $entries);
        $positions = array_map(static fn(string $k): int => array_search($k, array_keys(NewsFront::SECTIONS), true), $order);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'the sections run in paper order');
    }

    public function testASectionThatOverflowsAColumnContinuesInTheNextOne(): void
    {
        $columns = $this->busyDayColumns();
        $front = [];
        foreach ($columns as $c => $column) {
            foreach ($column as $block) {
                if ($block['key'] === 'front') {
                    $front[] = [$c, $block['cont'], $block['note'] === null];
                }
            }
        }
        $this->assertCount(2, $front, 'the long Front Page runs over into a second column');
        $this->assertSame([[0, false, false], [1, true, true]], $front, 'the second part is marked as a continuation and has no note');
        // The short sections are not broken up, and a continuation always opens a column.
        foreach ($columns as $column) {
            foreach ($column as $at => $block) {
                if (in_array($block['key'], ['honours', 'federation'], true)) {
                    $this->assertFalse($block['cont'], $block['key'] . ' stays in one piece');
                }
                if ($block['cont']) {
                    $this->assertSame(0, $at, 'a continued section is the first block of its column');
                }
            }
        }
    }

    public function testNoColumnEndsWithASingleLineOfASplitSection(): void
    {
        foreach ($this->busyDayColumns() as $column) {
            foreach ($column as $block) {
                $this->assertTrue(count($block['entries']) >= 1);
            }
        }
        $items = [$this->courier('Lead')];
        for ($i = 1; $i <= 14; $i++) {
            $items[] = $this->death("Killer$i", "Victim$i", sprintf('%02d:00:00', $i));
        }
        foreach (NewsFront::columns(NewsFront::paper($items)['sections']) as $column) {
            foreach ($column as $block) {
                $this->assertTrue(count($block['entries']) >= 2, 'a split never leaves a lone line in a column');
            }
        }
    }

    public function testWhateverTheMixNothingIsLostAndTheOrderHolds(): void
    {
        $keys = array_keys(NewsFront::SECTIONS);
        foreach ([[1, 0, 0, 0], [0, 40, 0, 0], [3, 3, 3, 3], [20, 1, 1, 1], [1, 1, 1, 25], [0, 0, 7, 7], [12, 12, 12, 12], [2, 30, 2, 30]] as $sizes) {
            $sections = [];
            foreach ($sizes as $at => $n) {
                if ($n > 0) {
                    $sections[] = ['key' => $keys[$at], 'title' => $keys[$at], 'note' => 'note', 'cont' => false,
                        'entries' => array_map(static fn(int $i): array => ['type' => $i % 3 === 0 ? 'story' : 'line', 'n' => $i], range(1, $n))];
                }
            }
            $columns = NewsFront::columns($sections);
            $this->assertTrue(count($columns) <= NewsFront::COLUMNS, json_encode($sizes) . ' fits the columns');
            $seen = [];
            foreach ($columns as $column) {
                $this->assertTrue($column !== [], 'no empty column in the middle');
                foreach ($column as $block) {
                    foreach ($block['entries'] as $entry) {
                        $seen[] = $block['key'] . $entry['n'];
                    }
                }
            }
            $expected = [];
            foreach ($sections as $section) {
                foreach ($section['entries'] as $entry) {
                    $expected[] = $section['key'] . $entry['n'];
                }
            }
            $this->assertSame($expected, $seen, json_encode($sizes) . ': every entry once, in reading order');
        }
    }

    public function testNameLists(): void
    {
        $this->assertSame('', NewsFront::nameList([]));
        $this->assertSame('Ann', NewsFront::nameList(['Ann']));
        $this->assertSame('Ann and Bo', NewsFront::nameList(['Ann', 'Bo']));
        $this->assertSame('Ann, Bo and Cy', NewsFront::nameList(['Ann', 'Bo', 'Cy']));
    }

    public function testTheDayAskedForIsValidatedAndCapped(): void
    {
        $this->assertSame(0, NewsFront::day(null), 'no day asked for is today');
        $this->assertSame(0, NewsFront::day('abc'));
        $this->assertSame(0, NewsFront::day('-3'));
        $this->assertSame(0, NewsFront::day('1.5'));
        $this->assertSame(0, NewsFront::day(['1']));
        $this->assertSame(0, NewsFront::day(''));
        $this->assertSame(0, NewsFront::day('0'));
        $this->assertSame(3, NewsFront::day('3'));
        $this->assertSame(NewsFront::MAX_DAYS, NewsFront::day('999999'), 'far back is capped');
        $this->assertSame(NewsFront::MAX_DAYS, NewsFront::day('99999999999999999999'), 'even past the integer range');
    }

    public function testDayLinksKeepTheFilter(): void
    {
        $this->assertSame('/news', NewsFront::url('', 0));
        $this->assertSame('/news?day=3', NewsFront::url('', 3));
        $this->assertSame('/news?type=combat', NewsFront::url('type=combat', 0));
        $this->assertSame('/news?type=combat&day=2', NewsFront::url('type=combat', 2));
    }

    public function testTheFilterBarMatchesWhatTheControllerTakes(): void
    {
        $this->assertSame(['', 'source=journalist', 'source=system', 'type=combat', 'type=milestones', 'type=events', 'type=federation'],
            array_keys(NewsFront::FILTERS));
        $this->assertSame('', NewsFront::filterKey(null, null));
        $this->assertSame('type=combat', NewsFront::filterKey(null, 'combat'));
        $this->assertSame('source=journalist', NewsFront::filterKey('journalist', null));
    }

    public function testTheDateLineAndTheEditionLabel(): void
    {
        $this->assertSame('31 happenings', NewsFront::dateLine(31));
        $this->assertSame('1 happening', NewsFront::dateLine(1));
        $this->assertSame('0 happenings', NewsFront::dateLine(0));
        $this->assertSame("Today's edition", NewsFront::edition(0));
        $this->assertSame("Yesterday's edition", NewsFront::edition(1));
        $this->assertSame('Back edition, 6 days ago', NewsFront::edition(6));
    }

    public function testTheStripNamesTheRoundAndItsDay(): void
    {
        $round = ['id' => 7, 'label' => 'Blitz', 'started' => '2026-12-10 08:00:00+00'];
        $this->assertSame('Round 7, Blitz · Day 1', NewsFront::roundLine($round, '2026-12-10'));
        $this->assertSame('Round 7, Blitz · Day 5', NewsFront::roundLine($round, '2026-12-14'));
        $this->assertNull(NewsFront::roundLine($round, '2026-12-09'), 'a day before the round began');
        $this->assertSame('Round 7', NewsFront::roundLine(['id' => 7, 'label' => ''], '2026-12-14'), 'without a start date the day is left out');
        $this->assertNull(NewsFront::roundLine(null, '2026-12-14'));
    }

    public function testTheStandfirstIsTheFirstSentenceAndTheRestIsTheBody(): void
    {
        [$standfirst, $body] = NewsFront::split("Vex took the planet at dawn. It was quick.\n\nNobody expected it.");
        $this->assertSame('Vex took the planet at dawn.', $standfirst);
        $this->assertSame(['It was quick.', 'Nobody expected it.'], $body);
        [$standfirst, $body] = NewsFront::split('Only one sentence here.');
        $this->assertSame('', $standfirst, 'a single sentence is not repeated as a standfirst');
        $this->assertSame(['Only one sentence here.'], $body);
        $this->assertSame(['', []], NewsFront::split(''));
    }

    public function testBylinesDropTheTeamTagAndRetractionsHaveNone(): void
    {
        $this->assertSame('Vex', NewsFront::byline($this->courier('x')));
        $this->assertNull(NewsFront::byline($this->item('Courier retraction', 'journalist', 'retraction')));
        $this->assertNull(NewsFront::byline($this->wire('x')));
        $noName = $this->courier('x');
        $noName['byline'] = null;
        $this->assertNull(NewsFront::byline($noName));
    }
}
