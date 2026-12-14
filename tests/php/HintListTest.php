<?php

declare(strict_types=1);

namespace BNT\Tests;

/**
 * Issue #183: the How to Earn Skill Points bullets sat on the box's edge, because the page resets list padding and the
 * list had no left space of its own. It now shares the port's hint-list class, which keeps room for the bullets.
 */
final class HintListTest extends TestCase
{
    public function testHintListsKeepRoomForTheirBullets(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/space.css');
        $this->assertSame(1, preg_match('/\.hint-list\s*\{([^}]*)\}/', $css, $m), 'the hint-list rule');
        $this->assertSame(1, preg_match('/margin:\s*8px 0 0 20px/', $m[1]), 'room on the left for the bullets');
    }

    public function testTheSkillsAndPortHintListsShareTheClass(): void
    {
        $views = dirname(__DIR__, 2) . '/src/Views/';
        $skills = (string)file_get_contents($views . 'skills.php');
        $this->assertSame(1, preg_match('#How to Earn Skill Points</h3>\s*<ul class="hint-list[ "]#', $skills), 'the skills list');
        $this->assertSame(1, preg_match('#Trade Formula</h4>\s*<p>[^<]*</p>\s*<ul class="hint-list"#', (string)file_get_contents($views . 'port.php')), 'the port list');
    }
}
