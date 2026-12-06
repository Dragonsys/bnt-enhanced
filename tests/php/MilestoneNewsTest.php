<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Models\News;
use BNT\Services\MilestoneService;

/** Trade, player and team milestones (MilestoneService) and the news filters. */
class MilestoneNewsTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        self::$config['milestones'] = ['enabled' => true, 'include_npcs' => false, 'levels' => []];
        $this->rewire();
    }

    private function rewire(): void
    {
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function ms(): MilestoneService
    {
        return $this->svc('milestoneService');
    }

    /** Run the first (silent) scan so later scans announce. */
    private function baseline(): void
    {
        $this->assertTrue($this->ms()->scan()['baseline']);
    }

    private function news(?string $type = null): array
    {
        return $this->db()->fetchAll(
            'SELECT headline, newstext, news_type FROM news WHERE news_type LIKE :t ORDER BY news_id',
            ['t' => $type ?? '%_milestone']
        );
    }

    private function set(int $id, array $cols): void
    {
        foreach ($cols as $k => $v) {
            $this->db()->execute("UPDATE ships SET $k = :v WHERE ship_id = :id", ['v' => $v, 'id' => $id]);
        }
    }

    public function testFirstScanRecordsQuietlyThenAnnouncesNewLevels(): void
    {
        $a = $this->makePlayer('Veteran', ['score' => 12_000]);
        $r = $this->ms()->scan();
        $this->assertTrue($r['baseline']);
        $this->assertSame(2, $r['reached'], 'score 2,500 and 10,000 recorded');
        $this->assertSame(0, $r['announced']);
        $this->assertCount(0, $this->news(), 'an existing galaxy is not flooded with old news');

        $this->set($a, ['score' => 30_000]);
        $r = $this->ms()->scan();
        $this->assertFalse($r['baseline']);
        $this->assertSame(1, $r['announced']);
        $news = $this->news();
        $this->assertCount(1, $news);
        $this->assertSame('player_milestone', $news[0]['news_type']);
        $this->assertSame('Veteran reaches a score of 25,000', $news[0]['headline']);
        $this->assertSame(0, $this->ms()->scan()['reached'], 'nothing new, nothing repeated');
        $this->assertCount(1, $this->news());
    }

    public function testOnlyTheHighestNewLevelIsAnnounced(): void
    {
        $this->baseline();
        $a = $this->makePlayer('Rocket', ['turns_used' => 12_000]);
        $r = $this->ms()->scan();
        $this->assertSame(2, $r['reached']);
        $this->assertSame(1, $r['announced']);
        $this->assertSame(['Rocket logs 10,000 turns'], array_column($this->news(), 'headline'));
        $kinds = $this->ms()->of('ship', $a);
        $this->assertCount(2, $kinds);
        $this->assertSame([10_000, 1_000], array_column($kinds, 'level'));
        $this->assertSame([true, false], array_column($kinds, 'announced'));
        $this->assertSame('10,000 turns', $this->ms()->label('turns_used', 10_000));
    }

    public function testTradingCountsTowardTradeMilestones(): void
    {
        $this->baseline();
        $a = $this->makePlayer('Merchant', ['sector' => 3, 'credits' => 5_000_000, 'hull' => 5]);
        $r = $this->svc('tradeService')->trade($a, 'ore', 'buy', 100);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(abs($r['credits_delta']), (int)$this->ship($a)['trade_volume']);
        $this->set($a, ['trade_volume' => 12_000_000]);
        $this->ms()->scan();
        $news = $this->news('trade_milestone');
        $this->assertCount(1, $news);
        $this->assertSame('Merchant passes 10 million credits in trade', $news[0]['headline']);
        $this->assertContains('10,000,000 credits', $news[0]['newstext']);
    }

    public function testPlanetsAndKills(): void
    {
        $this->baseline();
        $a = $this->makePlayer('Lander');
        $b = $this->makePlayer('Victim');
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Home', 6, :o)", ['o' => $a]);
        $this->db()->execute(
            "INSERT INTO attack_logs (attacker_id, attacker_name, defender_id, defender_name, attack_type, result) VALUES (:a, 'Lander', :d, 'Victim', 'ship', 'destroyed')",
            ['a' => $a, 'd' => $b]
        );
        $this->ms()->scan();
        $heads = array_column($this->news(), 'headline');
        $this->assertTrue(in_array('Lander claims a first world', $heads, true), implode(' | ', $heads));
        $this->assertTrue(in_array('Lander scores a first kill', $heads, true), implode(' | ', $heads));
    }

    public function testTeamMilestones(): void
    {
        $this->baseline();
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = $this->makePlayer("Crew $i", ['score' => 2_100, 'trade_volume' => 2_100_000]);
        }
        $this->db()->execute("INSERT INTO teams (id, team_name, creator) VALUES (7, 'Star Guild', :c)", ['c' => $ids[0]]);
        $this->db()->execute('UPDATE ships SET team = 7 WHERE ship_id IN (' . implode(',', $ids) . ')');
        $this->ms()->scan();
        $heads = array_column($this->news('team_milestone'), 'headline');
        sort($heads);
        $this->assertSame([
            'Star Guild grows to 5 members',
            'Star Guild passes 10 million credits in trade',
            'Star Guild reaches a combined score of 10,000',
        ], $heads);
        $this->assertCount(3, $this->ms()->of('team', 7));
        $this->assertCount(0, $this->news('player_milestone'), 'no member reached score 2,500 alone');
    }

    public function testNpcsExcludedUnlessConfigured(): void
    {
        $this->baseline();
        $npc = $this->makePlayer('Bot', ['score' => 3_000]);
        $this->set($npc, ['is_npc' => 'true']);
        $this->assertSame(0, $this->ms()->scan()['reached']);
        self::$config['milestones']['include_npcs'] = true;
        $this->rewire();
        $this->assertSame(1, $this->ms()->scan()['announced']);
    }

    public function testConfigLevelsAndSwitches(): void
    {
        self::$config['milestones']['levels'] = ['score' => [500], 'turns_used' => []];
        $this->rewire();
        $this->assertSame([], $this->ms()->levels('turns_used'));
        $this->assertSame([500], $this->ms()->levels('score'));
        $this->baseline();
        $this->makePlayer('Small', ['score' => 600, 'turns_used' => 5_000]);
        $this->ms()->scan();
        $this->assertSame(['Small reaches a score of 500'], array_column($this->news(), 'headline'));

        self::$config['milestones']['enabled'] = false;
        $this->rewire();
        $this->makePlayer('Later', ['score' => 600]);
        $this->assertSame(['reached' => 0, 'announced' => 0, 'baseline' => false], $this->ms()->scan());
        $this->assertSame('1 billion', MilestoneService::short(1_000_000_000));
        $this->assertSame('2,500', MilestoneService::short(2_500));
    }

    public function testSchedulerTaskAndNewsFilter(): void
    {
        $migration = (string)file_get_contents(__DIR__ . '/../../database/migrations/add_milestones.sql');
        $this->assertContains("('milestone_news', 30,", $migration);
        $tasks = \BNT\Core\GameSchedule::build($this->db(), self::$config, self::$svc)->getStatus();
        $this->assertSame('30 minutes', $tasks['milestone_news']['interval'] ?? null, 'registered for page loads and cron');
        $this->baseline();
        $this->makePlayer('Famous', ['score' => 3_000]);
        $this->ms()->scan();
        $this->db()->execute("INSERT INTO news (headline, newstext, user_id, news_type) VALUES ('Ship destroyed', 'x', NULL, 'ship_destroyed'), ('Plague', 'y', NULL, 'event')");
        $news = new News($this->db());
        $this->assertSame(['Famous reaches a score of 2,500'], array_column($news->recent(50, null, 'milestones'), 'headline'));
        $this->assertSame(['Ship destroyed'], array_column($news->recent(50, null, 'combat'), 'headline'));
        $this->assertSame(['Plague'], array_column($news->recent(50, 'system', 'events'), 'headline'));
        $this->assertCount(3, $news->recent(50, null, 'nonsense'), 'an unknown filter shows everything');
        $this->assertCount(0, $news->recent(50, 'journalist', 'milestones'));
    }
}
