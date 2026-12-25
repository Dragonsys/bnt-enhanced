<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\GameSettings;
use BNT\Services\PlayerAlerts;

/**
 * Issue #276: a player is messaged when their ship is attacked, when a planet of theirs is attacked, captured or scanned,
 * and when a bounty is placed on them. Repeats are bundled into the earlier message while it is unread and inside the window.
 */
class PlayerAlertsTest extends DbTestCase
{
    private int $courier = 0;

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        // The Courier first: the press ship is cached across tests and ship ids start again at 1 after every wipe.
        $this->courier = (int)$this->svc('pressService')->reporterId();
        $this->assertGreaterThan(0, $this->courier);
    }

    private function alerts(array $over = []): PlayerAlerts
    {
        $config = self::$config;
        $config['alerts'] = $over + ($config['alerts'] ?? []);
        return new PlayerAlerts($this->db(), $config, $this->svc('pressService'));
    }

    /** @return array<int, array<string, mixed>> */
    private function inbox(int $shipId): array
    {
        return $this->db()->fetchAll('SELECT * FROM messages WHERE to_id = :id ORDER BY message_id', ['id' => $shipId]);
    }

    private function who(int $shipId): array
    {
        return ['ship_id' => $shipId, 'character_name' => $this->ship($shipId)['character_name']];
    }

    private function planet(string $name, int $owner, int $sector = 6, int $fighters = 0): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, fighters) VALUES (:n, :s, :o, :f)',
            ['n' => $name, 's' => $sector, 'o' => $owner, 'f' => $fighters]);
        return (int)$this->db()->fetchOne('SELECT planet_id FROM planets WHERE planet_name = :n', ['n' => $name])['planet_id'];
    }

    private function assertStartsWith(string $prefix, string $text): void
    {
        $this->assertSame($prefix, substr($text, 0, strlen($prefix)), "starts with the same words");
    }

    private function markRead(int $messageId): void
    {
        $this->db()->execute('UPDATE messages SET read = TRUE WHERE message_id = :id', ['id' => $messageId]);
    }

    private function age(int $messageId, int $minutes): void
    {
        $this->db()->execute("UPDATE messages SET sent_at = now() - (CAST(:m AS INTEGER) * interval '1 minute') WHERE message_id = :id",
            ['m' => $minutes, 'id' => $messageId]);
    }

    // ------------------------------------------------------------ the five events, through the game

    public function testAnAttackOnAShipMessagesItsOwner(): void
    {
        $a = $this->makePlayer('Raider', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6, 'armor' => 60, 'armor_pts' => 1000000]);
        $r = $this->svc('combatService')->attackShip($this->ship($a), $b);
        $this->assertTrue($r['success'], $r['text']);
        $this->assertTrue($r['data']['outcome'] !== 'destroyed', 'a hit that leaves the ship afloat');

        $mail = $this->inbox($b);
        $this->assertCount(1, $mail);
        $this->assertSame($this->courier, (int)$mail[0]['from_id'], 'it comes from the Courier, like the other system notices');
        $this->assertSame('Your ship was attacked', $mail[0]['subject']);
        $this->assertSame('Raider attacked your ship in sector 6.', $mail[0]['message']);
        $this->assertFalse($mail[0]['read']);
        $this->assertCount(0, $this->inbox($a), 'the attacker is told nothing');
    }

    public function testADestroyedShipGetsAMessageOfItsOwn(): void
    {
        $a = $this->makePlayer('Raider', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6]);
        $r = $this->svc('combatService')->attackShip($this->ship($a), $b);
        $this->assertSame('destroyed', $r['data']['outcome']);
        $mail = $this->inbox($b);
        $this->assertCount(1, $mail);
        $this->assertSame('Your ship was destroyed', $mail[0]['subject']);
        $this->assertSame('Raider attacked your ship in sector 6 and destroyed it.', $mail[0]['message']);
    }

    public function testAnEscapeByEmergencyWarpIsStillAnAttack(): void
    {
        $a = $this->makePlayer('Raider', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6, 'dev_emerwarp' => 1]);
        $r = $this->svc('combatService')->attackShip($this->ship($a), $b);
        $this->assertSame('escaped', $r['data']['outcome']);
        $mail = $this->inbox($b);
        $this->assertCount(1, $mail);
        $this->assertSame('Raider attacked your ship in sector 6.', $mail[0]['message']);
    }

    public function testAnAttackOnAPlanetMessagesItsOwner(): void
    {
        $a = $this->makePlayer('Raider', ['sector' => 6, 'turns' => 100]);
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $p = $this->planet('Hope', $owner, 6, 1000000);
        $r = $this->svc('combatService')->attackPlanet($this->ship($a), $p);
        $this->assertTrue($r["success"], json_encode($r));
        $this->assertFalse($r['data']['captured']);

        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail);
        $this->assertSame('Your planet Hope was attacked', $mail[0]['subject']);
        $this->assertSame('Raider attacked your planet Hope in sector 6.', $mail[0]['message']);
    }

    public function testBombingAPlanetCountsAsAnAttack(): void
    {
        $a = $this->makePlayer('Bomber', ['sector' => 6, 'turns' => 100, 'ship_fighters' => 500]);
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $p = $this->planet('Hope', $owner, 6, 50);
        $r = $this->svc('combatService')->bombPlanet($this->ship($a), $p, 100);
        $this->assertTrue($r['success'], $r['text']);
        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail);
        $this->assertSame('Bomber attacked your planet Hope in sector 6.', $mail[0]['message']);
    }

    public function testACapturedPlanetMessagesItsFormerOwnerOnceAndNotAsAnAttack(): void
    {
        $a = $this->makePlayer('Captor', $this->strong(['sector' => 6]));
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $p = $this->planet('Hope', $owner, 6, 0);
        $r = $this->svc('combatService')->attackPlanet($this->ship($a), $p);
        $this->assertTrue($r['data']['captured'], $r['text']);

        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail, 'one message for the capture, none more for the attack');
        $this->assertSame('Your planet Hope was captured', $mail[0]['subject']);
        $this->assertSame('Captor captured your planet Hope in sector 6.', $mail[0]['message']);
    }

    public function testAPlayerBountyMessagesItsTargetAndNamesThePlacer(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $this->db()->execute('UPDATE ibank_accounts SET balance = 500000 WHERE ship_id = :id', ['id' => $placer]);
        $r = $this->svc('bountyService')->place($placer, $target, 25000);
        $this->assertTrue($r['success'], json_encode($r));
        $mail = $this->inbox($target);
        $this->assertCount(1, $mail);
        $this->assertSame('A bounty was placed on you', $mail[0]['subject']);
        $this->assertSame('Placer placed a bounty of 25,000 credits on you.', $mail[0]['message']);
    }

    public function testAnAnonymousBountyNeverNamesItsPlacer(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $this->db()->execute('UPDATE ibank_accounts SET balance = 500000 WHERE ship_id = :id', ['id' => $placer]);
        $this->assertTrue($this->svc('bountyService')->place($placer, $target, 25000, true)['success']);
        $this->assertTrue($this->svc('bountyService')->place($placer, $target, 30000, true)['success']);
        $mail = $this->inbox($target);
        $this->assertCount(1, $mail, 'two anonymous bounties bundle');
        foreach ([$mail[0]['subject'], $mail[0]['message']] as $text) {
            $this->assertNotContains("placer", strtolower($text));
        }
        $this->assertContains('2 bounties totalling 55,000 credits', $mail[0]['message']);
        $this->assertContains('an anonymous captain', $mail[0]['message']);
    }

    public function testAFailedBountyMessagesNobody(): void
    {
        $placer = $this->makePlayer('Placer');
        $target = $this->makePlayer('Target');
        $this->db()->execute('UPDATE ibank_accounts SET balance = 100 WHERE ship_id = :id', ['id' => $placer]);
        $this->assertFalse($this->svc('bountyService')->place($placer, $target, 25000)['success']);
        $this->assertCount(0, $this->inbox($target));
    }

    public function testAScanMessagesThePlanetsOwnerAndARefusedScanDoesNot(): void
    {
        $scanner = $this->makePlayer('Prowler', ['sector' => 6, 'turns' => 50]);
        $owner = $this->makePlayer('Owner', ['sector' => 9]);
        $p = $this->planet('Hope', $owner, 6, 10);

        $far = $this->makePlayer('Distant', ['sector' => 9, 'turns' => 50]);
        $this->assertFalse($this->svc('planetScanService')->scan($this->ship($far), $p)['success'], 'wrong sector');
        $broke = $this->makePlayer('Broke', ['sector' => 6, 'turns' => 0]);
        $this->assertFalse($this->svc('planetScanService')->scan($this->ship($broke), $p)['success'], 'no turns');
        $this->assertCount(0, $this->inbox($owner), 'a scan that did not happen is not reported');

        $this->svc('planetScanService')->setRoller(fn() => false);   // a scan that finds nothing still happened
        try {
            $r = $this->svc('planetScanService')->scan($this->ship($scanner), $p);
        } finally {
            $this->svc('planetScanService')->setRoller(null);
        }
        $this->assertTrue($r['success'], json_encode($r));
        $mail = $this->inbox($owner);
        $this->assertCount(1, $mail);
        $this->assertSame('Your planet Hope was scanned', $mail[0]['subject']);
        $this->assertSame('Prowler scanned your planet Hope in sector 6.', $mail[0]['message']);
    }

    // ------------------------------------------------------------ who is never told

    public function testNpcsAndSelfAttacksGetNothing(): void
    {
        $me = $this->makePlayer('Me', ['sector' => 6]);
        $other = $this->makePlayer('Other', ['sector' => 6]);
        $npc = $this->makePlayer('Robot', ['sector' => 6]);
        $this->db()->execute('UPDATE ships SET is_npc = TRUE WHERE ship_id = :id', ['id' => $npc]);

        $alerts = $this->alerts();
        $alerts->shipAttacked($npc, $this->who($other), 6);
        $alerts->planetAttacked($npc, $this->who($other), 'Hope', 6);
        $alerts->planetCaptured($npc, $this->who($other), 'Hope', 6);
        $alerts->planetScanned($npc, $this->who($other), 'Hope', 6);
        $alerts->bountyPlaced($npc, $this->who($other), 20000, false);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages')['c'], 'nothing for an NPC');

        $alerts->shipAttacked($me, $this->who($me), 6);
        $alerts->planetScanned($me, $this->who($me), 'Hope', 6);
        $alerts->bountyPlaced($me, $this->who($me), 20000, false);
        $this->assertSame(0, (int)$this->db()->fetchOne('SELECT COUNT(*) AS c FROM messages')['c'], 'nothing for something done to oneself');
    }

    public function testAnNpcAttackerIsNamedLikeAnyOther(): void
    {
        $victim = $this->makePlayer('Victim', ['sector' => 6]);
        $npc = $this->makePlayer('Xenobe Raider', ['sector' => 6]);
        $this->db()->execute('UPDATE ships SET is_npc = TRUE WHERE ship_id = :id', ['id' => $npc]);
        $this->alerts()->shipAttacked($victim, $this->who($npc), 6);
        $this->assertSame('Xenobe Raider attacked your ship in sector 6.', $this->inbox($victim)[0]['message']);
    }

    // ------------------------------------------------------------ bundling

    public function testRepeatedAttacksUpdateTheUnreadMessage(): void
    {
        $me = $this->makePlayer('Me', ['sector' => 6]);
        $x = $this->makePlayer('Xavier');
        $y = $this->makePlayer('Yolanda');
        $alerts = $this->alerts();

        $alerts->shipAttacked($me, $this->who($x), 6);
        $first = (int)$this->inbox($me)[0]['message_id'];
        $sentAt = $this->inbox($me)[0]['sent_at'];
        $alerts->shipAttacked($me, $this->who($y), 7);
        $alerts->shipAttacked($me, $this->who($x), 6);

        $mail = $this->inbox($me);
        $this->assertCount(1, $mail, 'one message for three attacks');
        $this->assertSame($first, (int)$mail[0]['message_id']);
        $this->assertSame($sentAt, $mail[0]['sent_at'], 'it keeps the first attack\'s time');
        $this->assertFalse($mail[0]['read']);
        $this->assertSame("Your ship was attacked 3 times in the last hour, by Xavier and Yolanda.\n\nXavier: 2 attacks\nYolanda: 1 attack", $mail[0]['message']);

        $alerts->shipAttacked($me, $this->who($y), 6);
        $this->assertStartsWith('Your ship was attacked 4 times in the last hour, by Xavier and Yolanda.', $this->inbox($me)[0]['message']);
        $this->assertContains("Yolanda: 2 attacks", $this->inbox($me)[0]['message']);
    }

    public function testAReadMessageIsLeftAloneAndTheNextEventGetsANewOne(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts();
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->markRead((int)$this->inbox($me)[0]['message_id']);
        $alerts->shipAttacked($me, $this->who($x), 6);

        $mail = $this->inbox($me);
        $this->assertCount(2, $mail);
        $this->assertSame('Xavier attacked your ship in sector 6.', $mail[0]['message'], 'the read one is unchanged');
        $this->assertSame('Xavier attacked your ship in sector 6.', $mail[1]['message']);
        $this->assertFalse($mail[1]['read']);
    }

    public function testAMessageOutsideTheWindowIsLeftAlone(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts();
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->age((int)$this->inbox($me)[0]['message_id'], 61);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(2, $this->inbox($me));

        // Just inside the window it still bundles, and a longer window reaches further back.
        $this->age((int)$this->inbox($me)[1]['message_id'], 59);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(2, $this->inbox($me));
        $this->assertStartsWith('Your ship was attacked 2 times', $this->inbox($me)[1]['message']);

        $this->markRead((int)$this->inbox($me)[0]['message_id']);
        $this->age((int)$this->inbox($me)[1]['message_id'], 100);
        $this->alerts(['bundle_minutes' => 120])->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(2, $this->inbox($me));
        $this->assertStartsWith('Your ship was attacked 3 times in the last 2 hours', $this->inbox($me)[1]['message']);
    }

    public function testAWindowOfZeroNeverBundles(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts(['bundle_minutes' => 0]);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(3, $this->inbox($me));
    }

    public function testADeletedMessageIsNotBundledInto(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts();
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->db()->execute('UPDATE messages SET deleted_by_recipient = TRUE WHERE to_id = :id', ['id' => $me]);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(2, $this->inbox($me));
    }

    public function testPlanetsBundlePerPlanetAndPerKind(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $y = $this->makePlayer('Yolanda');
        $alerts = $this->alerts();
        $alerts->planetAttacked($me, $this->who($x), 'Hope', 6);
        $alerts->planetAttacked($me, $this->who($y), 'Hope', 6);
        $alerts->planetAttacked($me, $this->who($x), 'Haven', 8);
        $alerts->planetScanned($me, $this->who($x), 'Hope', 6);
        $alerts->planetScanned($me, $this->who($x), 'Hope', 6);
        $alerts->planetCaptured($me, $this->who($y), 'Hope', 6);
        $alerts->shipAttacked($me, $this->who($y), 6);

        $by = [];
        foreach ($this->inbox($me) as $m) {
            $by[$m['subject']] = $m['message'];
        }
        $this->assertCount(5, $by, "attacked Hope, attacked Haven, scanned Hope, captured Hope, and the ship");
        $this->assertSame("Your planet Hope was attacked 2 times in the last hour, by Xavier and Yolanda.\n\nXavier: 1 attack\nYolanda: 1 attack", $by['Your planet Hope was attacked']);
        $this->assertSame('Xavier attacked your planet Haven in sector 8.', $by['Your planet Haven was attacked']);
        $this->assertSame("Your planet Hope was scanned 2 times in the last hour, by Xavier.\n\nXavier: 2 scans", $by['Your planet Hope was scanned']);
        $this->assertSame('Yolanda captured your planet Hope in sector 6.', $by['Your planet Hope was captured']);
        $this->assertSame('Yolanda attacked your ship in sector 6.', $by['Your ship was attacked']);
    }

    public function testBountiesBundleWithNamedAndAnonymousPlacers(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $z = $this->makePlayer('Zed');
        $alerts = $this->alerts();
        $alerts->bountyPlaced($me, $this->who($x), 20000, false);
        $alerts->bountyPlaced($me, $this->who($z), 50000, true);
        $alerts->bountyPlaced($me, $this->who($x), 15000, false);
        $mail = $this->inbox($me);
        $this->assertCount(1, $mail);
        $this->assertSame("3 bounties totalling 85,000 credits were placed on you in the last hour, by Xavier and an anonymous captain.\n\n"
            . "Xavier: 2 bounties, 35,000 credits\nAn anonymous captain: 1 bounty, 50,000 credits", $mail[0]['message']);
        $this->assertNotContains('Zed', $mail[0]['message']);
    }

    public function testOddNamesSurviveBundling(): void
    {
        $me = $this->makePlayer('Me');
        $names = ['Smith and Jones', 'Ann: 2 attacks', '123', 'Dot.'];
        $alerts = $this->alerts();
        foreach ($names as $i => $name) {
            $id = $this->makePlayer($name);
            $alerts->shipAttacked($me, $this->who($id), 6);
            $alerts->shipAttacked($me, $this->who($id), 6);
        }
        $mail = $this->inbox($me);
        $this->assertCount(1, $mail);
        $this->assertStartsWith('Your ship was attacked 8 times in the last hour, by Smith and Jones, Ann: 2 attacks, 123 and Dot..', $mail[0]['message']);
        foreach ($names as $name) {
            $this->assertContains("\n$name: 2 attacks", "\n" . explode("\n\n", $mail[0]['message'], 2)[1]);
        }
    }

    public function testTextThatIsNotOursStartsAFreshMessage(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts();
        $alerts->shipAttacked($me, $this->who($x), 6);
        $this->db()->execute("UPDATE messages SET message = 'Edited by an admin' WHERE to_id = :id", ['id' => $me]);
        $alerts->shipAttacked($me, $this->who($x), 6);
        $mail = $this->inbox($me);
        $this->assertCount(2, $mail);
        $this->assertSame('Edited by an admin', $mail[0]['message'], 'left as it was');
    }

    public function testAnEventBuildsOnWhatAnotherRequestJustWrote(): void
    {
        // A second connection holds the advisory lock the way a concurrent request would: the first event
        // waits for it, then finds the message the other one wrote and adds to it.
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $y = $this->makePlayer('Yolanda');
        $this->alerts()->shipAttacked($me, $this->who($x), 6);

        $other = $this->otherConnection();
        $other->beginTransaction();
        $other->prepare("UPDATE messages SET message = 'Your ship was attacked 2 times in the last hour, by Xavier and Yolanda.' || chr(10) || chr(10) || 'Xavier: 1 attack' || chr(10) || 'Yolanda: 1 attack' WHERE to_id = ?")
            ->execute([$me]);
        $other->commit();   // committed before ours starts: ours must build on it, not on a stale copy

        $this->alerts()->shipAttacked($me, $this->who($y), 6);
        $mail = $this->inbox($me);
        $this->assertCount(1, $mail);
        $this->assertStartsWith('Your ship was attacked 3 times in the last hour, by Xavier and Yolanda.', $mail[0]['message']);
        $this->assertContains('Yolanda: 2 attacks', $mail[0]['message']);
    }

    public function testAMessageReadOnAnotherConnectionIsNotRewritten(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $alerts = $this->alerts();
        $alerts->shipAttacked($me, $this->who($x), 6);
        $id = (int)$this->inbox($me)[0]['message_id'];

        // The player opens it on another connection; an update that waits behind that must not touch the read message.
        $other = $this->otherConnection();
        $other->exec("UPDATE messages SET read = TRUE WHERE message_id = $id");
        $alerts->shipAttacked($me, $this->who($x), 6);
        $mail = $this->inbox($me);
        $this->assertCount(2, $mail);
        $this->assertSame('Xavier attacked your ship in sector 6.', $mail[0]['message']);
    }

    // ------------------------------------------------------------ settings

    public function testEachSwitchTurnsItsKindOff(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $calls = [
            'ship_attacked' => fn(PlayerAlerts $a) => $a->shipAttacked($me, $this->who($x), 6),
            'planet_attacked' => fn(PlayerAlerts $a) => $a->planetAttacked($me, $this->who($x), 'Hope', 6),
            'planet_captured' => fn(PlayerAlerts $a) => $a->planetCaptured($me, $this->who($x), 'Hope', 6),
            'bounty_placed' => fn(PlayerAlerts $a) => $a->bountyPlaced($me, $this->who($x), 20000, false),
            'planet_scanned' => fn(PlayerAlerts $a) => $a->planetScanned($me, $this->who($x), 'Hope', 6),
            'market_sale' => fn(PlayerAlerts $a) => $a->marketSale($me, $this->who($x), 'Hope', 6, 'ore', 100, 1500),
        ];
        $this->assertSame(PlayerAlerts::KINDS, array_keys($calls));
        foreach ($calls as $kind => $call) {
            $this->db()->execute('DELETE FROM messages');
            $call($this->alerts([$kind => false]));
            $this->assertCount(0, $this->inbox($me), "$kind off: no message");
            foreach (array_diff(array_keys($calls), [$kind]) as $other) {
                $this->db()->execute('DELETE FROM messages');
                $calls[$other]($this->alerts([$kind => false]));
                $this->assertCount(1, $this->inbox($me), "$kind off leaves $other on");
            }
            $this->db()->execute('DELETE FROM messages');
            $call($this->alerts());
            $this->assertCount(1, $this->inbox($me), "$kind on by default");
        }
    }

    public function testASwitchedOffKindStaysQuietThroughTheGame(): void
    {
        $a = $this->makePlayer('Raider', $this->strong(['sector' => 6]));
        $b = $this->makePlayer('Victim', ['sector' => 6, 'armor' => 60, 'armor_pts' => 1000000]);
        $combat = $this->svc('combatService');
        $combat->setAlerts($this->alerts(['ship_attacked' => false]));
        try {
            $this->assertTrue($combat->attackShip($this->ship($a), $b)['success']);
        } finally {
            $combat->setAlerts($this->svc('playerAlerts'));
        }
        $this->assertCount(0, $this->inbox($b));
    }

    public function testTheSettingsAreOnAdminSettingsWithTheirDefaults(): void
    {
        $specs = GameSettings::specs();
        foreach (PlayerAlerts::KINDS as $kind) {
            $this->assertSame('bool', $specs["alerts.$kind"]['type'], $kind);
            $this->assertSame('Player alerts', $specs["alerts.$kind"]['group']);
            $this->assertTrue(GameSettings::get(self::$config, "alerts.$kind"), "$kind is on by default");
        }
        $this->assertSame('int', $specs['alerts.bundle_minutes']['type']);
        $this->assertSame([0, 1440], [$specs['alerts.bundle_minutes']['min'], $specs['alerts.bundle_minutes']['max']]);
        $this->assertSame(60, GameSettings::get(self::$config, 'alerts.bundle_minutes'));
        $this->assertSame(['ok' => true, 'value' => 0], GameSettings::validate('alerts.bundle_minutes', '0'));
        $this->assertFalse(GameSettings::validate('alerts.bundle_minutes', '1441')['ok']);
        $this->assertFalse(GameSettings::validate('alerts.bundle_minutes', '-1')['ok']);
        $this->assertSame(159, count($specs));
    }

    public function testTheBundleWindowIsKeptInRange(): void
    {
        $this->assertSame(60, $this->alerts()->bundleMinutes());
        $this->assertSame(0, $this->alerts(['bundle_minutes' => -5])->bundleMinutes());
        $this->assertSame(1440, $this->alerts(['bundle_minutes' => 99999])->bundleMinutes());
    }

    public function testNothingIsSentWithoutACourier(): void
    {
        $me = $this->makePlayer('Me');
        $x = $this->makePlayer('Xavier');
        $quiet = new PlayerAlerts($this->db(), self::$config, null);
        $quiet->shipAttacked($me, $this->who($x), 6);
        $this->assertCount(0, $this->inbox($me));
    }
}
