<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\UniverseGenerator;

/** Universe creation and reset (UniverseGenerator), as used by scripts/create_universe.php and Admin -> Universe. */
class UniverseGeneratorTest extends DbTestCase
{
    private function gen(): UniverseGenerator
    {
        return $this->svc('universeGenerator');
    }

    private function count(string $sql, array $p = []): int
    {
        return (int)$this->db()->fetchOne($sql, $p)['c'];
    }

    public function testCreatesAConnectedUniverseWithZonesAndPlanets(): void
    {
        $this->assertSame('INVALID_SECTORS', $this->gen()->create(5, 10)['code']);
        $this->assertSame('INVALID_SECTORS', $this->gen()->create((int)self::$config['game']['sector_max'] + 1, 10)['code']);
        $this->assertSame('INVALID_PLANETS', $this->gen()->create(50, -1)['code']);

        $r = $this->gen()->create(120, 30);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(120, $this->count('SELECT COUNT(*) AS c FROM universe'));
        $this->assertSame(120, $this->count('SELECT MAX(sector_id) AS c FROM universe'));
        // 10% of the 30 planets (issue #217) go to the NPC factions; the planet count stays what was asked for.
        $this->assertSame(30, $this->count('SELECT COUNT(*) AS c FROM planets'));
        $this->assertSame(27, $this->count('SELECT COUNT(*) AS c FROM planets WHERE owner IS NULL'));
        $this->assertSame(3, $this->count('SELECT COUNT(*) AS c FROM planets p JOIN npc_profiles n ON n.ship_id = p.owner'));
        $this->assertSame(3, array_sum($r['npc_planets']));
        $this->assertSame($r['links'], $this->count('SELECT COUNT(*) AS c FROM links'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM links l WHERE NOT EXISTS
            (SELECT 1 FROM links b WHERE b.link_start = l.link_dest AND b.link_dest = l.link_start)'), 'every link goes both ways');

        $one = $this->db()->fetchOne('SELECT is_starbase, zone_id FROM universe WHERE sector_id = 1');
        $this->assertTrue((bool)$one['is_starbase']);
        $this->assertSame(2, (int)$one['zone_id']);
        $this->assertTrue((bool)$this->db()->fetchOne('SELECT is_federation FROM zones WHERE zone_id = 2')['is_federation']);
        $this->assertGreaterThan(0, $this->count('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 3'));
        $this->assertGreaterThan(0, $this->count('SELECT COUNT(*) AS c FROM universe WHERE zone_id = 4'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM universe WHERE is_starbase AND zone_id IN (3, 4)'));

        // Every sector is reachable from sector 1.
        $seen = [1 => true];
        $queue = [1];
        while ($queue) {
            foreach ($this->db()->fetchAll('SELECT link_dest FROM links WHERE link_start = :s', ['s' => array_shift($queue)]) as $l) {
                if (!isset($seen[(int)$l['link_dest']])) {
                    $seen[(int)$l['link_dest']] = true;
                    $queue[] = (int)$l['link_dest'];
                }
            }
        }
        $this->assertCount(120, $seen);

        $this->assertSame('UNIVERSE_EXISTS', $this->gen()->create(50, 5)['code']);
        $status = $this->gen()->status();
        $this->assertSame(120, $status['sectors']);
        $this->assertSame(30, $status['planets']);
    }

    public function testResetKeepingThePlayers(): void
    {
        $this->makeUniverse(12);
        $p = $this->makePlayer('Old Timer', ['sector' => 7, 'credits' => 123456]);
        $teams = new \BNT\Models\Team($this->db());
        $teamId = (int)$teams->create($p, 'Veterans');
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Homestead', 7, :o)", ['o' => $p]);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = 1 WHERE ship_id = :id', ['id' => $p]);
        $this->db()->execute('INSERT INTO ship_known_ports (ship_id, sector_id) VALUES (:s, 3)', ['s' => $p]);
        $this->db()->execute("INSERT INTO ship_explored_sectors (ship_id, sector_id, how) VALUES (:s, 7, 'visit'), (:s, 9, 'scan')", ['s' => $p]);

        $this->assertSame('INVALID_MODE', $this->gen()->reset('everything', 40, 5)['code']);
        $this->assertSame('INVALID_SECTORS', $this->gen()->reset('keep_players', 2, 5)['code']);
        $this->assertSame(12, $this->count('SELECT COUNT(*) AS c FROM universe'), 'nothing touched by a refused reset');

        $r = $this->gen()->reset('keep_players', 40, 6);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('all ships are in sector 1', $r['message']);
        $this->assertSame(40, $this->count('SELECT COUNT(*) AS c FROM universe'));
        $this->assertSame(6, $this->count('SELECT COUNT(*) AS c FROM planets'));
        $this->assertSame(0, $this->count("SELECT COUNT(*) AS c FROM planets WHERE planet_name = 'Homestead'"));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM ship_known_ports'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM ship_explored_sectors'), 'the old map\'s explored sectors are forgotten');
        $ship = $this->ship($p);
        $this->assertSame(1, (int)$ship['sector']);
        $this->assertFalse((bool)$ship['on_planet']);
        $this->assertSame(123456, (int)$ship['credits']);
        $this->assertSame($teamId, (int)$ship['team']);
        $this->assertSame('The galaxy has been remade', $this->db()->fetchOne('SELECT headline FROM news ORDER BY news_id DESC LIMIT 1')['headline']);
    }

    public function testResetWipingEverything(): void
    {
        $this->makeUniverse(12);
        $p = $this->makePlayer('Gone Soon');
        $q = $this->makePlayer('Also Gone');
        (new \BNT\Models\Team($this->db()))->create($p, 'Doomed');
        $this->svc('banService')->ban($q, null, 'cheating', null);
        $this->svc('banService')->ban(null, '198.51.100.0/24', 'spam', null);
        $this->svc('announcementService')->create('Season ends Friday');
        $this->db()->execute('UPDATE zones SET owner = :p WHERE zone_id = 3', ['p' => $p]);

        $r = $this->gen()->reset('wipe_all', 30, 4);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM ships'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM teams'));
        $this->assertSame(1, $this->count('SELECT COUNT(*) AS c FROM bans'), 'the IP ban stays, the account ban goes');
        $this->assertSame(1, $this->count('SELECT COUNT(*) AS c FROM announcements'));
        $this->assertSame(4, $this->count('SELECT COUNT(*) AS c FROM zones WHERE owner IS NULL'));
        $this->assertSame(['A new game begins'], array_column($this->db()->fetchAll('SELECT headline FROM news'), 'headline'));
        $this->assertSame(30, $this->count('SELECT COUNT(*) AS c FROM universe'));
        $this->assertSame(1, $this->makePlayer('First Again'), 'ship ids start over');
    }
}
