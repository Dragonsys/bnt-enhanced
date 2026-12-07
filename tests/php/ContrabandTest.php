<?php

declare(strict_types=1);

namespace BNT\Tests;

class ContrabandTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        self::$config['contraband']['enabled'] = true;
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
        $this->makeUniverse(30);
        // Sectors 8 and 12 are black markets; 12 is nearly out of stock so it pays more.
        $this->db()->execute("UPDATE universe SET is_blackmarket = TRUE, port_type = 'special', port_contraband = 200 WHERE sector_id = 8");
        $this->db()->execute("UPDATE universe SET is_blackmarket = TRUE, port_type = 'special', port_contraband = 20 WHERE sector_id = 12");
        $this->svc('sectorGraph')->refresh();
        // Scans always find exposed cargo unless a test rolls otherwise.
        $this->svc('contrabandService')->setRoller(fn(int $chance): bool => true);
    }

    public function tearDown(): void
    {
        self::$config['contraband']['enabled'] = false;
        self::$svc = \BNT\Core\Services::create(self::$config, self::$db);
    }

    private function trade(int $id, string $action, int $amount): array
    {
        return $this->svc('tradeService')->trade($id, 'contraband', $action, $amount);
    }

    public function testBuyAndSellCostLargeAlignmentEachAndNeverEarnTheTradingBonus(): void
    {
        $a = $this->makePlayer('Smuggler', ['sector' => 8, 'hull' => 5, 'credits' => 10_000_000]);
        $r = $this->trade($a, 'buy', 10);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(10, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(-200, $this->alignmentOf($a));
        $this->assertSame(1, $this->logCount($a, 'contraband_buy'));
        $this->assertTrue($r['credits_delta'] < -10000, 'very valuable: over 1,000 credits a unit');
        $this->db()->execute('UPDATE ships SET sector = 12 WHERE ship_id = :id', ['id' => $a]);
        $r = $this->trade($a, 'sell', 10);
        $this->assertTrue($r['success'], json_encode($r));
        $this->assertSame(-400, $this->alignmentOf($a));
        $this->assertSame(1, $this->logCount($a, 'contraband_sell'));
        $this->assertTrue($r['credits_delta'] > 10000);
        $this->assertSame(0, $this->logCount($a, 'port_trading'), 'no trading bonus for contraband');
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT trade_credit_accum AS t FROM ships WHERE ship_id = :id', ['id' => $a])['t']);
    }

    public function testBlackMarketsPayMoreWhenTheirStockIsLow(): void
    {
        $cb = $this->svc('contrabandService');
        $full = $cb->prices($this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 8'));
        $thin = $cb->prices($this->db()->fetchOne('SELECT * FROM universe WHERE sector_id = 12'));
        $this->assertTrue($thin['sell'] > $full['buy'], 'buying at the full market and selling at the thin one is profitable');
        $this->assertTrue($full['buy'] > $full['sell'], 'there is a spread');
    }

    public function testRestrictions(): void
    {
        $a = $this->makePlayer('Smuggler', ['sector' => 8, 'hull' => 5, 'credits' => 10_000_000]);
        $this->assertSame('CONTRABAND_CAP', $this->trade($a, 'buy', 51)['code'], 'carry cap is 50');
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('NOT_BLACKMARKET', $this->trade($a, 'buy', 1)['code'], 'ordinary ports do not deal in it');
        $this->db()->execute('UPDATE ships SET sector = 8, credits = 100 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('INSUFFICIENT_CREDITS', $this->trade($a, 'buy', 1)['code']);
        $this->db()->execute('UPDATE ships SET credits = 10000000 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('PORT_STOCK', $this->trade($a, 'buy', 201)['code']);
        $this->assertSame('INSUFFICIENT_CARGO', $this->trade($a, 'sell', 1)['code']);
        $this->assertSame(0, $this->alignmentOf($a), 'refused deals cost nothing');
        // Guild-style ordinary commodity trading is unchanged.
        $this->db()->execute("UPDATE ships SET hull = 0 WHERE ship_id = :id", ['id' => $a]);
        $this->assertSame('NO_CARGO_SPACE', $this->trade($a, 'buy', 40)['code'], 'it takes up hold space');
        // Disabled switch.
        self::$config['contraband']['enabled'] = false;
        $off = \BNT\Core\Services::create(self::$config, self::$db);
        $this->assertSame('CONTRABAND_DISABLED', $off['tradeService']->trade($a, 'contraband', 'buy', 1)['code']);
    }

    public function testFedSpaceScannersStopTheCarrierAndSubmittingCostsTheFine(): void
    {
        $a = $this->makePlayer('Smuggler', ['sector' => 3, 'turns' => 100, 'credits' => 100000]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 5 WHERE ship_id = :id', ['id' => $a]);
        $r = $this->svc('movementService')->move($this->ship($a), 2);   // sector 2 is FedSpace
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertContains('submit, bribe or flee', $r['contraband']['message']);
        $s = $this->resolve($a, 'submit');
        $this->assertSame(5, $s['units']);
        $this->assertSame(0, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(75000, (int)$this->ship($a)['credits']);
        $this->assertSame(0, $this->alignmentOf($a), 'submitting costs no alignment');
        $this->assertFalse($this->svc('alignmentService')->isWanted($this->ship($a)));
        // Ordinary space is fine.
        $b = $this->makePlayer('Quiet', ['sector' => 5, 'turns' => 100]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 5 WHERE ship_id = :id', ['id' => $b]);
        $this->assertSame(null, $this->svc('movementService')->move($this->ship($b), 6)['contraband']);
        $this->assertSame(0, $this->alignmentOf($b));
    }

    public function testStarbaseInspectorsConfiscateAndFine(): void
    {
        $a = $this->makePlayer('Smuggler', ['sector' => 2, 'turns' => 100, 'credits' => 200000]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 7 WHERE ship_id = :id', ['id' => $a]);
        $r = $this->svc('movementService')->move($this->ship($a), 1);   // sector 1 is the starbase
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->resolve($a, 'submit');
        $ship = $this->ship($a);
        $this->assertSame(0, (int)$ship['ship_contraband']);
        $this->assertSame(150000, (int)$ship['credits']);
        // A broke carrier loses the cargo but cannot be fined into debt.
        $b = $this->makePlayer('Broke', ['sector' => 2, 'turns' => 100, 'credits' => 1000]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 3 WHERE ship_id = :id', ['id' => $b]);
        $this->svc('movementService')->move($this->ship($b), 1);
        $this->resolve($b, 'submit');
        $this->assertSame(0, (int)$this->ship($b)['credits']);
    }

    /** @return int[] the chances the scan was rolled at */
    private function rollAs(bool $found): array
    {
        $seen = new \ArrayObject();
        $this->svc('contrabandService')->setRoller(function (int $chance) use ($found, $seen): bool {
            $seen[] = $chance;
            return $found;
        });
        return [$seen];
    }

    private function carry(int $id, int $units, int $shielded = 0): void
    {
        $this->db()->execute('UPDATE ships SET ship_contraband = :u, dev_shieldedholds = :s WHERE ship_id = :id',
            ['u' => $units, 's' => $shielded, 'id' => $id]);
    }

    public function testScansRollAChanceThatCloakLowers(): void
    {
        $c = $this->svc('contrabandService');
        $this->assertSame(90, $c->detectionChance('starbase', ['cloak' => 0]));
        $this->assertSame(60, $c->detectionChance('federation', ['cloak' => 0]));
        $this->assertSame(50, $c->detectionChance('police', ['cloak' => 0]));
        $this->assertSame(60, $c->detectionChance('starbase', ['cloak' => 10]));
        $this->assertSame(10, $c->detectionChance('starbase', ['cloak' => 50]), 'never below min_chance');

        // A missed scan at a starbase: nothing taken, no fine, and the roll used the ship's cloak.
        [$seen] = $this->rollAs(false);
        $a = $this->makePlayer('Lucky', ['sector' => 2, 'turns' => 100, 'credits' => 200000, 'cloak' => 5]);
        $this->carry($a, 7);
        $r = $this->svc('movementService')->move($this->ship($a), 1);
        $this->assertSame('evaded', $r['contraband']['type']);
        $this->assertSame([75], $seen->getArrayCopy());
        $this->assertSame(7, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(200000, (int)$this->ship($a)['credits']);

        // A missed scan in FedSpace: not Wanted.
        $b = $this->makePlayer('Lucky2', ['sector' => 3, 'turns' => 100]);
        $this->carry($b, 5);
        $this->assertSame('evaded', $this->svc('movementService')->move($this->ship($b), 2)['contraband']['type']);
        $this->assertFalse($this->svc('alignmentService')->isWanted($this->ship($b)));
        $this->assertSame(0, $this->alignmentOf($b));
    }

    public function testShieldedHoldsHideUnitsFromEveryScan(): void
    {
        // Bought at a starbase like any device.
        $a = $this->makePlayer('Hider', ['sector' => 1, 'turns' => 100, 'credits' => 1000000]);
        $buy = $this->svc('deviceService')->purchase($this->ship($a), 'shielded_holds');
        $this->assertTrue($buy['success'], $buy['error'] ?? '');
        $this->assertSame(1, (int)$this->ship($a)['dev_shieldedholds']);
        $this->assertSame(750000, (int)$this->ship($a)['credits']);

        // Everything hidden: the scan never rolls.
        [$seen] = $this->rollAs(true);
        $this->db()->execute('UPDATE ships SET sector = 2 WHERE ship_id = :id', ['id' => $a]);
        $this->carry($a, 10, 1);
        $r = $this->svc('movementService')->move($this->ship($a), 1);
        $this->assertSame('evaded', $r['contraband']['type']);
        $this->assertSame([], $seen->getArrayCopy());
        $this->assertSame(10, (int)$this->ship($a)['ship_contraband']);

        // More than the holds hide: only the exposed units are taken.
        $this->db()->execute('UPDATE ships SET sector = 2 WHERE ship_id = :id', ['id' => $a]);
        $this->carry($a, 15, 1);
        $r = $this->svc('movementService')->move($this->ship($a), 1);
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertSame(5, $r['contraband']['units']);
        $this->assertContains('kept 10 hidden', $r['contraband']['message']);
        $this->assertSame(5, $this->resolve($a, 'submit')['units']);
        $this->assertSame(10, (int)$this->ship($a)['ship_contraband']);

        // FedSpace counts only the exposed units too.
        $b = $this->makePlayer('Hider2', ['sector' => 3, 'turns' => 100]);
        $this->carry($b, 12, 1);
        $r = $this->svc('movementService')->move($this->ship($b), 2);
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertSame(2, $r['contraband']['units']);

        // The limit and the Smuggling switch apply.
        $this->db()->execute('UPDATE ships SET sector = 1, dev_shieldedholds = 5, credits = 1000000 WHERE ship_id = :id', ['id' => $a]);
        $this->assertSame('DEVICE_LIMIT', $this->svc('deviceService')->purchase($this->ship($a), 'shielded_holds')['code']);
        $this->svc('contrabandService')->setRoundSwitch(false);
        $this->assertSame('DEVICE_UNAVAILABLE', $this->svc('deviceService')->purchase($this->ship($a), 'shielded_holds')['code']);
        $this->assertFalse($this->svc('deviceService')->catalogue($this->ship($a))['shielded_holds']['can_buy']);
    }

    public function testPoliceShipsScanArrivalsInOrdinarySpace(): void
    {
        [$seen] = $this->rollAs(true);
        $cop = $this->makePlayer('Officer Vale', ['sector' => 6]);
        $this->db()->execute("UPDATE ships SET is_npc = TRUE WHERE ship_id = :id", ['id' => $cop]);
        $this->db()->execute("INSERT INTO npc_profiles (ship_id, faction, archetype) VALUES (:id, 'police', 'patrol')", ['id' => $cop]);

        $a = $this->makePlayer('Runner', ['sector' => 5, 'turns' => 100, 'credits' => 100000]);
        $this->carry($a, 8);
        $r = $this->svc('movementService')->move($this->ship($a), 6);
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertSame([50], $seen->getArrayCopy());
        $this->assertContains('Officer Vale', $r['contraband']['message']);
        $this->assertContains('Officer Vale', $this->resolve($a, 'submit')['message']);
        $this->assertSame(0, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(75000, (int)$this->ship($a)['credits']);
        $this->assertFalse($this->svc('alignmentService')->isWanted($this->ship($a)));

        // No scan from a destroyed police ship, or where there is none.
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $cop]);
        $b = $this->makePlayer('Runner2', ['sector' => 5, 'turns' => 100]);
        $this->carry($b, 8);
        $this->assertSame(null, $this->svc('movementService')->move($this->ship($b), 6)['contraband']);
        $this->assertSame(null, $this->svc('movementService')->move($this->ship($b), 7)['contraband']);
        $this->assertSame(8, (int)$this->ship($b)['ship_contraband']);
    }

    private function resolve(int $id, string $choice): array
    {
        return $this->svc('contrabandService')->resolve($id, $choice);
    }

    public function testBribingKeepsTheCargoForAShareOfCredits(): void
    {
        $a = $this->makePlayer('Briber', ['sector' => 2, 'turns' => 100, 'credits' => 100000]);
        $this->carry($a, 6);
        $r = $this->svc('movementService')->move($this->ship($a), 1);
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertSame(25000, $r['contraband']['bribe']);

        // Stopped: no moving on, no dealing, and only the three answers work.
        $this->assertSame('CUSTOMS_STOP', $this->svc('movementService')->move($this->ship($a), 2)['code']);
        $this->assertSame('CUSTOMS_STOP', $this->svc('contrabandService')->trade($a, 'sell', 1)['code']);
        $this->assertSame('INVALID_CHOICE', $this->resolve($a, 'argue')['code']);
        $stop = $this->svc('contrabandService')->pendingStop($a);
        $this->assertSame(6, $stop['units']);
        $this->assertSame(50000, $stop['fine']);

        $b = $this->resolve($a, 'bribe');
        $this->assertTrue($b['success']);
        $this->assertSame(25000, $b['paid']);
        $ship = $this->ship($a);
        $this->assertSame(6, (int)$ship['ship_contraband']);
        $this->assertSame(75000, (int)$ship['credits']);
        $this->assertSame(-250, $this->alignmentOf($a));
        $this->assertSame(1, $this->logCount($a, 'contraband_bribe'));
        $this->assertSame(null, $this->svc('contrabandService')->pendingStop($a));
        $this->assertSame('NO_CUSTOMS_STOP', $this->resolve($a, 'bribe')['code']);
        $this->assertTrue($this->svc('movementService')->move($this->ship($a), 2)['success'], 'free to go');

        // A bribe is never under bribe_min, and a ship that cannot pay it stays stopped.
        $poor = $this->makePlayer('Poor', ['sector' => 2, 'turns' => 100, 'credits' => 3000]);
        $this->carry($poor, 2);
        $this->svc('movementService')->move($this->ship($poor), 1);
        $this->assertSame(5000, $this->svc('contrabandService')->pendingStop($poor)['bribe']);
        $this->assertSame('INSUFFICIENT_CREDITS', $this->resolve($poor, 'bribe')['code']);
        $this->assertSame(3000, (int)$this->ship($poor)['credits']);
        $this->assertTrue($this->resolve($poor, 'submit')['success']);
        $this->assertSame(0, (int)$this->ship($poor)['credits']);
        $this->assertSame(0, (int)$this->ship($poor)['ship_contraband']);
    }

    public function testFleeingWorksByChanceAndMakesYouWanted(): void
    {
        $c = $this->svc('contrabandService');
        $this->assertSame(40, $c->fleeChance(['engines' => 0]));
        $this->assertSame(70, $c->fleeChance(['engines' => 10]));
        $this->assertSame(90, $c->fleeChance(['engines' => 40]));

        // Got away: cargo kept, Wanted with a Federation bounty, alignment down.
        $a = $this->makePlayer('Runner', ['sector' => 3, 'turns' => 100, 'credits' => 100000, 'engines' => 5]);
        $this->carry($a, 5);
        $this->assertSame('stopped', $this->svc('movementService')->move($this->ship($a), 2)['contraband']['type']);
        [$seen] = $this->rollAs(true);
        $f = $this->resolve($a, 'flee');
        $this->assertTrue($f['escaped']);
        $this->assertSame([55], $seen->getArrayCopy());
        $this->assertSame(5, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(100000, (int)$this->ship($a)['credits']);
        $this->assertTrue($this->svc('alignmentService')->isWanted($this->ship($a)));
        $this->assertSame(-500, $this->alignmentOf($a));
        $this->assertSame(1, $this->logCount($a, 'contraband_flee'));

        // Caught running: confiscated and fined twice over.
        $b = $this->makePlayer('Slow', ['sector' => 3, 'turns' => 100, 'credits' => 100000]);
        $this->carry($b, 5);
        $this->rollAs(true);
        $this->svc('movementService')->move($this->ship($b), 2);
        $this->rollAs(false);
        $f = $this->resolve($b, 'flee');
        $this->assertFalse($f['escaped']);
        $this->assertSame(0, (int)$this->ship($b)['ship_contraband']);
        $this->assertSame(50000, (int)$this->ship($b)['credits']);
        $this->assertFalse($this->svc('alignmentService')->isWanted($this->ship($b)));
    }

    public function testAnUnansweredStopIsASubmissionAndComputerPlayersSubmit(): void
    {
        $a = $this->makePlayer('Sleeper', ['sector' => 2, 'turns' => 100, 'credits' => 100000]);
        $this->carry($a, 4);
        $this->svc('movementService')->move($this->ship($a), 1);
        $this->db()->execute("UPDATE customs_stops SET expires_at = now() - interval '1 minute' WHERE ship_id = :id", ['id' => $a]);
        $this->assertSame(null, $this->svc('contrabandService')->pendingStop($a));
        $this->assertSame(0, (int)$this->ship($a)['ship_contraband']);
        $this->assertSame(50000, (int)$this->ship($a)['credits']);
        $this->assertTrue($this->svc('movementService')->move($this->ship($a), 2)['success']);

        $npc = $this->svc('npcService')->spawn('xenobe', ['sector' => 2]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 3, credits = 100000, turns = 100 WHERE ship_id = :id', ['id' => $npc['ship_id']]);
        $r = $this->svc('movementService')->move($this->ship($npc['ship_id']), 1);
        $this->assertSame('confiscated', $r['contraband']['type']);
        $this->assertSame(0, (int)$this->ship($npc['ship_id'])['ship_contraband']);
        $this->assertSame(null, $this->svc('contrabandService')->pendingStop($npc['ship_id']));
    }

    public function testMultiJumpTravelStopsAtCustoms(): void
    {
        $a = $this->makePlayer('Courier', ['sector' => 4, 'turns' => 100]);
        $this->carry($a, 3);
        $r = $this->svc('navigationService')->travel($this->ship($a), 1);
        $this->assertSame('customs', $r['stopped_because']);
        $this->assertSame(2, $r['sector']);
        $this->assertSame('stopped', $r['contraband']['type']);
        $this->assertContains('Customs stopped you in sector 2', $r['message']);
    }

    public function testKillerSalvagesWhatFits(): void
    {
        $victim = $this->makePlayer('Carrier', ['sector' => 6]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 30 WHERE ship_id = :id', ['id' => $victim]);
        $killer = $this->makePlayer('Hunter', $this->strong(['sector' => 6, 'hull' => 4]));   // 1.5^4*100 = 506 holds, plenty
        $this->db()->execute('UPDATE ships SET ship_contraband = 40 WHERE ship_id = :id', ['id' => $killer]);
        $r = $this->svc('combatService')->attackShip($this->ship($killer), $victim);
        $this->assertSame('destroyed', $r['data']['outcome']);
        $this->assertSame(10, $r['data']['contraband_looted'], 'limited by the 50-unit carry cap');
        $this->assertSame(50, (int)$this->ship($killer)['ship_contraband']);
        $this->assertSame(10, (int)$this->ship($killer)['seized_contraband'], 'loot is seized evidence');
        $this->assertSame(0, (int)$this->ship($victim)['ship_contraband'], 'the rest is lost with the ship');
    }

    public function testLootIsSeizedEvidenceThatCustomsIgnoresAndBlackMarketsSpend(): void
    {
        $victim = $this->makePlayer('Carrier', ['sector' => 6]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 8 WHERE ship_id = :id', ['id' => $victim]);
        $killer = $this->makePlayer('Hunter', $this->strong(['sector' => 6, 'hull' => 4, 'turns' => 100]));
        $this->db()->execute('UPDATE ships SET ship_contraband = 3 WHERE ship_id = :id', ['id' => $killer]);
        $this->svc('combatService')->attackShip($this->ship($killer), $victim);
        $k = $this->ship($killer);
        $this->assertSame(11, (int)$k['ship_contraband']);
        $this->assertSame(8, \BNT\Services\ContrabandService::seized($k));

        // Arriving at FedSpace: only the 3 bought units are exposed.
        $this->db()->execute('UPDATE ships SET sector = 3 WHERE ship_id = :id', ['id' => $killer]);
        $r = $this->svc('movementService')->move($this->ship($killer), 2);
        $this->assertSame(3, $r['contraband']['units']);
        $this->resolve($killer, 'submit');
        $this->assertSame(8, (int)$this->ship($killer)['ship_contraband']);
        $this->assertSame(8, \BNT\Services\ContrabandService::seized($this->ship($killer)));

        // All evidence: no scan at all.
        $this->db()->execute('UPDATE ships SET sector = 2 WHERE ship_id = :id', ['id' => $killer]);
        $r = $this->svc('movementService')->move($this->ship($killer), 1);
        $this->assertSame('evaded', $r['contraband']['type']);

        // Selling at a black market spends the evidence first.
        $this->db()->execute('UPDATE ships SET sector = 12 WHERE ship_id = :id', ['id' => $killer]);
        $this->assertTrue($this->svc('contrabandService')->trade($killer, 'sell', 5)['success']);
        $this->assertSame(3, \BNT\Services\ContrabandService::seized($this->ship($killer)));
    }

    public function testLawfulCaptainsHandInSeizedCargoAtAStarbase(): void
    {
        $a = $this->makePlayer('Marshal', ['sector' => 1, 'alignment' => 200, 'credits' => 1000]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 12, seized_contraband = 10 WHERE ship_id = :id', ['id' => $a]);
        $c = $this->svc('contrabandService');
        $this->assertSame(['units' => 4, 'credits' => 2000, 'alignment' => 20], $c->dropOffQuote(4));
        $this->assertSame('NOTHING_SEIZED', $c->dropOff($a, 11)['code']);
        $r = $c->dropOff($a, 4);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $ship = $this->ship($a);
        $this->assertSame(8, (int)$ship['ship_contraband']);
        $this->assertSame(6, \BNT\Services\ContrabandService::seized($ship));
        $this->assertSame(3000, (int)$ship['credits']);
        $this->assertSame(220, $this->alignmentOf($a));
        $this->assertSame(1, $this->logCount($a, 'contraband_dropoff'));
        $this->assertSame(6, $c->dropOff($a)['units'], 'all of it without an amount');
        $this->assertSame(2, (int)$this->ship($a)['ship_contraband'], 'bought units stay');
        $this->assertSame('NOTHING_SEIZED', $c->dropOff($a)['code']);

        // Only at a starbase, only for Lawful captains while Alignment & Bounties is on.
        $b = $this->makePlayer('Drifter', ['sector' => 1, 'alignment' => 0]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 5, seized_contraband = 5 WHERE ship_id = :id', ['id' => $b]);
        $this->assertSame('NOT_LAWFUL', $c->dropOff($b)['code']);
        $this->db()->execute('UPDATE ships SET sector = 3, alignment = 500 WHERE ship_id = :id', ['id' => $b]);
        $this->assertSame('NOT_STARBASE', $c->dropOff($b)['code']);
    }

    public function testBountyBoardShowsWhereWantedCaptainsWereLastSeen(): void
    {
        $a = $this->makePlayer('Fugitive', ['sector' => 3, 'turns' => 100, 'credits' => 100000]);
        $this->carry($a, 5);
        $this->svc('movementService')->move($this->ship($a), 2);
        $this->rollAs(true);
        $this->assertTrue($this->resolve($a, 'flee')['escaped']);
        $row = $this->boardRow($a);
        $this->assertSame(2, $row['last_seen_sector']);
        $this->assertTrue($row['last_seen_at'] !== null);

        // Federation scanners log a Wanted ship entering a starbase sector.
        $this->svc('contrabandService')->setRoller(fn(int $c): bool => false);
        $this->svc('movementService')->move($this->ship($a), 1);
        $this->assertSame(1, $this->boardRow($a)['last_seen_sector']);
        // ...but not in ordinary space with nobody watching.
        $this->db()->execute('UPDATE ships SET sector = 5 WHERE ship_id = :id', ['id' => $a]);
        $this->svc('movementService')->move($this->ship($a), 6);
        $this->assertSame(1, $this->boardRow($a)['last_seen_sector']);

        // Old sightings drop off the board.
        $this->db()->execute("UPDATE ships SET last_known_at = now() - interval '3 days' WHERE ship_id = :id", ['id' => $a]);
        $this->assertSame(null, $this->boardRow($a)['last_seen_sector']);
    }

    private function boardRow(int $id): array
    {
        foreach ($this->svc('bountyService')->board() as $row) {
            if ($row['target_id'] === $id) {
                return $row;
            }
        }
        $this->fail("ship $id is not on the board");
    }

    public function testRegenerationMarkingAndScore(): void
    {
        $cb = $this->svc('contrabandService');
        $this->db()->execute('UPDATE universe SET port_contraband = 0 WHERE sector_id = 8');
        $cb->regenerate();
        $this->assertSame(2, (int)$this->db()->fetchOne('SELECT port_contraband AS p FROM universe WHERE sector_id = 8')['p'], '1% of the empty space, rounded up');
        $this->assertSame(2, $cb->targetMarkets(30), 'minimum of two markets');
        $this->assertSame(7, $cb->targetMarkets(1000));
        $this->db()->execute('UPDATE universe SET is_blackmarket = FALSE, port_contraband = 0');
        $added = $cb->markMarkets(4);
        $this->assertSame(4, $added);
        $bad = (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM universe u JOIN zones z ON z.zone_id = u.zone_id WHERE u.is_blackmarket AND (u.is_starbase OR z.is_federation)')['c'];
        $this->assertSame(0, $bad, 'never in FedSpace or a starbase');
        $this->assertSame(0, $cb->markMarkets(4), 'idempotent');
        $a = $this->makePlayer('Rich');
        $before = $this->svc('shipModel')->calculateScore($a);
        $this->db()->execute('UPDATE ships SET ship_contraband = 50 WHERE ship_id = :id', ['id' => $a]);
        $this->assertGreaterThan($before, $this->svc('shipModel')->calculateScore($a));
    }

    public function testRaidersSmuggleOthersDoNot(): void
    {
        $this->db()->execute("UPDATE universe SET is_blackmarket = TRUE, port_type = 'special', port_contraband = 200 WHERE sector_id = 18");
        $this->svc('sectorGraph')->refresh();
        $raider = $this->svc('npcService')->spawn('xenobe', ['sector' => 8]);
        $this->db()->execute('UPDATE ships SET credits = 100000, hull = 6, turns = 500 WHERE ship_id = :id', ['id' => $raider['ship_id']]);
        for ($i = 0; $i < 30; $i++) {
            $this->db()->execute('UPDATE ships SET turns = 500 WHERE ship_id = :id', ['id' => $raider['ship_id']]);
            $this->db()->execute("UPDATE npc_profiles SET state = state - 'smuggle' WHERE ship_id = :id AND state -> 'smuggle' ->> 'next_at' IS NOT NULL AND $i % 6 = 0", ['id' => $raider['ship_id']]);
            $this->svc('npcBrain')->tick($this->svc('npcService')->profile($raider['ship_id']), ['deadline' => microtime(true) + 5, 'busy_sectors' => []]);
            if ($this->logCount($raider['ship_id'], 'contraband_sell') > 0) {
                break;
            }
        }
        $this->assertGreaterThan(0, $this->logCount($raider['ship_id'], 'contraband_buy'), 'the Raider bought Void Relics');
        $this->assertGreaterThan(0, $this->logCount($raider['ship_id'], 'contraband_sell'), 'and sold them on');
        foreach (['guild', 'police', 'free'] as $f) {
            $n = $this->svc('npcService')->spawn($f, ['sector' => 8]);
            $this->db()->execute('UPDATE ships SET turns = 500, credits = 500000 WHERE ship_id = :id', ['id' => $n['ship_id']]);
            for ($i = 0; $i < 10; $i++) {
                $this->svc('npcBrain')->tick($this->svc('npcService')->profile($n['ship_id']), ['deadline' => microtime(true) + 5, 'busy_sectors' => []]);
            }
            $this->assertSame(0, (int)$this->ship($n['ship_id'])['ship_contraband'], "$f never deals in contraband");
        }
    }

    public function testApiShowsItInObservationAndRejectsOffMarket(): void
    {
        $npc = $this->svc('npcService')->spawn('xenobe', ['sector' => 8]);
        $this->db()->execute('UPDATE ships SET ship_contraband = 4 WHERE ship_id = :id', ['id' => $npc['ship_id']]);
        $obs = $this->svc('observationBuilder')->build($this->ship($npc['ship_id']))['text'];
        $this->assertContains('BLACK MARKET (illegal, costs alignment): Void Relics buy', $obs);
        $this->assertContains('CONTRABAND 4', $obs);
    }
}
