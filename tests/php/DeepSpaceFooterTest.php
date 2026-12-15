<?php

declare(strict_types=1);

namespace BNT\Tests;

/** The footer in the Deep Space style: centred, with a red Admin link (issue #190); the classic style keeps its own look. */
final class DeepSpaceFooterTest extends TestCase
{
    private function css(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/deep-space.css');
    }

    /** The declarations of the one rule whose selector is exactly $selector. */
    private function rule(string $css, string $selector): string
    {
        $this->assertSame(1, preg_match('/(?:^|[}\/])\s*' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $m), "rule $selector");
        return $m[1];
    }

    public function testTheDeepSpaceFooterIsCentred(): void
    {
        $this->assertSame(1, preg_match('/text-align:\s*center\s*;/', $this->rule($this->css(), '.ds .ds-footer')), 'footer centred');
    }

    public function testTheAdminLinkIsRedInDeepSpaceOnly(): void
    {
        $css = $this->css();
        $this->assertSame(1, preg_match('/color:\s*#e74c3c\s*!important\s*;/i', $this->rule($css, '.ds .ds-footer a.footer-admin')), 'red Admin link');
        // Scoped to Deep Space: no loose footer rule for the class, and the classic stylesheet is not touched.
        $this->assertSame(0, preg_match('/(?:^|\})\s*(?:a\.)?\.?footer-admin\s*\{/', $css), 'no unscoped footer-admin rule');
        $space = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/space.css');
        $this->assertNotContains('footer-admin', $space, 'space.css (classic) unchanged');
    }

    public function testTheAdminLinkHasItsClassAndKeepsTheClassicColour(): void
    {
        $layout = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Views/layout.php');
        $this->assertSame(1, preg_match('#<a href="/admin/login" class="footer-admin" style="color: \#e74c3c; text-decoration: none;">Admin</a>#', $layout), 'Admin link class and classic inline red');
    }
}
