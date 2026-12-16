<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Services\Migrator;

/** Browser database setup: installing schema.sql into an empty database and applying tracked migrations. */
class MigratorTest extends DbTestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function migrator(?string $root = null): Migrator
    {
        return new Migrator($this->db(), $root ?? self::root());
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->db()->execute('TRUNCATE schema_migrations');
    }

    private static function bin(string $b): string
    {
        $pgBin = getenv('PG_BIN') ?: '';
        return ($pgBin ? rtrim($pgBin, '/') . '/' : '') . $b;
    }

    /** Run $fn against a brand-new empty database, then restore the class database connection. */
    private function withEmptyDatabase(callable $fn): void
    {
        $name = self::$dbName . '_empty';
        exec('LC_ALL=en_US.UTF-8 ' . escapeshellarg(self::bin('createdb')) . ' ' . escapeshellarg($name) . ' 2>&1');
        $ref = new \ReflectionProperty(Database::class, 'connection');
        $saved = $ref->getValue();
        $ref->setValue(null, null);
        $config = self::$config;
        $config['database']['database'] = $name;
        try {
            $fn(new Database($config));
        } finally {
            $ref->setValue(null, null);   // closes the empty database's connection
            $ref->setValue(null, $saved);
            exec(escapeshellarg(self::bin('dropdb')) . ' --if-exists ' . escapeshellarg($name) . ' 2>&1');
        }
    }

    public function testAnOldPostgreSqlIsRefusedAndNamed(): void
    {
        // The test server is new enough; the version is read and shown.
        $this->assertNull($this->migrator()->serverTooOld());
        $this->assertMatchesVersion($this->migrator()->serverVersion());

        // A server reporting PostgreSQL 15 is refused for install and migrate, with the reason (issue #108).
        $old = new class([]) extends Database {
            public function fetchOne(string $sql, array $params = []): ?array
            {
                return match ($sql) {
                    'SHOW server_version_num' => ['server_version_num' => '150008'],
                    'SHOW server_version' => ['server_version' => '15.8 (Debian 15.8-1)'],
                    default => null,
                };
            }
            public function getConnection(): \PDO
            {
                throw new \LogicException('not used');
            }
        };
        $m = new Migrator($old, self::root());
        $this->assertSame('15.8', $m->serverVersion());
        $this->assertContains('PostgreSQL 15.8; the game needs PostgreSQL 16 or newer', (string)$m->serverTooOld());
        $this->assertSame([false, $m->serverTooOld()], [$m->install()['success'], $m->install()['error']]);
        $this->assertSame([false, []], [$m->migrate()['success'], $m->migrate()['results']]);
    }

    private function assertMatchesVersion(?string $v): void
    {
        $this->assertTrue($v !== null && preg_match('/^\d+(\.\d+)?/', $v) === 1, (string)$v);
    }

    public function testEveryMigrationFileHasAPlaceInTheOrder(): void
    {
        $names = array_map(fn($f) => basename($f, '.sql'), glob(self::root() . '/database/migrations/*.sql'));
        sort($names);
        $ordered = Migrator::ORDER;
        sort($ordered);
        $this->assertSame($ordered, $names, 'Migrator::ORDER lists exactly the files in database/migrations/');
        $this->assertSame(Migrator::ORDER[count(Migrator::ORDER) - 1], array_key_last($this->migrator()->files()), 'new migrations go at the end');
    }

    public function testInstallLoadsTheSchemaIntoAnEmptyDatabaseOnlyOnce(): void
    {
        $this->withEmptyDatabase(function (Database $db) {
            $m = new Migrator($db, self::root());
            $this->assertFalse($m->schemaInstalled(), 'empty to begin with');
            $this->assertTrue($m->gameTablesMissing());
            $r = $m->install();
            $this->assertTrue($r['success'], $r['error'] ?? '');
            $this->assertContains('migrations recorded as applied', $r['message']);
            $this->assertTrue($m->schemaInstalled());
            $this->assertFalse($m->gameTablesMissing());
            $this->assertSame([], $m->pending(), 'a fresh install has every migration already');
            $this->assertTrue((int)$db->fetchOne('SELECT COUNT(*) AS c FROM scheduler_tasks')['c'] >= 15, 'seed rows loaded');

            $again = $m->install();
            $this->assertFalse($again['success'], 'refuses once a schema exists');
            $this->assertContains('already has tables', $again['error']);
        });
    }

    public function testInstallRefusesADatabaseWithAnyTable(): void
    {
        $this->withEmptyDatabase(function (Database $db) {
            $db->execute('CREATE TABLE someone_elses (id INT)');
            $r = (new Migrator($db, self::root()))->install();
            $this->assertFalse($r['success']);
            $this->assertNull($db->fetchOne("SELECT to_regclass('public.ships') AS t")['t'], 'nothing loaded');
        });
    }

    public function testAnUntrackedServerAppliesEverythingOnceAndRecordsIt(): void
    {
        $m = $this->migrator();
        $this->assertTrue($m->untracked(), 'no rows yet: a server from before tracking');
        $this->assertCount(count(Migrator::ORDER), $m->pending());
        $r = $m->migrate();
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertCount(count(Migrator::ORDER), $r['results']);
        foreach ($r['results'] as $row) {
            $this->assertTrue($row['ok'], $row['name'] . ': ' . ($row['error'] ?? ''));
        }
        $this->assertSame([], $m->pending());
        $this->assertFalse($m->untracked());
        $this->assertSame('Nothing to apply: the database is up to date.', $m->migrate()['message']);
        $this->assertSame([], $m->migrate()['results'], 'nothing runs twice');
    }

    public function testAMissingTrackingTableIsCreated(): void
    {
        $this->db()->execute('DROP TABLE schema_migrations');
        $m = $this->migrator();
        $this->assertTrue($m->untracked());
        $this->assertCount(count(Migrator::ORDER), $m->pending(), 'status works without the table');
        $r = $m->migrate('add_admin_tools');
        $this->assertTrue($r['success'], $r['error'] ?? '');
        $this->assertSame(['add_admin_tools'], array_column($r['results'], 'name'), 'only the one asked for');
        $this->assertCount(count(Migrator::ORDER) - 1, $m->pending());
    }

    public function testAFailingMigrationRollsBackAndStopsTheRun(): void
    {
        $root = sys_get_temp_dir() . '/bnt_mig_' . bin2hex(random_bytes(4));
        mkdir($root . '/database/migrations', 0777, true);
        copy(self::root() . '/database/migrations/add_schema_migrations.sql', $root . '/database/migrations/add_schema_migrations.sql');
        file_put_contents($root . '/database/migrations/zz_a_good.sql', "-- Adds a table\nCREATE TABLE IF NOT EXISTS zz_good (id INT);\n");
        file_put_contents($root . '/database/migrations/zz_b_bad.sql', "CREATE TABLE IF NOT EXISTS zz_partial (id INT);\nSELECT 1/0;\n");
        file_put_contents($root . '/database/migrations/zz_c_after.sql', "CREATE TABLE IF NOT EXISTS zz_after (id INT);\n");
        try {
            $m = $this->migrator($root);
            $this->assertSame(['add_schema_migrations', 'zz_a_good', 'zz_b_bad', 'zz_c_after'], array_keys($m->files()));
            $this->assertSame('Adds a table', $m->status()[1]['description']);
            $r = $m->migrate();
            $this->assertFalse($r['success']);
            $this->assertSame(['add_schema_migrations', 'zz_a_good', 'zz_b_bad'], array_column($r['results'], 'name'));
            $this->assertFalse($r['results'][2]['ok']);
            $this->assertContains('division by zero', $r['results'][2]['error']);
            $this->assertContains('zz_b_bad failed and was rolled back; 1 later migration was not run', $r['error']);
            $this->assertNotNull($this->db()->fetchOne("SELECT to_regclass('public.zz_good') AS t")['t'], 'earlier migration kept');
            $this->assertNull($this->db()->fetchOne("SELECT to_regclass('public.zz_partial') AS t")['t'], 'failed migration rolled back');
            $this->assertNull($this->db()->fetchOne("SELECT to_regclass('public.zz_after') AS t")['t'], 'later migration not run');
            $this->assertSame(['zz_b_bad', 'zz_c_after'], $m->pending());

            // Fix the file and carry on.
            file_put_contents($root . '/database/migrations/zz_b_bad.sql', "CREATE TABLE IF NOT EXISTS zz_partial (id INT);\n");
            $this->assertTrue($m->migrate()['success']);
            $this->assertSame([], $m->pending());
        } finally {
            $this->db()->execute('DROP TABLE IF EXISTS zz_good, zz_partial, zz_after');
            array_map('unlink', glob($root . '/database/migrations/*.sql'));
            rmdir($root . '/database/migrations');
            rmdir($root . '/database');
            rmdir($root);
        }
    }

    public function testAChangedFileIsFlaggedAndCanBeRunAgain(): void
    {
        $m = $this->migrator();
        $m->migrate();
        $this->db()->execute("UPDATE schema_migrations SET checksum = REPEAT('0', 40) WHERE name = 'add_milestones'");
        $row = array_values(array_filter($m->status(), fn($s) => $s['name'] === 'add_milestones'))[0];
        $this->assertTrue($row['applied'] && $row['changed']);
        $this->assertSame([], $m->pending(), 'a changed file is not pending');
        $this->assertSame([], $m->migrate()['results'], 'and is not re-run by Apply all');
        $r = $m->migrate('add_milestones');
        $this->assertSame(['add_milestones'], array_column($r['results'], 'name'), 'but can be run again on its own');
        $row = array_values(array_filter($m->status(), fn($s) => $s['name'] === 'add_milestones'))[0];
        $this->assertFalse($row['changed']);
        $this->assertFalse($m->migrate('nope')['success']);
    }

    /** A scratch migrations folder holding the tracking table's file and the given extra files (name => SQL). */
    private function scratchRoot(array $files): string
    {
        $root = sys_get_temp_dir() . '/bnt_mig_' . bin2hex(random_bytes(4));
        mkdir($root . '/database/migrations', 0777, true);
        copy(self::root() . '/database/migrations/add_schema_migrations.sql', $root . '/database/migrations/add_schema_migrations.sql');
        foreach ($files as $name => $sql) {
            file_put_contents($root . '/database/migrations/' . $name . '.sql', $sql);
        }
        return $root;
    }

    private function removeScratchRoot(string $root): void
    {
        array_map('unlink', glob($root . '/database/migrations/*.sql'));
        rmdir($root . '/database/migrations');
        rmdir($root . '/database');
        rmdir($root);
    }

    public function testAMigrationBlockedByAnotherConnectionGivesUpAndRollsBack(): void
    {
        $root = $this->scratchRoot(['zz_lock' => "CREATE TABLE IF NOT EXISTS zz_lock_new (id INT);\nALTER TABLE zz_locked ADD COLUMN IF NOT EXISTS extra INT;\n"]);
        $this->db()->execute('CREATE TABLE zz_locked (id INT)');
        $holder = $this->otherConnection();
        try {
            $holder->exec('BEGIN');
            $holderPid = (int)$holder->query('SELECT pg_backend_pid()')->fetchColumn();
            $holder->exec('LOCK TABLE zz_locked IN ACCESS EXCLUSIVE MODE');

            $m = new Migrator($this->db(), $root, ['migration_lock_timeout' => 1]);
            $started = microtime(true);
            $r = $m->migrate();
            $this->assertLessThan(8, microtime(true) - $started, 'gives up after the lock timeout instead of waiting for PHP to be killed');
            $this->assertFalse($r['success']);
            $this->assertContains('zz_lock waited 1 s for a table another connection is using and was rolled back; nothing changed. '
                . 'Try again, or end the connection holding it below.', $r['error']);
            $this->assertContains("connection $holderPid (idle in transaction", $r['error'], 'names the holder');
            $last = end($r['results']);
            $this->assertFalse($last['ok']);
            $this->assertSame($holderPid, $last['blockers'][0]['pid']);
            $this->assertNull($this->db()->fetchOne("SELECT to_regclass('public.zz_lock_new') AS t")['t'], 'the whole migration was rolled back');
            $this->assertSame(['zz_lock'], $m->pending(), 'and is still pending');

            // The holder is listed (the default list only shows transactions open for a few seconds), and only listed pids can be ended.
            $this->assertSame([], array_filter($m->openTransactions(), fn($t) => $t['pid'] === $holderPid), 'a new transaction is not listed by default');
            $open = array_values(array_filter($m->openTransactions(0), fn($t) => $t['pid'] === $holderPid));
            $this->assertCount(1, $open);
            $this->assertSame('idle in transaction', $open[0]['state']);
            $this->assertContains('LOCK TABLE zz_locked', $open[0]['query']);
            $own = (int)$this->db()->fetchOne('SELECT pg_backend_pid() AS p')['p'];
            $this->assertSame([], array_filter($m->openTransactions(0), fn($t) => $t['pid'] === $own), 'never lists this connection');
            foreach ([$own, 1, 2147483000] as $bad) {
                $res = $m->terminate($bad, 0);
                $this->assertFalse($res['success'], "pid $bad refused");
                $this->assertContains('was left alone', $res['error']);
            }
            $this->assertFalse($m->terminate($holderPid)['success'], 'too young for the default list, so refused');
            $holder->query('SELECT 1');   // still alive after the refusals

            $res = $m->terminate($holderPid, 0);
            $this->assertTrue($res['success'], $res['error'] ?? '');
            $this->assertContains("Connection $holderPid was ended", $res['message']);
            usleep(200000);
            $this->assertSame([], array_filter($m->openTransactions(0), fn($t) => $t['pid'] === $holderPid));

            $r = $m->migrate();
            $this->assertTrue($r['success'], $r['error'] ?? '');
            $this->assertNotNull($this->db()->fetchOne("SELECT to_regclass('public.zz_lock_new') AS t")['t']);
        } finally {
            $holder = null;
            usleep(200000);
            $this->db()->execute('DROP TABLE IF EXISTS zz_locked, zz_lock_new');
            $this->removeScratchRoot($root);
        }
    }

    public function testASlowMigrationIsStoppedByTheStatementTimeout(): void
    {
        $root = $this->scratchRoot(['zz_slow' => "CREATE TABLE IF NOT EXISTS zz_slow_new (id INT);\nSELECT pg_sleep(5);\n"]);
        try {
            $m = new Migrator($this->db(), $root, ['migration_statement_timeout' => 1]);
            $started = microtime(true);
            $r = $m->migrate();
            $this->assertLessThan(4, microtime(true) - $started);
            $this->assertFalse($r['success']);
            $this->assertContains('zz_slow ran longer than 1 s and was rolled back; nothing changed.', $r['error']);
            $this->assertNull($this->db()->fetchOne("SELECT to_regclass('public.zz_slow_new') AS t")['t']);
            $this->assertSame(['zz_slow'], $m->pending());
            $this->assertSame('0', $this->db()->fetchOne('SHOW lock_timeout')['lock_timeout'], 'SET LOCAL does not outlive the transaction');
        } finally {
            $this->db()->execute('DROP TABLE IF EXISTS zz_slow_new');
            $this->removeScratchRoot($root);
        }
    }

    public function testChecksumIgnoresLineEndings(): void
    {
        $a = tempnam(sys_get_temp_dir(), 'mig');
        $b = tempnam(sys_get_temp_dir(), 'mig');
        file_put_contents($a, "SELECT 1;\nSELECT 2;\n");
        file_put_contents($b, "SELECT 1;\r\nSELECT 2;\r\n");
        $this->assertSame(Migrator::checksum($a), Migrator::checksum($b));
        unlink($a);
        unlink($b);
    }
}
