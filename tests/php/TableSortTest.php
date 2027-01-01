<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Html;
use BNT\Core\TableSort;

/** The server-side sort behind the clickable column headers (issue #283): a whitelist, never the visitor's text. */
final class TableSortTest extends TestCase
{
    private const COLUMNS = ['name' => 'lower(name)', 'credits' => 'credits', 'seen' => 'last_seen'];

    private function sort(array $query): TableSort
    {
        return TableSort::fromQuery($query, self::COLUMNS, 'seen', 'desc', 'id');
    }

    public function testNoQueryKeepsTheListsOwnOrder(): void
    {
        $s = $this->sort([]);
        $this->assertSame('seen', $s->key());
        $this->assertSame('desc', $s->dir());
        $this->assertSame('ORDER BY last_seen DESC NULLS LAST, id', $s->orderBy());
        $this->assertSame([], $s->params(), 'the default order needs nothing in the address');
    }

    public function testAKnownColumnSortsInTheAskedDirection(): void
    {
        $s = $this->sort(['sort' => 'credits', 'dir' => 'desc']);
        $this->assertSame('ORDER BY credits DESC NULLS LAST, id', $s->orderBy());
        $this->assertSame(['sort' => 'credits', 'dir' => 'desc'], $s->params());
        $this->assertSame('ORDER BY lower(name) ASC NULLS LAST, id', $this->sort(['sort' => 'name', 'dir' => 'ASC'])->orderBy(), 'the direction is not case sensitive');
    }

    public function testAColumnWithoutADirectionRunsUpwardsExceptTheDefaultColumn(): void
    {
        $this->assertSame('asc', $this->sort(['sort' => 'name'])->dir());
        $this->assertSame('desc', $this->sort(['sort' => 'seen'])->dir());
        $this->assertSame('asc', $this->sort(['sort' => 'name', 'dir' => 'sideways'])->dir(), 'a bad direction is ignored');
    }

    public function testBadInputFallsBackToTheDefaultAndNeverReachesTheQuery(): void
    {
        foreach (['sort' => ['x' => 'credits'], 'dir' => ['asc']] as $k => $v) {
            $this->assertSame('seen', $this->sort([$k => $v])->key(), "$k as an array");
        }
        foreach (['nope', '', 'credits; DROP TABLE ships', 'name) --', '1', 'LOWER(NAME)', '__proto__'] as $bad) {
            $s = $this->sort(['sort' => $bad, 'dir' => 'desc; DELETE']);
            $this->assertSame('ORDER BY last_seen DESC NULLS LAST, id', $s->orderBy(), "bad key '$bad'");
            $this->assertNotContains('DROP', $s->orderBy());
        }
        $threw = false;
        try {
            TableSort::fromQuery([], self::COLUMNS, 'missing');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a default column that is not in the whitelist is a coding mistake');
    }

    public function testLinksKeepTheSortAndOtherParameters(): void
    {
        $s = $this->sort(['sort' => 'name', 'dir' => 'desc']);
        $this->assertSame('/list?search=ann&page=2&sort=name&dir=desc', $s->url('/list', ['search' => 'ann', 'page' => 2]));
        $this->assertSame('/list?page=3&sort=name&dir=desc', $s->url('/list', ['search' => '', 'page' => 3]), 'empty parameters are left out');
        $this->assertSame('/list?page=2', $this->sort([])->url('/list', ['page' => 2]));
        $this->assertSame('/list', $this->sort([])->url('/list'));
    }

    public function testHeadersLinkToTheOtherDirectionAndMarkTheActiveColumn(): void
    {
        $s = $this->sort(['sort' => 'name', 'dir' => 'asc']);
        $active = $s->header('Name', 'name', '/list', ['search' => 'a b']);
        $this->assertContains('aria-sort="ascending"', $active);
        $this->assertContains('href="/list?search=a+b&amp;sort=name&amp;dir=desc"', $active, 'a second click reverses');
        $other = $s->header('Credits', 'credits', '/list');
        $this->assertNotContains('aria-sort', $other);
        $this->assertContains('href="/list?sort=credits&amp;dir=asc"', $other);
        $this->assertContains('scope="col"', $other);
        $this->assertContains('aria-sort="descending"', $this->sort([])->header('Seen', 'seen', '/list'), 'the default column is marked too');
        $this->assertContains('href="/list?sort=seen&amp;dir=asc"', $this->sort([])->header('Seen', 'seen', '/list'));
        $this->assertSame('<th scope="col" style="width: 5px;">Plain</th>', $s->header('Plain', 'unlisted', '/list', [], ['style' => 'width: 5px;']), 'a column outside the whitelist is plain');
        $this->assertContains('&lt;b&gt;', $s->header('<b>', 'name', '/list'), 'the label is escaped');
    }

    public function testViewsCanWriteTheirOwnHeaderCells(): void
    {
        $s = $this->sort(['sort' => 'name', 'dir' => 'desc']);
        $this->assertSame(' aria-sort="descending"', $s->ariaSort('name'));
        $this->assertSame('', $s->ariaSort('credits'));
        $this->assertSame('', $s->ariaSort('unlisted'));
        $this->assertSame('<a class="sort-link" href="/list?sort=name&amp;dir=asc">Name</a>', $s->link('Name', 'name', '/list'));
        $this->assertSame('Plain &amp; simple', $s->link('Plain & simple', 'unlisted', '/list'));
    }

    public function testTheSortScriptTagIsWrittenOncePerPage(): void
    {
        $first = Html::sortableScript();
        $this->assertContains('src="/assets/js/sortable.js', $first);
        $this->assertContains('defer', $first);
        $this->assertSame('', Html::sortableScript(), 'a second table on the page does not load it again');
    }
}
