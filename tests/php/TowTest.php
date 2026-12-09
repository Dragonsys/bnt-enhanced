<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameSchedule;

/** Ships with a hull above starbase.max_hull_level are towed out of sector 1, and told so. */
class TowTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
    }

    public function testATowedPlayerGetsAnInboxNotice(): void
    {
        $max = (int)(self::$config['starbase']['max_hull_level'] ?? 5);
        $big = $this->makePlayer('Too Big', ['sector' => 1, 'hull' => $max + 1]);
        $small = $this->makePlayer('Fits', ['sector' => 1, 'hull' => $max]);

        GameSchedule::build($this->db(), self::$config, self::$svc)->forceRun('tow_large_ships');

        $to = (int)$this->ship($big)['sector'];
        $this->assertTrue($to !== 1, 'the big ship left sector 1');
        $this->assertSame(1, (int)$this->ship($small)['sector'], 'a ship at the limit stays');

        $msg = $this->db()->fetchOne('SELECT subject, message FROM messages WHERE to_id = :id', ['id' => $big]);
        $this->assertNotNull($msg, 'the towed player has a message');
        $this->assertSame("Your ship was towed to sector $to", $msg['subject']);
        $this->assertContains("hull of level $max or less, and yours is level " . ($max + 1), $msg['message']);
        $this->assertNull($this->db()->fetchOne('SELECT 1 AS x FROM messages WHERE to_id = :id', ['id' => $small]));
    }
}
