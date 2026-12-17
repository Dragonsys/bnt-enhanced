<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Admin -> Players -> Edit Player: the sections fill the content column instead of sitting in an 800px strip (issue #185). */
class PlayerEditorLayoutTest extends TestCase
{
    private function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/' . $path));
    }

    public function testViewHasNoWidthCapOrInlineStyles(): void
    {
        $view = $this->read('src/Views/admin_player_edit.php');
        $this->assertFalse(str_contains($view, 'max-width'), 'the view must not cap any section width inline');
        $this->assertFalse(str_contains($view, '800px'), 'no 800px cap in the view');
        $this->assertFalse(str_contains($view, ' style="'), 'inline styles live in space.css');
        $this->assertFalse(str_contains($view, '<style'), 'the stylesheet is space.css, not the view');
    }

    /** Issue #216: the planet list and editor follow the same rules, with their styles in space.css. */
    public function testPlanetViewsHaveNoInlineStylesAndTheirClassesExist(): void
    {
        $css = $this->read('public/assets/css/space.css');
        foreach (['src/Views/admin_planets.php', 'src/Views/admin_planet_edit.php'] as $path) {
            $view = $this->read($path);
            $this->assertFalse(str_contains($view, ' style="'), "$path: inline styles live in space.css");
            $this->assertFalse(str_contains($view, '<style'), "$path: the stylesheet is space.css");
            $this->assertFalse(str_contains($view, 'max-width'), "$path: no width cap in the view");
        }
        foreach (['.pl-search', '.pl-pages', '.pl-empty', '#planet fieldset', '.btn-compact', '.ship-grid'] as $selector) {
            $this->assertTrue(str_contains($css, $selector), "space.css has $selector");
        }
        $this->assertTrue((bool)preg_match('/\.pe-section\s*\{/', $css), 'the planet editor section uses .pe-section');
    }

    public function testSectionRulesDoNotCapWidth(): void
    {
        $css = $this->read('public/assets/css/space.css');
        foreach (['.pe-section', '.pe-box', '#ship'] as $selector) {
            preg_match_all('/(?:^|\n)' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $css, $m);
            $this->assertTrue($m[1] !== [] || $selector === '#ship', "$selector has a rule");
            foreach ($m[1] as $body) {
                $this->assertFalse(str_contains($body, 'max-width'), "$selector must fill the column");
            }
        }
    }

    public function testFieldsAndButtonsAreCappedNotTheSections(): void
    {
        $css = $this->read('public/assets/css/space.css');
        $this->assertTrue((bool)preg_match('/\.pe-field input\s*\{[^}]*max-width/', $css), 'form inputs keep a sensible width');
        $this->assertTrue((bool)preg_match('/\.pe-link\s*\{[^}]*max-width/', $css), 'the reset link input keeps a sensible width');
        $this->assertTrue((bool)preg_match('/\.pe-columns\s*\{[^}]*auto-fit/', $css), 'the player form flows into more columns');
    }
}
