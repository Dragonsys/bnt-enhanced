<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameSchedule;
use BNT\Core\Services;
use BNT\Services\GameRules;
use BNT\Services\WinConditions;

/** Game modes part B: team standings, the Standard and Blitz win conditions, the Hall of Fame and the round lock. */
final class WinConditionsTest extends DbTestCase
{
    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function win(): WinConditions
    {
        return new WinConditions(self::$db, self::$config);
    }

    private function team(string $name, int ...$members): int
    {
        $id = (int)self::$db->fetchOne('INSERT INTO teams (team_name, creator) VALUES (:n, :c) RETURNING id', ['n' => $name, 'c' => $members[0]])['id'];
        foreach ($members as $m) {
            self::$db->execute('UPDATE ships SET team = :t WHERE ship_id = :id', ['t' => $id, 'id' => $m]);
        }
        return $id;
    }

    private function round(): array
    {
        return self::$db->fetchOne('SELECT * FROM rounds ORDER BY round_id DESC LIMIT 1');
    }

    private function newsTypes(string $type): array
    {
        return array_column(self::$db->fetchAll('SELECT headline FROM news WHERE news_type = :t ORDER BY news_id', ['t' => $type]), 'headline');
    }

    public function testTeamsAddUpTheirMembersAndNpcsNeverCount(): void
    {
        $this->makeUniverse(5);
        $a = $this->makePlayer('Ada');
        $b = $this->makePlayer('Bo');
        $c = $this->makePlayer('Cy');
        $npc = $this->makePlayer('Raider', ['is_npc' => true]);
        $this->team('Iron Comet', $a, $b);
        foreach ([$a => 300, $b => 200, $c => 450, $npc => 9999] as $id => $score) {
            self::$db->execute('UPDATE ships SET score = :s WHERE ship_id = :id', ['s' => $score, 'id' => $id]);
        }
        $s = $this->win()->standings();
        $this->assertCount(2, $s, 'one team and one captain alone; the NPC is left out');
        $this->assertSame('Iron Comet', $s[0]['name']);
        $this->assertSame(500, $s[0]['score']);
        $this->assertSame(['Ada', 'Bo'], array_column($s[0]['members'], 'name'));
        $this->assertSame('Cy', $s[1]['name']);
        $this->assertSame('ship:' . $c, $s[1]['key']);
    }

    public function testStandardEndsWhenTimeRunsOutAndTheHallOfFameKeepsTheResult(): void
    {
        $this->makeUniverse(5);
        $a = $this->makePlayer('Ada', ['credits' => 4000000]);
        $b = $this->makePlayer('Bo', ['credits' => 1000000]);
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);

        $this->assertContains('Round running, leader Ada', $this->win()->check());
        $this->assertFalse($this->win()->isOver());

        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertContains('Round over: time ran out, Ada wins', $this->win()->check());
        $r = $this->round();
        $this->assertSame('ended', $r['state']);
        $winner = json_decode($r['winner'], true);
        $this->assertSame('Ada', $winner['name']);
        $this->assertSame('time', $winner['reason']);
        $this->assertTrue($this->win()->isOver());
        $this->assertSame('The round is over', $this->win()->check(), 'nothing more happens');

        $hof = $this->win()->hallOfFame();
        $this->assertCount(1, $hof);
        $this->assertSame('Standard', $hof[0]['mode_label']);
        $this->assertSame('Ada', $hof[0]['winner']['name']);
        $this->assertSame(['Ada', 'Bo'], array_column($hof[0]['standings'], 'name'));
        $this->assertSame(['Ada wins the round'], $this->newsTypes('round'));

        // The summary players see says so.
        self::$svc = Services::create(self::$config, self::$db);
        $sum = self::$svc['gameRules']->summary();
        $this->assertTrue($sum['over']);
        $this->assertSame('Ada', $sum['winner']['name']);
    }

    public function testBlitzCountdownStartsBreaksAndWins(): void
    {
        $this->makeUniverse(5);
        $a = $this->makePlayer('Ada', ['credits' => 20000000000]);   // a score of about 141,000
        $b = $this->makePlayer('Bo', ['credits' => 1000000]);
        $this->team('Iron Comet', $a, $b);
        $c = $this->makePlayer('Cy', ['credits' => 5000000000]);
        GameRules::startRound(self::$db, 'blitz', ['round_hours' => 48, 'target_score' => 100000, 'countdown_minutes' => 60], 'random_web', []);

        $this->assertSame('Countdown started for Iron Comet', $this->win()->check());
        $r = $this->round();
        $this->assertSame('countdown', $r['state']);
        $this->assertSame('Iron Comet', $r['countdown_name']);
        $this->assertSame(['Iron Comet reached the target'], $this->newsTypes('round'));
        $this->assertContains('Round running', $this->win()->check(), 'nothing new while the countdown runs');

        // Dropping below the target breaks the countdown.
        self::$db->execute('UPDATE ships SET credits = 1000000 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('Countdown cancelled: Iron Comet fell below the target', $this->win()->check());
        $this->assertSame('running', $this->round()['state']);
        $this->assertNull($this->round()['countdown_ends_at']);

        // Back above it, a new countdown; when it runs out with the team still there, it wins.
        self::$db->execute('UPDATE ships SET credits = 20000000000 WHERE ship_id = :id', ['id' => $a]);
        $this->win()->check();
        self::$db->execute("UPDATE rounds SET countdown_ends_at = now() - interval '1 second'");
        $this->assertContains('Round over: Iron Comet held the target score', $this->win()->check());
        $winner = json_decode($this->round()['winner'], true);
        $this->assertSame(['name' => 'Iron Comet', 'reason' => 'target'], ['name' => $winner['name'], 'reason' => $winner['reason']]);
        $this->assertSame(['Ada', 'Bo'], $winner['members']);
        $this->assertSame(['Iron Comet reached the target', 'The countdown is broken', 'Iron Comet reached the target', 'Iron Comet wins the round'],
            $this->newsTypes('round'));
        $this->assertSame('Cy', $this->win()->hallOfFame()[0]['standings'][1]['name']);
    }

    public function testBlitzWithoutAWinnerEndsOnTimeLikeStandard(): void
    {
        $this->makeUniverse(5);
        $this->makePlayer('Ada', ['credits' => 1000000]);
        GameRules::startRound(self::$db, 'blitz', ['round_hours' => 48, 'target_score' => 100000], 'random_web', []);
        self::$db->execute("UPDATE rounds SET ends_at = now() - interval '1 minute'");
        $this->assertContains('time ran out, Ada wins', $this->win()->check());
    }

    public function testAnAdminCanEndTheRoundAndTheGalaxyStandsStill(): void
    {
        $this->makeUniverse(5);
        $a = $this->makePlayer('Ada', ['credits' => 1000000, 'turns' => 10]);
        $this->assertSame('NO_ROUND', $this->win()->endNow()['code']);
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        $r = $this->win()->endNow();
        $this->assertTrue($r['success']);
        $this->assertSame('The round is over: Ada wins', $r['message']);
        $this->assertSame('admin', $this->win()->hallOfFame()[0]['reason']);
        $this->assertSame('ROUND_OVER', $this->win()->endNow()['code']);

        // The scheduler holds every game task once the round is over (their clocks restart, so no catch-up later).
        self::$svc = Services::create(self::$config, self::$db);
        self::$db->execute("INSERT INTO scheduler_tasks (task_name, last_run, interval_minutes) VALUES ('turn_generation', now() - interval '1 hour', 2)");
        $results = GameSchedule::build(self::$db, self::$config, self::$svc)->run();
        $this->assertSame('The round is over', $results['turn_generation']['reason'] ?? null);
        $this->assertSame(10, (int)$this->ship($a)['turns'], 'no turns were handed out');
        $this->assertTrue(isset($results['round_check']), 'the round check is still registered');
        $age = (int)self::$db->fetchOne("SELECT EXTRACT(EPOCH FROM now() - last_run) AS a FROM scheduler_tasks WHERE task_name = 'turn_generation'")['a'];
        $this->assertLessThan(60, $age, 'its clock was restarted');
    }

    public function testTheHallOfFameSurvivesStartingANewGame(): void
    {
        $this->makeUniverse(5);
        $this->makePlayer('Ada', ['credits' => 1000000]);
        GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web', []);
        $this->win()->endNow();
        $r = self::$svc['universeGenerator']->reset('wipe_all', 30, 5, 'random_web', [], ['mode' => 'blitz', 'settings' => []]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, (int)self::$db->fetchOne('SELECT COUNT(*) AS c FROM ships WHERE is_npc = FALSE')['c'], 'every player is gone (the NPC planet holders are new)');
        $this->assertCount(1, $this->win()->hallOfFame());
        $this->assertFalse($this->win()->isOver(), 'the new round is running');
        $this->assertSame('running', $this->round()['state']);
    }
}
