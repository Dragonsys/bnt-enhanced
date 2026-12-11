<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\RouteRanking;

/** Trade loops ranked by credits per turn, with the guardrails from GitHub issue #89. */
final class RouteRankingTest extends DbTestCase
{
    private array $saved = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->saved = self::$config;
    }

    public function tearDown(): void
    {
        self::$config = $this->saved;
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function ranking(): RouteRanking
    {
        return $this->svc('routeRanking');
    }

    /** A saved snapshot, as docking would leave it, $hoursAgo old. */
    private function priced(int $shipId, int $sector, array $prices, int $hoursAgo = 0): void
    {
        self::$db->execute(
            "INSERT INTO ship_known_ports (ship_id, sector_id, seen_at, prices, priced_at)
             VALUES (:s, :sec, now(), CAST(:p AS JSONB), now() - make_interval(hours => :h))
             ON CONFLICT (ship_id, sector_id) DO UPDATE SET prices = EXCLUDED.prices, priced_at = EXCLUDED.priced_at",
            ['s' => $shipId, 'sec' => $sector, 'p' => json_encode($prices), 'h' => $hoursAgo]
        );
    }

    public function testLoopsAreRankedFromSavedPricesOfDockedPortsOnly(): void
    {
        $this->makeUniverse(8);
        $id = $this->makePlayer('Planner', ['sector' => 3, 'hull' => 0]);   // 100 holds
        // Sector 3 sells ore at 10 and buys goods at 50; sector 4 sells goods at 20 and buys ore at 30.
        $this->priced($id, 3, ['ore' => ['buy' => 10, 'sell' => 0, 'stock' => 5000], 'goods' => ['buy' => 0, 'sell' => 50, 'stock' => 0]]);
        $this->priced($id, 4, ['goods' => ['buy' => 20, 'sell' => 0, 'stock' => 5000], 'ore' => ['buy' => 0, 'sell' => 30, 'stock' => 0]], 2);
        // Sector 5 was only seen on a scan: no prices, so it is not ranked even though its live port would pay well.
        self::$db->execute('INSERT INTO ship_known_ports (ship_id, sector_id) VALUES (:s, 5) ON CONFLICT DO NOTHING', ['s' => $id]);

        $r = $this->ranking()->rank($this->ship($id));
        $this->assertTrue($r['enabled']);
        $this->assertSame([2, 0], [$r['ports'], $r['stale']]);
        $this->assertCount(1, $r['routes']);
        $top = $r['routes'][0];
        $this->assertSame([3, 4], [$top['source'], $top['dest']]);
        // 100 ore x (30 - 10) out, 100 goods x (50 - 20) back.
        $this->assertSame([2000, 3000, 5000], [$top['outbound']['profit'], $top['return']['profit'], $top['profit']]);
        $this->assertSame(intdiv(5000, $top['turns']), $top['profit_per_turn']);
        $this->assertSame('2h ago', $top['prices_ago'], 'the older end\'s age');
    }

    public function testStalePricesAreLeftOut(): void
    {
        $this->makeUniverse(8);
        $id = $this->makePlayer('Planner', ['sector' => 3, 'hull' => 0]);
        $stale = (int)self::$config['known_ports']['stale_hours'] + 1;
        $this->priced($id, 3, ['ore' => ['buy' => 10, 'sell' => 0, 'stock' => 5000], 'goods' => ['buy' => 0, 'sell' => 50, 'stock' => 0]]);
        $this->priced($id, 4, ['goods' => ['buy' => 20, 'sell' => 0, 'stock' => 5000], 'ore' => ['buy' => 0, 'sell' => 30, 'stock' => 0]], $stale);
        $r = $this->ranking()->rank($this->ship($id));
        $this->assertSame([1, 1, []], [$r['ports'], $r['stale'], $r['routes']]);
    }

    public function testSwitchAndIronmanTurnItOffForPlayersAndNpcs(): void
    {
        $this->makeUniverse(8);
        $id = $this->makePlayer('Planner', ['sector' => 3]);
        self::$config['trade_routes']['ranking'] = false;
        self::$svc = Services::create(self::$config, self::$db);
        $r = $this->ranking()->rank($this->ship($id));
        $this->assertSame([false, []], [$r['enabled'], $r['routes']]);
        $this->assertContains('switched off', (string)$r['off_reason']);
        $this->assertContains('switched off', $this->svc('agentService')->findTrades($this->ship($id), 5)['note']);

        self::$config = $this->saved;
        self::$db->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['v' => json_encode(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24]])]);
        self::$svc = Services::create(self::$config, self::$db);
        $r = $this->ranking()->rank($this->ship($id));
        $this->assertFalse($r['enabled']);
        $this->assertContains('Sudden Death / Ironman', (string)$r['off_reason']);
    }
}
