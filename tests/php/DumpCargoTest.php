<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\DumpCargoService;
use BNT\Services\GameSettings;
use BNT\Services\SalvageService;

/** Issue #264: dump cargo. Amounts are validated, it costs turns, Federation space refuses it, and the cargo becomes debris. */
class DumpCargoTest extends DbTestCase
{
    private function dumper(array $over = []): int
    {
        static $n = 0;
        return $this->makePlayer('Dumper' . ++$n, $over + ['sector' => 5, 'turns' => 10, 'ship_ore' => 100, 'ship_organics' => 50,
            'ship_goods' => 40, 'ship_energy' => 30, 'ship_colonists' => 20, 'alignment' => 0]);
    }

    private function service(array $dump = []): DumpCargoService
    {
        $config = self::$config;
        $config['dump_cargo'] = $dump + ($config['dump_cargo'] ?? []);
        return new DumpCargoService($this->db(), $this->svc('salvageService'), $this->svc('sectorRules'), $this->svc('alignmentService'), $config);
    }

    private function debris(int $sector = 5): array
    {
        return $this->db()->fetchAll('SELECT * FROM salvage WHERE sector_id = :s ORDER BY salvage_id', ['s' => $sector]);
    }

    public function testDumpTakesTheCargoAndATurnAndLeavesDebris(): void
    {
        $this->makeUniverse(8);
        $id = $this->dumper();
        $r = $this->svc('dumpCargoService')->dump($this->ship($id), ['ore' => '30', 'goods' => 40, 'energy' => '', 'colonists' => 0]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(['ore' => 30, 'goods' => 40], $r['dumped']);
        $this->assertSame(1, $r['turns_spent']);
        $this->assertContains('You dumped 30 ore, 40 goods', $r['message']);

        $ship = $this->ship($id);
        $this->assertSame(70, (int)$ship['ship_ore']);
        $this->assertSame(0, (int)$ship['ship_goods']);
        $this->assertSame(30, (int)$ship['ship_energy'], 'untouched');
        $this->assertSame(9, (int)$ship['turns']);
        $this->assertSame(0, $this->alignmentOf($id), 'only colonists cost alignment');

        $debris = $this->debris();
        $this->assertCount(1, $debris);
        $d = $debris[0];
        $this->assertSame((int)$r['debris_id'], (int)$d['salvage_id']);
        $this->assertSame(SalvageService::DEBRIS, $d['from_name']);
        $this->assertNull($d['claim_ship_id'], 'no first claim: anyone may scoop it');
        $this->assertSame([30, 0, 40, 0, 0, 0], [(int)$d['ore'], (int)$d['organics'], (int)$d['goods'], (int)$d['energy'], (int)$d['colonists'], (int)$d['credits']]);
        $hours = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM (expires_at - now())) / 3600 AS h FROM salvage WHERE salvage_id = :id', ['id' => $d['salvage_id']])['h'];
        $this->assertTrue(abs(48 - $hours) < 0.1, 'hours: ' . $hours);

        // Another ship in the sector sees it, may claim it at once and scoops it for a turn.
        $other = $this->makePlayer('Scavenger', ['sector' => 5, 'turns' => 10, 'ship_ore' => 0, 'ship_organics' => 0, 'ship_goods' => 0, 'ship_energy' => 0, 'ship_colonists' => 0]);
        $seen = $this->svc('salvageService')->inSector(5, $other);
        $this->assertCount(1, $seen);
        $this->assertTrue($seen[0]['can_claim']);
        $c = $this->svc('salvageService')->claim($this->ship($other), (int)$d['salvage_id']);
        $this->assertTrue($c['success'], $c['error'] ?? '');
        $this->assertContains('from the jettisoned cargo', $c['message']);
        $this->assertSame(30, (int)$this->ship($other)['ship_ore']);
        $this->assertSame(40, (int)$this->ship($other)['ship_goods']);
        $this->assertSame([], $this->debris(), 'scooped clean');
    }

    public function testBadAmountsAreRefusedAndChangeNothing(): void
    {
        $this->makeUniverse(8);
        $id = $this->dumper();
        $svc = $this->svc('dumpCargoService');
        $cases = [
            'negative' => [['ore' => -1], 'INVALID_AMOUNT'],
            'negative string' => [['ore' => '-5'], 'INVALID_AMOUNT'],
            'text' => [['ore' => 'abc'], 'INVALID_AMOUNT'],
            'decimal' => [['ore' => '2.5'], 'INVALID_AMOUNT'],
            'float' => [['ore' => 2.5], 'INVALID_AMOUNT'],
            'boolean' => [['ore' => true], 'INVALID_AMOUNT'],
            'more than held' => [['ore' => 101], 'INSUFFICIENT_CARGO'],
            'one of two too many' => [['ore' => 10, 'colonists' => 21], 'INSUFFICIENT_CARGO'],
            'unknown commodity' => [['credits' => 5], 'INVALID_COMMODITY'],
            'contraband is not dumpable' => [['contraband' => 1], 'INVALID_COMMODITY'],
            'nothing' => [[], 'NOTHING_TO_DUMP'],
            'only zeros and blanks' => [['ore' => 0, 'goods' => ''], 'NOTHING_TO_DUMP'],
        ];
        foreach ($cases as $label => [$amounts, $code]) {
            $r = $svc->dump($this->ship($id), $amounts);
            $this->assertFalse($r['success'], $label);
            $this->assertSame($code, $r['code'], $label);
        }
        $ship = $this->ship($id);
        $this->assertSame(10, (int)$ship['turns']);
        $this->assertSame(100, (int)$ship['ship_ore']);
        $this->assertSame(20, (int)$ship['ship_colonists']);
        $this->assertSame([], $this->debris());
        $this->assertSame(0, $this->logCount($id, 'dump_colonists'));

        // Exactly what you hold is fine.
        $this->assertTrue($svc->dump($this->ship($id), ['ore' => 100])['success']);
        $this->assertSame(0, (int)$this->ship($id)['ship_ore']);
    }

    public function testItCostsTurnsAndNeedsThem(): void
    {
        $this->makeUniverse(8);
        $broke = $this->dumper(['turns' => 0]);
        $r = $this->svc('dumpCargoService')->dump($this->ship($broke), ['ore' => 1]);
        $this->assertFalse($r['success']);
        $this->assertSame('INSUFFICIENT_TURNS', $r['code']);
        $this->assertSame(100, (int)$this->ship($broke)['ship_ore']);
        $this->assertSame([], $this->debris());

        // The cost is a setting: 3 turns, then free.
        $id = $this->dumper(['turns' => 5]);
        $r = $this->service(['turns' => 3])->dump($this->ship($id), ['ore' => 1]);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(3, $r['turns_spent']);
        $this->assertSame(2, (int)$this->ship($id)['turns']);
        $this->assertSame('INSUFFICIENT_TURNS', $this->service(['turns' => 3])->dump($this->ship($id), ['ore' => 1])['code']);
        $free = $this->service(['turns' => 0])->dump($this->ship($id), ['ore' => 1]);
        $this->assertTrue($free['success']);
        $this->assertSame(2, (int)$this->ship($id)['turns'], 'free at 0 turns');
        $this->assertSame(1, $this->svc('dumpCargoService')->turns(), 'default is 1 turn');
    }

    public function testNotInFederationSpace(): void
    {
        $this->makeUniverse(8);
        $inFed = $this->dumper(['sector' => 2]);   // sector 2 is in Federation space
        $svc = $this->svc('dumpCargoService');
        $this->assertSame('You cannot dump cargo in Federation space', $svc->view($this->ship($inFed))['refusal']);
        $r = $svc->dump($this->ship($inFed), ['ore' => 10]);
        $this->assertFalse($r['success']);
        $this->assertSame('FEDERATION_SPACE', $r['code']);
        $ship = $this->ship($inFed);
        $this->assertSame(10, (int)$ship['turns']);
        $this->assertSame(100, (int)$ship['ship_ore']);
        $this->assertSame([], $this->debris(2));

        $outside = $this->dumper(['sector' => 3]);
        $this->assertNull($svc->view($this->ship($outside))['refusal']);
        $this->assertTrue($svc->dump($this->ship($outside), ['ore' => 10])['success']);
    }

    public function testDumpsInOneSectorShareOneDebrisFieldThatExpiresLikeAWreck(): void
    {
        $this->makeUniverse(8);
        $a = $this->dumper();
        $b = $this->dumper();
        $svc = $this->svc('dumpCargoService');
        $first = $svc->dump($this->ship($a), ['ore' => 10, 'colonists' => 2]);
        $this->db()->execute("UPDATE salvage SET expires_at = now() + interval '1 hour'");
        $second = $svc->dump($this->ship($b), ['ore' => 5, 'energy' => 7]);
        $this->assertSame($first['debris_id'], $second['debris_id']);
        $field = $this->debris();
        $this->assertCount(1, $field);
        $this->assertSame([15, 7, 2], [(int)$field[0]['ore'], (int)$field[0]['energy'], (int)$field[0]['colonists']]);
        $hours = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM (expires_at - now())) / 3600 AS h FROM salvage')['h'];
        $this->assertTrue(abs(48 - $hours) < 0.1, 'hours: ' . $hours);

        // Another sector gets its own field; a wreck in the sector is not mixed with debris.
        $c = $this->dumper(['sector' => 6]);
        $svc->dump($this->ship($c), ['goods' => 3]);
        $this->assertCount(1, $this->debris(6));
        $this->db()->execute("INSERT INTO salvage (sector_id, from_name, claim_until, expires_at, ore) VALUES (5, 'Some Wreck', now(), now() + interval '1 day', 9)");
        $svc->dump($this->ship($a), ['ore' => 1]);
        $this->assertCount(2, $this->debris(5));

        // Expired debris is cleared by the scheduler's job and a new dump starts a new field.
        $this->db()->execute("UPDATE salvage SET expires_at = now() - interval '1 minute' WHERE from_name = :n", ['n' => SalvageService::DEBRIS]);
        $this->assertSame([], array_filter($this->svc('salvageService')->inSector(5, $a), fn($r) => $r['from_name'] === SalvageService::DEBRIS));
        $third = $svc->dump($this->ship($a), ['ore' => 1]);
        $this->assertTrue($first['debris_id'] !== $third['debris_id'], 'a new field');
        $this->assertSame(2, $this->svc('salvageService')->clearExpired(), 'the expired fields in sectors 5 and 6');
    }

    public function testDebrisLastsAsLongAsTheRoundsWrecks(): void
    {
        $this->makeUniverse(8);
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES ('universe.modifiers', :v, now())",
            ['v' => json_encode(['wreck_fields' => ['percent' => 35, 'claim_minutes' => 30, 'hours' => 6]])]);
        $id = $this->dumper();
        $this->assertSame(6, $this->svc('salvageService')->debrisHours());
        $this->svc('dumpCargoService')->dump($this->ship($id), ['ore' => 1]);
        $hours = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM (expires_at - now())) / 3600 AS h FROM salvage')['h'];
        $this->assertTrue(abs(6 - $hours) < 0.1, 'hours: ' . $hours);
    }

    public function testDumpingColonistsCostsAlignment(): void
    {
        $this->makeUniverse(8);
        $id = $this->dumper();
        $svc = $this->svc('dumpCargoService');

        $svc->dump($this->ship($id), ['ore' => 10]);
        $this->assertSame(0, $this->logCount($id, 'dump_colonists'), 'ore is free of penalty');

        $r = $svc->dump($this->ship($id), ['colonists' => 5]);
        $this->assertSame(-10, $r['alignment_change']);
        $this->assertSame(-10, $this->alignmentOf($id));
        $this->assertSame(1, $this->logCount($id, 'dump_colonists'));
        $this->assertContains('cost you 10 alignment', $r['message']);
        $this->assertSame(15, (int)$this->ship($id)['ship_colonists']);
        $this->assertSame(5, (int)$this->debris()[0]['colonists'], 'colonists are salvageable');

        $off = $this->service(['colonist_penalty' => 0])->dump($this->ship($id), ['colonists' => 5]);
        $this->assertSame(0, $off['alignment_change']);
        $this->assertSame(-10, $this->alignmentOf($id), 'penalty 0 turns it off');
        $big = $this->service(['colonist_penalty' => 40])->dump($this->ship($id), ['colonists' => 1]);
        $this->assertSame(-40, $big['alignment_change']);
        $this->assertSame(-50, $this->alignmentOf($id));
    }

    public function testSettingsAreListedForTheAdmin(): void
    {
        $specs = GameSettings::specs();
        $this->assertSame('int', $specs['dump_cargo.turns']['type']);
        $this->assertSame([0, 10], [$specs['dump_cargo.turns']['min'], $specs['dump_cargo.turns']['max']]);
        $this->assertSame('int', $specs['dump_cargo.colonist_penalty']['type']);
        $this->assertSame(1, self::$config['dump_cargo']['turns']);
        $this->assertSame(10, self::$config['dump_cargo']['colonist_penalty']);
    }
}
