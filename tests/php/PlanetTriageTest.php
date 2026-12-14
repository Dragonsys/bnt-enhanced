<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\PlanetTriageService;

/** The planet triage table (GitHub issue #93): what needs attention across a captain's planets and the team's. */
class PlanetTriageTest extends DbTestCase
{
    private function triage(): PlanetTriageService
    {
        return $this->svc('planetTriageService');
    }

    private function planet(string $name, int $sector, int $owner, array $over = []): int
    {
        $cols = $over + ['colonists' => 100000, 'fighters' => 100, 'torps' => 10, 'base' => true, 'organics' => 1000000];
        $set = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($cols)));
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner) VALUES (:n, :s, :o)', ['n' => $name, 's' => $sector, 'o' => $owner]);
        $id = (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
        $params = array_map(fn($v) => is_bool($v) ? ($v ? 't' : 'f') : $v, $cols);
        $this->db()->execute("UPDATE planets SET $set WHERE planet_id = :id", $params + ['id' => $id]);
        return $id;
    }

    private function byName(array $rows): array
    {
        return array_column($rows, null, 'name');
    }

    public function testNoFilterRaisesNoDeprecationNotice(): void
    {
        // Issue #181: with no filter, PHP 8.5 warned about null as an array key on the My Planets page.
        $this->makeUniverse(10);
        $me = $this->makePlayer('Governor');
        $this->planet('Fine', 2, $me);
        $notices = [];
        set_error_handler(function (int $no, string $msg) use (&$notices): bool {
            $notices[] = $msg;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED | E_WARNING | E_NOTICE);
        try {
            $all = $this->triage()->triage($me);
            $unknown = $this->triage()->triage($me, 'no-such-filter');
            $starving = $this->triage()->triage($me, 'starving');
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $notices, 'no PHP notices: ' . implode('; ', $notices));
        $this->assertNull($all['filter']);
        $this->assertCount(1, $all['planets']);
        $this->assertNull($unknown['filter'], 'an unknown filter is ignored');
        $this->assertCount(1, $unknown['planets']);
        $this->assertSame('starving', $starving['filter']);
        $this->assertCount(0, $starving['planets']);
    }

    public function testEachCheckFindsThePlanetsThatNeedAttention(): void
    {
        $this->makeUniverse(10);
        $me = $this->makePlayer('Governor');
        $this->planet('Fine', 2, $me);
        // 20% of production goes to ore and the ore store is full.
        $this->planet('Clogged', 3, $me, ['ore' => 100000000]);
        $this->planet('Hungry', 4, $me, ['organics' => 0, 'prod_organics' => 0, 'prod_ore' => 40]);
        $this->planet('Naked', 5, $me, ['fighters' => 0, 'torps' => 0, 'base' => false]);
        $this->planet('Rich', 6, $me, ['credits' => 9800000, 'base' => false]);
        $hit = $this->planet('Besieged', 7, $me);
        $this->svc('attackLogModel')->logAttack(1, 'Raider', $me, 'Besieged', 'planet', 'success', 40, 7);
        $this->svc('attackLogModel')->logAttack(1, 'Raider', $me, 'Fine', 'planet', 'success', 40, 9);  // another sector: not Fine
        $this->db()->execute("UPDATE attack_logs SET timestamp = now() - interval '2 days' WHERE sector = 9");
        $this->svc('attackLogModel')->logAttack(1, 'Raider', $me, 'Fine', 'planet', 'failure', 0, 9);

        $t = $this->triage()->triage($me);
        $rows = $this->byName($t['planets']);
        $this->assertCount(6, $rows);
        $this->assertSame([], $rows['Fine']['flags']);
        $this->assertSame(['idle', 'storage'], $rows['Clogged']['flags']);
        $this->assertSame(20.0, $rows['Clogged']['idle_percent']);
        $this->assertSame('ore', $rows['Clogged']['fullest']);
        $this->assertSame(['starving'], $rows['Hungry']['flags']);
        $this->assertSame(['undefended', 'no_base'], $rows['Naked']['flags']);
        $this->assertSame(['storage', 'no_base'], $rows['Rich']['flags'], '98% of the 10M unbased credit limit');
        $this->assertSame('credits', $rows['Rich']['fullest']);
        $this->assertSame(['attacked'], $rows['Besieged']['flags']);
        $this->assertNotNull($rows['Besieged']['attacked_at']);
        $this->assertSame(1000, $rows['Fine']['production'], '1% of 100,000 colonists');
        $this->assertSame(['idle' => 1, 'storage' => 2, 'starving' => 1, 'undefended' => 1, 'no_base' => 2, 'attacked' => 1], $t['counts']);
        $this->assertSame($hit, $rows['Besieged']['planet_id']);

        // Filters keep only the matching planets; unknown ones show everything.
        $this->assertSame(['Naked', 'Rich'], array_column($this->triage()->triage($me, 'no_base')['planets'], 'name'));
        $this->assertCount(6, $this->triage()->triage($me, 'bogus')['planets']);
    }

    public function testSortingAndTeamPlanets(): void
    {
        $this->makeUniverse(10);
        $me = $this->makePlayer('Lead');
        $mate = $this->makePlayer('Mate');
        $outsider = $this->makePlayer('Outsider');
        $this->planet('Bravo', 4, $me, ['colonists' => 5000]);
        $this->planet('alpha', 8, $me, ['colonists' => 90000]);
        $this->planet('Charlie', 2, $me, ['colonists' => 20000]);
        $teams = new \BNT\Models\Team($this->db());
        $team = (int)$teams->create($me, 'Triage Guild');
        $teams->addMember($mate, $team);
        $this->planet('Shared', 6, $mate, ['corp' => $team]);
        $this->planet('Private', 7, $mate);
        $this->planet('Foreign', 9, $outsider, ['corp' => $team]);  // not a member: not shown

        $this->assertSame(['alpha', 'Bravo', 'Charlie'], array_column($this->triage()->triage($me)['planets'], 'name'));
        $t = $this->triage()->triage($me, null, 'colonists', 'desc');
        $this->assertSame(['alpha', 'Charlie', 'Bravo'], array_column($t['planets'], 'name'));
        $this->assertSame(['colonists', 'desc'], [$t['sort'], $t['dir']]);
        $this->assertSame([2, 4, 8], array_column($this->triage()->triage($me, null, 'sector')['planets'], 'sector'));
        $this->assertSame('name', $this->triage()->triage($me, null, 'nonsense')['sort']);

        $this->assertSame(['Shared'], array_column($t['team_planets'], 'name'));
        $this->assertSame('Mate', $t['team_planets'][0]['owner_name']);
        $this->assertSame([], $this->triage()->triage($outsider)['team_planets']);
        $this->assertSame(['Private', 'Shared'], array_column($this->triage()->triage($mate)['planets'], 'name'));
    }
}
