<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\KnownPorts;

/** Saved port prices per ship and their age (GitHub issue #88). */
final class KnownPortsTest extends DbTestCase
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

    private function known(): KnownPorts
    {
        return $this->svc('knownPorts');
    }

    public function testAgesReadNaturally(): void
    {
        $now = 1_800_000_000;
        $this->assertSame('never', KnownPorts::ago(null, $now));
        $this->assertSame('just now', KnownPorts::ago(date('c', $now - 20), $now));
        $this->assertSame('14m ago', KnownPorts::ago(date('c', $now - 14 * 60 - 5), $now));
        $this->assertSame('3h ago', KnownPorts::ago(date('c', $now - 3 * 3600 - 100), $now));
        $this->assertSame('2d ago', KnownPorts::ago(date('c', $now - 2 * 86400 - 100), $now));
    }

    public function testDockingAndTradingSaveThePricesTheShipSaw(): void
    {
        $this->makeUniverse(8);
        $id = $this->makePlayer('Trader', ['sector' => 3, 'credits' => 1000000, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0]);
        $trade = $this->svc('tradeService');

        // Docking at the ore port in sector 3: the port's prices and stock as shown to this ship.
        $trade->snapshotPort($this->ship($id), 3);
        $k = $this->known()->forShip($id)[0];
        $this->assertSame([3, 'ore', 'just now', false], [$k['sector_id'], $k['port_type'], $k['priced_ago'], $k['stale']]);
        $this->assertSame(150000, $k['prices']['ore']['stock']);
        $live = $trade->prices(self::$db->fetchOne('SELECT * FROM universe WHERE sector_id = 3'), $trade->bonusFor($this->ship($id)));
        $this->assertSame($live['ore']['buy'], $k['prices']['ore']['buy']);
        $this->assertContains('ore sells at', KnownPorts::summary($k['prices']));

        // A trade saves the prices after it: the stock went down.
        $r = $trade->trade($id, 'ore', 'buy', 50);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(150000 - 50, $this->known()->forShip($id)[0]['prices']['ore']['stock']);

        // In its own sector the ship sees the live prices, not the saved ones.
        self::$db->execute('UPDATE universe SET port_ore = 5000 WHERE sector_id = 3');
        $this->assertSame(150000 - 50, $this->known()->bySector($id)[3]['prices']['ore']['stock'], 'saved');
        $here = array_column($trade->knownPortsLive($this->ship($id)), null, 'sector_id')[3];
        $this->assertSame([true, 5000], [$here['live'], $here['prices']['ore']['stock']]);
        $this->assertTrue(KnownPorts::forApi($here)['live']);

        // Ports seen from a distance have no prices; snapshots older than the limit are stale.
        $trade->recordKnownPort($id, 4, 'organics');
        $rows = $this->known()->bySector($id);
        $this->assertSame([null, 'never'], [$rows[4]['prices'], $rows[4]['priced_ago']]);
        self::$db->execute("UPDATE ship_known_ports SET priced_at = now() - interval '30 hours' WHERE ship_id = :id AND sector_id = 3", ['id' => $id]);
        $rows = $this->known()->bySector($id);
        $this->assertSame(['1d ago', true], [$rows[3]['priced_ago'], $rows[3]['stale']]);
        self::$config['known_ports']['stale_hours'] = 48;
        self::$svc = Services::create(self::$config, self::$db);
        $this->assertFalse($this->known()->bySector($id)[3]['stale'], 'the admin can lengthen the limit');
        $api = KnownPorts::forApi($this->known()->bySector($id)[3]);
        $this->assertSame(['sector_id', 'name', 'port_type', 'starbase', 'seen_at', 'priced_at', 'prices', 'stale', 'live'], array_keys($api));
    }

    public function testTheLongRangeScanAndNpcsShowHowOldThePricesAre(): void
    {
        $this->makeUniverse(8);
        $id = $this->makePlayer('Scanner', ['sector' => 3, 'turns' => 100, 'sensors' => 10]);
        $this->svc('tradeService')->snapshotPort($this->ship($id), 5);
        self::$db->execute("UPDATE ship_known_ports SET priced_at = now() - interval '14 minutes' WHERE ship_id = :id", ['id' => $id]);

        $scan = $this->svc('navigationService')->longRangeScan($this->ship($id));
        $this->assertTrue($scan['success'], $scan['error'] ?? '');
        $bySector = array_column($scan['sectors'], null, 'sector_id');
        $this->assertSame('14m ago', $bySector[5]['prices_ago']);
        $this->assertNotNull($bySector[5]['prices_seen_at']);
        $this->assertNull($bySector[6]['prices_ago'], 'scanned only: no prices');
        $this->assertNull($this->known()->bySector($id)[6]['priced_at'], 'a scan does not save prices');

        // NPC captains see the same: the prices they saw and how long ago, or that they have none.
        $text = $this->svc('observationBuilder')->build($this->ship($id))['text'];
        $this->assertContains('[sector 5] GOODS sells goods', $text);
        $this->assertContains('prices you saw 14m ago: goods sells at', $text);
        $this->assertContains('prices unknown', $text);
    }
}
