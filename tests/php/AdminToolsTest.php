<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\AnnouncementService;
use BNT\Services\BanService;
use BNT\Services\MaintenanceMode;

/** Admin tools: bans (BanService), announcements (AnnouncementService) and maintenance mode (MaintenanceMode). */
class AdminToolsTest extends DbTestCase
{
    private function bans(): BanService
    {
        return $this->svc('banService');
    }

    private function announcements(): AnnouncementService
    {
        return $this->svc('announcementService');
    }

    public function testBanRules(): void
    {
        $this->makeUniverse(6);
        $p = $this->makePlayer('Griefer');
        $this->assertSame('REASON_REQUIRED', $this->bans()->ban($p, null, '  ', 24)['code']);
        $this->assertSame('NOTHING_TO_BAN', $this->bans()->ban(null, '', 'spam', 24)['code']);
        $this->assertSame('PLAYER_NOT_FOUND', $this->bans()->ban(9999, null, 'spam', 24)['code']);
        $this->assertSame('INVALID_IP', $this->bans()->ban(null, '300.1.1.1', 'spam', 24)['code']);
        $this->assertSame('INVALID_IP', $this->bans()->ban(null, '10.0.0.0/33', 'spam', 24)['code']);
        $this->assertSame('INVALID_DURATION', $this->bans()->ban($p, null, 'spam', 0)['code']);
        $npc = $this->svc('npcService')->spawn('guild', ['name' => 'Trader Bot']);
        $this->assertSame('NPC_NOT_BANNABLE', $this->bans()->ban((int)$npc['ship_id'], null, 'spam', 24)['code']);
        $this->assertNull($this->bans()->activeFor($p, '198.51.100.4'));
    }

    public function testAccountBanExpiresAndCanBeLifted(): void
    {
        $p = $this->makePlayer('Griefer');
        $other = $this->makePlayer('Bystander');
        $r = $this->bans()->ban($p, null, 'Harassing new players', 72);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertContains('Griefer banned until', $r['message']);

        $ban = $this->bans()->activeFor($p, null);
        $this->assertSame('Harassing new players', $ban['reason']);
        $this->assertContains('This account is suspended until', BanService::describe($ban));
        $this->assertNull($this->bans()->activeFor($other, null));
        $this->assertSame([$p], $this->bans()->bannedShipIds());

        // A second ban on the same player replaces the first.
        $this->bans()->ban($p, null, 'Still at it', null);
        $this->assertCount(1, $this->bans()->active());
        $this->assertSame('Still at it', $this->bans()->activeFor($p, null)['reason']);
        $this->assertContains('permanently', BanService::describe($this->bans()->activeFor($p, null)));
        $this->assertSame('Replaced by a new ban', $this->bans()->history()[0]['lift_reason']);

        $id = (int)$this->bans()->active()[0]['id'];
        $this->assertTrue($this->bans()->lift($id, 'Appeal accepted')['success']);
        $this->assertSame('NOT_FOUND', $this->bans()->lift($id)['code'], 'already lifted');
        $this->assertNull($this->bans()->activeFor($p, null));
        $this->assertCount(2, $this->bans()->history());

        // An expired ban no longer counts.
        $this->bans()->ban($p, null, 'Short one', 1);
        $this->db()->execute("UPDATE bans SET expires_at = now() - interval '1 minute' WHERE lifted_at IS NULL");
        $this->assertNull($this->bans()->activeFor($p, null));
        $this->assertSame([], $this->bans()->active());
    }

    public function testIpBansCoverRanges(): void
    {
        $this->assertTrue($this->bans()->ban(null, '203.0.113.0/24', 'Botnet', null)['success']);
        $this->assertTrue($this->bans()->ban(null, '2001:db8::1', 'Spam', 24)['success']);
        $this->assertNotNull($this->bans()->activeFor(null, '203.0.113.77'));
        $this->assertNull($this->bans()->activeFor(null, '203.0.114.1'));
        $this->assertNotNull($this->bans()->activeFor(null, '2001:db8::1'));
        $this->assertNull($this->bans()->activeFor(null, 'not-an-ip'));
        $this->assertContains('Access from your network is suspended', BanService::describe($this->bans()->activeFor(null, '203.0.113.5')));
        // A player is caught by an IP ban on the address they come from, as well as by their own.
        $p = $this->makePlayer('Roamer');
        $this->assertNotNull($this->bans()->activeFor($p, '203.0.113.9'));
        $this->assertNull($this->bans()->activeFor($p, '192.0.2.1'));
    }

    public function testAnnouncementLengthsIncludeTwoAndTwelveHours(): void
    {
        $this->assertSame([0, 1, 2, 6, 12, 24, 72, 168], array_keys(AnnouncementService::DURATIONS), 'shortest first');
        $this->assertSame('2 hours', AnnouncementService::DURATIONS[2]);
        $this->assertSame('12 hours', AnnouncementService::DURATIONS[12]);
        foreach ([2, 12] as $hours) {
            $r = $this->announcements()->create("Runs for $hours hours", 'info', $hours);
            $this->assertTrue($r['success'], $r['error'] ?? '');
            $row = $this->db()->fetchOne(
                'SELECT extract(epoch FROM (expires_at - now())) / 60 AS mins FROM announcements WHERE id = :id', ['id' => $r['id']]
            );
            $this->assertTrue(abs($hours * 60 - (float)$row['mins']) < 1.0, "$hours hours: {$row['mins']} minutes left");
        }
    }

    public function testAnnouncementsRunUntilTheyExpireOrEnd(): void
    {
        $this->assertSame('EMPTY_MESSAGE', $this->announcements()->create('   ')['code']);
        $this->assertSame('MESSAGE_TOO_LONG', $this->announcements()->create(str_repeat('x', 501))['code']);
        $this->assertSame('INVALID_LEVEL', $this->announcements()->create('Hi', 'shout')['code']);
        $this->assertSame('INVALID_DURATION', $this->announcements()->create('Hi', 'info', 24 * 91)['code']);

        $a = $this->announcements()->create("Server  restart\nat 18:00", 'warning', 6, true);
        $this->assertTrue($a['success'], $a['error'] ?? '');
        $b = $this->announcements()->create('Welcome to season 2', 'info');
        $active = $this->announcements()->active();
        $this->assertSame(['Welcome to season 2', 'Server restart at 18:00'], array_column($active, 'message'), 'newest first, whitespace folded');
        $news = $this->db()->fetchAll("SELECT headline, newstext FROM news WHERE news_type = 'announcement'");
        $this->assertCount(1, $news, 'only the one asked for goes to the news');
        $this->assertSame('Announcement: Server restart at 18:00', $news[0]['headline']);
        $this->assertCount(1, (new \BNT\Models\News($this->db()))->recent(10, null, 'events'), 'listed under the events filter');

        $this->assertTrue($this->announcements()->end($b['id'])['success']);
        $this->assertSame('NOT_FOUND', $this->announcements()->end($b['id'])['code']);
        $this->db()->execute("UPDATE announcements SET expires_at = now() - interval '1 minute' WHERE id = :id", ['id' => $a['id']]);
        $this->assertSame([], $this->announcements()->active());
        $recent = $this->announcements()->recent();
        $this->assertCount(2, $recent);
        $this->assertFalse($recent[0]['running']);

        for ($i = 1; $i <= 5; $i++) {
            $this->announcements()->create("Note $i");
        }
        $this->assertCount(3, $this->announcements()->active(), 'banner_limit');
        $this->assertCount(5, $this->announcements()->active(10));
    }

    public function testMaintenanceModeState(): void
    {
        $m = new MaintenanceMode($this->db(), self::$config);
        $this->assertFalse($m->enabled());
        $this->assertSame(self::$config['admin_tools']['maintenance_message'], $m->state()['message']);
        $this->assertSame('MESSAGE_TOO_LONG', $m->enable(str_repeat('x', 501))['code']);

        $this->assertTrue($m->enable('Upgrading the database.', 'about an hour')['success']);
        $fresh = new MaintenanceMode($this->db(), self::$config);
        $state = $fresh->state();
        $this->assertTrue($state['enabled']);
        $this->assertSame('Upgrading the database.', $state['message']);
        $this->assertSame('about an hour', $state['until']);
        $this->assertNotNull($state['since']);

        $m->disable();
        $this->assertFalse((new MaintenanceMode($this->db(), self::$config))->enabled());
        $m->enable();
        $this->assertSame(self::$config['admin_tools']['maintenance_message'], (new MaintenanceMode($this->db(), self::$config))->state()['message'], 'empty message falls back to the default');
    }
}
