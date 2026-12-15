<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Moving cargo between a ship and its planet (GitHub issue #223: fighters hit a column that does not exist). */
class PlanetTransferServiceTest extends DbTestCase
{
    /** @return array{0: int, 1: int} ship id, planet id */
    private function landed(array $shipOver = [], array $planetOver = []): array
    {
        $this->makeUniverse(10);
        $me = $this->makePlayer('Landlord', $shipOver + ['sector' => 5]);
        $cols = $planetOver + ['fighters' => 0, 'ore' => 0, 'credits' => 0];
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner) VALUES (:n, 5, :o)', ['n' => 'Home', 'o' => $me]);
        $pid = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $set = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($cols)));
        $this->db()->execute("UPDATE planets SET $set WHERE planet_id = :id", $cols + ['id' => $pid]);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $pid, 'id' => $me]);
        return [$me, $pid];
    }

    private function planetRow(int $pid): array
    {
        return $this->db()->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $pid]);
    }

    private function move(int $me, int $pid, string $resource, int $amount, string $direction): array
    {
        return $this->svc('planetTransferService')->transfer($this->ship($me), $pid, $resource, $amount, $direction);
    }

    public function testFightersMoveToThePlanetAndBack(): void
    {
        [$me, $pid] = $this->landed(['ship_fighters' => 80], ['fighters' => 5]);
        $r = $this->move($me, $pid, 'fighters', 30, 'to_planet');
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([50, 35], [(int)$this->ship($me)['ship_fighters'], (int)$this->planetRow($pid)['fighters']]);
        $r = $this->move($me, $pid, 'fighters', 20, 'to_ship');
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame([70, 15], [(int)$this->ship($me)['ship_fighters'], (int)$this->planetRow($pid)['fighters']]);
    }

    public function testCreditsAndCargoStillMove(): void
    {
        [$me, $pid] = $this->landed(['credits' => 1000, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0], ['ore' => 40]);
        $this->assertTrue($this->move($me, $pid, 'credits', 400, 'to_planet')['success']);
        $this->assertTrue($this->move($me, $pid, 'ore', 25, 'to_ship')['success']);
        $this->assertSame([600, 25], [(int)$this->ship($me)['credits'], (int)$this->ship($me)['ship_ore']]);
        $this->assertSame([400, 15], [(int)$this->planetRow($pid)['credits'], (int)$this->planetRow($pid)['ore']]);
    }

    public function testNotEnoughFightersOnEitherSide(): void
    {
        [$me, $pid] = $this->landed(['ship_fighters' => 10], ['fighters' => 5]);
        $r = $this->move($me, $pid, 'fighters', 11, 'to_planet');
        $this->assertSame('INSUFFICIENT_SHIP', $r['code']);
        $r = $this->move($me, $pid, 'fighters', 6, 'to_ship');
        $this->assertSame('INSUFFICIENT_PLANET', $r['code']);
        $this->assertSame([10, 5], [(int)$this->ship($me)['ship_fighters'], (int)$this->planetRow($pid)['fighters']]);
    }

    public function testTheShipTakesOnlyAsManyFightersAsItsComputerHolds(): void
    {
        // Computer level 0 holds 100 fighters, the same limit the starbase uses when selling them.
        [$me, $pid] = $this->landed(['ship_fighters' => 40, 'computer' => 0], ['fighters' => 500]);
        $r = $this->move($me, $pid, 'fighters', 61, 'to_ship');
        $this->assertFalse($r['success']);
        $this->assertSame('NO_FIGHTER_ROOM', $r['code']);
        $this->assertContains('room for only 60 more fighters', $r['error']);
        $this->assertSame([40, 500], [(int)$this->ship($me)['ship_fighters'], (int)$this->planetRow($pid)['fighters']]);
        $this->assertTrue($this->move($me, $pid, 'fighters', 60, 'to_ship')['success']);
        $this->assertSame(100, (int)$this->ship($me)['ship_fighters']);
        $this->assertSame('NO_FIGHTER_ROOM', $this->move($me, $pid, 'fighters', 1, 'to_ship')['code']);
        // A better computer holds more.
        $this->db()->execute('UPDATE ships SET computer = 3 WHERE ship_id = :id', ['id' => $me]);
        $this->assertTrue($this->move($me, $pid, 'fighters', 200, 'to_ship')['success']);
    }

    public function testRefusals(): void
    {
        [$me, $pid] = $this->landed(['ship_fighters' => 10], ['fighters' => 5]);
        $this->assertSame('INVALID_AMOUNT', $this->move($me, $pid, 'fighters', 0, 'to_planet')['code']);
        $this->assertSame('INVALID_RESOURCE', $this->move($me, $pid, 'torps', 1, 'to_planet')['code']);
        $this->assertSame('INVALID_DIRECTION', $this->move($me, $pid, 'fighters', 1, 'sideways')['code']);

        $other = $this->makePlayer('Stranger', ['ship_fighters' => 10]);
        $this->db()->execute('UPDATE ships SET on_planet = TRUE, planet_id = :p WHERE ship_id = :id', ['p' => $pid, 'id' => $other]);
        $this->assertSame('NOT_OWNER', $this->move($other, $pid, 'fighters', 1, 'to_planet')['code']);

        $this->db()->execute('UPDATE ships SET on_planet = FALSE, planet_id = 0 WHERE ship_id = :id', ['id' => $me]);
        $this->assertSame('NOT_ON_PLANET', $this->move($me, $pid, 'fighters', 1, 'to_planet')['code']);
        $this->assertSame([10, 5], [(int)$this->ship($me)['ship_fighters'], (int)$this->planetRow($pid)['fighters']]);
    }
}
