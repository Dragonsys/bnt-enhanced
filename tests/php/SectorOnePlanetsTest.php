<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Sector 1 never holds a planet (GitHub issue #71): universe creation, genesis, the database and the migration. */
class SectorOnePlanetsTest extends DbTestCase
{
    private function count(string $sql, array $p = []): int
    {
        return (int)$this->db()->fetchOne($sql, $p)['c'];
    }

    public function testANewUniverseHasNoPlanetInSectorOne(): void
    {
        // 600 planets over 12 sectors: before the fix, sector 1 got about 50 of them.
        $r = $this->svc('universeGenerator')->create(12, 600);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(600, $this->count('SELECT COUNT(*) AS c FROM planets'));
        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM planets WHERE sector_id = 1'));
    }

    public function testTheDatabaseRefusesAPlanetInSectorOne(): void
    {
        $this->makeUniverse(6);
        $refused = false;
        try {
            $this->db()->execute("INSERT INTO planets (planet_name, sector_id) VALUES ('Nope', 1)");
        } catch (\Throwable $e) {
            $refused = str_contains($e->getMessage(), 'chk_planet_not_sector_1');
        }
        $this->assertTrue($refused, 'the check constraint stops it');
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id) VALUES ('Fine', 2)");
        $this->assertSame(1, $this->count('SELECT COUNT(*) AS c FROM planets'));
    }

    public function testGenesisIsRefusedInSectorOne(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Maker', ['sector' => 1, 'dev_genesis' => 1]);
        $this->assertSame(['Planets cannot be created in Sector 1', 'RESTRICTED_SECTOR'],
            $this->svc('deviceService')->genesisBlocked($this->ship($a)));
    }

    public function testTheMigrationMovesExistingPlanetsAndTheShipsOnThem(): void
    {
        $this->makeUniverse(8);
        $a = $this->makePlayer('Lander', ['sector' => 1]);
        $this->db()->execute('ALTER TABLE planets DROP CONSTRAINT chk_planet_not_sector_1');
        $p = (int)$this->db()->fetchOne("INSERT INTO planets (planet_name, sector_id, owner) VALUES ('Old Keep', 1, :a) RETURNING planet_id", ['a' => $a])['planet_id'];
        $this->db()->execute("INSERT INTO planets (planet_name, sector_id) VALUES ('Old Rock', 1), ('Elsewhere', 5)");
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :a', ['p' => $p, 'a' => $a]);

        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/fix_no_planets_in_sector_1.sql'));

        $this->assertSame(0, $this->count('SELECT COUNT(*) AS c FROM planets WHERE sector_id = 1'));
        $this->assertSame(3, $this->count('SELECT COUNT(*) AS c FROM planets'), 'planets are moved, not deleted');
        $this->assertSame(5, $this->count("SELECT sector_id AS c FROM planets WHERE planet_name = 'Elsewhere'"), 'others stay put');
        $moved = $this->count('SELECT sector_id AS c FROM planets WHERE planet_id = :p', ['p' => $p]);
        $ship = $this->ship($a);
        $this->assertSame($moved, (int)$ship['sector'], 'the landed ship moves with its planet');
        $this->assertTrue((bool)$ship['on_planet']);
        $this->assertSame(1, $this->count("SELECT COUNT(*) AS c FROM pg_constraint WHERE conname = 'chk_planet_not_sector_1'"));

        // Running it again changes nothing.
        $this->db()->getConnection()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/database/migrations/fix_no_planets_in_sector_1.sql'));
        $this->assertSame($moved, $this->count('SELECT sector_id AS c FROM planets WHERE planet_id = :p', ['p' => $p]));
    }
}
