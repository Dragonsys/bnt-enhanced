<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * Issue #178: the Downgrade button stuck out of its card. The order forms now wrap onto their own lines when the card
 * is too narrow for both, and their styles live in the stylesheet instead of on each button.
 */
final class UpgradesPageTest extends TestCase
{
    public function testTheOrderFormsWrapInsideTheCard(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/space.css');
        $this->assertSame(1, preg_match('/\.upgrade-actions\s*\{[^}]*flex-wrap:\s*wrap/', $css), 'the order forms wrap');
        $this->assertSame(1, preg_match('/\.upgrade-order\s*\{[^}]*min-width:\s*0/', $css), 'an order form may shrink');
        $this->assertSame(1, preg_match('/\.upgrade-card\s*\{[^}]*min-width:\s*0/', $css), 'a card may shrink to its grid column');
        $this->assertSame(1, preg_match('/\.upgrade-grid\s*\{[^}]*minmax\(min\(320px, 100%\)/', $css), 'a card is never wider than a phone screen');
    }

    public function testTheCardsUseTheStylesheetInsteadOfInlineStyles(): void
    {
        $view = (string)file_get_contents(dirname(__DIR__, 2) . '/src/Views/upgrades.php');
        $this->assertSame(2, substr_count($view, 'class="upgrade-order"'), 'the upgrade and downgrade forms');
        $this->assertSame(1, preg_match('#<div class="upgrade-card">(.*?)<\?php endforeach; \?>#s', $view, $m), 'the card');
        $this->assertSame(0, substr_count($m[1], 'style='), 'no inline styles in the card');
        $this->assertSame(0, substr_count($m[1], 'onmouseover'), 'hover comes from the stylesheet');
    }
}
