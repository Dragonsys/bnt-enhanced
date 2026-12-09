<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * A small Markdown-to-HTML renderer for the game's own documents (shown at /help). It covers what those documents use:
 * headings (with GitHub-style ids, so #anchors keep working), paragraphs, bulleted and numbered lists (one level of
 * nesting, indented continuation lines), tables, ``` code blocks, horizontal rules, **bold**, *italic*, `code` and
 * [links](...). All text is escaped first, so a document cannot inject HTML.
 */
class MarkdownRenderer
{
    /** @param \Closure(string):?string|null $linkMap maps a link target to the href to use (null: show the text only) */
    public function __construct(private ?\Closure $linkMap = null) {}

    public function render(string $markdown): string
    {
        $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $markdown));
        $html = [];
        $paragraph = [];
        $list = null;   // ['tag' => ul|ol, 'items' => list<array{text: string, sub: ?array{tag: string, items: list<string>}}>]
        $table = [];
        $code = null;   // lines of an open ``` block
        $fenceIndent = 0;
        $ids = [];      // heading ids used so far: repeats get -1, -2, ... as on GitHub

        $flushParagraph = function () use (&$paragraph, &$html) {
            if ($paragraph) {
                $html[] = '<p>' . $this->inline(implode(' ', $paragraph)) . '</p>';
                $paragraph = [];
            }
        };
        $flushList = function () use (&$list, &$html) {
            if ($list) {
                $html[] = $this->listHtml($list);
                $list = null;
            }
        };
        $flushTable = function () use (&$table, &$html) {
            if ($table) {
                $html[] = $this->table($table);
                $table = [];
            }
        };
        $flush = function () use ($flushParagraph, $flushList, $flushTable) {
            $flushParagraph();
            $flushList();
            $flushTable();
        };

        foreach ($lines as $line) {
            if ($code !== null) {
                if (preg_match('/^\s*```\s*$/', $line)) {
                    $html[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>';
                    $code = null;
                } else {
                    $code[] = preg_replace('/^ {0,' . $fenceIndent . '}/', '', $line) ?? $line;
                }
                continue;
            }
            if (preg_match('/^(\s*)```/', $line, $m)) {
                $flush();
                $code = [];
                $fenceIndent = strlen($m[1]);
                continue;
            }
            if (trim($line) === '') {
                $flushParagraph();
                $flushTable();
                continue;   // a blank line inside a list keeps the list open; anything else closes it
            }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flush();
                $level = strlen($m[1]);
                $id = self::slug($m[2]);
                $n = $ids[$id] = isset($ids[$id]) ? $ids[$id] + 1 : 0;
                $html[] = sprintf('<h%d id="%s">%s</h%d>', $level, $n ? "$id-$n" : $id, $this->inline($m[2]), $level);
                continue;
            }
            if (preg_match('/^ {0,3}([-*_])(\s*\1){2,}\s*$/', $line)) {
                $flush();
                $html[] = '<hr>';
                continue;
            }
            if (str_starts_with(ltrim($line), '|')) {
                $flushParagraph();
                $flushList();
                $table[] = trim($line);
                continue;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $m)) {
                $flushParagraph();
                $flushTable();
                $tag = ctype_digit($m[2][0]) ? 'ol' : 'ul';
                if (strlen($m[1]) >= 2 && $list) {   // a nested item belongs to the last top-level item
                    $last = &$list['items'][count($list['items']) - 1];
                    $last['sub'] ??= ['tag' => $tag, 'items' => []];
                    $last['sub']['items'][] = $m[3];
                    unset($last);
                    continue;
                }
                if ($list && $list['tag'] !== $tag) {
                    $flushList();
                }
                $list ??= ['tag' => $tag, 'items' => []];
                $list['items'][] = ['text' => $m[3], 'sub' => null];
                continue;
            }
            if ($list && preg_match('/^\s+\S/', $line)) {   // continuation of the last item (or of its last sub-item)
                $last = &$list['items'][count($list['items']) - 1];
                if ($last['sub']) {
                    $last['sub']['items'][count($last['sub']['items']) - 1] .= ' ' . trim($line);
                } else {
                    $last['text'] .= ' ' . trim($line);
                }
                unset($last);
                continue;
            }
            $flushList();
            $flushTable();
            $paragraph[] = trim($line);
        }
        if ($code !== null) {
            $html[] = '<pre><code>' . htmlspecialchars(implode("\n", $code), ENT_QUOTES) . '</code></pre>';
        }
        $flush();
        return implode("\n", $html) . "\n";
    }

    /** @param array{tag: string, items: list<array{text: string, sub: ?array}>} $list */
    private function listHtml(array $list): string
    {
        $out = '';
        foreach ($list['items'] as $item) {
            $sub = '';
            if ($item['sub']) {
                $sub = '<' . $item['sub']['tag'] . '>'
                    . implode('', array_map(fn($s) => '<li>' . $this->inline($s) . '</li>', $item['sub']['items']))
                    . '</' . $item['sub']['tag'] . '>';
            }
            $out .= '<li>' . $this->inline($item['text']) . $sub . '</li>';
        }
        return '<' . $list['tag'] . '>' . $out . '</' . $list['tag'] . '>';
    }

    /** GitHub's heading anchors: lower case, punctuation dropped, spaces to hyphens. */
    public static function slug(string $heading): string
    {
        $text = strtolower(strip_tags(preg_replace('/[`*_]|\[([^\]]*)\]\([^)]*\)/', '$1', $heading) ?? $heading));
        $text = preg_replace('/[^\p{L}\p{N} \-]/u', '', $text) ?? $text;
        return str_replace(' ', '-', trim($text));
    }

    /** @param list<string> $rows */
    private function table(array $rows): string
    {
        $cells = fn(string $row) => array_map('trim', explode('|', trim(trim($row), '|')));
        $head = $cells(array_shift($rows));
        if ($rows && preg_match('/^\|?[\s:|-]+\|?$/', $rows[0])) {
            array_shift($rows);   // the --- separator
        }
        $out = '<table><thead><tr>' . implode('', array_map(fn($c) => '<th>' . $this->inline($c) . '</th>', $head)) . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $out .= '<tr>' . implode('', array_map(fn($c) => '<td>' . $this->inline($c) . '</td>', $cells($row))) . '</tr>';
        }
        return $out . '</tbody></table>';
    }

    private function inline(string $text): string
    {
        // Code spans first, so nothing inside them is formatted; they come back after the rest.
        $codes = [];
        $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codes) {
            $codes[] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES) . '</code>';
            return "\x00" . (count($codes) - 1) . "\x00";
        }, $text) ?? $text;
        $text = htmlspecialchars($text, ENT_QUOTES);
        $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function ($m) {
            $target = html_entity_decode($m[2], ENT_QUOTES);
            $href = $this->linkMap ? ($this->linkMap)($target) : $target;
            if ($href === null || !preg_match('~^(#|/|https?://)~', $href)) {
                return $m[1];
            }
            $external = str_starts_with($href, 'http');
            return '<a href="' . htmlspecialchars($href, ENT_QUOTES) . '"' . ($external ? ' rel="noopener"' : '') . '>' . $m[1] . '</a>';
        }, $text) ?? $text;
        $text = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $text) ?? $text;
        $text = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $text) ?? $text;
        // Single quotes, so PCRE reads \x00 itself: PHP 8.1 rejects a pattern that contains a raw NUL byte.
        return preg_replace_callback('/\x00(\d+)\x00/', fn($m) => $codes[(int)$m[1]], $text) ?? $text;
    }
}
