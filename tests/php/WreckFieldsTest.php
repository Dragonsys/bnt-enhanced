<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\RuleNotices;
use BNT\Services\UniverseModifiers;

/** The Wreck Fields modifier (GitHub issue #77): salvage in any round, cargo and parts only. */
final class WreckFieldsTest extends DbTestCase
{
    private function modifiers(array $mods): void
    {
        $this->db()->execute("INSERT INTO npc_settings (key, value, updated_at) VALUES (:k, :v, now())
            ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value",
            ['k' => UniverseModifiers::KEY, 'v' => json_encode($mods, JSON_FORCE_OBJECT)]);
    }

    public function testSettingsAreChecked(): void
    {
        $m = UniverseModifiers::normalise(['wreck_fields' => '1'], self::$config)['modifiers'];
        $this->assertSame(['percent' => 35, 'claim_minutes' => 30, 'hours' => 48], $m['wreck_fields']);
        $m = UniverseModifiers::normalise(['wreck_fields' => '1', 'wreck_fields_percent' => 50, 'wreck_fields_claim_minutes' => 0,
            'wreck_fields_hours' => 12], self::$config)['modifiers'];
        $this->assertSame(['percent' => 50, 'claim_minutes' => 0, 'hours' => 12], $m['wreck_fields']);
        $this->assertContains('Wreck Fields (50% of cargo and parts; first claim 0 min; wrecks last 12 h)', UniverseModifiers::describe($m));
        foreach ([['wreck_fields_percent' => 0], ['wreck_fields_percent' => 101], ['wreck_fields_claim_minutes' => 1441], ['wreck_fields_hours' => 0]] as $bad) {
            $this->assertSame('INVALID_MODIFIER', UniverseModifiers::normalise(['wreck_fields' => '1'] + $bad, self::$config)['code'] ?? null, json_encode($bad));
        }
    }

    public function testADestroyedShipLeavesItsCargoAndPartsButNotItsCredits(): void
    {
        $this->makeUniverse(8);
        $salvage = $this->svc('salvageService');
        $combat = $this->svc('combatModel');

        // Off: nothing drops.
        $plain = $this->makePlayer('Plain', ['ship_ore' => 100]);
        $combat->destroyShip($plain);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM salvage')['n']);

        $this->modifiers(['wreck_fields' => ['percent' => 40, 'claim_minutes' => 30, 'hours' => 48]]);
        $victim = $this->makePlayer('Hulk', ['credits' => 1000000, 'ship_ore' => 1000, 'ship_goods' => 20, 'hull' => 2, 'engines' => 1,
            'dev_escapepod' => true]);
        $killer = $this->makePlayer('Raider', ['turns' => 10]);
        $tech = $salvage->techValue($this->ship($victim));

        $combat->destroyShip($victim, $killer);
        $w = $salvage->inSector(5, $killer)[0];
        $this->assertSame((int)floor($tech * 0.4), (int)$w['credits'], 'parts only, no ship credits');
        $this->assertSame([400, 8], [(int)$w['ore'], (int)$w['goods']]);
        $this->assertSame($killer, (int)$w['claim_ship_id']);
        $this->assertSame(1000000, (int)$this->ship($victim)['credits'], 'the captain keeps their credits');
        $this->assertNull($this->ship($victim)['eliminated_at'], 'no Ironman elimination');
        $this->assertTrue((bool)$this->ship($victim)['dev_escapepod'], 'the escape pod still works');
        $hours = (float)$this->db()->fetchOne('SELECT EXTRACT(EPOCH FROM expires_at - now()) / 3600 AS h FROM salvage')['h'];
        $this->assertTrue($hours > 47.9 && $hours <= 48.0, "lasts 48 hours ($hours)");

        $r = $salvage->claim($this->ship($killer), (int)$w['salvage_id']);
        $this->assertTrue($r['success'], $r['error'] ?? '');

        // NPC wrecks too, open to anyone at once.
        $npc = $this->makePlayer('Drone', ['is_npc' => true, 'credits' => 5000, 'ship_organics' => 50]);
        $combat->destroyShip($npc);
        $open = array_values(array_filter($salvage->inSector(5, $killer), fn($w) => $w['from_name'] === 'Drone'));
        $this->assertCount(1, $open);
        $this->assertSame(20, (int)$open[0]['organics']);
        $this->assertTrue($open[0]['can_claim']);
    }

    public function testIronmanSalvageWinsWhenBothAreOn(): void
    {
        $this->makeUniverse(8);
        $this->modifiers(['ironman' => ['death_penalty' => 'cooldown_reset', 'cooldown_hours' => 24, 'rogue_defence_hours' => 24,
            'salvage_percent' => 10, 'salvage_claim_minutes' => 30, 'salvage_hours' => 48],
            'wreck_fields' => ['percent' => 60, 'claim_minutes' => 30, 'hours' => 48]]);
        $s = $this->svc('salvageService')->settings();
        $this->assertSame([10, true], [$s['percent'], $s['credits']]);
        $victim = $this->makePlayer('Both', ['credits' => 1000000]);
        $this->svc('combatModel')->destroyShip($victim);
        $this->assertSame(900000, (int)$this->ship($victim)['credits'], 'Ironman wrecks hold credits');
        $this->assertNotNull($this->ship($victim)['eliminated_at']);
        $this->assertSame(1, (int)$this->db()->fetchOne('SELECT COUNT(*) AS n FROM salvage')['n'], 'one wreck, not two');
    }

    public function testTheRuleShowsOnCombat(): void
    {
        \BNT\Services\GameRules::startRound(self::$db, 'standard', ['round_hours' => 720], 'random_web',
            ['wreck_fields' => ['percent' => 25, 'claim_minutes' => 15, 'hours' => 6]]);
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $notices = $this->svc('ruleNotices');
        $rules = array_column($notices->all(), null, 'key');
        $this->assertContains('25% of its cargo and equipment value', $rules['wreck_fields']['text'] ?? '');
        $this->assertContains('first claim for 15 minutes; wrecks last 6 hours', $rules['wreck_fields']['text']);
        $this->assertSame(['combat'], $rules['wreck_fields']['pages']);
    }
}
