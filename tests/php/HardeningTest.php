<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Controllers\CombatController;
use BNT\Core\Html;
use BNT\Models\Ship;

/** Fixes for SonarQube Cloud findings: the open redirect, column names in SQL, and page-unique field ids. */
final class HardeningTest extends DbTestCase
{
    public function testRetrievingDefencesOnlyReturnsToPagesOfThisGame(): void
    {
        $page = new \ReflectionMethod(CombatController::class, 'returnPage');
        $cases = ['combat' => '/combat', 'defenses' => '/defenses', '' => '/defenses',
            '/evil.example' => '/defenses', '//evil.example' => '/defenses', 'https://evil.example' => '/defenses'];
        $before = $_POST;
        try {
            foreach ($cases as $returnTo => $want) {
                $_POST = ['return_to' => $returnTo];
                $this->assertSame($want, $page->invoke(null), "return_to=$returnTo");
            }
            $_POST = [];
            $this->assertSame('/defenses', $page->invoke(null), 'no return_to');
        } finally {
            $_POST = $before;
        }
    }

    public function testOnlyPlainColumnNamesReachTheSql(): void
    {
        $ships = new Ship(self::$db);
        foreach (['credits = 0, score', 'credits; DROP TABLE ships', '"credits"', 'Credits', '1credits'] as $bad) {
            $threw = false;
            try {
                $ships->update(1, [$bad => 1]);
            } catch (\InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "refused: $bad");
        }
    }

    public function testFieldIdsAreUniqueOnAPage(): void
    {
        $a = Html::fieldId('amount');
        $b = Html::fieldId('amount');
        $this->assertTrue($a !== $b, 'a repeated field gets a new id');
        $this->assertSame(1, preg_match('/^f-amount-\d+$/', $a));
        $this->assertSame(1, preg_match('/^f-ship-type-\d+$/', Html::fieldId('Ship Type')));
    }
}
