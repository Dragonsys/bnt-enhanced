<?php

declare(strict_types=1);

namespace BNT\Services;

/**
 * A small Markdown-to-HTML renderer for the game's own documents (the Player Guide at /help). It covers what those
 * documents use: headings (with GitHub-style ids, so #anchors keep working), paragraphs, bulleted and numbered lists
 * (with indented continuation lines), tables, **bold**, *italic*, `code` and [links](...). All text is escaped first,
 * so a document cannot inject HTML.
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
        $list = null;   // ['tag' => ul|ol, 'items' => list<string>]
        $table = [];

        $flushParagraph = function () use (&$paragraph, &$html) {
            if ($paragraph) {
                $html[] = '<p>' . $this->inline(implode(' ', $paragraph)) . '</p>';
                $paragraph = [];
            }
        };
        $flushList = function () use (&$list, &$html) {
            if ($list) {
                $items = array_map(fn($i) => '<li>' . $this->inline($i) . '</li>', $list['items']);
                $html[] = '<' . $list['tag'] . '>' . implode('', $items) . '</' . $list['tag'] . '>';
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
            if (trim($line) === '') {
                $flush();
                continue;
            }
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m)) {
                $flush();
                $level = strlen($m[1]);
                $html[] = sprintf('<h%d id="%s">%s</h%d>', $level, self::slug($m[2]), $this->inline($m[2]), $level);
                continue;
            }
            if (str_starts_with(ltrim($line), '|')) {
                $flushParagraph();
                $flushList();
                $table[] = trim($line);
                continue;
            }
            if (preg_match('/^(\s*)([-*+]|\d+[.)])\s+(.*)$/', $line, $m) && strlen($m[1]) < 2) {
                $flushParagraph();
                $flushTable();
                $tag = ctype_digit($m[2][0]) ? 'ol' : 'ul';
                if ($list && $list['tag'] !== $tag) {
                    $flushList();
                }
                $list ??= ['tag' => $tag, 'items' => []];
                $list['items'][] = $m[3];
                continue;
            }
            if ($list && preg_match('/^\s+\S/', $line)) {
                $list['items'][count($list['items']) - 1] .= ' ' . trim($line);   // continuation of the last item
                continue;
            }
            $flushList();
            $flushTable();
            $paragraph[] = trim($line);
        }
        $flush();
        return implode("\n", $html) . "\n";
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
        return preg_replace_callback("/\x00(\d+)\x00/", fn($m) => $codes[(int)$m[1]], $text) ?? $text;
    }
}
