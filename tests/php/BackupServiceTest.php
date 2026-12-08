<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\BackupService;

/** Admin -> Backups: a backup holds the whole game, and restoring it puts the game back exactly, or changes nothing. */
final class BackupServiceTest extends DbTestCase
{
    private static string $dir = '';

    private function backups(): BackupService
    {
        if (self::$dir === '') {
            self::$dir = sys_get_temp_dir() . '/bnt_backup_test_' . bin2hex(random_bytes(4));
        }
        return new BackupService(self::$db, ['backup' => ['dir' => self::$dir, 'keep' => 2]] + self::$config);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        @rmdir(self::$dir);
        parent::tearDownAfterClass();
    }

    private function count(string $table): int
    {
        return (int)self::$db->fetchOne("SELECT COUNT(*) AS c FROM $table")['c'];
    }

    public function testABackupRestoresTheGameExactly(): void
    {
        $this->makeUniverse(6);
        $a = $this->makePlayer('Ada', ['credits' => 12345, 'ship_destroyed' => false]);
        $b = $this->makePlayer('Bo');
        self::$db->execute("INSERT INTO planets (planet_name, sector_id, owner, credits) VALUES ('Home', 3, :a, 777)", ['a' => $a]);
        self::$db->execute("INSERT INTO news (headline, newstext, news_type, user_id) VALUES ('Line one', E'two\\nlines \"quoted\" ünïcode', 'round', NULL)");
        self::$db->execute("INSERT INTO npc_settings (key, value) VALUES ('test.flag', CAST(:v AS JSONB))", ['v' => json_encode(['on' => true, 'list' => [1, 2]])]);
        $before = self::$db->fetchAll('SELECT * FROM ships ORDER BY ship_id');
        $news = self::$db->fetchOne('SELECT headline, newstext FROM news');

        $made = $this->backups()->create('manual', 'before the test');
        $this->assertTrue($made['success'], $made['error'] ?? '');
        $this->assertTrue(preg_match('/^bnt-\d{8}-\d{6}-manual\.bnt\.gz$/', $made['name']) === 1, $made['name']);
        $list = $this->backups()->list();
        $this->assertSame([$made['name'], 'manual', 'before the test'], [$list[0]['name'], $list[0]['kind'], $list[0]['note']]);
        $this->assertTrue($this->backups()->verify(self::$dir . '/' . $made['name'])['success']);
        $this->assertTrue(is_file(self::$dir . '/.htaccess'), 'web access refused in case the folder is under the web root');

        // The game moves on...
        self::$db->execute('UPDATE ships SET credits = 1 WHERE ship_id = :a', ['a' => $a]);
        self::$db->execute('DELETE FROM planets');
        $c = $this->makePlayer('Cy');
        self::$db->execute("INSERT INTO npc_settings (key, value) VALUES ('maintenance.enabled', 'true')");
        self::$db->execute("UPDATE scheduler_tasks SET last_run = now() - interval '30 days'");

        // ...and is put back.
        $r = $this->backups()->restore($made['name']);
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertTrue(str_ends_with((string)$r['safety'], '-before-restore.bnt.gz'), (string)$r['safety']);
        $this->assertSame($before, self::$db->fetchAll('SELECT * FROM ships ORDER BY ship_id'), 'every column of every ship');
        $this->assertSame(1, $this->count('planets'));
        $this->assertSame($news, self::$db->fetchOne('SELECT headline, newstext FROM news'));
        $this->assertSame(['on' => true, 'list' => [1, 2]], json_decode(self::$db->fetchOne("SELECT value FROM npc_settings WHERE key = 'test.flag'")['value'], true));
        $this->assertSame('true', trim((string)self::$db->fetchOne("SELECT value FROM npc_settings WHERE key = 'maintenance.enabled'")['value'], '"'),
            'the maintenance switch stays as it is now');
        $this->assertSame(0, $this->count("scheduler_tasks WHERE last_run < now() - interval '1 minute'"), 'no catch-up for the time since the backup');

        // The sequences are back too: the next ship takes Cy's number again, not a new one.
        $this->assertSame($c, $this->makePlayer('Dee'));

        // Restoring the safety backup undoes the restore.
        $this->assertTrue($this->backups()->restore((string)$r['safety'], false)['success']);
        $this->assertSame(1, (int)self::$db->fetchOne('SELECT credits FROM ships WHERE ship_id = :a', ['a' => $a])['credits']);
        $this->assertSame(0, $this->count('planets'));
    }

    public function testADamagedOrIncompatibleBackupChangesNothing(): void
    {
        $this->makeUniverse(4);
        $this->makePlayer('Ada');
        $made = $this->backups()->create();
        $path = self::$dir . '/' . $made['name'];

        // Cut short: the last line is missing.
        $lines = explode("\n", rtrim(gzdecode((string)file_get_contents($path)), "\n"));
        $cut = self::$dir . '/bnt-cut.bnt.gz';
        file_put_contents($cut, gzencode(implode("\n", array_slice($lines, 0, -1)) . "\n"));
        $this->assertSame('The backup is incomplete (it was cut short or changed)', $this->backups()->restore('bnt-cut.bnt.gz')['error']);

        // A column this database does not have.
        $head = json_decode($lines[0], true);
        $head['tables']['ships'][] = 'warp_drive';
        $odd = self::$dir . '/bnt-odd.bnt.gz';
        file_put_contents($odd, gzencode(implode("\n", array_merge([json_encode($head)], array_slice($lines, 1))) . "\n"));
        $this->assertSame('The backup has columns this database does not: ships.warp_drive', $this->backups()->restore('bnt-odd.bnt.gz')['error']);

        // A row that breaks a foreign key: the whole restore is rolled back.
        self::$db->execute("INSERT INTO planets (planet_name, sector_id) VALUES ('Kept', 2)");
        $bad = $lines;
        $i = array_search('{"$table":"planets"}', $bad, true);
        array_splice($bad, $i + 1, 0, [json_encode(['planet_id' => 99, 'planet_name' => 'Nowhere', 'sector_id' => 9999])]);
        $endAt = count($bad) - 1;
        $end = json_decode($bad[$endAt], true);
        $end['$end']['rows']['planets']++;
        $bad[$endAt] = json_encode($end);
        file_put_contents(self::$dir . '/bnt-bad.bnt.gz', gzencode(implode("\n", $bad) . "\n"));
        $r = $this->backups()->restore('bnt-bad.bnt.gz', false);
        $this->assertFalse($r['success']);
        $this->assertContains('Nothing restored', $r['error']);
        $this->assertSame(['Kept'], array_column(self::$db->fetchAll('SELECT planet_name FROM planets'), 'planet_name'));

        $this->assertSame('No such backup', $this->backups()->restore('../etc/passwd')['error']);
        $this->assertFalse(BackupService::validName('x.bnt.gz/../../a.bnt.gz'));
        $this->assertSame('Not a BlackNova Traders backup (or made by a newer version)', $this->backups()->import(__FILE__)['error']);
        $this->assertTrue($this->backups()->import($path)['success']);
    }

    public function testAutomaticBackupsKeepOnlyTheNewest(): void
    {
        foreach (glob(self::$dir . '/*.bnt.gz') ?: [] as $f) {
            unlink($f);
        }
        $this->backups()->create('manual');
        for ($i = 0; $i < 4; $i++) {
            $this->assertContains('Backup bnt-', $this->backups()->autoBackup());
        }
        $kinds = array_count_values(array_column($this->backups()->list(), 'kind'));
        $this->assertSame([2, 1], [$kinds['auto'], $kinds['manual']]);
    }
}
