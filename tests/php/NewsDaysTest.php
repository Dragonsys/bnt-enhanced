<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\News;

/**
 * Issue #184: the news page is one day's paper. The model reads a day's published news and finds the nearest day
 * with news before and after it, so the "Previous news" and "Newer news" links skip empty days.
 */
final class NewsDaysTest extends DbTestCase
{
    /** A news row $days days and $hours hours ago (the stamp is the database's own clock). */
    private function story(string $headline, int $days, int $hours = 0, string $source = 'system', string $type = 'trade_milestone', string $status = 'published'): void
    {
        $this->db()->execute(
            "INSERT INTO news (headline, newstext, user_id, news_type, source, status, date)
             VALUES (:h, 'x', NULL, :t, :s, :st, CURRENT_DATE - CAST(:d AS INTEGER) + CAST(:hr AS INTEGER) * interval '1 hour')",
            ['h' => $headline, 't' => $type, 's' => $source, 'st' => $status, 'd' => $days, 'hr' => 12 + $hours]
        );
    }

    public function testDayNamesTheDateThatManyDaysBack(): void
    {
        $news = new News($this->db());
        $today = (string)$this->db()->fetchOne("SELECT to_char(CURRENT_DATE, 'YYYY-MM-DD') AS d")['d'];
        $this->assertSame($today, $news->day(0));
        $this->assertSame((string)$this->db()->fetchOne("SELECT to_char(CURRENT_DATE - 3, 'YYYY-MM-DD') AS d")['d'], $news->day(3));
        $this->assertSame($today, $news->day(-5), 'never into the future');
    }

    public function testForDayReadsOnlyThatDaysPublishedNews(): void
    {
        $this->db()->execute('DELETE FROM news');
        $news = new News($this->db());
        $this->story('Today early', 0, -4);
        $this->story('Today late', 0, 3);
        $this->story('Yesterday', 1);
        $this->story('Two days ago', 2);
        $this->story('Held back', 0, 0, 'system', 'trade_milestone', 'pending_review');
        $this->story('Courier today', 0, 1, 'journalist', 'journalist');
        $this->story('Captured today', 0, 2, 'system', 'planet_capture');

        $this->assertSame(['Today late', 'Captured today', 'Courier today', 'Today early'], array_column($news->forDay($news->day(0)), 'headline'), 'newest first, published only');
        $this->assertSame(['Yesterday'], array_column($news->forDay($news->day(1)), 'headline'));
        $this->assertSame([], $news->forDay($news->day(3)), 'an empty day');
        $this->assertSame(['Courier today'], array_column($news->forDay($news->day(0), 'journalist'), 'headline'), 'the source filter holds');
        $this->assertSame(['Captured today'], array_column($news->forDay($news->day(0), null, 'combat'), 'headline'), 'the category filter holds');
        $this->assertSame(['Today late', 'Today early'], array_column($news->forDay($news->day(0), null, 'milestones'), 'headline'));
    }

    public function testTheNeighbouringDaysSkipDaysWithoutNews(): void
    {
        $this->db()->execute('DELETE FROM news');
        $news = new News($this->db());
        $this->story('Now', 0);
        $this->story('Four days ago', 4);
        $this->story('Four days ago too', 4, 2);
        $this->story('Nine days ago', 9, 0, 'journalist', 'journalist');
        $this->story('Held back', 6, 0, 'system', 'trade_milestone', 'pending_review');

        $this->assertSame(4, $news->neighbour($news->day(0), true), 'the nearest older day with news');
        $this->assertSame(9, $news->neighbour($news->day(4), true));
        $this->assertSame(9, $news->neighbour($news->day(7), true), 'from an empty day too, and an unpublished item does not count');
        $this->assertNull($news->neighbour($news->day(9), true), 'nothing older');
        $this->assertSame(4, $news->neighbour($news->day(9), false));
        $this->assertSame(0, $news->neighbour($news->day(4), false));
        $this->assertSame(4, $news->neighbour($news->day(7), false));
        $this->assertNull($news->neighbour($news->day(0), false), 'nothing newer than today');
        $this->assertSame(9, $news->neighbour($news->day(5), true, 'journalist'), 'filters apply to the neighbours');
        $this->assertNull($news->neighbour($news->day(0), true, null, 'combat'));
    }
}
