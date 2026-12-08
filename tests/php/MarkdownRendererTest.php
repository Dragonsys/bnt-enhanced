<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\MarkdownRenderer;

/** The small Markdown renderer behind /help: the parts of the Player Guide's Markdown it needs, always escaped. */
class MarkdownRendererTest extends TestCase
{
    public function testHeadingsGetGitHubStyleAnchors(): void
    {
        $this->assertSame('the-law-alignment-wanted-and-bounties', MarkdownRenderer::slug('The law: alignment, Wanted and bounties'));
        $this->assertSame('ship-types', MarkdownRenderer::slug('`Ship` types'));
        $html = (new MarkdownRenderer())->render("# Title\n\n## Getting started\n");
        $this->assertContains('<h1 id="title">Title</h1>', $html);
        $this->assertContains('<h2 id="getting-started">Getting started</h2>', $html);
    }

    public function testParagraphsListsAndTables(): void
    {
        $md = "One line\nand the next.\n\n- first\n  carried on\n- **second**\n\n1. one\n2. two\n\n| Ship | Holds |\n|---|---|\n| Scout | `10` |\n";
        $html = (new MarkdownRenderer())->render($md);
        $this->assertContains('<p>One line and the next.</p>', $html);
        $this->assertContains('<ul><li>first carried on</li><li><strong>second</strong></li></ul>', $html);
        $this->assertContains('<ol><li>one</li><li>two</li></ol>', $html);
        $this->assertContains('<thead><tr><th>Ship</th><th>Holds</th></tr></thead>', $html);
        $this->assertContains('<tr><td>Scout</td><td><code>10</code></td></tr>', $html);
        $this->assertNotContains('---', $html);
    }

    public function testCodeBlocksRulesAndNestedLists(): void
    {
        $md = "```bash\n  php scripts/x.php --flag <arg>\n**not bold**\n```\n\n---\n\n- top\n  - inner one\n    more\n  - inner two\n- next\n\n## Same\n\n## Same\n";
        $html = (new MarkdownRenderer())->render($md);
        $this->assertContains("<pre><code>  php scripts/x.php --flag &lt;arg&gt;\n**not bold**</code></pre>", $html);
        $this->assertContains('<hr>', $html);
        $this->assertContains('<ul><li>top<ul><li>inner one more</li><li>inner two</li></ul></li><li>next</li></ul>', $html);
        $this->assertContains('<h2 id="same">Same</h2>', $html);
        $this->assertContains('<h2 id="same-1">Same</h2>', $html, 'repeated headings get GitHub\'s -1 suffix');
    }

    public function testEverythingIsEscaped(): void
    {
        $html = (new MarkdownRenderer())->render("<script>alert(1)</script> *x* `<b>`\n\n[bad](javascript:alert(1))\n");
        $this->assertNotContains('<script>', $html);
        $this->assertContains('&lt;script&gt;', $html);
        $this->assertContains('<em>x</em>', $html);
        $this->assertContains('<code>&lt;b&gt;</code>', $html);
        $this->assertNotContains('javascript:', $html, 'unsafe links become plain text');
        $this->assertContains('bad', $html);
    }

    public function testLinksGoThroughTheLinkMap(): void
    {
        $r = new MarkdownRenderer(fn(string $t) => str_ends_with($t, '.md') ? null : $t);
        $html = $r->render("See [combat](#combat), [the source](https://example.test/x) and [rules](RULES.md).\n");
        $this->assertContains('<a href="#combat">combat</a>', $html);
        $this->assertContains('<a href="https://example.test/x" rel="noopener">the source</a>', $html);
        $this->assertContains(' and rules.', $html, 'a link the map drops is shown as text');
    }
}
