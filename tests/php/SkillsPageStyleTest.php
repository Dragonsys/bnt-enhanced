<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * Issue #182: the Skills page set its colours in inline style attributes, so neither stylesheet could change them and
 * the Deep Space style showed flat grey cards with bright green titles. The colours now live in classes: space.css
 * keeps the classic look and deep-space.css restyles the same classes with the theme's panels, lines and accent.
 */
final class SkillsPageStyleTest extends TestCase
{
    /** Every class the Skills page uses for its look. */
    private const CLASSES = [
        'skills-intro', 'skills-points', 'skills-note', 'skill-card', 'skill-head', 'skill-name', 'skill-level',
        'skill-max', 'skill-desc', 'skill-bonus', 'skill-bonus-value', 'skill-allocate', 'skill-form',
        'skill-points-input', 'skill-cost', 'skill-upgrade', 'skill-bar', 'skill-bar-fill', 'skills-earn-box',
        'skills-earn-title', 'skills-back',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function view(): string
    {
        return (string)file_get_contents($this->root() . '/src/Views/skills.php');
    }

    public function testNoInlineStylesCarryColoursOrLayout(): void
    {
        $this->assertSame(0, preg_match('/style="[^"]*(color|background|border|padding|margin|display|font)/i', $this->view()),
            'colours and layout belong in the stylesheets');
    }

    public function testTheOnlyInlineStyleIsTheBarWidth(): void
    {
        $count = preg_match_all('/style="([^"]*)"/', $this->view(), $m);
        $this->assertSame(1, $count, 'one style attribute, for the progress bar width');
        $this->assertSame(1, preg_match('/^width:\s*<\?= \(int\)\$skill\[\'level\'\] \?>%;?$/', $m[1][0]), 'it only sets the width');
    }

    public function testThePageUsesEveryClass(): void
    {
        $view = $this->view();
        foreach (self::CLASSES as $class) {
            $this->assertSame(1, preg_match('/class="[^"]*\b' . preg_quote($class, '/') . '\b/', $view), "skills.php uses $class");
        }
    }

    public function testTheClassicStyleHasARuleForEveryClass(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/space.css');
        foreach (self::CLASSES as $class) {
            $this->assertSame(1, preg_match('/\.' . preg_quote($class, '/') . '\b[^{]*\{/', $css), "space.css styles $class");
        }
    }

    public function testDeepSpaceRestylesThePanelsBarsAndButtons(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/deep-space.css');
        foreach (['skills-intro', 'skill-card', 'skill-name', 'skill-allocate', 'skill-bonus', 'skill-bar', 'skill-bar-fill',
                  'skill-upgrade', 'skills-earn-box', 'skills-back'] as $class) {
            $this->assertSame(1, preg_match('/\.ds [^{]*\.' . preg_quote($class, '/') . '\b[^{]*\{/', $css), "deep-space.css restyles $class");
        }
    }

    public function testDeepSpaceUsesTheThemeColoursNotTheOldGreyAndGreen(): void
    {
        $css = (string)file_get_contents($this->root() . '/public/assets/css/deep-space.css');
        preg_match_all('/\.ds [^{]*\.skills?-[^{]*\{[^}]*\}/', $css, $m);
        $rules = implode("\n", $m[0]);
        $this->assertContains('var(--ds-accent)', $rules, 'the accent colour');
        $this->assertContains('var(--ds-line)', $rules, 'the theme lines');
        foreach (['#1a1a1a', '#2a2a2a', '#4CAF50', '#45a049', '#2196F3'] as $old) {
            $this->assertFalse(stripos($rules, $old) !== false, "no $old in the Deep Space rules");
        }
    }
}
