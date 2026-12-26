<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * The Galactic News paper (issue #184): the choices the view should not make itself. One paper is one day's news:
 * which story leads, which section each news type belongs to, the tally of the day, the grouping of repeated deaths
 * and captures, how the sections spread over the three columns, and the day navigation. Pure functions of what the
 * News model returns, so the rules are tested without a page.
 */
final class NewsFront
{
    /** The furthest back (in days) a ?day= can reach. */
    public const MAX_DAYS = 3650;

    /** Columns on a wide screen (they stack on a phone). */
    public const COLUMNS = 3;

    /** The least height a column is planned for, so a quiet day is not spread thin. */
    private const MIN_COLUMN_WEIGHT = 5;

    /** A paper no heavier than this stays in one column. */
    private const ONE_COLUMN_WEIGHT = 7;

    /** How much taller than an even share the columns may be to keep every section in one piece (1.25 = a quarter, or two lines if more). */
    private const TOGETHER_SLACK = 1.25;

    /** News types that beat a Courier story for the lead when they are newer: a captured planet, a destroyed ship, a galaxy event. */
    public const BIG_TYPES = ['planet_capture', 'ship_destroyed', 'event'];

    /** The filter bar: query string => label. The keys are what the news page and the API take. */
    public const FILTERS = [
        '' => 'All',
        'source=journalist' => 'From the Courier',
        'source=system' => 'Wire reports',
        'type=combat' => 'Combat',
        'type=milestones' => 'Milestones',
        'type=events' => 'Events',
        'type=federation' => 'Federation',
    ];

    /**
     * The paper's sections, in the order they fill the columns. Every news type has a place: a type that is not listed
     * (an old or custom one) goes on the Front Page.
     */
    public const SECTIONS = [
        'front' => ['title' => 'Front Page', 'note' => 'The big stories of the day',
            'types' => ['journalist', 'retraction', 'planet_capture', 'planet_independence', 'planet_settled', 'lottery', 'self_destruct', 'event', 'round', 'announcement']],
        'obituaries' => ['title' => 'Obituaries', 'note' => 'Ships lost in the lanes',
            'types' => ['ship_destroyed']],
        'honours' => ['title' => 'Honours Board', 'note' => 'Milestones reached by captains and teams',
            'types' => ['trade_milestone', 'player_milestone', 'team_milestone']],
        'federation' => ['title' => 'Federation Bulletin', 'note' => 'Wanted notices and rulings',
            'types' => ['wanted', 'mismatch', 'protection']],
    ];

    /** The icon class of each news type (the stylesheets draw the icon): death, promotion, Federation notice; anything else is "big". */
    private const GLYPHS = [
        'ship_destroyed' => 'death',
        'trade_milestone' => 'promo', 'player_milestone' => 'promo', 'team_milestone' => 'promo',
        'wanted' => 'fed', 'mismatch' => 'fed', 'protection' => 'fed',
    ];

    /** What the tally counts, in the order it lists them: label for one and for several, and the news types it counts. */
    private const TALLY = [
        ['ship destroyed', 'ships destroyed', ['ship_destroyed']],
        ['planet captured', 'planets captured', ['planet_capture']],
        ['planet broke away', 'planets broke away', ['planet_independence']],
        ['planet settled', 'planets settled', ['planet_settled']],
        ['ship scuttled', 'ships scuttled', ['self_destruct']],
        ['lottery draw won', 'lottery draws won', ['lottery']],
        ['wanted notice', 'wanted notices', ['wanted']],
        ['milestone', 'milestones', ['trade_milestone', 'player_milestone', 'team_milestone']],
        ['galaxy event', 'galaxy events', ['event']],
        ['Courier story', 'Courier stories', ['journalist']],
        ['announcement', 'announcements', ['announcement']],
        ['round report', 'round reports', ['round']],
        ['Federation ruling', 'Federation rulings', ['mismatch', 'protection']],
        ['retraction', 'retractions', ['retraction']],
    ];

    /** The filter that is open, as a key of FILTERS. */
    public static function filterKey(?string $source, ?string $category): string
    {
        return $category ? 'type=' . $category : ($source ? 'source=' . $source : '');
    }

    /** The day asked for (?day=): 0 is today, 1 yesterday. Anything that is not a plain number is today; far past the data is capped. */
    public static function day(mixed $requested): int
    {
        if (!is_string($requested) || !ctype_digit($requested)) {
            return 0;
        }
        return strlen($requested) > 6 ? self::MAX_DAYS : min((int)$requested, self::MAX_DAYS);
    }

    /** Link to a day's paper: $filter is a key of FILTERS, $day 0 is today. */
    public static function url(string $filter, int $day): string
    {
        $parts = array_filter([$filter, $day > 0 ? 'day=' . $day : '']);
        return '/news' . ($parts ? '?' . implode('&', $parts) : '');
    }

    /** A story the Courier wrote (a retraction is the Courier's too, but it is never the lead). */
    private static function isCourier(array $item): bool
    {
        return ($item['source'] ?? 'system') === 'journalist';
    }

    private static function isStory(array $item): bool
    {
        return self::isCourier($item) && ($item['news_type'] ?? '') !== 'retraction';
    }

    /**
     * Which of the items (newest first) leads: the newest Courier story, unless a bigger event is newer than it; then
     * that event. With no Courier story the newest big event leads, then simply the newest item. Null for no items.
     */
    public static function leadIndex(array $items): ?int
    {
        $items = array_values($items);
        $courier = $big = null;
        foreach ($items as $i => $item) {
            if ($courier === null && self::isStory($item)) {
                $courier = $i;
            }
            if ($big === null && !self::isCourier($item) && in_array($item['news_type'] ?? '', self::BIG_TYPES, true)) {
                $big = $i;
            }
        }
        if ($courier !== null && ($big === null || $courier < $big)) {
            return $courier;
        }
        return $big ?? $courier ?? ($items ? 0 : null);
    }

    /** The section key of a news type. */
    public static function sectionOf(string $type): string
    {
        foreach (self::SECTIONS as $key => $section) {
            if (in_array($type, $section['types'], true)) {
                return $key;
            }
        }
        return 'front';
    }

    /** The icon class of a news type. */
    public static function glyphOf(string $type): string
    {
        return self::GLYPHS[$type] ?? 'big';
    }

    /**
     * The tally of a day's items by kind, in a fixed order, only the kinds that occurred.
     *
     * @return list<array{count: int, label: string}>
     */
    public static function tally(array $items): array
    {
        $byType = [];
        foreach ($items as $item) {
            $type = (string)($item['news_type'] ?? '');
            $byType[$type] = ($byType[$type] ?? 0) + 1;
        }
        $out = [];
        foreach (self::TALLY as [$one, $many, $types]) {
            $count = array_sum(array_map(static fn(string $t): int => $byType[$t] ?? 0, $types));
            if ($count > 0) {
                $out[] = ['count' => $count, 'label' => $count === 1 ? $one : $many];
            }
        }
        return $out;
    }

    /**
     * The names in a wire report's text, for the news types whose wording is known: the text as segments, each with a
     * flag that says whether it is a name. Null when the text is not recognised (the view then shows the headline and
     * the text as they are).
     *
     * @return ?list<array{0: string, 1: bool}>
     */
    public static function segments(array $item): ?array
    {
        $text = (string)($item['newstext'] ?? '');
        // type => [pattern, how the text is rebuilt: a number is a captured part (a name when flagged), a string is plain text]
        $patterns = [
            'ship_destroyed' => ['/^(.+) destroyed the ship of (.+)\.$/su', [[1, true], [' destroyed the ship of ', false], [2, true], ['.', false]]],
            'mismatch' => ['/^(.+) destroyed the far weaker ship of (.+)\. (The Federation notes the mismatch\.)$/su',
                [[1, true], [' destroyed the far weaker ship of ', false], [2, true], ['. ', false], [3, false]]],
            'planet_capture' => ['/^(.+) captured (.+)\.$/su', [[1, true], [' captured ', false], [2, true], ['.', false]]],
            'wanted' => ['/^(.+?) is now wanted by the Federation\. (Reason: .*)$/su', [[1, true], [' is now wanted by the Federation. ', false], [2, false]]],
            'protection' => ['/^(.+?) has outgrown newbie protection and can now be attacked\.$/su', [[1, true], [' has outgrown newbie protection and can now be attacked.', false]]],
        ];
        $type = (string)($item['news_type'] ?? '');
        if (self::isCourier($item) || !isset($patterns[$type]) || !preg_match($patterns[$type][0], $text, $m)) {
            return null;
        }
        $segments = [];
        foreach ($patterns[$type][1] as [$part, $isName]) {
            $segments[] = [is_int($part) ? (string)$m[$part] : $part, $isName];
        }
        return $segments;
    }

    /** Who did it and to whom ("Vex destroyed the ship of Rook." gives Vex, Rook), for ship_destroyed and planet_capture items. */
    private static function actors(array $item): ?array
    {
        if (!in_array($item['news_type'] ?? '', ['ship_destroyed', 'planet_capture'], true) || ($segments = self::segments($item)) === null) {
            return null;
        }
        return [$segments[0][0], $segments[2][0]];
    }

    /**
     * The entries of one section (newest first), one per item, except that a ship destroyed several times in the day
     * becomes one "was destroyed N times" entry and a captain who took several planets becomes one "captured N
     * planets" entry, each with the single stories to unfold. A group entry has the name it is about ("name"), the
     * others in it in the order they struck ("others": the killers, or the planets taken), and its "items".
     *
     * @return list<array<string, mixed>>
     */
    private static function entries(array $items): array
    {
        // The group a destroyed ship or a capture belongs to: by the victim for a death, by the captor for a capture.
        $keyOf = static function (array $item): ?array {
            $who = self::actors($item);
            if ($who === null) {
                return null;
            }
            $death = $item['news_type'] === 'ship_destroyed';
            return [$item['news_type'] . ':' . mb_strtolower($who[$death ? 1 : 0]), $who[$death ? 1 : 0], $who[$death ? 0 : 1]];
        };
        $counts = [];
        foreach ($items as $item) {
            if (($group = $keyOf($item)) !== null) {
                $counts[$group[0]] = ($counts[$group[0]] ?? 0) + 1;
            }
        }
        $entries = [];
        $at = [];
        foreach ($items as $item) {
            $type = (string)($item['news_type'] ?? '');
            $group = $keyOf($item);
            if ($group !== null && $counts[$group[0]] > 1) {
                [$key, $name, $other] = $group;
                if (!isset($at[$key])) {
                    $at[$key] = count($entries);
                    $entries[] = ['type' => $type === 'ship_destroyed' ? 'deaths' : 'captures', 'glyph' => self::glyphOf($type),
                        'name' => $name, 'others' => [], 'items' => []];
                }
                $entries[$at[$key]]['items'][] = $item;
                $entries[$at[$key]]['others'][] = $other;
                continue;
            }
            $entries[] = ['type' => self::isCourier($item) ? 'story' : 'line', 'glyph' => self::glyphOf($type), 'item' => $item];
        }
        // Inside a group the oldest comes first, and each name is listed once, in the order they struck.
        foreach ($entries as &$entry) {
            if (isset($entry['items'])) {
                $entry['items'] = array_reverse($entry['items']);
                $entry['others'] = array_values(array_unique(array_reverse($entry['others'])));
                $entry['count'] = count($entry['items']);
            }
        }
        return $entries;
    }

    /**
     * One day's news as a paper: the lead, the sections (only the ones with news), the tally and the number of
     * happenings. $items is the day's news, newest first.
     *
     * @return array{lead: ?array, sections: list<array<string, mixed>>, tally: list<array{count: int, label: string}>, total: int}
     */
    public static function paper(array $items): array
    {
        $items = array_values($items);
        $rest = $items;
        $lead = null;
        if (($index = self::leadIndex($items)) !== null) {
            $lead = $items[$index];
            unset($rest[$index]);
        }
        $bySection = [];
        foreach ($rest as $item) {
            $bySection[self::sectionOf((string)($item['news_type'] ?? ''))][] = $item;
        }
        $sections = [];
        foreach (self::SECTIONS as $key => $section) {
            if (!empty($bySection[$key])) {
                $sections[] = ['key' => $key, 'title' => $section['title'], 'note' => $section['note'], 'cont' => false,
                    'entries' => self::entries($bySection[$key])];
            }
        }
        return ['lead' => $lead, 'sections' => $sections, 'tally' => self::tally($items), 'total' => count($items)];
    }

    /** How much room an entry takes in a column: a Courier story is long, everything else is a line or two. */
    private static function weight(array $entry): int
    {
        return $entry['type'] === 'story' ? 4 : 1;
    }

    /**
     * Spreads the sections over the columns, in order, so that every column is used and no column is much taller than
     * the rest. A section stays in one piece when it fits a column; one that is longer goes on in the next column,
     * headed "(cont'd)". The columns' height is the smallest that lets the whole paper in: it is tried from an even
     * share upward until the sections pack into the columns. Sections no taller than an even share plus the slack are
     * never split, as long as that fills every column; if no height up to there does, any section may be split (never
     * leaving a lone line behind) so the columns come out level. A quiet day stays in one column.
     *
     * @param list<array<string, mixed>> $sections as paper() returns them
     * @return list<list<array<string, mixed>>> the columns that have something in them, each a list of section blocks
     */
    public static function columns(array $sections, int $count = self::COLUMNS): array
    {
        $count = max(1, $count);
        $sections = array_values($sections);
        $sizes = array_map(static fn(array $s): array => array_map([self::class, 'weight'], $s['entries']), $sections);
        $total = array_sum(array_map(static fn(array $s): int => 1 + array_sum($s), $sizes));
        $start = $total <= self::ONE_COLUMN_WEIGHT ? $total : max(self::MIN_COLUMN_WEIGHT, (int)ceil($total / $count));
        $limit = max($start + 2, (int)ceil($start * self::TOGETHER_SLACK));
        $need = $total <= self::ONE_COLUMN_WEIGHT ? 1 : $count;
        $plan = null;
        for ($height = $start; $plan === null && $height <= $limit; $height++) {
            $plan = self::pack($sizes, $height, $count, $limit);
            if ($plan !== null && count($plan) < $need) {
                $plan = null;   // short columns are only right for a quiet day
            }
        }
        for ($height = $start; $plan === null; $height++) {
            $plan = self::pack($sizes, $height, $count, 0);
        }
        $columns = [];
        foreach ($plan as $c => $pieces) {
            foreach ($pieces as [$i, $from, $to]) {
                $section = $sections[$i];
                $columns[$c][] = ['key' => $section['key'], 'title' => $section['title'], 'note' => $from > 0 ? null : $section['note'],
                    'cont' => $from > 0, 'entries' => array_slice($section['entries'], $from, $to - $from)];
            }
        }
        return array_values($columns);
    }

    /**
     * Tries to lay the sections out in at most $count columns of $height. Each section is a heading (weight 1) and its
     * entries. A section goes in whole when it fits what is left of the column; otherwise one of at most $keep
     * starts a fresh column (it is never split), and any other is split where the column is full. A split never
     * leaves a single line at the foot of a column. Each continued part has its own heading, which counts.
     *
     * @param list<list<int>> $sizes the entry weights of each section
     * @return ?list<list<array{int, int, int}>> per column the [section, first entry, end entry) pieces, or null when they do not fit
     */
    private static function pack(array $sizes, int $height, int $count, int $keep): ?array
    {
        $plan = [];
        $c = 0;
        $used = 0;
        foreach ($sizes as $i => $weights) {
            $from = 0;
            $n = count($weights);
            while ($from < $n) {
                $room = $height - $used;
                $rest = 1 + array_sum(array_slice($weights, $from));
                $to = $from;
                if ($rest <= $room) {
                    $to = $n;
                } elseif ($from === 0 && $rest <= $keep) {
                    if ($used === 0) {
                        return null;   // a section that must stay whole is taller than the column
                    }
                } else {
                    $weight = 1;
                    while ($to < $n && $weight + $weights[$to] <= $room) {
                        $weight += $weights[$to++];
                    }
                    if ($to - $from < min(2, $n - $from) && $used > 0) {
                        $to = $from;
                    } elseif ($to === $from) {
                        $to = $from + 1;   // a column too low for even one entry still takes one, so the loop ends
                    }
                }
                if ($to > $from) {
                    $plan[$c][] = [$i, $from, $to];
                    $used += 1 + array_sum(array_slice($weights, $from, $to - $from));
                    $from = $to;
                }
                if ($from < $n) {
                    if (++$c >= $count) {
                        return null;
                    }
                    $used = 0;
                }
            }
        }
        return $plan;
    }

    /** "Ann, Bo and Cy" for the names in a list (a single name stays as it is). */
    public static function nameList(array $names): string
    {
        $names = array_values($names);
        if (count($names) < 2) {
            return (string)($names[0] ?? '');
        }
        return implode(', ', array_slice($names, 0, -1)) . ' and ' . end($names);
    }

    /** The masthead's line under the name: only the day's count, "31 happenings" (no calendar date; stories carry the GSD). */
    public static function dateLine(int $happenings): string
    {
        return $happenings . ($happenings === 1 ? ' happening' : ' happenings');
    }

    /** The edition label: today's, yesterday's, or a back edition of an earlier day. */
    public static function edition(int $day): string
    {
        return match (true) {
            $day <= 0 => "Today's edition",
            $day === 1 => "Yesterday's edition",
            default => "Back edition, $day days ago",
        };
    }

    /**
     * The game's own date for the strip: the round and its day ("Round 3, Blitz · Day 5"). Null without a running
     * round, or for a day before the round began. $round carries id, label and started ('Y-m-d' or a timestamp).
     */
    public static function roundLine(?array $round, string $day): ?string
    {
        if ($round === null || !isset($round['id'])) {
            return null;
        }
        $line = 'Round ' . (int)$round['id'] . (!empty($round['label']) ? ', ' . $round['label'] : '');
        if (empty($round['started'])) {
            return $line;
        }
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', substr((string)$round['started'], 0, 10));
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($from === false || $at === false) {
            return $line;
        }
        $number = (int)$from->diff($at)->format('%r%a') + 1;
        return $number >= 1 ? $line . ' · Day ' . $number : null;
    }

    /**
     * A story's text as a standfirst (its first sentence) and the paragraphs that follow. A single sentence is all
     * body, so it is not shown twice.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function split(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['', []];
        }
        $parts = preg_split('/(?<=[.!?])\s+/', $text, 2) ?: [$text];
        if (count($parts) < 2) {
            return ['', self::paragraphs($text)];
        }
        return [$parts[0], self::paragraphs($parts[1])];
    }

    /**
     * A text as its paragraphs (split at blank lines).
     *
     * @return list<string>
     */
    public static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $text) ?: []), static fn(string $p): bool => $p !== ''));
    }

    /**
     * A story's text as segments, each with a flag that says whether it is the NPC marker the Courier puts after a
     * non-player captain (NewsService::NPC_MARKER): the view draws that one as a small tag.
     *
     * @return list<array{0: string, 1: bool}>
     */
    public static function withMarkers(string $text): array
    {
        $parts = explode(NewsService::NPC_MARKER, $text);
        $segments = [];
        foreach ($parts as $i => $part) {
            if ($i > 0) {
                $segments[] = [NewsService::NPC_MARKER, true];
            }
            if ($part !== '') {
                $segments[] = [$part, false];
            }
        }
        return $segments;
    }

    /** The reporter's name without a team tag, for a Courier story; null for wire reports, retractions and unsigned stories. */
    public static function byline(array $item): ?string
    {
        if (!self::isStory($item) || empty($item['byline'])) {
            return null;
        }
        $name = trim((string)preg_replace('/^\[[^\]]*\]\s*/', '', (string)$item['byline']));
        return $name !== '' ? $name : null;
    }
}
