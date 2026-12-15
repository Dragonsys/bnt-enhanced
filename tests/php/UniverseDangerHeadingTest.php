<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * Issue #186: the "Danger zone: reset the universe" heading on Admin -> Universe was a small h3 with an inline colour.
 * It is now a classed heading whose size and red come from the stylesheet, so both page styles show it larger.
 */
final class UniverseDangerHeadingTest extends TestCase
{
    public function testTheHeadingUsesAClassInsteadOfAnInlineStyle(): void
    {
        $view = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Views/admin_universe_setup.php');
        $this->assertSame(1, preg_match('#<h3 class="danger-zone-heading">(.*?)</h3>#s', $view, $m), 'the heading carries the class');
        $this->assertContains('Danger zone: reset the universe', $m[1]);
        $this->assertSame(0, substr_count($m[0], 'style='), 'no inline style on the heading');
    }

    public function testTheStylesheetMakesItLargerAndKeepsTheWarningColour(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/space.css');
        $this->assertSame(1, preg_match('/#universe-setup \.danger-zone-heading\s*\{([^}]*)\}/', $css, $m), 'the heading rule');
        $this->assertSame(1, preg_match('/font-size:\s*(\d+)px/', $m[1], $size), 'a pixel size');
        $this->assertTrue((int)$size[1] >= 24, 'at least page-heading size, the Deep Space h3 is 18px');
        $this->assertContains('color: #e74c3c', $m[1]);
        $this->assertSame(1, preg_match('/@media\(max-width: 768px\)\s*\{\s*#universe-setup \.danger-zone-heading\s*\{\s*font-size:\s*\d+px/', $css), 'a smaller size on phones');
    }
}
