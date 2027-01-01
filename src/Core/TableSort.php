<?php

declare(strict_types=1);

namespace BNT\Core;

/**
 * Sorting a list on the server by a clicked column header (issue #283), for lists that are paged or capped, where a
 * sort in the browser would only reorder the rows on screen. The page names its sortable columns once, as a whitelist
 * from a short key to a fixed SQL expression; the visitor's ?sort=<key>&dir=asc|desc only ever picks from it, so nothing
 * typed reaches the query. An unknown key or direction falls back to the list's own order.
 *
 *   $sort = TableSort::fromQuery($_GET, ['name' => 'lower(name)', 'credits' => 'credits'], 'name', 'asc', 'id');
 *   $rows = $db->fetchAll('SELECT ... ' . $sort->orderBy() . ' LIMIT 25');
 *   // in the view: $sort->header('Credits', 'credits', '/admin/things', ['search' => $q])
 *   //              $sort->url('/admin/things', ['search' => $q, 'page' => 2])
 */
final class TableSort
{
    /** @param array<string, string> $columns key => SQL expression; written in code, never taken from the request */
    private function __construct(
        private array $columns,
        private string $key,
        private string $dir,
        private string $defaultKey,
        private string $defaultDir,
        private string $tieBreak,
    ) {
    }

    /**
     * @param array<string, mixed> $query the request's query string ($_GET)
     * @param array<string, string> $columns key => SQL expression for every column that may be sorted
     * @param string $tieBreak SQL that settles equal rows (for example the primary key), so paging never repeats or skips a row
     */
    public static function fromQuery(array $query, array $columns, string $defaultKey, string $defaultDir = 'asc', string $tieBreak = ''): self
    {
        if (!isset($columns[$defaultKey])) {
            throw new \InvalidArgumentException("Unknown default sort column $defaultKey");
        }
        $defaultDir = $defaultDir === 'desc' ? 'desc' : 'asc';
        $key = $query['sort'] ?? null;
        $dir = $query['dir'] ?? null;
        if (!is_string($key) || !array_key_exists($key, $columns)) {
            return new self($columns, $defaultKey, $defaultDir, $defaultKey, $defaultDir, $tieBreak);
        }
        $dir = is_string($dir) ? strtolower($dir) : '';
        if ($dir !== 'asc' && $dir !== 'desc') {
            $dir = $key === $defaultKey ? $defaultDir : 'asc';
        }
        return new self($columns, $key, $dir, $defaultKey, $defaultDir, $tieBreak);
    }

    public function key(): string
    {
        return $this->key;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** The ORDER BY clause: the chosen column (empty values last, either way), then the tie-break. */
    public function orderBy(): string
    {
        $sql = 'ORDER BY ' . $this->columns[$this->key] . ' ' . ($this->dir === 'desc' ? 'DESC' : 'ASC') . ' NULLS LAST';
        return $this->tieBreak !== '' ? $sql . ', ' . $this->tieBreak : $sql;
    }

    /** The sort as query parameters: nothing while the list is in its own order, so plain links stay plain. */
    public function params(): array
    {
        if ($this->key === $this->defaultKey && $this->dir === $this->defaultDir) {
            return [];
        }
        return ['sort' => $this->key, 'dir' => $this->dir];
    }

    /**
     * A link on the page that keeps the current sort, for paging and other links. Empty values are left out.
     * @param array<string, mixed> $params the page's other parameters (search, page ...)
     */
    public function url(string $path, array $params = []): string
    {
        return self::build($path, $params + $this->params());
    }

    /**
     * The <th> of a sortable column: a link that sorts by it, or reverses the order when it already does, with aria-sort
     * on the active one. It goes back to the first page; other parameters (search ...) are kept. A key outside the
     * whitelist gives a plain header.
     * @param array<string, mixed> $params the page's parameters to keep (search ...), without page
     * @param array<string, string> $attributes more attributes for the <th>, such as style
     */
    public function header(string $label, string $key, string $path, array $params = [], array $attributes = []): string
    {
        $extra = '';
        foreach ($attributes as $name => $value) {
            $extra .= ' ' . htmlspecialchars($name, ENT_QUOTES) . '="' . htmlspecialchars($value, ENT_QUOTES) . '"';
        }
        return '<th scope="col"' . $this->ariaSort($key) . $extra . '>' . $this->link($label, $key, $path, $params) . '</th>';
    }

    /** The aria-sort attribute (with a leading space) for the column now sorted by, or '' for any other column. */
    public function ariaSort(string $key): string
    {
        if ($key !== $this->key || !array_key_exists($key, $this->columns)) {
            return '';
        }
        return ' aria-sort="' . ($this->dir === 'asc' ? 'ascending' : 'descending') . '"';
    }

    /**
     * What goes inside a sortable column's <th>, for views that write the <th> themselves: the sort link, or just the
     * label when the key is not in the whitelist.
     * @param array<string, mixed> $params the page's parameters to keep (search ...), without page
     */
    public function link(string $label, string $key, string $path, array $params = []): string
    {
        $text = htmlspecialchars($label, ENT_QUOTES);
        if (!array_key_exists($key, $this->columns)) {
            return $text;
        }
        $next = $key === $this->key && $this->dir === 'asc' ? 'desc' : 'asc';
        $href = self::build($path, $params + ['sort' => $key, 'dir' => $next]);
        return '<a class="sort-link" href="' . htmlspecialchars($href, ENT_QUOTES) . '">' . $text . '</a>';
    }

    /** @param array<string, mixed> $params */
    private static function build(string $path, array $params): string
    {
        $params = array_filter($params, static fn($v) => $v !== null && $v !== '' && $v !== false);
        return $params === [] ? $path : $path . '?' . http_build_query($params);
    }
}
