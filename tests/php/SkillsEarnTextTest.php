<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\CombatService;
use BNT\Services\ExploredSectors;
use BNT\Services\TradeService;

/**
 * Issue #204: the How to Earn Skill Points list promised "2-5 points" for a kill and points for exploring, and the game
 * gives neither. The list now reads its numbers from the constants the awarding code uses. Issue #207 brought the
 * Exploration line back, once the game really awarded those points.
 */
final class SkillsEarnTextTest extends TestCase
{
    /** Renders the Skills page with stub data and returns the text of each How to Earn list item. */
    private function earnList(): array
    {
        $skills = ['trading' => 0, 'combat' => 0, 'engineering' => 0, 'leadership' => 0, 'points' => 0];
        $skillDetails = [];
        foreach (['trading', 'combat', 'engineering', 'leadership'] as $type) {
            $skillDetails[$type] = ['name' => ucfirst($type), 'description' => '', 'bonus_text' => '', 'level' => 0, 'next_cost' => 1];
        }
        $session = new class {
            public function getCsrfToken(): string { return 'test'; }
            public function get(string $key): mixed { return null; }
            public function remove(string $key): void {}
        };
        $title = 'Character Skills';
        $showHeader = false;
        $config = ['game' => ['source_url' => 'https://example.invalid']];
        ob_start();
        try {
            include dirname(__DIR__, 2) . '/src/Views/skills.php';
        } finally {
            $html = (string)ob_get_clean();
        }
        $this->assertSame(1, preg_match('#<ul class="hint-list skills-earn">(.*?)</ul>#s', $html, $m), 'the list renders');
        preg_match_all('#<li>(.*?)</li>#s', $m[1], $items);
        return array_map(fn(string $item): string => trim(strip_tags($item)), $items[1]);
    }

    public function testTheListShowsTheValuesTheCodeAwards(): void
    {
        $items = $this->earnList();
        $text = implode("\n", $items);
        $this->assertSame(3, CombatService::KILL_SKILL_POINTS, 'a kill is worth 3 points');
        $this->assertTrue(str_contains($text, 'Earn ' . CombatService::KILL_SKILL_POINTS . ' points for each ship you destroy'), $text);
        $this->assertTrue(str_contains($text, 'Earn ' . CombatService::CAPTURE_SKILL_POINTS . ' points for capturing a planet'), $text);
        $this->assertTrue(str_contains($text, 'every ' . number_format(TradeService::TRADE_CREDITS_PER_SKILL_POINT) . ' credits a single trade is worth'), $text);
        $this->assertTrue(str_contains($text, 'multiple of ' . TradeService::UPGRADE_LEVELS_PER_SKILL_POINT), $text);
        $this->assertSame(100, ExploredSectors::SECTORS_PER_SKILL_POINT, 'exploration pays per 100 sectors');
        $this->assertTrue(str_contains($text, 'Exploration: Earn 1 point for every ' . ExploredSectors::SECTORS_PER_SKILL_POINT . ' different sectors you visit'), $text);
    }

    public function testTheListPromisesNothingTheGameDoesNotGive(): void
    {
        $items = $this->earnList();
        $text = implode("\n", $items);
        $this->assertFalse(str_contains($text, '2-5'), 'no 2-5 range: every kill is worth the same');
        $this->assertSame(5, count($items), 'trading, combat, planet capture, upgrades and exploration only');
    }
}
